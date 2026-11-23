<?php

namespace App\Models;

use App\Support\LandMeasure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DayBookEntry extends Model
{
    protected $fillable = [
        'entry_date',
        'voucher_no',
        'type',
        'amount',
        // Factory-only expense fields (nullable; only for Factory projects)
        'sub_category_id',
        'unit',
        'quantity',
        'unit_price',
        'description',
        'payment_method',
        'payment_bank',
        'account_id',
        'payment_reference',
        'paid_by_party_id',
        'link_type',
        'link_id',
        'project_id',
        'purchase_file_id',
        'plot_booking_id',
        'sold_area_marla',
        'sold_area_qty',
        'sold_area_unit',
        'party_sub_category_id',
    ];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date',
            'amount' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'sold_area_marla' => 'decimal:6',
            'sold_area_qty' => 'decimal:4',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function purchaseFile(): BelongsTo
    {
        return $this->belongsTo(PurchaseFile::class);
    }

    public function plotBooking(): BelongsTo
    {
        return $this->belongsTo(PlotBooking::class);
    }

    public function partySubCategory(): BelongsTo
    {
        return $this->belongsTo(PartySubCategory::class);
    }

    public function paidByParty(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'paid_by_party_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function subCategory(): BelongsTo
    {
        return $this->belongsTo(PartySubCategory::class, 'sub_category_id');
    }

    /**
     * True when this entry carries Factory expense details (Construction & Material).
     */
    public function isFactoryExpense(): bool
    {
        return $this->sub_category_id !== null
            || $this->quantity !== null
            || $this->unit_price !== null;
    }

    public function getFactorySubCategoryLabel(): string
    {
        $sc = $this->subCategory;
        if (! $sc) {
            return '—';
        }
        $cat = $sc->category?->name ?? '—';

        return $cat.' — '.$sc->name;
    }

    public const TYPE_CASH_IN = 'cash_in';

    public const TYPE_CASH_OUT = 'cash_out';

    public const PAYMENT_CASH = 'cash';

    public const PAYMENT_ONLINE = 'online';

    public const PAYMENT_CHEQUE = 'cheque';

    public const PAYMENT_PAYORDER = 'payorder';

    public const PAYMENT_CASH_DEPOSIT = 'cash_deposit';

    public const PAYMENT_ADJUSTMENT = 'adjustment';

    public const LINK_OFFICE = 'office';

    public const LINK_PROJECT = 'project';

    public const LINK_LAND = 'land';

    public const LINK_PLOT = 'plot';

    public const LINK_FACTORY = 'factory';

    public const LINK_CUSTOMER = 'customer';

    public const LINK_PARTY = 'party';

    /**
     * Daybook lines tied to this project (direct project_id or link_type + link_id project).
     */
    public function scopeLinkedToProject(Builder $query, Project $project): Builder
    {
        return $query->where(function ($q) use ($project) {
            $q->where('project_id', $project->id)
                ->orWhere(function ($q2) use ($project) {
                    $q2->where('link_type', self::LINK_PROJECT)
                        ->where('link_id', $project->id);
                });
        });
    }

    /**
     * Land purchase / acquisition payments (purchase file or land link).
     */
    public function isLandAcquisitionPayment(): bool
    {
        return $this->purchase_file_id !== null
            || $this->link_type === self::LINK_LAND;
    }

    public function scopeLandAcquisition(Builder $query): Builder
    {
        return $query->where(function ($q) {
            $q->whereNotNull('purchase_file_id')
                ->orWhere('link_type', self::LINK_LAND);
        });
    }

    /**
     * Development / operating expense — project cash-out that is not land acquisition.
     */
    public function scopeExcludingLandAcquisition(Builder $query): Builder
    {
        return $query
            ->whereNull('purchase_file_id')
            ->where(function ($q) {
                $q->whereNull('link_type')
                    ->orWhere('link_type', '!=', self::LINK_LAND);
            });
    }

    public function getLinkModel(): ?Model
    {
        if (! $this->link_type || ! $this->link_id) {
            return null;
        }

        return match ($this->link_type) {
            'project' => Project::find($this->link_id),
            'land' => Land::find($this->link_id),
            'plot' => Plot::find($this->link_id),
            'factory' => Factory::find($this->link_id),
            'customer' => Customer::find($this->link_id),
            'party' => Party::find($this->link_id),
            default => null,
        };
    }

    public function getLinkLabel(): string
    {
        if ($this->link_type === 'office' || ! $this->link_type) {
            return 'Office';
        }
        $m = $this->getLinkModel();
        if (! $m) {
            return '—';
        }
        if ($m instanceof Plot) {
            return 'Plot: '.$m->plot_number.' ('.$m->land->name.')';
        }
        if ($m instanceof Party) {
            return $this->appendPurchaseFileToLabel('Party: '.($m->name ?? ('#'.$this->link_id)));
        }

        return $this->appendPurchaseFileToLabel($m->name ?? ('#'.$this->link_id));
    }

    public function getPurchaseFileLabel(): string
    {
        return $this->purchaseFile?->file_name ?? '—';
    }

    private function appendPurchaseFileToLabel(string $label): string
    {
        $fileName = $this->purchaseFile?->file_name;
        if ($fileName) {
            return $label.' · File: '.$fileName;
        }

        return $label;
    }

    public function getPartySubCategoryLabel(): string
    {
        $sc = $this->partySubCategory;
        if (! $sc) {
            return '—';
        }
        $cat = $sc->category?->name ?? '—';

        return $cat.' — '.$sc->name;
    }

    public function getVoucherNumber(): string
    {
        return \App\Support\DaybookVoucher::display($this->voucher_no);
    }

    public function getSettlementLabel(): string
    {
        $method = $this->payment_method;
        if ($method === null || $method === '') {
            return '—';
        }

        $accountBit = $this->accountSettlementBit();

        return match ($method) {
            self::PAYMENT_CASH => 'Cash',
            self::PAYMENT_ONLINE => 'Online'
                .($this->payment_bank ? ' · Bank: '.$this->payment_bank : '')
                .$accountBit
                .($this->payment_reference ? ' · TID '.$this->payment_reference : ''),
            self::PAYMENT_CHEQUE => 'Cheque'
                .($this->payment_bank ? ' · Bank: '.$this->payment_bank : '')
                .$accountBit
                .($this->payment_reference ? ' · No. '.$this->payment_reference : ''),
            self::PAYMENT_PAYORDER => 'Pay order'
                .($this->payment_bank ? ' · Bank: '.$this->payment_bank : '')
                .$accountBit
                .($this->payment_reference ? ' · No. '.$this->payment_reference : ''),
            self::PAYMENT_CASH_DEPOSIT => 'Cash Deposit to Bank'
                .($this->payment_bank ? ' · Bank: '.$this->payment_bank : '')
                .$accountBit
                .($this->payment_reference ? ' · Ref. '.$this->payment_reference : ''),
            self::PAYMENT_ADJUSTMENT => 'Adjustment',
            default => (string) $method,
        };
    }

    private function accountSettlementBit(): string
    {
        $account = $this->account;
        if (! $account) {
            return '';
        }

        $label = trim((string) $account->name);
        if ($label === '') {
            return '';
        }

        $number = trim((string) ($account->account_number ?? ''));
        if ($number !== '') {
            $label .= ' ('.$number.')';
        }

        return ' · Account: '.$label;
    }

    /**
     * Whether this line moves the cash drawer / daily cash closing.
     * Adjustment is a book settlement only (party/project ledger), not cash.
     */
    public function affectsCash(): bool
    {
        return $this->payment_method !== self::PAYMENT_ADJUSTMENT;
    }

    public function getPaidByLabel(): string
    {
        return $this->paidByParty?->name ?? '—';
    }

    public function hasFileSaleArea(): bool
    {
        return $this->sold_area_marla !== null && (float) $this->sold_area_marla > 1e-6;
    }

    public function getSoldAreaLabel(): string
    {
        if (! $this->hasFileSaleArea()) {
            return '—';
        }

        $qty = $this->sold_area_qty !== null ? (float) $this->sold_area_qty : null;
        $unit = trim((string) $this->sold_area_unit);
        if ($qty !== null && $qty > 0 && $unit !== '' && in_array($unit, ['marla', 'kanal', 'acre', 'sqft'], true)) {
            return LandMeasure::formatAmountUnit($qty, $unit)
                .' ('.LandMeasure::formatAkmsLabelFromMarla((float) $this->sold_area_marla).')';
        }

        return LandMeasure::formatAkmsLabelFromMarla((float) $this->sold_area_marla);
    }

    /**
     * Settlement plus optional paid-by party for lists / ledgers / history.
     */
    public function getSettlementWithPaidByLabel(): string
    {
        $settlement = $this->getSettlementLabel();
        $paidBy = $this->getPaidByLabel();
        if ($paidBy === '—') {
            return $settlement;
        }
        if ($settlement === '—') {
            return 'Paid by: '.$paidBy;
        }

        return $settlement.' · Paid by: '.$paidBy;
    }

    /**
     * Compact detail tags for daybook ledger description (account, file, project, etc.).
     * Bank/ref stay in Settlement only — not repeated here.
     *
     * @return list<array{label: string, value: string}>
     */
    public function ledgerDescriptionDetailTags(): array
    {
        $tags = [];

        // Bank / cheque ref stay in the Settlement column — omit here to avoid duplication.

        $account = $this->getPartySubCategoryLabel();
        if ($account !== '—') {
            $tags[] = ['label' => 'Account', 'value' => $account];
        }

        $fileName = trim((string) ($this->purchaseFile?->file_name ?? ''));
        if ($fileName !== '') {
            $tags[] = ['label' => 'File', 'value' => $fileName];
        }

        $projectName = trim((string) ($this->project?->name ?? ''));
        if ($projectName !== '') {
            $tags[] = ['label' => 'Project', 'value' => $projectName];
        }

        if ($this->hasFileSaleArea()) {
            $tags[] = ['label' => 'Sold area', 'value' => $this->getSoldAreaLabel()];
        }

        return $tags;
    }

    /**
     * Compact payment settlement lines for purchase file ledger (PDF / UI).
     *
     * @return list<array{kind: string, text: string}>
     */
    public function ledgerPaymentDetailLines(): array
    {
        $method = $this->payment_method;
        $lines = [];

        $methodLabel = match ($method) {
            self::PAYMENT_CASH => 'Cash',
            self::PAYMENT_ONLINE => 'Online',
            self::PAYMENT_CHEQUE => 'Cheque',
            self::PAYMENT_PAYORDER => 'Pay Order',
            self::PAYMENT_CASH_DEPOSIT => 'Cash Deposit to Bank',
            self::PAYMENT_ADJUSTMENT => 'Adjustment',
            null, '' => $this->type === self::TYPE_CASH_IN ? null : 'Cash',
            default => ucfirst(str_replace('_', ' ', (string) $method)),
        };

        if ($methodLabel !== null && $methodLabel !== '') {
            $lines[] = ['kind' => 'method', 'text' => $methodLabel];
        }

        $paidBy = $this->getPaidByLabel();
        if ($paidBy !== '—') {
            $lines[] = ['kind' => 'meta', 'text' => 'Paid by: '.$paidBy];
        }

        if ($this->hasFileSaleArea()) {
            $lines[] = ['kind' => 'meta', 'text' => 'Sold area: '.$this->getSoldAreaLabel()];
        }

        $bank = trim((string) $this->payment_bank);
        if ($bank !== '' && in_array($method, [self::PAYMENT_CHEQUE, self::PAYMENT_PAYORDER, self::PAYMENT_ONLINE, self::PAYMENT_CASH_DEPOSIT], true)) {
            $lines[] = ['kind' => 'meta', 'text' => $bank];
        }

        $reference = trim((string) $this->payment_reference);
        if ($reference !== '' && in_array($method, [self::PAYMENT_ONLINE, self::PAYMENT_CHEQUE, self::PAYMENT_PAYORDER, self::PAYMENT_CASH_DEPOSIT], true)) {
            $prefix = match ($method) {
                self::PAYMENT_ONLINE => 'TID',
                self::PAYMENT_PAYORDER => 'PO#',
                self::PAYMENT_CASH_DEPOSIT => 'Dep#',
                default => 'Chq#',
            };
            $lines[] = ['kind' => 'meta', 'text' => $prefix.' '.$reference];
        }

        $description = trim((string) $this->description);
        if ($description !== '') {
            $lines[] = ['kind' => 'desc', 'text' => $description];
        }

        return $lines;
    }
}
