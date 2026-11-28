<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Bank;
use App\Models\Customer;
use App\Models\DayBookEntry;
use App\Models\DaybookOpeningBalance;
use App\Models\Factory;
use App\Models\Land;
use App\Models\LandType;
use App\Models\Party;
use App\Models\PartyCategory;
use App\Models\PartySubCategory;
use App\Models\Plot;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\PlotBooking;
use App\Models\ProjectPlot;
use App\Models\PurchaseFile;
use App\Models\FileSaleRecord;
use App\Models\Sale;
use App\Models\SaleParticipant;
use App\Models\Setting;
use App\Support\DaybookVoucher;
use App\Support\FileSaleRecordService;
use App\Support\LandMeasure;
use App\Support\SocietyLandSaleFile;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DayBookController extends Controller
{
    /**
     * Party sub-categories limited to "Construction & Material" (Factory expenses UI).
     *
     * @return \Illuminate\Support\Collection<int, array{id:int,label:string,unit:?string}>
     */
    private function factoryConstructionSubCategoriesJsonPayload(): Collection
    {
        return PartySubCategory::query()
            ->select(['id', 'name', 'unit', 'category_id'])
            ->whereHas('category', fn ($q) => $q->where('name', 'Construction & Material'))
            ->orderBy('name')
            ->get()
            ->map(fn (PartySubCategory $sc) => [
                'id' => $sc->id,
                'label' => $sc->name,
                'unit' => $sc->unit,
            ])
            ->values();
    }

    /**
     * Closing balance for a calendar day: carried opening + petty cash + entries.
     */
    private function computeClosingForDate(Carbon $day): float
    {
        $dateStr = $day->toDateString();
        $rec = DaybookOpeningBalance::query()
            ->where('balance_date', $dateStr)
            ->first();
        $openingCarried = $rec ? (float) $rec->amount : 0.0;
        $petty = $rec ? (float) $rec->petty_cash : 0.0;

        $entries = DayBookEntry::query()
            ->whereDate('entry_date', $day)
            ->orderBy('id')
            ->get();

        $running = $openingCarried + $petty;
        foreach ($entries as $e) {
            if (! $e->affectsCash()) {
                continue;
            }
            if ($e->type === DayBookEntry::TYPE_CASH_IN) {
                $running += (float) $e->amount;
            } else {
                $running -= (float) $e->amount;
            }
        }

        return $running;
    }

    /**
     * True when the previous calendar day has ledger activity — then this day's carried opening must equal that day's closing.
     */
    private function shouldCarryOpeningFromPreviousDay(Carbon $day): bool
    {
        $prev = $day->copy()->subDay();
        $prevClosing = $this->computeClosingForDate($prev);
        $prevRec = DaybookOpeningBalance::query()
            ->where('balance_date', $prev->toDateString())
            ->first();
        $prevOpeningCarried = $prevRec ? (float) $prevRec->amount : 0.0;
        $prevPetty = $prevRec ? (float) $prevRec->petty_cash : 0.0;
        $prevHasEntries = DayBookEntry::query()->whereDate('entry_date', $prev)->exists();

        return $prevClosing != 0.0
            || $prevHasEntries
            || $prevOpeningCarried != 0.0
            || $prevPetty != 0.0;
    }

    /**
     * Next day's opening must match previous day's closing when the previous day has any ledger activity.
     * If the previous day is completely empty (no opening, no entries), keep this day's stored opening so a starting balance can be set once.
     */
    private function syncOpeningFromPreviousDay(Carbon $day): void
    {
        $dateStr = $day->toDateString();

        if ($this->shouldCarryOpeningFromPreviousDay($day)) {
            $prevClosing = $this->computeClosingForDate($day->copy()->subDay());
            DaybookOpeningBalance::updateOrCreate(
                ['balance_date' => $dateStr],
                ['amount' => $prevClosing]
            );
        } else {
            DaybookOpeningBalance::firstOrCreate(
                ['balance_date' => $dateStr],
                ['amount' => 0, 'petty_cash' => 0]
            );
        }
    }

    /**
     * Normalised from/to for ledger (party handled separately).
     * Empty date fields use defaults (month start → today). Request preserves blank inputs for the form.
     *
     * @return array{from: Carbon, to: Carbon, from_input: string, to_input: string}
     */
    private function ledgerDateRangeFromRequest(Request $request): array
    {
        $fromRaw = $request->input('from');
        $toRaw = $request->input('to');

        $request->merge([
            'from' => ($fromRaw !== null && $fromRaw !== '') ? $fromRaw : null,
            'to' => ($toRaw !== null && $toRaw !== '') ? $toRaw : null,
        ]);

        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $dates = $this->normalizeLedgerDates($validated['from'] ?? null, $validated['to'] ?? null);

        return [
            'from' => $dates['from'],
            'to' => $dates['to'],
            'from_input' => ($fromRaw !== null && $fromRaw !== '') ? (string) $fromRaw : '',
            'to_input' => ($toRaw !== null && $toRaw !== '') ? (string) $toRaw : '',
        ];
    }

    /**
     * @param  mixed  $fromRaw
     * @param  mixed  $toRaw
     * @return array{from: Carbon, to: Carbon}
     */
    private function normalizeLedgerDates($fromRaw, $toRaw): array
    {
        $to = ! empty($toRaw)
            ? Carbon::parse($toRaw)->startOfDay()
            : Carbon::today();
        $from = ! empty($fromRaw)
            ? Carbon::parse($fromRaw)->startOfDay()
            : $to->copy()->startOfMonth();

        if ($from->gt($to)) {
            $tmp = $from->copy();
            $from = $to->copy();
            $to = $tmp;
        }

        if ($from->diffInDays($to) >= 366) {
            $from = $to->copy()->subDays(365);
        }

        return [
            'from' => $from,
            'to' => $to,
        ];
    }

    /**
     * One calendar day of daybook (opening, petty, entries, closing) for reports / ledger.
     * With $partyId set, only rows linked to that party are included and running balance continues from $partyRunningStart.
     *
     * @return array<string, mixed>|null
     */
    private function buildSingleDayLedger(Carbon $day, ?int $partyId = null, float $partyRunningStart = 0.0): ?array
    {
        $dateStr = $day->toDateString();
        $this->syncOpeningFromPreviousDay($day);

        $openingRecord = DaybookOpeningBalance::query()
            ->where('balance_date', $dateStr)
            ->first();
        if (! $openingRecord) {
            return null;
        }

        $openingAmount = (float) $openingRecord->amount;
        $pettyCashAmount = (float) $openingRecord->petty_cash;

        $prevDay = $day->copy()->subDay();
        $previousDayClosing = $this->computeClosingForDate($prevDay);

        $entriesQuery = DayBookEntry::query()
            ->whereDate('entry_date', $day)
            ->with('paidByParty')
            ->orderBy('id');

        if ($partyId !== null) {
            $entriesQuery
                ->where('link_type', DayBookEntry::LINK_PARTY)
                ->where('link_id', $partyId);
        }

        $entries = $entriesQuery->get();

        if ($partyId !== null) {
            $cashIn = (float) DayBookEntry::query()
                ->whereDate('entry_date', $day)
                ->where('type', DayBookEntry::TYPE_CASH_IN)
                ->where('link_type', DayBookEntry::LINK_PARTY)
                ->where('link_id', $partyId)
                ->sum('amount');
            $cashOut = (float) DayBookEntry::query()
                ->whereDate('entry_date', $day)
                ->where('type', DayBookEntry::TYPE_CASH_OUT)
                ->where('link_type', DayBookEntry::LINK_PARTY)
                ->where('link_id', $partyId)
                ->sum('amount');

            $running = $partyRunningStart;
            $tableRows = [];
            foreach ($entries as $e) {
                $signedDelta = $e->type === DayBookEntry::TYPE_CASH_IN
                    ? (float) $e->amount
                    : -(float) $e->amount;
                if ($e->type === DayBookEntry::TYPE_CASH_IN) {
                    $running += (float) $e->amount;
                    $amountStr = '+Rs '.number_format((float) $e->amount, 0);
                    $typeLabel = 'Payment in';
                } else {
                    $running -= (float) $e->amount;
                    $amountStr = '-Rs '.number_format((float) $e->amount, 0);
                    $typeLabel = 'Payment out';
                }
                $tableRows[] = [
                    'description' => $e->description ?: '—',
                    'type_label' => $typeLabel,
                    'amount_str' => $amountStr,
                    'balance' => $running,
                    'signed_delta' => $signedDelta,
                    'settlement' => $e->getSettlementWithPaidByLabel(),
                ];
            }
            $closingBalance = $running;

            return [
                'day' => $day->copy(),
                'prevDay' => $prevDay,
                'previousDayClosing' => $previousDayClosing,
                'openingAmount' => $openingAmount,
                'pettyCashAmount' => $pettyCashAmount,
                'cashIn' => $cashIn,
                'cashOut' => $cashOut,
                'closingBalance' => $closingBalance,
                'tableRows' => $tableRows,
                'party_filter' => true,
                'party_running_open' => $partyRunningStart,
            ];
        }

        $cashIn = (float) DayBookEntry::query()
            ->whereDate('entry_date', $day)
            ->where('type', DayBookEntry::TYPE_CASH_IN)
            ->where(function ($q) {
                $q->whereNull('payment_method')
                    ->orWhere('payment_method', '!=', DayBookEntry::PAYMENT_ADJUSTMENT);
            })
            ->sum('amount');
        $cashOut = (float) DayBookEntry::query()
            ->whereDate('entry_date', $day)
            ->where('type', DayBookEntry::TYPE_CASH_OUT)
            ->where(function ($q) {
                $q->whereNull('payment_method')
                    ->orWhere('payment_method', '!=', DayBookEntry::PAYMENT_ADJUSTMENT);
            })
            ->sum('amount');

        $running = $openingAmount + $pettyCashAmount;
        $tableRows = [];
        foreach ($entries as $e) {
            $affectsCash = $e->affectsCash();
            $signedDelta = $affectsCash
                ? ($e->type === DayBookEntry::TYPE_CASH_IN ? (float) $e->amount : -(float) $e->amount)
                : 0.0;
            if ($affectsCash) {
                if ($e->type === DayBookEntry::TYPE_CASH_IN) {
                    $running += (float) $e->amount;
                } else {
                    $running -= (float) $e->amount;
                }
            }
            if ($e->type === DayBookEntry::TYPE_CASH_IN) {
                $amountStr = '+Rs '.number_format((float) $e->amount, 0);
                $typeLabel = $affectsCash ? 'Payment in' : 'Adjustment in';
            } else {
                $amountStr = '-Rs '.number_format((float) $e->amount, 0);
                $typeLabel = $affectsCash ? 'Payment out' : 'Adjustment';
            }
            $tableRows[] = [
                'description' => $e->description ?: '—',
                'type_label' => $typeLabel,
                'amount_str' => $amountStr,
                'balance' => $running,
                'signed_delta' => $signedDelta,
                'settlement' => $e->getSettlementWithPaidByLabel(),
            ];
        }
        $closingBalance = $running;

        return [
            'day' => $day->copy(),
            'prevDay' => $prevDay,
            'previousDayClosing' => $previousDayClosing,
            'openingAmount' => $openingAmount,
            'pettyCashAmount' => $pettyCashAmount,
            'cashIn' => $cashIn,
            'cashOut' => $cashOut,
            'closingBalance' => $closingBalance,
            'tableRows' => $tableRows,
            'party_filter' => false,
            'party_running_open' => 0.0,
        ];
    }

    /**
     * Balance column for ledger: negatives as (2,600,000); zero or positive as normal digits.
     */
    private function formatLedgerBalanceCell(float $value): string
    {
        if ($value < 0) {
            return '('.number_format(abs($value), 0).')';
        }

        return number_format($value, 0);
    }

    /**
     * Summary line opening balance: negative as (2,600,000); otherwise "Rs …".
     */
    private function formatLedgerOpeningSummaryLine(float $value): string
    {
        if ($value < 0) {
            return '('.number_format(abs($value), 0).')';
        }

        return 'Rs '.number_format($value, 0);
    }

    /**
     * Strip "Rs" from daybook amount_str for ledger cells; units (Rs.) are shown in column headings.
     */
    private function ledgerStatementAmountCell(string $amountStr): string
    {
        $s = trim($amountStr);
        if ($s === '' || $s === '—') {
            return '—';
        }
        $s = str_replace(['+Rs ', '-Rs ', '+Rs', '-Rs', 'Rs '], ['+', '-', '+', '-', ''], $s);
        $s = ltrim($s);

        return $s === '' ? '—' : $s;
    }

    /**
     * Flat rows for party ledger: date, payment, settlement, amount, description, balance.
     * Running balance starts at opening (from date) and follows party-linked entries in date order.
     *
     * @return list<array{date: string, payment: string, settlement: string, amount: string, description: string, description_tags: list<array{label: string, value: string}>, balance: float, balance_display: string, is_meta?: bool}>
     */
    private function ledgerStatementRows(Carbon $from, Carbon $to, int $partyId): array
    {
        $openingBase = $this->ledgerOpeningBalanceForSummary($from);
        $running = $openingBase;
        $rows = [];

        $entries = DayBookEntry::query()
            ->whereBetween('entry_date', [$from->toDateString(), $to->toDateString()])
            ->where('link_type', DayBookEntry::LINK_PARTY)
            ->where('link_id', $partyId)
            ->with(['paidByParty', 'account', 'project.landType', 'purchaseFile', 'partySubCategory.category', 'subCategory.category'])
            ->orderBy('entry_date')
            ->orderBy('id')
            ->get();

        foreach ($entries as $e) {
            if ($e->type === DayBookEntry::TYPE_CASH_IN) {
                $running += (float) $e->amount;
                $amountStr = '+Rs '.number_format((float) $e->amount, 0);
                $typeLabel = 'Payment in';
            } else {
                $running -= (float) $e->amount;
                $amountStr = '-Rs '.number_format((float) $e->amount, 0);
                $typeLabel = 'Payment out';
            }

            $rows[] = $this->ledgerStatementRowFromEntry($e, $running, $amountStr, $typeLabel);
        }

        return $rows;
    }

    /**
     * All daybook entries in range (every link type), chronological, with running balance from opening + petty on from-date.
     *
     * @return list<array{date: string, payment: string, settlement: string, amount: string, description: string, description_tags: list<array{label: string, value: string}>, balance: float, balance_display: string, is_meta?: bool}>
     */
    private function ledgerStatementRowsDateWise(Carbon $from, Carbon $to): array
    {
        $this->syncOpeningFromPreviousDay($from);
        $opening = $this->ledgerOpeningBalanceForSummary($from);
        $petty = $this->ledgerPettyCashForSummary($from);
        $running = $opening + $petty;

        $entries = DayBookEntry::query()
            ->whereBetween('entry_date', [$from->toDateString(), $to->toDateString()])
            ->with(['paidByParty', 'account', 'project.landType', 'purchaseFile', 'partySubCategory.category', 'subCategory.category'])
            ->orderBy('entry_date')
            ->orderBy('id')
            ->get();

        $rows = [];
        foreach ($entries as $e) {
            $affectsCash = $e->affectsCash();
            if ($affectsCash) {
                if ($e->type === DayBookEntry::TYPE_CASH_IN) {
                    $running += (float) $e->amount;
                } else {
                    $running -= (float) $e->amount;
                }
            }
            if ($e->type === DayBookEntry::TYPE_CASH_IN) {
                $amountStr = '+Rs '.number_format((float) $e->amount, 0);
                $typeLabel = $affectsCash ? 'Payment in' : 'Adjustment in';
            } else {
                $amountStr = '-Rs '.number_format((float) $e->amount, 0);
                $typeLabel = $affectsCash ? 'Payment out' : 'Adjustment';
            }
            $linkLabel = $e->getLinkLabel();
            $desc = ($e->description ?: '—');
            if ($linkLabel !== '' && $linkLabel !== 'Office') {
                $desc .= ' · '.$linkLabel;
            }

            $rows[] = $this->ledgerStatementRowFromEntry($e, $running, $amountStr, $typeLabel, $desc);
        }

        return $rows;
    }

    private function ledgerPettyCashForSummary(Carbon $from): float
    {
        $this->syncOpeningFromPreviousDay($from);
        $rec = DaybookOpeningBalance::query()
            ->where('balance_date', $from->toDateString())
            ->first();

        return $rec ? (float) $rec->petty_cash : 0.0;
    }

    private function earliestPartyEntryDate(int $partyId): ?Carbon
    {
        $min = DayBookEntry::query()
            ->where('link_type', DayBookEntry::LINK_PARTY)
            ->where('link_id', $partyId)
            ->min('entry_date');
        if ($min === null) {
            return null;
        }

        return Carbon::parse($min)->startOfDay();
    }

    /**
     * @return array{0: float, 1: float} [cash in, cash out] for all links in range
     */
    private function ledgerGrandTotalsAllForRange(Carbon $from, Carbon $to): array
    {
        $fromStr = $from->toDateString();
        $toStr = $to->toDateString();
        $grandCashIn = (float) DayBookEntry::query()
            ->where('entry_date', '>=', $fromStr)
            ->where('entry_date', '<=', $toStr)
            ->where('type', DayBookEntry::TYPE_CASH_IN)
            ->sum('amount');
        $grandCashOut = (float) DayBookEntry::query()
            ->where('entry_date', '>=', $fromStr)
            ->where('entry_date', '<=', $toStr)
            ->where('type', DayBookEntry::TYPE_CASH_OUT)
            ->sum('amount');

        return [$grandCashIn, $grandCashOut];
    }

    /**
     * @return array{0: float, 1: float} [cash in, cash out]
     */
    private function ledgerGrandTotalsForRange(Carbon $from, Carbon $to, int $partyId): array
    {
        $fromStr = $from->toDateString();
        $toStr = $to->toDateString();
        $grandCashIn = (float) DayBookEntry::query()
            ->where('entry_date', '>=', $fromStr)
            ->where('entry_date', '<=', $toStr)
            ->where('type', DayBookEntry::TYPE_CASH_IN)
            ->where('link_type', DayBookEntry::LINK_PARTY)
            ->where('link_id', $partyId)
            ->sum('amount');
        $grandCashOut = (float) DayBookEntry::query()
            ->where('entry_date', '>=', $fromStr)
            ->where('entry_date', '<=', $toStr)
            ->where('type', DayBookEntry::TYPE_CASH_OUT)
            ->where('link_type', DayBookEntry::LINK_PARTY)
            ->where('link_id', $partyId)
            ->sum('amount');

        return [$grandCashIn, $grandCashOut];
    }

    /**
     * Right-aligned totals block under the ledger table (web + PDF).
     *
     * @return list<array{label: string, value: string}>
     */
    private function ledgerTableFooterRows(float $openingBalanceSummary, float $grandCashIn, float $grandCashOut, array $ledgerRows): array
    {
        if ($ledgerRows === []) {
            return [
                ['label' => 'Balance', 'value' => $this->formatLedgerOpeningSummaryLine($openingBalanceSummary)],
            ];
        }

        $closing = (float) end($ledgerRows)['balance'];
        $lines = [];
        if ($openingBalanceSummary != 0.0) {
            $lines[] = ['label' => 'Opening Balance', 'value' => $this->formatLedgerOpeningSummaryLine($openingBalanceSummary)];
        }
        if ($grandCashIn > 0.0) {
            $lines[] = ['label' => 'Total Received', 'value' => 'Rs '.number_format($grandCashIn, 0)];
        }
        if ($grandCashOut > 0.0) {
            $lines[] = ['label' => 'Total Given', 'value' => 'Rs '.number_format($grandCashOut, 0)];
        }
        $lines[] = ['label' => 'Closing Balance', 'value' => $this->formatLedgerOpeningSummaryLine($closing)];

        return $lines;
    }

    /**
     * Carried cash opening on the first day of the ledger range (for summary line, not table rows).
     */
    private function ledgerOpeningBalanceForSummary(Carbon $from): float
    {
        $this->syncOpeningFromPreviousDay($from);
        $rec = DaybookOpeningBalance::query()
            ->where('balance_date', $from->toDateString())
            ->first();

        return $rec ? (float) $rec->amount : 0.0;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, DayBookEntry>  $entries
     * @return array{
     *     cash: array{in: float, out: float, net: float},
     *     bank: array{
     *         in: float,
     *         out: float,
     *         net: float,
     *         payorder: array{in: float, out: float, net: float},
     *         cheque: array{in: float, out: float, net: float},
     *         online: array{in: float, out: float, net: float},
     *     }
     * }
     */
    private function daybookPaymentBreakdown(Collection $entries): array
    {
        $methods = [
            DayBookEntry::PAYMENT_CASH => ['in' => 0.0, 'out' => 0.0],
            DayBookEntry::PAYMENT_PAYORDER => ['in' => 0.0, 'out' => 0.0],
            DayBookEntry::PAYMENT_CHEQUE => ['in' => 0.0, 'out' => 0.0],
            DayBookEntry::PAYMENT_ONLINE => ['in' => 0.0, 'out' => 0.0],
            DayBookEntry::PAYMENT_CASH_DEPOSIT => ['in' => 0.0, 'out' => 0.0],
        ];

        foreach ($entries as $entry) {
            $method = $entry->payment_method;
            if ($method === null || $method === '') {
                $method = DayBookEntry::PAYMENT_CASH;
            }
            if (! isset($methods[$method])) {
                continue;
            }

            $amount = (float) $entry->amount;
            if ($entry->type === DayBookEntry::TYPE_CASH_IN) {
                $methods[$method]['in'] += $amount;
            } else {
                $methods[$method]['out'] += $amount;
            }
        }

        $withNet = static function (array $bucket): array {
            return [
                'in' => $bucket['in'],
                'out' => $bucket['out'],
                'net' => $bucket['in'] - $bucket['out'],
                'total' => $bucket['in'] + $bucket['out'],
            ];
        };

        $cash = $withNet($methods[DayBookEntry::PAYMENT_CASH]);
        $payorder = $withNet($methods[DayBookEntry::PAYMENT_PAYORDER]);
        $cheque = $withNet($methods[DayBookEntry::PAYMENT_CHEQUE]);
        $online = $withNet($methods[DayBookEntry::PAYMENT_ONLINE]);
        $cashDeposit = $withNet($methods[DayBookEntry::PAYMENT_CASH_DEPOSIT]);

        $bankIn = $payorder['in'] + $cheque['in'] + $online['in'] + $cashDeposit['in'];
        $bankOut = $payorder['out'] + $cheque['out'] + $online['out'] + $cashDeposit['out'];

        return [
            'cash' => $cash,
            'bank' => [
                'in' => $bankIn,
                'out' => $bankOut,
                'net' => $bankIn - $bankOut,
                'total' => $bankIn + $bankOut,
                'payorder' => $payorder,
                'cheque' => $cheque,
                'online' => $online,
                'cash_deposit' => $cashDeposit,
            ],
        ];
    }

    public function index(Request $request)
    {
        $day = $request->filled('date')
            ? Carbon::parse($request->date)->startOfDay()
            : (Setting::daybookDefaultCalendarDay() ?? Carbon::today());

        $dateStr = $day->toDateString();

        $this->syncOpeningFromPreviousDay($day);

        $entries = DayBookEntry::query()
            ->whereDate('entry_date', $day)
            ->with(['partySubCategory.category', 'purchaseFile', 'paidByParty', 'account'])
            ->orderBy('id')
            ->get();

        $openingRecord = DaybookOpeningBalance::query()
            ->where('balance_date', $dateStr)
            ->firstOrFail();
        $openingAmount = (float) $openingRecord->amount;
        $pettyCashAmount = (float) $openingRecord->petty_cash;

        $prevDay = $day->copy()->subDay();
        $previousDayClosing = $this->computeClosingForDate($prevDay);

        $cashIn = (float) DayBookEntry::query()
            ->whereDate('entry_date', $day)
            ->where('type', DayBookEntry::TYPE_CASH_IN)
            ->where(function ($q) {
                $q->whereNull('payment_method')
                    ->orWhere('payment_method', '!=', DayBookEntry::PAYMENT_ADJUSTMENT);
            })
            ->sum('amount');
        $cashOut = (float) DayBookEntry::query()
            ->whereDate('entry_date', $day)
            ->where('type', DayBookEntry::TYPE_CASH_OUT)
            ->where(function ($q) {
                $q->whereNull('payment_method')
                    ->orWhere('payment_method', '!=', DayBookEntry::PAYMENT_ADJUSTMENT);
            })
            ->sum('amount');

        $running = $openingAmount + $pettyCashAmount;
        foreach ($entries as $e) {
            if (! $e->affectsCash()) {
                continue;
            }
            if ($e->type === DayBookEntry::TYPE_CASH_IN) {
                $running += (float) $e->amount;
            } else {
                $running -= (float) $e->amount;
            }
        }
        $closingBalance = $running;

        $paymentBreakdown = $this->daybookPaymentBreakdown($entries);

        $projects = Project::orderBy('name')->get();
        $parties = Party::orderBy('name')->get();
        $partySubCategories = PartySubCategory::query()
            ->with('category')
            ->orderBy('category_id')
            ->orderBy('name')
            ->get();

        $landTypes = LandType::orderBy('name')->get();
        $partyCategories = PartyCategory::orderBy('name')->get();
        $customers = Customer::query()->orderBy('name')->get(['id', 'name']);

        $daybookProjectIdDefault = '';
        $daybookPurchaseFileIdDefault = '';
        if ($request->filled('project') && Project::query()->whereKey((int) $request->query('project'))->exists()) {
            $daybookProjectIdDefault = (string) (int) $request->query('project');
            if ($request->filled('purchase_file_id')) {
                $fileOk = PurchaseFile::query()
                    ->whereKey((int) $request->query('purchase_file_id'))
                    ->where('project_id', (int) $daybookProjectIdDefault)
                    ->exists();
                if ($fileOk) {
                    $daybookPurchaseFileIdDefault = (string) (int) $request->query('purchase_file_id');
                }
            }
        }

        $canEditOpening = ! $this->shouldCarryOpeningFromPreviousDay($day);

        return view('daybook.index', [
            'day' => $day,
            'prevDay' => $prevDay,
            'entries' => $entries,
            'openingRecord' => $openingRecord,
            'openingAmount' => $openingAmount,
            'canEditOpening' => $canEditOpening,
            'pettyCashAmount' => $pettyCashAmount,
            'previousDayClosing' => $previousDayClosing,
            'cashIn' => $cashIn,
            'cashOut' => $cashOut,
            'closingBalance' => $closingBalance,
            'paymentBreakdown' => $paymentBreakdown,
            'projects' => $projects,
            'daybookProjectsJson' => $this->daybookProjectsJsonPayload(),
            'factoryConstructionSubCategoriesJson' => $this->factoryConstructionSubCategoriesJsonPayload(),
            'parties' => $parties,
            'partySubCategories' => $partySubCategories,
            'partyCategories' => $partyCategories,
            'landTypes' => $landTypes,
            'customers' => $customers,
            'daybookProjectIdDefault' => $daybookProjectIdDefault,
            'daybookPurchaseFileIdDefault' => $daybookPurchaseFileIdDefault,
        ]);
    }

    /**
     * Daily entry report: filter day_book_entries by entry_date or created_at range.
     */
    public function dailyEntryReport(Request $request)
    {
        $data = $this->buildDailyEntryReportData($request);

        return view('daybook.daily-entry-report', $data);
    }

    /**
     * Stream daily entry report PDF inline (open in browser tab).
     */
    public function dailyEntryReportPdf(Request $request)
    {
        $data = $this->buildDailyEntryReportData($request);
        abort_unless($data['filtered'], 422, 'Choose From and To dates first.');

        $generatedAt = now();
        $pdf = Pdf::loadView('daybook.daily-entry-report-pdf', array_merge($data, [
            'generatedAt' => $generatedAt,
        ]));
        $pdf->setPaper('a4', 'landscape');

        $filename = 'daily-entry-report-'.$data['from'].'_to_'.$data['to'].'.pdf';

        return $pdf->stream($filename);
    }

    /**
     * Download daily entry report as Excel-compatible CSV.
     */
    public function dailyEntryReportExcel(Request $request)
    {
        $data = $this->buildDailyEntryReportData($request);
        abort_unless($data['filtered'], 422, 'Choose From and To dates first.');

        /** @var Collection<int, DayBookEntry> $entries */
        $entries = $data['entries'];
        $filterBy = $data['filterBy'];
        $from = $data['from'];
        $to = $data['to'];
        $cashIn = $data['cashIn'];
        $cashOut = $data['cashOut'];
        $closingBalance = $data['closingBalance'];

        $filename = 'daily-entry-report-'.$from.'_to_'.$to.'.csv';

        return response()->streamDownload(function () use ($entries, $filterBy, $from, $to, $cashIn, $cashOut, $closingBalance) {
            $out = fopen('php://output', 'w');
            // UTF-8 BOM so Excel opens Urdu/special chars correctly
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                'Daily entry report',
                $filterBy === 'created_at' ? 'Created at' : 'Entry date',
                $from.' to '.$to,
            ]);
            fputcsv($out, []);
            fputcsv($out, [
                'Sr # / Voucher',
                'Date',
                'Created at',
                'Project',
                'File',
                'Linked to',
                'Party sub category',
                'Description',
                'Settlement',
                'Payment',
                'Amount (Rs)',
                'Balance (Rs)',
            ]);

            foreach ($entries as $i => $e) {
                $isCashIn = $e->type === DayBookEntry::TYPE_CASH_IN;
                $createdAtPk = $e->created_at
                    ? $e->created_at->copy()->timezone('Asia/Karachi')
                    : null;
                $settlementLabel = $e->getSettlementLabel();
                $partySubCategoryLabel = $e->getPartySubCategoryLabel();
                $fileLabel = $e->getPurchaseFileLabel();
                $projectLabel = $e->project?->name ?? '';
                if ($e->project?->landType?->name) {
                    $projectLabel .= ' ('.$e->project->landType->name.')';
                }

                fputcsv($out, [
                    ($i + 1).' / '.$e->getVoucherNumber(),
                    $e->entry_date->format('Y-m-d'),
                    $createdAtPk ? $createdAtPk->format('Y-m-d H:i:s') : '',
                    $projectLabel,
                    $fileLabel !== '—' ? $fileLabel : '',
                    $e->getLinkLabel(),
                    $partySubCategoryLabel !== '—' ? $partySubCategoryLabel : '',
                    $e->description ?: '',
                    $settlementLabel !== '—' ? $settlementLabel : '',
                    $isCashIn ? 'Payment in' : 'Payment out',
                    number_format((float) $e->amount, 2, '.', ''),
                    number_format((float) $e->running_balance, 2, '.', ''),
                ]);
            }

            fputcsv($out, []);
            fputcsv($out, ['', '', '', '', '', '', '', '', '', 'Payment in', number_format($cashIn, 2, '.', ''), '']);
            fputcsv($out, ['', '', '', '', '', '', '', '', '', 'Payment out', number_format($cashOut, 2, '.', ''), '']);
            fputcsv($out, ['', '', '', '', '', '', '', '', '', 'Net', number_format($cashIn - $cashOut, 2, '.', ''), number_format($closingBalance, 2, '.', '')]);

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return array{
     *     filterBy: string,
     *     from: ?string,
     *     to: ?string,
     *     filtered: bool,
     *     entries: Collection<int, DayBookEntry>,
     *     cashIn: float,
     *     cashOut: float,
     *     closingBalance: float
     * }
     */
    private function buildDailyEntryReportData(Request $request): array
    {
        $filterBy = $request->query('filter_by', 'date') === 'created_at' ? 'created_at' : 'date';

        $parseDate = static function (?string $value): ?string {
            if ($value === null || trim($value) === '') {
                return null;
            }
            try {
                return Carbon::parse($value)->toDateString();
            } catch (\Throwable) {
                return null;
            }
        };

        $from = $parseDate($request->query('from'));
        $to = $parseDate($request->query('to'));
        $filtered = $request->boolean('_filter') || ($from !== null && $to !== null);

        if ($from && $to && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        $entries = collect();
        $cashIn = 0.0;
        $cashOut = 0.0;
        $closingBalance = 0.0;

        if ($filtered && $from && $to) {
            $query = DayBookEntry::query()
                ->with(['project.landType', 'partySubCategory.category', 'subCategory.category', 'purchaseFile', 'paidByParty', 'account']);

            // Oldest first so running balance reads top → bottom.
            if ($filterBy === 'created_at') {
                $query
                    ->where('created_at', '>=', Carbon::parse($from)->startOfDay())
                    ->where('created_at', '<=', Carbon::parse($to)->endOfDay())
                    ->orderBy('created_at')
                    ->orderBy('id');
            } else {
                $query
                    ->whereBetween('entry_date', [$from, $to])
                    ->orderBy('entry_date')
                    ->orderBy('id');
            }

            $running = 0.0;
            $entries = $query->get()->map(function (DayBookEntry $e) use (&$running, &$cashIn, &$cashOut) {
                $amount = (float) $e->amount;
                if ($e->type === DayBookEntry::TYPE_CASH_IN) {
                    $running += $amount;
                    $cashIn += $amount;
                } else {
                    $running -= $amount;
                    $cashOut += $amount;
                }
                $e->setAttribute('running_balance', $running);

                return $e;
            });
            $closingBalance = $running;
        }

        return [
            'filterBy' => $filterBy,
            'from' => $from,
            'to' => $to,
            'filtered' => (bool) ($filtered && $from && $to),
            'entries' => $entries,
            'cashIn' => $cashIn,
            'cashOut' => $cashOut,
            'closingBalance' => $closingBalance,
        ];
    }

    /**
     * Global searchable list of recent daybook lines (separate from the daily daybook screen).
     */
    public function entries(Request $request)
    {
        $parseDate = static function (?string $value): ?string {
            if ($value === null || trim($value) === '') {
                return null;
            }
            try {
                return Carbon::parse($value)->toDateString();
            } catch (\Throwable) {
                return null;
            }
        };

        $dateFrom = $parseDate($request->query('date_from'));
        $dateTo = $parseDate($request->query('date_to'));

        // Legacy ?date= still works as a single-day range.
        $legacyDate = $parseDate($request->query('date'));
        if ($legacyDate && ! $dateFrom && ! $dateTo) {
            $dateFrom = $legacyDate;
            $dateTo = $legacyDate;
        }

        if ($dateFrom && $dateTo && $dateFrom > $dateTo) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }

        $highlightDate = ($dateFrom && $dateTo && $dateFrom === $dateTo) ? $dateFrom : null;

        $sidebarEntryRows = $this->buildDaybookSidebarRows(1200);

        return view('daybook.entries', [
            'sidebarEntryRows' => $sidebarEntryRows,
            'highlightDate' => $highlightDate,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
        ]);
    }

    /**
     * Recent daybook lines for the global entries screen: precomputed labels and a flat search string.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function buildDaybookSidebarRows(int $limit): Collection
    {
        $entries = DayBookEntry::query()
            ->with(['project.landType', 'partySubCategory.category', 'subCategory.category', 'purchaseFile', 'paidByParty', 'account'])
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        if ($entries->isEmpty()) {
            return collect();
        }

        $partyIds = $entries->where('link_type', DayBookEntry::LINK_PARTY)->pluck('link_id')->filter()->unique()->all();
        $projectLinkIds = $entries->where('link_type', DayBookEntry::LINK_PROJECT)->pluck('link_id')->filter()->unique()->all();
        $landIds = $entries->where('link_type', DayBookEntry::LINK_LAND)->pluck('link_id')->filter()->unique()->all();
        $plotIds = $entries->where('link_type', DayBookEntry::LINK_PLOT)->pluck('link_id')->filter()->unique()->all();
        $factoryIds = $entries->where('link_type', DayBookEntry::LINK_FACTORY)->pluck('link_id')->filter()->unique()->all();
        $customerIds = $entries->where('link_type', DayBookEntry::LINK_CUSTOMER)->pluck('link_id')->filter()->unique()->all();

        $parties = Party::query()->whereIn('id', $partyIds)->get()->keyBy('id');
        $projectsByLink = Project::query()->whereIn('id', $projectLinkIds)->with('landType')->get()->keyBy('id');
        $lands = Land::query()->whereIn('id', $landIds)->get()->keyBy('id');
        $plots = Plot::query()->whereIn('id', $plotIds)->with('land')->get()->keyBy('id');
        $factories = Factory::query()->whereIn('id', $factoryIds)->get()->keyBy('id');
        $customers = Customer::query()->whereIn('id', $customerIds)->get()->keyBy('id');

        return $entries->map(function (DayBookEntry $e) use ($parties, $projectsByLink, $lands, $plots, $factories, $customers) {
            $linkLabel = $this->daybookSidebarLinkLabel($e, $parties, $projectsByLink, $lands, $plots, $factories, $customers);
            $linkProject = ($e->link_type === DayBookEntry::LINK_PROJECT && $e->link_id)
                ? $projectsByLink->get((int) $e->link_id)
                : null;
            $linkedProjectAreaLine = $linkProject ? $this->formatDaybookProjectLandLine($linkProject) : '';
            $subCat = $e->getPartySubCategoryLabel();
            $categoryName = $e->partySubCategory?->category?->name ?? '';
            $settlement = $e->getSettlementLabel();
            $ctxProject = $e->project;
            $projectName = $ctxProject?->name ?? '';
            $projectArea = $ctxProject ? $this->formatDaybookProjectLandLine($ctxProject) : '';
            $landTypeName = $ctxProject?->landType?->name ?? '';
            $purchaseFileName = $e->purchaseFile?->file_name ?? '';
            $typeLabel = $e->type === DayBookEntry::TYPE_CASH_IN ? 'Payment in' : 'Payment out';
            $dateStr = $e->entry_date->format('Y-m-d');
            $dateDisp = $e->entry_date->format('j M Y');
            $dateDispShort = $e->entry_date->format('d-M-y');
            $createdAtPk = $e->created_at
                ? $e->created_at->copy()->timezone('Asia/Karachi')
                : null;
            $createdAtDisplay = $createdAtPk
                ? $createdAtPk->format('j M Y, h:i A')
                : '—';
            $createdAtSearch = $createdAtPk
                ? implode(' ', [
                    $createdAtPk->format('Y-m-d'),
                    $createdAtPk->format('j M Y'),
                    $createdAtPk->format('d-M-y'),
                    $createdAtPk->format('h:i A'),
                    $createdAtPk->format('H:i'),
                ])
                : '';
            $voucherNo = $e->voucher_no;
            $voucherDisplay = $e->getVoucherNumber();

            $parts = array_filter([
                (string) $e->id,
                $dateStr,
                $dateDisp,
                $dateDispShort,
                $createdAtSearch,
                $voucherNo !== null ? (string) $voucherNo : '',
                $voucherNo !== null ? strtolower($voucherDisplay) : '',
                $voucherNo !== null ? 'voucher '.$voucherNo : '',
                strtolower($e->description ?? ''),
                $e->type,
                $typeLabel,
                (string) $e->amount,
                number_format((float) $e->amount, 0),
                number_format((float) $e->amount, 2),
                strtolower($e->payment_method ?? ''),
                strtolower($e->payment_bank ?? ''),
                strtolower($e->payment_reference ?? ''),
                strtolower($e->paidByParty?->name ?? ''),
                strtolower($settlement),
                strtolower($linkLabel),
                strtolower($linkProject?->name ?? ''),
                strtolower($linkedProjectAreaLine),
                strtolower($e->link_type ?? ''),
                $e->link_id !== null ? (string) $e->link_id : '',
                strtolower($projectName),
                strtolower($projectArea),
                strtolower($landTypeName),
                strtolower($purchaseFileName),
                strtolower($e->getSoldAreaLabel()),
                strtolower($subCat),
                strtolower($categoryName),
            ]);

            $searchBlob = mb_strtolower(implode(' ', $parts), 'UTF-8');

            return [
                'id' => $e->id,
                'url' => route('daybook.show', $e),
                'entry_date' => $dateStr,
                'date_display' => $dateDisp,
                'created_at_display' => $createdAtDisplay,
                'voucher_no' => $voucherNo,
                'voucher_display' => $voucherNo !== null ? $voucherDisplay : '',
                'description' => $e->description,
                'type_label' => $typeLabel,
                'amount' => (float) $e->amount,
                'is_cash_in' => $e->type === DayBookEntry::TYPE_CASH_IN,
                'amount_display' => number_format((float) $e->amount, 0),
                'settlement' => $settlement,
                'paid_by' => $e->getPaidByLabel(),
                'link_label' => $linkLabel,
                'linked_project_name' => $linkProject?->name ?? '',
                'linked_project_is_dha' => $linkProject?->isDha(),
                'linked_project_area' => $linkedProjectAreaLine,
                'project_name' => $projectName,
                'project_is_dha' => $ctxProject?->isDha(),
                'project_area' => $projectArea,
                'sub_category' => $subCat,
                'category' => $categoryName,
                'land_type' => $landTypeName,
                'purchase_file_name' => $purchaseFileName,
                'sold_area' => $e->getSoldAreaLabel(),
                'is_factory' => $e->isFactoryExpense(),
                'factory_sub_category' => $e->getFactorySubCategoryLabel(),
                'unit' => $e->unit ?? '',
                'quantity' => $e->quantity !== null ? number_format((int) $e->quantity) : '',
                'unit_price' => $e->unit_price !== null ? number_format((float) $e->unit_price, 2) : '',
                'is_today' => $e->entry_date->toDateString() === Carbon::today()->toDateString(),
                'search_blob' => $searchBlob,
            ];
        });
    }

    private function daybookSidebarLinkLabel(
        DayBookEntry $e,
        Collection $parties,
        Collection $projectsByLink,
        Collection $lands,
        Collection $plots,
        Collection $factories,
        Collection $customers
    ): string {
        if ($e->link_type === DayBookEntry::LINK_OFFICE || ! $e->link_type) {
            return 'Office';
        }
        if ($e->link_type === DayBookEntry::LINK_PARTY && $e->link_id) {
            $p = $parties->get((int) $e->link_id);

            return 'Party: '.($p?->name ?? ('#'.$e->link_id));
        }
        if ($e->link_type === DayBookEntry::LINK_PROJECT && $e->link_id) {
            $p = $projectsByLink->get((int) $e->link_id);

            return $p?->name ?? ('Project #'.$e->link_id);
        }
        if ($e->link_type === DayBookEntry::LINK_LAND && $e->link_id) {
            $l = $lands->get((int) $e->link_id);

            return $l?->name ?? ('Land #'.$e->link_id);
        }
        if ($e->link_type === DayBookEntry::LINK_PLOT && $e->link_id) {
            $plot = $plots->get((int) $e->link_id);
            if (! $plot) {
                return 'Plot #'.$e->link_id;
            }
            $landName = $plot->relationLoaded('land') && $plot->land ? $plot->land->name : '—';

            return 'Plot: '.$plot->plot_number.' ('.$landName.')';
        }
        if ($e->link_type === DayBookEntry::LINK_FACTORY && $e->link_id) {
            $f = $factories->get((int) $e->link_id);

            return $f?->name ?? ('Factory #'.$e->link_id);
        }
        if ($e->link_type === DayBookEntry::LINK_CUSTOMER && $e->link_id) {
            $c = $customers->get((int) $e->link_id);

            return $c?->name ?? ('Customer #'.$e->link_id);
        }

        return '—';
    }

    private function formatDaybookProjectLandLine(Project $project): string
    {
        $project->loadMissing('parties');
        $marla = LandMeasure::partiesTotalMarla($project->parties);
        if ($marla <= 0) {
            return '';
        }

        return LandMeasure::formatAkmsLabelFromMarla($marla).' · '.LandMeasure::formatMarlaTotal($marla);
    }

    /**
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function daybookProjectsJsonPayload(?int $excludeDaybookEntryId = null)
    {
        return Project::query()
            ->orderBy('name')
            ->with([
                'landType',
                'parties',
                'purchaseFiles' => fn ($q) => $q->orderBy('file_name')->with(['purchaseItems.party', 'fileSaleLand', 'sales']),
                'projectFiles' => fn ($q) => $q->orderBy('file_number')->with('sales'),
                'societyPlots' => fn ($q) => $q->with('block')->orderBy('plot_number'),
                'plotBookings' => fn ($q) => $q
                    ->whereNotIn('status', [PlotBooking::STATUS_CANCELLED, PlotBooking::STATUS_TRANSFERRED])
                    ->with(['plot', 'party', 'customer'])
                    ->orderBy('id'),
            ])
            ->get()
            ->map(function (Project $p) use ($excludeDaybookEntryId) {
                $landTypeName = $p->landType?->name;
                $isFactory = $landTypeName !== null && mb_strtolower(trim($landTypeName)) === 'factory';

                $saleFiles = $p->purchaseFiles
                    ->map(fn (PurchaseFile $f) => $f->daybookSaleFilePayload($excludeDaybookEntryId))
                    ->values()
                    ->all();

                $legacyPlotFiles = $p->projectFiles
                    ->map(function (ProjectFile $f) {
                        $total = (float) $f->land_area_marla;
                        $remaining = $f->remainingMarla();
                        $sold = max(0.0, $total - $remaining);

                        return [
                            'id' => $f->id,
                            'source' => 'project_file',
                            'label' => $f->file_number,
                            'file_number' => $f->file_number,
                            'project_id' => $f->project_id,
                            'total_marla' => $total,
                            'sold_marla' => $sold,
                            'remaining_marla' => $remaining,
                            'area_acre' => (int) ($f->area_acre ?? 0),
                            'area_kanal' => (int) ($f->area_kanal ?? 0),
                            'area_marla' => (int) ($f->area_marla ?? 0),
                            'area_sqft' => (int) ($f->area_sqft ?? 0),
                            'total_label' => $total > 0 ? LandMeasure::formatAkmsLabelFromMarla($total) : '—',
                            'sold_label' => $sold > 0 ? LandMeasure::formatAkmsLabelFromMarla($sold) : '—',
                            'remaining_label' => $total > 0 ? LandMeasure::formatAkmsLabelFromMarla($remaining) : '—',
                            'is_fully_sold' => $remaining <= 1e-6 && $total > 1e-6,
                        ];
                    })
                    ->values()
                    ->all();

                $societyPlots = $p->societyPlots
                    ->map(function (ProjectPlot $plot) {
                        $total = (float) $plot->land_area_marla;
                        $soldOut = in_array($plot->status, [
                            ProjectPlot::STATUS_SOLD,
                            ProjectPlot::STATUS_BOOKED,
                        ], true);
                        $remaining = $soldOut ? 0.0 : $total;
                        $sold = $soldOut ? $total : 0.0;
                        $block = $plot->block?->name;
                        $label = 'Plot '.$plot->plot_number
                            .($block ? ' · '.$block : '')
                            .' · '.LandMeasure::formatAkmsLabelFromMarla($total);

                        return [
                            'id' => $plot->id,
                            'source' => 'society_plot',
                            'label' => $label,
                            'file_number' => $plot->plot_number,
                            'project_id' => $plot->project_id,
                            'total_marla' => $total,
                            'sold_marla' => $sold,
                            'remaining_marla' => $remaining,
                            'area_acre' => (int) $plot->area_acre,
                            'area_kanal' => (int) $plot->area_kanal,
                            'area_marla' => (int) $plot->area_marla,
                            'area_sqft' => (int) $plot->area_sqft,
                            'total_label' => $total > 0 ? LandMeasure::formatAkmsLabelFromMarla($total) : '—',
                            'sold_label' => $sold > 0 ? LandMeasure::formatAkmsLabelFromMarla($sold) : '—',
                            'remaining_label' => $remaining > 0 ? LandMeasure::formatAkmsLabelFromMarla($remaining) : ($soldOut ? 'Sold' : '—'),
                            'is_fully_sold' => $soldOut || ($remaining <= 1e-6 && $total > 1e-6),
                            'status' => $plot->status,
                        ];
                    })
                    ->values()
                    ->all();

                // Prefer society inventory for non-DHA; keep legacy project_files as fallback.
                $plotFiles = $societyPlots !== []
                    ? $societyPlots
                    : $legacyPlotFiles;

                $societySaleFiles = $p->plotBookings
                    ->map(function (PlotBooking $booking) {
                        $plot = $booking->plot;
                        $fileNo = $plot?->plot_number ?? ('#'.$booking->id);
                        $buyer = $booking->party?->name ?: ($booking->customer?->name ?? '—');
                        $areaLabel = $plot
                            ? LandMeasure::formatAkmsLabelFromMarla((float) $plot->land_area_marla)
                            : '—';
                        $received = $booking->fileReceivedAmount();
                        $outstanding = $booking->fileOutstandingAmount();
                        $total = (float) $booking->total_price;

                        return [
                            'id' => $booking->id,
                            'source' => 'society_booking',
                            'plot_booking_id' => $booking->id,
                            'label' => 'File '.$fileNo.' · '.$buyer.' · '.$areaLabel,
                            'file_number' => $fileNo,
                            'party_id' => $booking->party_id,
                            'customer_id' => $booking->customer_id,
                            'project_id' => $booking->project_id,
                            'sale_price' => $total,
                            'received' => $received,
                            'outstanding' => $outstanding,
                            'total_label' => 'Rs '.number_format($total, 0),
                            'sold_label' => 'Rs '.number_format($received, 0),
                            'remaining_label' => 'Rs '.number_format($outstanding, 0),
                            'status' => $booking->statusLabel(),
                            'is_fully_sold' => $outstanding <= 0.01,
                            'is_file_sale' => false,
                        ];
                    })
                    ->values()
                    ->all();

                return array_merge(
                    [
                        'id' => $p->id,
                        'label' => $p->name,
                        'is_dha' => $p->isDha(),
                        'land_type' => $landTypeName,
                        'is_factory' => $isFactory,
                        'sale_files' => $saleFiles,
                        'purchase_files' => collect($saleFiles)->map(fn (array $f) => [
                            'id' => $f['id'],
                            'label' => $f['label'],
                        ])->values()->all(),
                        'society_sale_files' => $societySaleFiles,
                        'plot_files' => $plotFiles,
                    ],
                    LandMeasure::projectPartyAreaPayload($p)
                );
            })
            ->values();
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function applyPurchaseFileToEntry(array $validated, ?int $contextProjectId, ?int $excludeEntryId = null): array
    {
        $fileId = $validated['purchase_file_id'] ?? null;
        unset($validated['purchase_file_id']);

        $soldAreaQty = $validated['sold_area_qty'] ?? null;
        $soldAreaUnit = $validated['sold_area_unit'] ?? null;
        unset($validated['sold_area_qty'], $validated['sold_area_unit'], $validated['sold_area_marla']);

        $hasSoldAreaInput = $soldAreaQty !== null && $soldAreaQty !== '' && (float) $soldAreaQty > 0;

        if (empty($fileId)) {
            if ($hasSoldAreaInput) {
                throw ValidationException::withMessages([
                    'purchase_file_id' => 'Select a project sale file before entering sold area.',
                ]);
            }
            $validated['purchase_file_id'] = null;
            $validated['sold_area_marla'] = null;
            $validated['sold_area_qty'] = null;
            $validated['sold_area_unit'] = null;

            return $validated;
        }

        if (empty($contextProjectId)) {
            throw ValidationException::withMessages([
                'purchase_file_id' => 'Select a project before choosing a sale file.',
            ]);
        }

        /** @var PurchaseFile|null $file */
        $file = PurchaseFile::query()
            ->where('id', (int) $fileId)
            ->where('project_id', (int) $contextProjectId)
            ->with(['purchaseItems', 'fileSaleLand', 'sales'])
            ->lockForUpdate()
            ->first();

        if (! $file) {
            throw ValidationException::withMessages([
                'purchase_file_id' => 'The selected file does not belong to this project.',
            ]);
        }

        $validated['purchase_file_id'] = (int) $file->id;

        if (! $hasSoldAreaInput) {
            $validated['sold_area_marla'] = null;
            $validated['sold_area_qty'] = null;
            $validated['sold_area_unit'] = null;

            return $validated;
        }

        if (! $file->isMovedToFileSale()) {
            throw ValidationException::withMessages([
                'sold_area_qty' => 'Sold area can only be recorded for files moved to File Sale.',
            ]);
        }

        $unit = is_string($soldAreaUnit) ? strtolower(trim($soldAreaUnit)) : '';
        if (! in_array($unit, ['marla', 'kanal', 'acre', 'sqft'], true)) {
            throw ValidationException::withMessages([
                'sold_area_unit' => 'Choose a valid area unit (marla, kanal, acre, or sq ft).',
            ]);
        }

        $qty = round((float) $soldAreaQty, 4);
        if ($qty <= 0) {
            throw ValidationException::withMessages([
                'sold_area_qty' => 'Sold area must be greater than zero.',
            ]);
        }

        $soldMarla = round(LandMeasure::toMarla($qty, $unit), 6);
        if ($soldMarla <= 1e-6) {
            throw ValidationException::withMessages([
                'sold_area_qty' => 'Sold area must be greater than zero.',
            ]);
        }

        $remaining = $file->remainingLandMarla($excludeEntryId);
        if ($soldMarla - $remaining > 1e-4) {
            throw ValidationException::withMessages([
                'sold_area_qty' => 'Cannot sell more than the available balance ('
                    .LandMeasure::formatAkmsLabelFromMarla($remaining).').',
            ]);
        }

        if ($file->isFullySold($excludeEntryId) && $excludeEntryId === null) {
            throw ValidationException::withMessages([
                'purchase_file_id' => 'This sale file is fully sold and cannot accept further sales.',
            ]);
        }

        $validated['sold_area_marla'] = number_format($soldMarla, 6, '.', '');
        $validated['sold_area_qty'] = number_format($qty, 4, '.', '');
        $validated['sold_area_unit'] = $unit;

        return $validated;
    }

    public function ledger(Request $request)
    {
        $parties = Party::query()->orderBy('name')->get();

        $fromRaw = $request->input('from');
        $toRaw = $request->input('to');
        $hasFromInput = $fromRaw !== null && $fromRaw !== '';
        $hasToInput = $toRaw !== null && $toRaw !== '';

        $defaultRange = $this->normalizeLedgerDates(null, null);
        $emptyPayload = [
            'from' => $defaultRange['from'],
            'to' => $defaultRange['to'],
            'ledger_from_input' => '',
            'ledger_to_input' => '',
            'party_id' => null,
            'selectedParty' => null,
            'parties' => $parties,
            'ledgerRows' => [],
            'grandCashIn' => 0.0,
            'grandCashOut' => 0.0,
            'openingBalanceSummary' => 0.0,
            'openingBalanceSummaryDisplay' => $this->formatLedgerOpeningSummaryLine(0.0),
            'ledgerFooter' => [],
            'ledger_ready' => false,
            'ledger_scope' => null,
        ];

        if (! $request->filled('_ledger')) {
            return view('daybook.ledger', $emptyPayload);
        }

        $partyId = null;
        if ($request->filled('party_id')) {
            $validatedParty = $request->validate([
                'party_id' => ['required', 'integer', Rule::exists('parties', 'id')],
            ], [], ['party_id' => 'party']);
            $partyId = (int) $validatedParty['party_id'];
        }

        $ledger_scope = 'date_range';
        $from = null;
        $to = null;
        $ledger_from_input = '';
        $ledger_to_input = '';

        if ($partyId !== null && ! $hasFromInput && ! $hasToInput) {
            $ledger_scope = 'party_all_time';
            $earliest = $this->earliestPartyEntryDate($partyId);
            $from = $earliest ?? Carbon::today();
            $to = Carbon::today();
            if ($from->gt($to)) {
                $from = $to->copy();
            }
            $maxDays = 366 * 40;
            if ($from->diffInDays($to) > $maxDays) {
                $from = $to->copy()->subDays($maxDays);
            }
        } else {
            $range = $this->ledgerDateRangeFromRequest($request);
            $from = $range['from'];
            $to = $range['to'];
            $ledger_from_input = $range['from_input'];
            $ledger_to_input = $range['to_input'];
            if ($partyId !== null) {
                $ledger_scope = 'party_date_range';
            }
        }

        if ($partyId === null) {
            $ledgerRows = $this->ledgerStatementRowsDateWise($from, $to);
            [$grandCashIn, $grandCashOut] = $this->ledgerGrandTotalsAllForRange($from, $to);
        } else {
            $ledgerRows = $this->ledgerStatementRows($from, $to, $partyId);
            [$grandCashIn, $grandCashOut] = $this->ledgerGrandTotalsForRange($from, $to, $partyId);
        }

        $openingBalanceSummary = $this->ledgerOpeningBalanceForSummary($from);
        $ledgerFooter = $this->ledgerTableFooterRows($openingBalanceSummary, $grandCashIn, $grandCashOut, $ledgerRows);

        $selectedParty = $partyId !== null ? Party::query()->findOrFail($partyId) : null;

        return view('daybook.ledger', [
            'from' => $from,
            'to' => $to,
            'ledger_from_input' => $ledger_from_input,
            'ledger_to_input' => $ledger_to_input,
            'party_id' => $partyId,
            'selectedParty' => $selectedParty,
            'parties' => $parties,
            'ledgerRows' => $ledgerRows,
            'grandCashIn' => $grandCashIn,
            'grandCashOut' => $grandCashOut,
            'openingBalanceSummary' => $openingBalanceSummary,
            'openingBalanceSummaryDisplay' => $this->formatLedgerOpeningSummaryLine($openingBalanceSummary),
            'ledgerFooter' => $ledgerFooter,
            'ledger_ready' => true,
            'ledger_scope' => $ledger_scope,
        ]);
    }

    public function ledgerPdf(Request $request)
    {
        $fromRaw = $request->input('from');
        $toRaw = $request->input('to');
        $request->merge([
            'from' => ($fromRaw !== null && $fromRaw !== '') ? $fromRaw : null,
            'to' => ($toRaw !== null && $toRaw !== '') ? $toRaw : null,
        ]);

        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'party_id' => ['nullable', 'integer', Rule::exists('parties', 'id')],
        ]);

        $hasFromInput = $fromRaw !== null && $fromRaw !== '';
        $hasToInput = $toRaw !== null && $toRaw !== '';
        $partyId = isset($validated['party_id']) && $validated['party_id'] !== null && $validated['party_id'] !== ''
            ? (int) $validated['party_id']
            : null;

        if ($partyId !== null && ! $hasFromInput && ! $hasToInput) {
            $earliest = $this->earliestPartyEntryDate($partyId);
            $from = $earliest ?? Carbon::today();
            $to = Carbon::today();
            if ($from->gt($to)) {
                $from = $to->copy();
            }
            $maxDays = 366 * 40;
            if ($from->diffInDays($to) > $maxDays) {
                $from = $to->copy()->subDays($maxDays);
            }
        } else {
            $dates = $this->normalizeLedgerDates($validated['from'] ?? null, $validated['to'] ?? null);
            $from = $dates['from'];
            $to = $dates['to'];
        }

        if ($partyId === null) {
            $ledgerRows = $this->ledgerStatementRowsDateWise($from, $to);
            [$grandCashIn, $grandCashOut] = $this->ledgerGrandTotalsAllForRange($from, $to);
        } else {
            $ledgerRows = $this->ledgerStatementRows($from, $to, $partyId);
            [$grandCashIn, $grandCashOut] = $this->ledgerGrandTotalsForRange($from, $to, $partyId);
        }

        $openingBalanceSummary = $this->ledgerOpeningBalanceForSummary($from);
        $ledgerFooter = $this->ledgerTableFooterRows($openingBalanceSummary, $grandCashIn, $grandCashOut, $ledgerRows);

        $generatedAt = now();
        $selectedParty = $partyId !== null ? Party::query()->findOrFail($partyId) : null;

        $pdf = Pdf::loadView('daybook.ledger-pdf', [
            'from' => $from,
            'to' => $to,
            'party_id' => $partyId,
            'selectedParty' => $selectedParty,
            'ledgerRows' => $ledgerRows,
            'grandCashIn' => $grandCashIn,
            'grandCashOut' => $grandCashOut,
            'openingBalanceSummary' => $openingBalanceSummary,
            'openingBalanceSummaryDisplay' => $this->formatLedgerOpeningSummaryLine($openingBalanceSummary),
            'ledgerFooter' => $ledgerFooter,
            'generatedAt' => $generatedAt,
        ]);
        $pdf->setPaper('a4', 'portrait');

        $slug = $from->format('Y-m-d').'_to_'.$to->format('Y-m-d');
        $filename = $partyId !== null
            ? 'daybook-ledger-'.$slug.'-party-'.$partyId.'.pdf'
            : 'daybook-ledger-'.$slug.'-all-parties.pdf';

        return $pdf->download($filename);
    }

    /**
     * Party ledger summary: list projects for the party, click one to view its ledger; print one or all.
     */
    public function ledgerSummary(Request $request)
    {
        $parties = Party::query()->orderBy('name')->get();
        $fromRaw = $request->input('from');
        $toRaw = $request->input('to');
        $hasFromInput = $fromRaw !== null && $fromRaw !== '';
        $hasToInput = $toRaw !== null && $toRaw !== '';

        $defaultRange = $this->normalizeLedgerDates(null, null);
        $emptyPayload = [
            'from' => $defaultRange['from'],
            'to' => $defaultRange['to'],
            'ledger_from_input' => '',
            'ledger_to_input' => '',
            'party_id' => null,
            'project_id' => null,
            'selectedParty' => null,
            'selectedProject' => null,
            'parties' => $parties,
            'projectSummaries' => [],
            'ledgerRows' => [],
            'grandCashIn' => 0.0,
            'grandCashOut' => 0.0,
            'ledgerFooter' => [],
            'summary_ready' => false,
            'ledger_ready' => false,
        ];

        if (! $request->filled('_summary')) {
            return view('daybook.ledger-summary', $emptyPayload);
        }

        $validated = $request->validate([
            'party_id' => ['required', 'integer', Rule::exists('parties', 'id')],
            'project_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ], [], ['party_id' => 'party', 'project_id' => 'project']);

        $partyId = (int) $validated['party_id'];
        $projectKey = array_key_exists('project_id', $validated) && $validated['project_id'] !== null && $validated['project_id'] !== ''
            ? (int) $validated['project_id']
            : null;

        $ledger_from_input = '';
        $ledger_to_input = '';
        if (! $hasFromInput && ! $hasToInput) {
            $earliest = $this->earliestPartyEntryDate($partyId);
            $from = $earliest ?? Carbon::today();
            $to = Carbon::today();
            if ($from->gt($to)) {
                $from = $to->copy();
            }
            $maxDays = 366 * 40;
            if ($from->diffInDays($to) > $maxDays) {
                $from = $to->copy()->subDays($maxDays);
            }
        } else {
            $range = $this->ledgerDateRangeFromRequest($request);
            $from = $range['from'];
            $to = $range['to'];
            $ledger_from_input = $range['from_input'];
            $ledger_to_input = $range['to_input'];
        }

        $selectedParty = Party::query()->findOrFail($partyId);
        $projectSummaries = $this->partyProjectLedgerSummaries($from, $to, $partyId);

        $selectedProject = null;
        $ledgerRows = [];
        $grandCashIn = 0.0;
        $grandCashOut = 0.0;
        $ledgerFooter = [];
        $ledgerReady = false;

        if ($projectKey !== null) {
            $match = collect($projectSummaries)->firstWhere('project_id', $projectKey);
            if ($match === null) {
                throw ValidationException::withMessages([
                    'project_id' => 'That project has no ledger entries for this party in the selected range.',
                ]);
            }
            $selectedProject = $match;
            [$ledgerRows, $grandCashIn, $grandCashOut] = $this->ledgerStatementRowsForPartyProject(
                $from,
                $to,
                $partyId,
                $projectKey === 0 ? null : $projectKey
            );
            $ledgerFooter = $this->ledgerTableFooterRows(0.0, $grandCashIn, $grandCashOut, $ledgerRows);
            $ledgerReady = true;
        }

        return view('daybook.ledger-summary', [
            'from' => $from,
            'to' => $to,
            'ledger_from_input' => $ledger_from_input,
            'ledger_to_input' => $ledger_to_input,
            'party_id' => $partyId,
            'project_id' => $projectKey,
            'selectedParty' => $selectedParty,
            'selectedProject' => $selectedProject,
            'parties' => $parties,
            'projectSummaries' => $projectSummaries,
            'ledgerRows' => $ledgerRows,
            'grandCashIn' => $grandCashIn,
            'grandCashOut' => $grandCashOut,
            'ledgerFooter' => $ledgerFooter,
            'summary_ready' => true,
            'ledger_ready' => $ledgerReady,
        ]);
    }

    public function ledgerSummaryPdf(Request $request)
    {
        $fromRaw = $request->input('from');
        $toRaw = $request->input('to');
        $request->merge([
            'from' => ($fromRaw !== null && $fromRaw !== '') ? $fromRaw : null,
            'to' => ($toRaw !== null && $toRaw !== '') ? $toRaw : null,
        ]);

        $validated = $request->validate([
            'party_id' => ['required', 'integer', Rule::exists('parties', 'id')],
            'project_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ], [], ['party_id' => 'party', 'project_id' => 'project']);

        $partyId = (int) $validated['party_id'];
        $hasFromInput = $fromRaw !== null && $fromRaw !== '';
        $hasToInput = $toRaw !== null && $toRaw !== '';
        $projectKey = array_key_exists('project_id', $validated) && $validated['project_id'] !== null && $validated['project_id'] !== ''
            ? (int) $validated['project_id']
            : null;

        if (! $hasFromInput && ! $hasToInput) {
            $earliest = $this->earliestPartyEntryDate($partyId);
            $from = $earliest ?? Carbon::today();
            $to = Carbon::today();
            if ($from->gt($to)) {
                $from = $to->copy();
            }
            $maxDays = 366 * 40;
            if ($from->diffInDays($to) > $maxDays) {
                $from = $to->copy()->subDays($maxDays);
            }
        } else {
            $dates = $this->normalizeLedgerDates($validated['from'] ?? null, $validated['to'] ?? null);
            $from = $dates['from'];
            $to = $dates['to'];
        }

        $selectedParty = Party::query()->findOrFail($partyId);
        $projectSummaries = $this->partyProjectLedgerSummaries($from, $to, $partyId);

        if ($projectKey !== null) {
            $projectSummaries = array_values(array_filter(
                $projectSummaries,
                fn (array $row) => (int) $row['project_id'] === $projectKey
            ));
            if ($projectSummaries === []) {
                abort(404, 'No ledger for that project and party.');
            }
        }

        $sections = [];
        foreach ($projectSummaries as $summary) {
            $pid = (int) $summary['project_id'];
            [$rows, $cashIn, $cashOut] = $this->ledgerStatementRowsForPartyProject(
                $from,
                $to,
                $partyId,
                $pid === 0 ? null : $pid
            );
            $sections[] = [
                'summary' => $summary,
                'ledgerRows' => $rows,
                'grandCashIn' => $cashIn,
                'grandCashOut' => $cashOut,
                'ledgerFooter' => $this->ledgerTableFooterRows(0.0, $cashIn, $cashOut, $rows),
            ];
        }

        $generatedAt = now();
        $pdf = Pdf::loadView('daybook.ledger-summary-pdf', [
            'from' => $from,
            'to' => $to,
            'selectedParty' => $selectedParty,
            'sections' => $sections,
            'print_all' => $projectKey === null,
            'generatedAt' => $generatedAt,
        ]);
        $pdf->setPaper('a4', 'portrait');

        $slug = $from->format('Y-m-d').'_to_'.$to->format('Y-m-d');
        $filename = $projectKey !== null
            ? 'ledger-summary-party-'.$partyId.'-project-'.$projectKey.'-'.$slug.'.pdf'
            : 'ledger-summary-party-'.$partyId.'-all-projects-'.$slug.'.pdf';

        return $pdf->download($filename);
    }

    /**
     * Global daybook breakdown: under Projects / under Files / No Project (for reassignment).
     */
    public function projectCategorizationReport(Request $request)
    {
        $fromRaw = $request->input('from');
        $toRaw = $request->input('to');
        $hasFromInput = $fromRaw !== null && $fromRaw !== '';
        $hasToInput = $toRaw !== null && $toRaw !== '';

        $emptyPayload = [
            'from' => null,
            'to' => null,
            'from_input' => '',
            'to_input' => '',
            'report_ready' => false,
            'totals' => null,
            'detailView' => 'total',
            'detailTitle' => 'All entries',
            'detailRows' => collect(),
            'detailPaginator' => null,
            'detailTotal' => 0,
            'srStart' => 1,
            'showAll' => false,
        ];

        if (! $request->filled('_report')) {
            return view('daybook.project-categorization', $emptyPayload);
        }

        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'view' => ['nullable', 'string', Rule::in([
                'total',
                'complete',
                'project_missing',
                'file_missing',
                'neither',
                'double',
            ])],
            'all' => ['nullable', 'boolean'],
        ]);

        $detailView = $validated['view'] ?? 'total';
        $showAll = $request->boolean('all');
        $from_input = $hasFromInput ? (string) $fromRaw : '';
        $to_input = $hasToInput ? (string) $toRaw : '';

        if (! $hasFromInput && ! $hasToInput) {
            $earliestRaw = DayBookEntry::query()->min('entry_date');
            $from = $earliestRaw ? Carbon::parse($earliestRaw)->startOfDay() : Carbon::today();
            $to = Carbon::today();
        } else {
            $to = $hasToInput
                ? Carbon::parse($toRaw)->startOfDay()
                : Carbon::today();
            if ($hasFromInput) {
                $from = Carbon::parse($fromRaw)->startOfDay();
            } else {
                $earliestRaw = DayBookEntry::query()->min('entry_date');
                $from = $earliestRaw
                    ? Carbon::parse($earliestRaw)->startOfDay()
                    : $to->copy()->startOfMonth();
            }
        }

        if ($from->gt($to)) {
            if ($hasFromInput && $hasToInput) {
                [$from, $to] = [$to->copy(), $from->copy()];
            } else {
                $from = $to->copy();
            }
        }

        $maxDays = 366 * 40;
        if ($from->diffInDays($to) > $maxDays) {
            $from = $to->copy()->subDays($maxDays);
        }

        $totals = $this->projectCategorizationTotals($from, $to);
        [$entries, $paginator, $detailTotal, $srStart] = $this->projectCategorizationDetailEntries(
            $from,
            $to,
            $detailView,
            $showAll,
            max(1, (int) $request->input('page', 1))
        );
        $includeSuggestions = in_array($detailView, ['project_missing', 'neither'], true);
        $detailRows = $this->mapProjectCategorizationDetailRows($entries, $includeSuggestions);

        $detailTitles = [
            'total' => 'All entries',
            'complete' => 'Complete entries (project + file)',
            'project_missing' => 'Project missing',
            'file_missing' => 'File missing',
            'neither' => 'No project + file',
            'double' => 'Double entries (same party, date, amount)',
        ];

        return view('daybook.project-categorization', [
            'from' => $from,
            'to' => $to,
            'from_input' => $from_input,
            'to_input' => $to_input,
            'report_ready' => true,
            'totals' => $totals,
            'detailView' => $detailView,
            'detailTitle' => $detailTitles[$detailView],
            'detailRows' => $detailRows,
            'detailPaginator' => $paginator,
            'detailTotal' => $detailTotal,
            'srStart' => $srStart,
            'showAll' => $showAll,
        ]);
    }

    /**
     * @return array{total: int, complete: int, project_missing: int, file_missing: int, neither: int, double: int}
     */
    private function projectCategorizationTotals(Carbon $from, Carbon $to): array
    {
        $fromStr = $from->toDateString();
        $toStr = $to->toDateString();

        $row = DayBookEntry::query()
            ->whereBetween('entry_date', [$fromStr, $toStr])
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN (project_id IS NOT NULL AND project_id > 0) AND (purchase_file_id IS NOT NULL AND purchase_file_id > 0) THEN 1 ELSE 0 END) as complete')
            ->selectRaw('SUM(CASE WHEN project_id IS NULL OR project_id = 0 THEN 1 ELSE 0 END) as project_missing')
            ->selectRaw('SUM(CASE WHEN purchase_file_id IS NULL OR purchase_file_id = 0 THEN 1 ELSE 0 END) as file_missing')
            ->selectRaw('SUM(CASE WHEN (project_id IS NULL OR project_id = 0) AND (purchase_file_id IS NULL OR purchase_file_id = 0) THEN 1 ELSE 0 END) as neither')
            ->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'complete' => (int) ($row->complete ?? 0),
            'project_missing' => (int) ($row->project_missing ?? 0),
            'file_missing' => (int) ($row->file_missing ?? 0),
            'neither' => (int) ($row->neither ?? 0),
            'double' => count($this->projectCategorizationDoubleEntryIds($from, $to)),
        ];
    }

    /**
     * Entry IDs that share the same party, date, and amount with at least one other entry.
     *
     * @return list<int>
     */
    private function projectCategorizationDoubleEntryIds(Carbon $from, Carbon $to): array
    {
        $fromStr = $from->toDateString();
        $toStr = $to->toDateString();

        return DayBookEntry::query()
            ->whereBetween('entry_date', [$fromStr, $toStr])
            ->where('link_type', DayBookEntry::LINK_PARTY)
            ->whereNotNull('link_id')
            ->whereExists(function ($q) use ($fromStr, $toStr) {
                $q->select(DB::raw(1))
                    ->from('day_book_entries as d2')
                    ->whereColumn('d2.link_id', 'day_book_entries.link_id')
                    ->whereColumn('d2.entry_date', 'day_book_entries.entry_date')
                    ->whereColumn('d2.amount', 'day_book_entries.amount')
                    ->where('d2.link_type', DayBookEntry::LINK_PARTY)
                    ->whereBetween('d2.entry_date', [$fromStr, $toStr])
                    ->whereColumn('d2.id', '!=', 'day_book_entries.id');
            })
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @return array{0: \Illuminate\Support\Collection<int, DayBookEntry>, 1: \Illuminate\Contracts\Pagination\LengthAwarePaginator<int, DayBookEntry>|null, 2: int, 3: int}
     */
    private function projectCategorizationDetailEntries(Carbon $from, Carbon $to, string $view, bool $showAll, int $page = 1): array
    {
        $query = DayBookEntry::query()
            ->with(['project', 'purchaseFile', 'paidByParty'])
            ->whereBetween('entry_date', [$from->toDateString(), $to->toDateString()]);

        match ($view) {
            'complete' => $query
                ->whereNotNull('project_id')->where('project_id', '>', 0)
                ->whereNotNull('purchase_file_id')->where('purchase_file_id', '>', 0),
            'project_missing' => $query->where(function ($q) {
                $q->whereNull('project_id')->orWhere('project_id', 0);
            }),
            'file_missing' => $query->where(function ($q) {
                $q->whereNull('purchase_file_id')->orWhere('purchase_file_id', 0);
            }),
            'neither' => $query->where(function ($q) {
                $q->whereNull('project_id')->orWhere('project_id', 0);
            })->where(function ($q) {
                $q->whereNull('purchase_file_id')->orWhere('purchase_file_id', 0);
            }),
            'double' => $query->whereIn('id', $this->projectCategorizationDoubleEntryIds($from, $to) ?: [0]),
            default => null,
        };

        if ($view === 'double') {
            $query->orderBy('link_id')->orderBy('entry_date')->orderBy('amount')->orderBy('id');
        } else {
            $query->orderBy('entry_date')->orderBy('id');
        }

        if ($showAll) {
            $entries = $query->get();

            return [$entries, null, $entries->count(), 1];
        }

        $paginator = $query->paginate(50, ['*'], 'page', $page)->withQueryString();

        return [
            collect($paginator->items()),
            $paginator,
            (int) $paginator->total(),
            (int) ($paginator->firstItem() ?: 1),
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, DayBookEntry>  $entries
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function mapProjectCategorizationDetailRows(Collection $entries, bool $includeSuggestions = false): Collection
    {
        $partyProjectHints = [];
        $parties = collect();

        if ($includeSuggestions) {
            $partyIds = $entries
                ->filter(fn (DayBookEntry $e) => $e->link_type === DayBookEntry::LINK_PARTY && $e->link_id)
                ->pluck('link_id')
                ->unique()
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

            $parties = $partyIds === []
                ? collect()
                : Party::query()->with('projects')->whereIn('id', $partyIds)->get()->keyBy('id');

            if ($partyIds !== []) {
                $hintAgg = DayBookEntry::query()
                    ->where('link_type', DayBookEntry::LINK_PARTY)
                    ->whereIn('link_id', $partyIds)
                    ->whereNotNull('project_id')
                    ->where('project_id', '>', 0)
                    ->selectRaw('link_id, project_id, COUNT(*) as c')
                    ->groupBy('link_id', 'project_id')
                    ->get();

                $hintProjectIds = $hintAgg->pluck('project_id')->unique()->map(fn ($id) => (int) $id)->all();
                $hintProjects = $hintProjectIds === []
                    ? collect()
                    : Project::query()->whereIn('id', $hintProjectIds)->get(['id', 'name', 'is_dha'])->keyBy('id');

                foreach ($hintAgg as $agg) {
                    $pid = (int) $agg->link_id;
                    $project = $hintProjects->get((int) $agg->project_id);
                    if (! $project) {
                        continue;
                    }
                    $partyProjectHints[$pid][] = [
                        'project_id' => (int) $project->id,
                        'project_name' => $project->name,
                        'project_is_dha' => $project->isDha(),
                        'entries_count' => (int) $agg->c,
                    ];
                }

                foreach ($partyProjectHints as $pid => $list) {
                    usort($list, fn ($a, $b) => $b['entries_count'] <=> $a['entries_count']);
                    $partyProjectHints[$pid] = $list;
                }
            }
        }

        if (! $includeSuggestions) {
            $partyIds = $entries
                ->filter(fn (DayBookEntry $e) => $e->link_type === DayBookEntry::LINK_PARTY && $e->link_id)
                ->pluck('link_id')
                ->unique()
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
            $parties = $partyIds === []
                ? collect()
                : Party::query()->whereIn('id', $partyIds)->get()->keyBy('id');
        }

        return $entries->map(function (DayBookEntry $entry) use ($includeSuggestions, $parties, $partyProjectHints) {
            $party = null;
            $linkedProjects = [];
            $daybookHints = [];
            $suggested = null;

            if ($entry->link_type === DayBookEntry::LINK_PARTY && $entry->link_id) {
                $party = $parties->get((int) $entry->link_id);
                if ($includeSuggestions) {
                    $daybookHints = $partyProjectHints[(int) $entry->link_id] ?? [];
                    if ($party) {
                        $linkedProjects = $party->projects->map(fn (Project $p) => [
                            'project_id' => (int) $p->id,
                            'project_name' => $p->name,
                            'project_is_dha' => $p->isDha(),
                        ])->values()->all();
                    }
                    if ($daybookHints !== []) {
                        $suggested = $daybookHints[0];
                    } elseif (count($linkedProjects) === 1) {
                        $suggested = $linkedProjects[0];
                    }
                }
            }

            $project = $entry->project;

            return [
                'id' => (int) $entry->id,
                'entry_date' => $entry->entry_date?->toDateString(),
                'voucher_no' => $entry->voucher_no,
                'type' => $entry->type,
                'type_label' => $entry->type === DayBookEntry::TYPE_CASH_IN ? 'Payment in' : 'Payment out',
                'amount' => (float) $entry->amount,
                'description' => (string) ($entry->description ?? ''),
                'link_type' => $entry->link_type,
                'link_label' => $entry->getLinkLabel(),
                'party_id' => $party?->id,
                'party_name' => $party?->name,
                'project_id' => $project?->id,
                'project_name' => $project?->name,
                'project_is_dha' => $project ? $project->isDha() : false,
                'purchase_file_id' => $entry->purchase_file_id,
                'file_name' => $entry->purchaseFile?->file_name,
                'daybook_hints' => $daybookHints,
                'linked_projects' => $linkedProjects,
                'suggested_project_id' => $suggested['project_id'] ?? null,
                'suggested_project_name' => $suggested['project_name'] ?? null,
                'suggested_project_is_dha' => $suggested['project_is_dha'] ?? false,
                'edit_url' => route('daybook.edit', $entry),
            ];
        })->values();
    }

    /**
     * Projects linked to this party via daybook entries and/or party–project pivot, with period totals.
     *
     * @return list<array{project_id: int, project_name: string, project_is_dha: bool, project_status: string, project_status_label: string, land_type: string, entries_count: int, cash_in: float, cash_out: float, net: float}>
     */
    private function partyProjectLedgerSummaries(Carbon $from, Carbon $to, int $partyId): array
    {
        $fromStr = $from->toDateString();
        $toStr = $to->toDateString();

        $agg = DayBookEntry::query()
            ->where('link_type', DayBookEntry::LINK_PARTY)
            ->where('link_id', $partyId)
            ->whereBetween('entry_date', [$fromStr, $toStr])
            ->selectRaw('project_id')
            ->selectRaw('COUNT(*) as entries_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN type = ? THEN amount ELSE 0 END), 0) as cash_in', [DayBookEntry::TYPE_CASH_IN])
            ->selectRaw('COALESCE(SUM(CASE WHEN type = ? THEN amount ELSE 0 END), 0) as cash_out', [DayBookEntry::TYPE_CASH_OUT])
            ->groupBy('project_id')
            ->get()
            ->keyBy(fn ($row) => $row->project_id === null ? 0 : (int) $row->project_id);

        $projectIds = $agg->keys()->filter(fn ($id) => (int) $id > 0)->map(fn ($id) => (int) $id)->values()->all();

        $attachedIds = DB::table('party_project')
            ->where('party_id', $partyId)
            ->pluck('project_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $allProjectIds = array_values(array_unique(array_merge($projectIds, $attachedIds)));
        $projects = Project::query()
            ->with('landType')
            ->whereIn('id', $allProjectIds)
            ->orderBy('name')
            ->get()
            ->keyBy('id');

        $rows = [];
        foreach ($projects as $project) {
            $stats = $agg->get($project->id);
            $cashIn = $stats ? (float) $stats->cash_in : 0.0;
            $cashOut = $stats ? (float) $stats->cash_out : 0.0;
            $status = $project->status ?: Project::STATUS_IN_PROGRESS;
            $rows[] = [
                'project_id' => (int) $project->id,
                'project_name' => $project->name,
                'project_is_dha' => $project->isDha(),
                'project_status' => $status,
                'project_status_label' => $project->statusLabel(),
                'land_type' => $project->landType?->name ?? '',
                'entries_count' => $stats ? (int) $stats->entries_count : 0,
                'cash_in' => $cashIn,
                'cash_out' => $cashOut,
                'net' => $cashIn - $cashOut,
            ];
        }

        if ($agg->has(0)) {
            $stats = $agg->get(0);
            $cashIn = (float) $stats->cash_in;
            $cashOut = (float) $stats->cash_out;
            $rows[] = [
                'project_id' => 0,
                'project_name' => 'No project',
                'project_is_dha' => false,
                'project_status' => '',
                'project_status_label' => '',
                'land_type' => '',
                'entries_count' => (int) $stats->entries_count,
                'cash_in' => $cashIn,
                'cash_out' => $cashOut,
                'net' => $cashIn - $cashOut,
            ];
        }

        usort($rows, function (array $a, array $b) {
            if ($a['project_id'] === 0) {
                return 1;
            }
            if ($b['project_id'] === 0) {
                return -1;
            }

            return strcasecmp($a['project_name'], $b['project_name']);
        });

        return $rows;
    }

    /**
     * Party + optional project ledger rows (running balance starts at 0 for the project slice).
     *
     * @return array{0: list<array<string, mixed>>, 1: float, 2: float}
     */
    private function ledgerStatementRowsForPartyProject(Carbon $from, Carbon $to, int $partyId, ?int $projectId): array
    {
        $running = 0.0;
        $rows = [];
        $cashIn = 0.0;
        $cashOut = 0.0;

        $query = DayBookEntry::query()
            ->whereBetween('entry_date', [$from->toDateString(), $to->toDateString()])
            ->where('link_type', DayBookEntry::LINK_PARTY)
            ->where('link_id', $partyId)
            ->with(['paidByParty', 'account', 'project.landType', 'purchaseFile', 'partySubCategory.category', 'subCategory.category'])
            ->orderBy('entry_date')
            ->orderBy('id');

        if ($projectId === null) {
            $query->whereNull('project_id');
        } else {
            $query->where('project_id', $projectId);
        }

        foreach ($query->get() as $e) {
            if ($e->type === DayBookEntry::TYPE_CASH_IN) {
                $running += (float) $e->amount;
                $cashIn += (float) $e->amount;
                $amountStr = '+Rs '.number_format((float) $e->amount, 0);
                $typeLabel = 'Payment in';
            } else {
                $running -= (float) $e->amount;
                $cashOut += (float) $e->amount;
                $amountStr = '-Rs '.number_format((float) $e->amount, 0);
                $typeLabel = 'Payment out';
            }

            $rows[] = $this->ledgerStatementRowFromEntry($e, $running, $amountStr, $typeLabel);
        }

        return [$rows, $cashIn, $cashOut];
    }

    /**
     * Shared ledger statement row + voucher / entry-modal payload.
     *
     * @return array<string, mixed>
     */
    private function ledgerStatementRowFromEntry(
        DayBookEntry $e,
        float $running,
        string $amountStr,
        string $typeLabel,
        ?string $description = null
    ): array {
        $isCashIn = $e->type === DayBookEntry::TYPE_CASH_IN;
        $voucherDisplay = $e->voucher_no !== null ? $e->getVoucherNumber() : '';
        $createdAtPk = $e->created_at
            ? $e->created_at->copy()->timezone('Asia/Karachi')
            : null;
        $desc = $description ?? ($e->description ?: '—');
        $project = $e->project;
        $subCat = $e->getPartySubCategoryLabel();
        $categoryName = $e->partySubCategory?->category?->name ?? '';

        // Keep voucher out of description tags — it has its own column.
        $descriptionTags = array_values(array_filter(
            $e->ledgerDescriptionDetailTags(),
            function (array $tag): bool {
                $label = strtolower(trim((string) ($tag['label'] ?? '')));

                return ! in_array($label, ['voucher', 'voucher no', 'voucher no.', 'voucher#'], true);
            }
        ));

        return [
            'date' => $e->entry_date->format('d M Y'),
            'voucher' => $voucherDisplay,
            'payment' => $typeLabel,
            'settlement' => $e->getSettlementWithPaidByLabel(),
            'amount' => $this->ledgerStatementAmountCell($amountStr),
            'description' => $desc,
            'description_tags' => $descriptionTags,
            'balance' => $running,
            'balance_display' => $this->formatLedgerBalanceCell($running),
            'entry_modal' => [
                'id' => $e->id,
                'url' => route('daybook.show', $e),
                'edit_url' => route('daybook.edit', ['entry' => $e, 'embed' => 1]),
                'voucher_url' => route('daybook.voucher', $e),
                'voucher' => $voucherDisplay,
                'date' => $e->entry_date->format('j M Y'),
                'created_at' => $createdAtPk ? $createdAtPk->format('j M Y, h:i A') : '—',
                'type_label' => $typeLabel,
                'is_cash_in' => $isCashIn,
                'amount' => number_format((float) $e->amount, 0),
                'settlement' => $e->getSettlementLabel(),
                'paid_by' => $e->getPaidByLabel(),
                'description' => $e->description ?: '—',
                'link_label' => $e->getLinkLabel(),
                'project_name' => $project?->name ?? '',
                'project_is_dha' => $project?->isDha() ?? false,
                'land_type' => $project?->landType?->name ?? '',
                'purchase_file' => $e->purchaseFile?->file_name ?? '',
                'sold_area' => $e->getSoldAreaLabel(),
                'category' => $categoryName,
                'sub_category' => $subCat,
                'is_factory' => $e->isFactoryExpense(),
                'factory_sub_category' => $e->getFactorySubCategoryLabel(),
                'unit' => $e->unit ?? '',
                'quantity' => $e->quantity !== null ? number_format((int) $e->quantity) : '',
                'unit_price' => $e->unit_price !== null ? number_format((float) $e->unit_price, 2) : '',
            ],
        ];
    }

    public function reportPdf(Request $request)
    {
        $day = $request->filled('date')
            ? Carbon::parse($request->date)->startOfDay()
            : Carbon::today();

        $data = $this->buildSingleDayLedger($day);
        if ($data === null) {
            abort(404);
        }

        $generatedAt = now();

        $pdf = Pdf::loadView('daybook.report-pdf', array_merge($data, [
            'generatedAt' => $generatedAt,
        ]));
        $pdf->setPaper('a4', 'portrait');

        $filename = 'daybook-report-'.$day->format('Y-m-d').'.pdf';

        return $pdf->download($filename);
    }

    public function updatePettyCash(Request $request)
    {
        $validated = $request->validate([
            'balance_date' => ['required', 'date'],
            'petty_cash' => ['required', 'numeric', 'min:0'],
        ]);

        $day = Carbon::parse($validated['balance_date'])->startOfDay();
        $dateStr = $day->toDateString();

        $this->syncOpeningFromPreviousDay($day);

        $record = DaybookOpeningBalance::query()
            ->where('balance_date', $dateStr)
            ->firstOrFail();

        $record->update(['petty_cash' => $validated['petty_cash']]);

        return redirect()
            ->route('daybook.index', ['date' => $dateStr])
            ->with('success', 'Petty cash saved.');
    }

    public function updateOpeningBalance(Request $request)
    {
        $validated = $request->validate([
            'balance_date' => ['required', 'date'],
            'amount' => ['required', 'numeric'],
        ]);

        $day = Carbon::parse($validated['balance_date'])->startOfDay();
        $dateStr = $day->toDateString();

        if ($this->shouldCarryOpeningFromPreviousDay($day)) {
            return redirect()
                ->route('daybook.index', ['date' => $dateStr])
                ->withErrors(['amount' => 'Opening balance is carried from the previous day and cannot be edited.']);
        }

        $this->syncOpeningFromPreviousDay($day);

        $record = DaybookOpeningBalance::query()
            ->where('balance_date', $dateStr)
            ->firstOrFail();

        $record->update(['amount' => $validated['amount']]);

        return redirect()
            ->route('daybook.index', ['date' => $dateStr])
            ->with('success', 'Opening balance saved.');
    }

    /**
     * DHA file details for the daybook Sale wizard (owners, land info, formula plot options).
     */
    public function fileSaleDetails(Request $request, FileSaleRecordService $fileSaleRecords)
    {
        $validated = $request->validate([
            'project_id' => ['required', 'integer', 'exists:projects,id'],
            'purchase_file_id' => ['required', 'integer', 'exists:purchase_files,id'],
        ]);

        /** @var Project $project */
        $project = Project::query()->findOrFail((int) $validated['project_id']);
        if (! $project->isDha()) {
            throw ValidationException::withMessages([
                'project_id' => 'Only DHA projects use file sales.',
            ]);
        }

        /** @var PurchaseFile $purchaseFile */
        $purchaseFile = PurchaseFile::query()
            ->whereKey((int) $validated['purchase_file_id'])
            ->where('project_id', $project->id)
            ->firstOrFail();

        if (! $purchaseFile->isMovedToFileSale()) {
            throw ValidationException::withMessages([
                'purchase_file_id' => 'Move this file to File Sale before recording a sale here.',
            ]);
        }

        return response()->json([
            'ok' => true,
            'file' => $fileSaleRecords->buildFileDetails($project, $purchaseFile),
        ]);
    }

    /**
     * Record a DHA file sale from the daybook Sale wizard (multipart JSON/form).
     */
    public function storeFileSale(Request $request, FileSaleRecordService $fileSaleRecords)
    {
        $validated = $request->validate([
            'project_id' => ['required', 'integer', 'exists:projects,id'],
            'purchase_file_id' => ['required', 'integer', 'exists:purchase_files,id'],
            'e_stamp_id' => ['nullable', 'string', 'max:120'],
            'purchaser_name' => ['nullable', 'string', 'max:255'],
            'land_owner' => ['nullable', 'string', 'max:255'],
            'land_provider' => ['nullable', 'string', 'max:255'],
            'component' => ['required', 'string', 'max:40'],
            'plot_type' => ['required', 'string', 'max:40'],
            'plot_quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'total_amount' => ['required', 'numeric', 'min:0.01'],
            'status' => ['required', 'string', Rule::in([
                FileSaleRecord::STATUS_PENDING,
                FileSaleRecord::STATUS_COMPLETE,
                FileSaleRecord::STATUS_CANCELLED,
            ])],
            'notes' => ['nullable', 'string', 'max:2000'],
            'documents' => ['sometimes', 'array'],
            'documents.*' => ['file', 'max:10240'],
        ]);

        /** @var Project $project */
        $project = Project::query()->findOrFail((int) $validated['project_id']);
        if (! $project->isDha()) {
            throw ValidationException::withMessages([
                'project_id' => 'Only DHA projects use file sales.',
            ]);
        }

        /** @var PurchaseFile $purchaseFile */
        $purchaseFile = PurchaseFile::query()
            ->whereKey((int) $validated['purchase_file_id'])
            ->where('project_id', $project->id)
            ->with(['purchaseItems.party', 'fileSaleLand', 'sales'])
            ->firstOrFail();

        if (! $purchaseFile->isMovedToFileSale()) {
            throw ValidationException::withMessages([
                'purchase_file_id' => 'Move this file to File Sale before recording a sale here.',
            ]);
        }

        $documents = $this->uploadedDocuments($request);

        $record = $fileSaleRecords->store($project, $purchaseFile, $validated, $documents);

        $purchaseFile->refresh()->load(['purchaseItems.party', 'fileSaleLand', 'sales']);
        $saleFilePayload = $purchaseFile->daybookSaleFilePayload();

        return response()->json([
            'ok' => true,
            'message' => 'File sale recorded.',
            'record' => [
                'id' => $record->id,
                'e_stamp_id' => $record->e_stamp_id,
                'purchaser_name' => $record->purchaser_name,
                'status' => $record->status,
                'status_label' => $record->statusLabel(),
                'component' => $record->component,
                'plot_type' => $record->plot_type,
                'plot_quantity' => $record->plot_quantity,
                'land_area_marla' => (float) $record->land_area_marla,
                'land_area_label' => LandMeasure::formatAkmsLabelFromMarla((float) $record->land_area_marla),
                'total_amount' => (float) $record->total_amount,
                'documents_count' => $record->documents->count(),
                'documents' => $record->documents->map(fn ($doc) => [
                    'id' => $doc->id,
                    'name' => $doc->name,
                    'file_path' => $doc->file_path,
                ])->values()->all(),
            ],
            'sale_file' => $saleFilePayload,
        ]);
    }

    /**
     * Record a non-DHA land/plot sale from the daybook Sale wizard (JSON).
     * Free-form area + party → Sale + society customer file (plot SF-### + booking + payment sheet).
     */
    public function storePlotSale(Request $request)
    {
        $validated = $request->validate([
            'project_id' => ['required', 'integer', 'exists:projects,id'],
            'party_id' => ['required', 'integer', 'exists:parties,id'],
            'area_acre' => ['required', 'integer', 'min:0'],
            'area_kanal' => ['required', 'integer', 'min:0'],
            'area_marla' => ['required', 'integer', 'min:0'],
            'area_sqft' => ['required', 'integer', 'min:0'],
            'total_amount' => ['required', 'numeric', 'min:0.01'],
            'booking_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        /** @var Project $project */
        $project = Project::query()->findOrFail((int) $validated['project_id']);
        if ($project->isDha()) {
            throw ValidationException::withMessages([
                'project_id' => 'DHA projects sell files, not plots. Use the file sale flow.',
            ]);
        }

        $marla = LandMeasure::marlaFromAkms(
            (int) $validated['area_acre'],
            (int) $validated['area_kanal'],
            (int) $validated['area_marla'],
            (int) $validated['area_sqft']
        );
        if ($marla <= 0) {
            throw ValidationException::withMessages([
                'area_acre' => 'Enter at least one positive whole number in Acre, Kanal, Marla, or Sq ft.',
            ]);
        }

        $total = round((float) $validated['total_amount'], 2);

        // Receipts / installment schedule are managed later on Society Sales.
        $created = SocietyLandSaleFile::createFromDaybookSale($project, [
            'party_id' => (int) $validated['party_id'],
            'area_acre' => (int) $validated['area_acre'],
            'area_kanal' => (int) $validated['area_kanal'],
            'area_marla' => (int) $validated['area_marla'],
            'area_sqft' => (int) $validated['area_sqft'],
            'land_area_marla' => $marla,
            'total_amount' => $total,
            'received_amount' => 0,
            'installment_count' => 1,
            'first_due_date' => null,
            'booking_date' => $validated['booking_date'] ?? now()->toDateString(),
            'notes' => $validated['notes'] ?? null,
        ]);

        $sale = $created['sale'];
        $booking = $created['booking'];
        $plot = $created['plot'];
        $customer = $created['customer'];
        $areaLabel = LandMeasure::formatAkmsLabelFromMarla((float) $sale->land_area_marla);

        return response()->json([
            'ok' => true,
            'message' => 'Sale recorded. Society customer file '.$plot->plot_number.' created.',
            'sale' => [
                'id' => $sale->id,
                'total_amount' => (float) $sale->total_amount,
                'land_area_marla' => (float) $sale->land_area_marla,
                'area_label' => $areaLabel,
                'party_id' => (int) $validated['party_id'],
                'customer_id' => $customer->id,
                'customer_name' => $customer->name,
                'project_plot_id' => $plot->id,
                'plot_number' => $plot->plot_number,
                'plot_booking_id' => $booking->id,
                'received_amount' => (float) $booking->booking_amount,
                'outstanding' => $booking->outstanding(),
                'society_sales_url' => route('society.sales', $project),
            ],
        ]);
    }

    /**
     * Collect valid uploaded documents from the sale wizard request.
     *
     * @return list<\Illuminate\Http\UploadedFile>
     */
    private function uploadedDocuments(Request $request): array
    {
        $files = $request->file('documents');

        if ($files === null) {
            $all = $request->allFiles();
            $files = $all['documents'] ?? [];
        }

        if (! is_array($files)) {
            $files = $files ? [$files] : [];
        }

        $documents = [];
        foreach (array_values($files) as $index => $file) {
            if (! $file instanceof \Illuminate\Http\UploadedFile) {
                continue;
            }
            if (! $file->isValid()) {
                throw ValidationException::withMessages([
                    'documents.'.$index => [$file->getErrorMessage() ?: 'Document upload failed.'],
                ]);
            }
            $documents[] = $file;
        }

        return $documents;
    }

    /**
     * Clear bank / reference when settlement method does not use them (after validation).
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function normalizePaymentSettlement(array $validated): array
    {
        $method = $validated['payment_method'] ?? null;
        if ($method === DayBookEntry::PAYMENT_CASH || $method === DayBookEntry::PAYMENT_ADJUSTMENT) {
            $validated['payment_bank'] = null;
            $validated['payment_reference'] = null;
            $validated['account_id'] = null;
        }

        $paymentReference = isset($validated['payment_reference']) ? trim((string) $validated['payment_reference']) : '';
        $validated['payment_reference'] = $paymentReference !== '' ? $paymentReference : null;

        $paidByPartyId = $validated['paid_by_party_id'] ?? null;
        $validated['paid_by_party_id'] = ! empty($paidByPartyId) ? (int) $paidByPartyId : null;

        $accountId = $validated['account_id'] ?? null;
        $validated['account_id'] = ! empty($accountId) ? (int) $accountId : null;

        if ($validated['account_id']) {
            $account = Account::query()->with('bank')->find($validated['account_id']);
            if (! $account) {
                throw ValidationException::withMessages([
                    'account_id' => 'The selected account is invalid.',
                ]);
            }

            $bankName = trim((string) ($validated['payment_bank'] ?? ''));
            $accountBankName = trim((string) ($account->bank?->name ?? ''));
            if ($bankName === '' && $accountBankName !== '') {
                $validated['payment_bank'] = $accountBankName;
            } elseif ($accountBankName !== '' && $bankName !== $accountBankName) {
                throw ValidationException::withMessages([
                    'account_id' => 'The selected account does not belong to the chosen bank.',
                ]);
            }
        }

        return $validated;
    }

    /**
     * @return list<string>
     */
    private function daybookBankNames(?string $include = null): array
    {
        $names = Bank::query()->orderBy('name')->pluck('name')->all();
        $include = $include !== null ? trim($include) : '';
        if ($include !== '' && ! in_array($include, $names, true)) {
            $names[] = $include;
        }

        return $names;
    }

    /**
     * Keep / resolve society file link on the daybook line.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function resolvePlotBookingOnEntry(array $validated): array
    {
        $bookingId = ! empty($validated['plot_booking_id']) ? (int) $validated['plot_booking_id'] : null;
        if ($bookingId) {
            $booking = PlotBooking::query()->find($bookingId);
            if (! $booking) {
                $validated['plot_booking_id'] = null;

                return $validated;
            }
            if (! empty($validated['project_id']) && (int) $booking->project_id !== (int) $validated['project_id']) {
                $validated['plot_booking_id'] = null;
            }

            return $validated;
        }

        // Fallback: single active society file for this project + party.
        if (($validated['type'] ?? null) === DayBookEntry::TYPE_CASH_IN
            && ($validated['link_type'] ?? null) === DayBookEntry::LINK_PARTY
            && ! empty($validated['link_id'])
            && ! empty($validated['project_id'])
        ) {
            $matches = PlotBooking::query()
                ->where('project_id', (int) $validated['project_id'])
                ->where('party_id', (int) $validated['link_id'])
                ->whereIn('status', [PlotBooking::STATUS_ACTIVE, PlotBooking::STATUS_BOOKED])
                ->orderByDesc('id')
                ->limit(2)
                ->get();
            if ($matches->count() === 1) {
                $validated['plot_booking_id'] = $matches->first()->id;
            }
        }

        return $validated;
    }

    /**
     * Mirror daybook cash-in onto the society file (received + installment remaining).
     */
    private function syncPlotBookingReceiptFromEntry(DayBookEntry $entry): void
    {
        if ($entry->type !== DayBookEntry::TYPE_CASH_IN || ! $entry->plot_booking_id) {
            return;
        }

        $booking = PlotBooking::query()->whereKey($entry->plot_booking_id)->first();
        if (! $booking) {
            return;
        }

        if (! $booking->booking_day_book_entry_id) {
            $booking->update(['booking_day_book_entry_id' => $entry->id]);
        }

        $booking->syncFromDaybookReceipts();
    }

    public function create()
    {
        $projects = Project::orderBy('name')->get();
        $lands = Land::orderBy('name')->get();
        $plots = Plot::with('land')->orderBy('id')->get();
        $factories = Factory::orderBy('name')->get();
        $customers = Customer::orderBy('name')->get();

        $daybookDefaultEntryDate = Setting::daybookDefaultCalendarDay()?->toDateString() ?? now()->toDateString();

        return view('daybook.create', compact('projects', 'lands', 'plots', 'factories', 'customers', 'daybookDefaultEntryDate'));
    }

    public function store(Request $request)
    {
        if (! $request->has('payment_method')) {
            $request->merge(['payment_method' => DayBookEntry::PAYMENT_CASH]);
        }

        $bankNames = $this->daybookBankNames();
        $needsBank = in_array($request->input('payment_method'), [
            DayBookEntry::PAYMENT_ONLINE,
            DayBookEntry::PAYMENT_CHEQUE,
            DayBookEntry::PAYMENT_PAYORDER,
            DayBookEntry::PAYMENT_CASH_DEPOSIT,
        ], true);

        $validated = $request->validate(
            [
                'entry_date' => ['required', 'date'],
                'type' => ['required', 'in:cash_in,cash_out'],
                'amount' => ['required', 'regex:/^\d+(\.\d{1,2})?$/', 'numeric', 'min:0.01'],
                'description' => ['nullable', 'string'],
                'payment_method' => ['required', Rule::in([
                    DayBookEntry::PAYMENT_CASH,
                    DayBookEntry::PAYMENT_ONLINE,
                    DayBookEntry::PAYMENT_CHEQUE,
                    DayBookEntry::PAYMENT_PAYORDER,
                    DayBookEntry::PAYMENT_CASH_DEPOSIT,
                    DayBookEntry::PAYMENT_ADJUSTMENT,
                ])],
                'payment_bank' => Rule::when(
                    $needsBank,
                    ['required', 'string', 'max:120', Rule::in($bankNames)],
                    ['nullable']
                ),
                'account_id' => Rule::when(
                    $needsBank,
                    ['nullable', 'integer', Rule::exists('accounts', 'id')],
                    ['nullable']
                ),
                'payment_reference' => Rule::when(
                    in_array($request->input('payment_method'), [
                        DayBookEntry::PAYMENT_CHEQUE,
                        DayBookEntry::PAYMENT_PAYORDER,
                        DayBookEntry::PAYMENT_CASH_DEPOSIT,
                    ], true),
                    ['required', 'string', 'max:100'],
                    ['nullable', 'string', 'max:100']
                ),
                'paid_by_party_id' => ['nullable', 'integer', Rule::exists('parties', 'id')],
                'project_id' => ['nullable', 'integer', Rule::exists('projects', 'id')],
                'purchase_file_id' => ['nullable', 'integer', Rule::exists('purchase_files', 'id')],
                'plot_booking_id' => ['nullable', 'integer', Rule::exists('plot_bookings', 'id')],
                'sold_area_qty' => ['nullable', 'numeric', 'min:0'],
                'sold_area_unit' => ['nullable', 'string', Rule::in(['marla', 'kanal', 'acre', 'sqft'])],
                'party_id' => ['nullable', 'integer', Rule::exists('parties', 'id')],
                'party_sub_category_id' => ['nullable', 'integer', Rule::exists('party_sub_categories', 'id')],
                // Factory-only (Construction & Material)
                'sub_category_id' => ['nullable', 'integer', Rule::exists('party_sub_categories', 'id')],
                'unit' => ['nullable', 'string', 'max:50'],
                'quantity' => ['nullable', 'integer', 'min:1'],
                'unit_price' => ['nullable', 'regex:/^\d+(\.\d{1,2})?$/', 'numeric', 'min:0.01'],
                'link_type' => ['nullable', 'in:office,project,land,plot,factory,customer,party'],
                'link_id' => ['nullable', 'integer', 'min:1'],
            ],
            [
                'project_id.exists' => 'The selected project is invalid.',
                'purchase_file_id.exists' => 'The selected sale file is invalid.',
                'party_id.exists' => 'The selected party is invalid.',
                'paid_by_party_id.exists' => 'The selected paid-by party is invalid.',
                'party_sub_category_id.exists' => 'The selected sub category is invalid.',
                'sub_category_id.exists' => 'The selected sub category is invalid.',
                'payment_bank.in' => 'Please choose a bank from Data Bank.',
                'account_id.exists' => 'The selected account is invalid.',
                'sold_area_unit.in' => 'Choose a valid area unit.',
            ]
        );

        $formProjectId = $validated['project_id'] ?? null;
        $formPartyId = $validated['party_id'] ?? null;
        $contextProjectId = null;

        if (! empty($formPartyId)) {
            $validated['link_type'] = 'party';
            $validated['link_id'] = $formPartyId;
            $contextProjectId = $formProjectId ? (int) $formProjectId : null;
        } elseif (! empty($formProjectId)) {
            $validated['link_type'] = 'project';
            $validated['link_id'] = $formProjectId;
            $contextProjectId = (int) $formProjectId;
        } elseif (empty($validated['link_type']) || $validated['link_type'] === 'office') {
            $validated['link_type'] = 'office';
            $validated['link_id'] = null;
        } else {
            if (empty($validated['link_id'])) {
                return back()->withErrors(['link_id' => 'Please select a record to link.'])->withInput();
            }
        }

        unset($validated['project_id'], $validated['party_id']);
        $validated['project_id'] = $contextProjectId;
        if (empty($validated['party_sub_category_id'])) {
            $validated['party_sub_category_id'] = null;
        }
        if (empty($validated['plot_booking_id'])) {
            $validated['plot_booking_id'] = null;
        }

        $isConstructionBuilder = ! empty($contextProjectId) && $request->boolean('construction_builder');

        if ($isConstructionBuilder) {
            $request->validate([
                'sub_category_id' => ['required', 'integer', Rule::exists('party_sub_categories', 'id')],
                'quantity' => ['required', 'integer', 'min:1'],
                'unit_price' => ['required', 'regex:/^\d+(\.\d{1,2})?$/', 'numeric', 'min:0.01'],
            ], [], [
                'sub_category_id' => 'sub category',
                'unit_price' => 'unit price',
            ]);

            $sc = PartySubCategory::query()
                ->where('id', (int) $validated['sub_category_id'])
                ->whereHas('category', fn ($q) => $q->where('name', 'Construction & Material'))
                ->first();
            if (! $sc) {
                return back()
                    ->withErrors(['sub_category_id' => 'Please choose a sub category from Construction & Material.'])
                    ->withInput();
            }

            $submittedUnit = trim((string) ($validated['unit'] ?? ''));
            $validated['unit'] = $submittedUnit !== '' ? $submittedUnit : $sc->unit;
            $validated['quantity'] = (int) $validated['quantity'];
            $validated['unit_price'] = number_format((float) $validated['unit_price'], 2, '.', '');
            // Amount stays editable; Quantity × Unit Price is only a frontend helper.
        } else {
            $validated['sub_category_id'] = null;
            $validated['unit'] = null;
            $validated['quantity'] = null;
            $validated['unit_price'] = null;
        }

        unset($validated['construction_builder']);

        $entry = DB::transaction(function () use ($validated, $contextProjectId) {
            $validated = $this->applyPurchaseFileToEntry($validated, $contextProjectId);
            $validated = $this->normalizePaymentSettlement($validated);
            $validated = $this->resolvePlotBookingOnEntry($validated);

            $entry = DayBookEntry::create($validated);
            DaybookVoucher::assignIfMissing($entry);
            $this->syncPlotBookingReceiptFromEntry($entry);

            return $entry;
        });

        $dateParam = $request->input('return_date', $validated['entry_date']);

        return redirect()
            ->route('daybook.index', ['date' => Carbon::parse($dateParam)->toDateString()])
            ->with('success', 'DayBook entry added. It is linked to the selected record.');
    }

    public function show(DayBookEntry $entry)
    {
        $entry->load(['partySubCategory.category', 'subCategory.category', 'purchaseFile', 'project.landType', 'paidByParty', 'account']);
        $entry = DaybookVoucher::assignIfMissing($entry);

        return view('daybook.show', compact('entry'));
    }

    public function voucher(DayBookEntry $entry)
    {
        $entry->load(['partySubCategory.category', 'purchaseFile', 'paidByParty', 'account']);
        $entry = DaybookVoucher::assignIfMissing($entry);

        return view('daybook.voucher', compact('entry'));
    }

    public function edit(Request $request, DayBookEntry $entry)
    {
        $entry->load(['partySubCategory.category', 'purchaseFile', 'paidByParty', 'account']);

        $projects = Project::orderBy('name')->get();
        $parties = Party::orderBy('name')->get();
        $partySubCategories = PartySubCategory::query()
            ->with('category')
            ->orderBy('category_id')
            ->orderBy('name')
            ->get();
        $landTypes = LandType::orderBy('name')->get();
        $partyCategories = PartyCategory::orderBy('name')->get();
        $customers = Customer::query()->orderBy('name')->get(['id', 'name']);

        $formPartyId = $entry->link_type === DayBookEntry::LINK_PARTY ? $entry->link_id : null;
        $formProjectId = null;
        if ($entry->link_type === DayBookEntry::LINK_PROJECT) {
            $formProjectId = $entry->link_id;
        } elseif ($entry->project_id) {
            $formProjectId = $entry->project_id;
        }

        return view('daybook.edit', [
            'entry' => $entry,
            'projects' => $projects,
            'daybookProjectsJson' => $this->daybookProjectsJsonPayload((int) $entry->id),
            'factoryConstructionSubCategoriesJson' => $this->factoryConstructionSubCategoriesJsonPayload(),
            'parties' => $parties,
            'partySubCategories' => $partySubCategories,
            'partyCategories' => $partyCategories,
            'landTypes' => $landTypes,
            'customers' => $customers,
            'daybookEmbed' => $request->boolean('embed'),
            'daybookEmbedSaved' => $request->boolean('saved'),
            'daybookProjectIdDefault' => $formProjectId !== null ? (string) $formProjectId : '',
            'daybookPartyIdDefault' => $formPartyId !== null ? (string) $formPartyId : '',
            'daybookPartySubCategoryIdDefault' => $entry->party_sub_category_id !== null ? (string) $entry->party_sub_category_id : '',
            'daybookFactorySubCategoryIdDefault' => $entry->sub_category_id !== null ? (string) $entry->sub_category_id : '',
            'daybookFactoryUnitDefault' => $entry->unit ?? '',
            'daybookFactoryQuantityDefault' => $entry->quantity !== null ? (string) $entry->quantity : '',
            'daybookFactoryUnitPriceDefault' => $entry->unit_price !== null ? number_format((float) $entry->unit_price, 2, '.', '') : '',
            'daybookEntryDate' => $entry->entry_date->format('Y-m-d'),
            'daybookTypeDefault' => $entry->type,
            'daybookAmountDefault' => number_format((float) $entry->amount, 2, '.', ''),
            'daybookDescriptionDefault' => $entry->description ?? '',
            'daybookPaymentMethodDefault' => $entry->payment_method ?? DayBookEntry::PAYMENT_CASH,
            'daybookPaymentBankDefault' => $entry->payment_bank ?? '',
            'daybookAccountIdDefault' => $entry->account_id !== null ? (string) $entry->account_id : '',
            'daybookPaymentReferenceDefault' => $entry->payment_reference ?? '',
            'daybookPaidByPartyIdDefault' => $entry->paid_by_party_id !== null ? (string) $entry->paid_by_party_id : '',
            'daybookPurchaseFileIdDefault' => $entry->purchase_file_id !== null ? (string) $entry->purchase_file_id : '',
            'daybookSoldAreaQtyDefault' => $entry->sold_area_qty !== null ? rtrim(rtrim(number_format((float) $entry->sold_area_qty, 4, '.', ''), '0'), '.') : '',
            'daybookSoldAreaUnitDefault' => $entry->sold_area_unit ?: 'marla',
        ]);
    }

    public function update(Request $request, DayBookEntry $entry)
    {
        $bankNames = $this->daybookBankNames($entry->payment_bank);
        $needsBank = in_array($request->input('payment_method'), [
            DayBookEntry::PAYMENT_ONLINE,
            DayBookEntry::PAYMENT_CHEQUE,
            DayBookEntry::PAYMENT_PAYORDER,
            DayBookEntry::PAYMENT_CASH_DEPOSIT,
        ], true);

        $validated = $request->validate(
            [
                'entry_date' => ['required', 'date'],
                'type' => ['required', 'in:cash_in,cash_out'],
                'amount' => ['required', 'regex:/^\d+(\.\d{1,2})?$/', 'numeric', 'min:0.01'],
                'description' => ['nullable', 'string'],
                'payment_method' => ['required', Rule::in([
                    DayBookEntry::PAYMENT_CASH,
                    DayBookEntry::PAYMENT_ONLINE,
                    DayBookEntry::PAYMENT_CHEQUE,
                    DayBookEntry::PAYMENT_PAYORDER,
                    DayBookEntry::PAYMENT_CASH_DEPOSIT,
                    DayBookEntry::PAYMENT_ADJUSTMENT,
                ])],
                'payment_bank' => Rule::when(
                    $needsBank,
                    ['required', 'string', 'max:120', Rule::in($bankNames)],
                    ['nullable']
                ),
                'account_id' => Rule::when(
                    $needsBank,
                    ['nullable', 'integer', Rule::exists('accounts', 'id')],
                    ['nullable']
                ),
                'payment_reference' => Rule::when(
                    in_array($request->input('payment_method'), [
                        DayBookEntry::PAYMENT_CHEQUE,
                        DayBookEntry::PAYMENT_PAYORDER,
                        DayBookEntry::PAYMENT_CASH_DEPOSIT,
                    ], true),
                    ['required', 'string', 'max:100'],
                    ['nullable', 'string', 'max:100']
                ),
                'paid_by_party_id' => ['nullable', 'integer', Rule::exists('parties', 'id')],
                'project_id' => ['nullable', 'integer', Rule::exists('projects', 'id')],
                'purchase_file_id' => ['nullable', 'integer', Rule::exists('purchase_files', 'id')],
                'plot_booking_id' => ['nullable', 'integer', Rule::exists('plot_bookings', 'id')],
                'sold_area_qty' => ['nullable', 'numeric', 'min:0'],
                'sold_area_unit' => ['nullable', 'string', Rule::in(['marla', 'kanal', 'acre', 'sqft'])],
                'party_id' => ['nullable', 'integer', Rule::exists('parties', 'id')],
                'party_sub_category_id' => ['nullable', 'integer', Rule::exists('party_sub_categories', 'id')],
                // Factory-only (Construction & Material)
                'sub_category_id' => ['nullable', 'integer', Rule::exists('party_sub_categories', 'id')],
                'unit' => ['nullable', 'string', 'max:50'],
                'quantity' => ['nullable', 'integer', 'min:1'],
                'unit_price' => ['nullable', 'regex:/^\d+(\.\d{1,2})?$/', 'numeric', 'min:0.01'],
                'link_type' => ['nullable', 'in:office,project,land,plot,factory,customer,party'],
                'link_id' => ['nullable', 'integer', 'min:1'],
            ],
            [
                'project_id.exists' => 'The selected project is invalid.',
                'purchase_file_id.exists' => 'The selected sale file is invalid.',
                'party_id.exists' => 'The selected party is invalid.',
                'paid_by_party_id.exists' => 'The selected paid-by party is invalid.',
                'party_sub_category_id.exists' => 'The selected sub category is invalid.',
                'sub_category_id.exists' => 'The selected sub category is invalid.',
                'payment_bank.in' => 'Please choose a bank from Data Bank.',
                'account_id.exists' => 'The selected account is invalid.',
                'sold_area_unit.in' => 'Choose a valid area unit.',
            ]
        );

        $formProjectId = $validated['project_id'] ?? null;
        $formPartyId = $validated['party_id'] ?? null;
        $contextProjectId = null;

        if (! empty($formPartyId)) {
            $validated['link_type'] = 'party';
            $validated['link_id'] = $formPartyId;
            $contextProjectId = $formProjectId ? (int) $formProjectId : null;
        } elseif (! empty($formProjectId)) {
            $validated['link_type'] = 'project';
            $validated['link_id'] = $formProjectId;
            $contextProjectId = (int) $formProjectId;
        } elseif (empty($validated['link_type']) || $validated['link_type'] === 'office') {
            $validated['link_type'] = 'office';
            $validated['link_id'] = null;
        } else {
            if (empty($validated['link_id'])) {
                return back()->withErrors(['link_id' => 'Please select a record to link.'])->withInput();
            }
        }

        unset($validated['project_id'], $validated['party_id']);
        $validated['project_id'] = $contextProjectId;
        if (empty($validated['party_sub_category_id'])) {
            $validated['party_sub_category_id'] = null;
        }
        if (empty($validated['plot_booking_id'])) {
            $validated['plot_booking_id'] = null;
        }

        $isConstructionBuilder = ! empty($contextProjectId) && $request->boolean('construction_builder');

        if ($isConstructionBuilder) {
            $request->validate([
                'sub_category_id' => ['required', 'integer', Rule::exists('party_sub_categories', 'id')],
                'quantity' => ['required', 'integer', 'min:1'],
                'unit_price' => ['required', 'regex:/^\d+(\.\d{1,2})?$/', 'numeric', 'min:0.01'],
            ], [], [
                'sub_category_id' => 'sub category',
                'unit_price' => 'unit price',
            ]);

            $sc = PartySubCategory::query()
                ->where('id', (int) $validated['sub_category_id'])
                ->whereHas('category', fn ($q) => $q->where('name', 'Construction & Material'))
                ->first();
            if (! $sc) {
                return back()
                    ->withErrors(['sub_category_id' => 'Please choose a sub category from Construction & Material.'])
                    ->withInput();
            }

            $submittedUnit = trim((string) ($validated['unit'] ?? ''));
            $validated['unit'] = $submittedUnit !== '' ? $submittedUnit : $sc->unit;
            $validated['quantity'] = (int) $validated['quantity'];
            $validated['unit_price'] = number_format((float) $validated['unit_price'], 2, '.', '');
            // Amount stays editable; Quantity × Unit Price is only a frontend helper.
        } else {
            $validated['sub_category_id'] = null;
            $validated['unit'] = null;
            $validated['quantity'] = null;
            $validated['unit_price'] = null;
        }

        unset($validated['construction_builder']);

        DB::transaction(function () use ($validated, $contextProjectId, $entry) {
            $validated = $this->applyPurchaseFileToEntry($validated, $contextProjectId, (int) $entry->id);
            $validated = $this->normalizePaymentSettlement($validated);
            $validated = $this->resolvePlotBookingOnEntry($validated);
            $entry->update($validated);
            $this->syncPlotBookingReceiptFromEntry($entry->fresh());
        });

        if ($request->boolean('embed')) {
            return redirect()
                ->route('daybook.edit', ['entry' => $entry, 'embed' => 1, 'saved' => 1])
                ->with('success', 'DayBook entry updated.');
        }

        return redirect()
            ->route('daybook.show', $entry)
            ->with('success', 'DayBook entry updated.');
    }

    public function destroy(DayBookEntry $entry)
    {
        DB::transaction(function () use ($entry) {
            $entry->delete();
        });

        return redirect()->route('daybook.index')->with('success', 'Entry deleted.');
    }
}
