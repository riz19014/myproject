<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Bank;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AccountController extends Controller
{
    public function index()
    {
        $accounts = Account::query()
            ->with('bank')
            ->orderBy('name')
            ->paginate(20);

        $banks = Bank::query()->orderBy('name')->get();

        return view('accounts.index', compact('accounts', 'banks'));
    }

    public function create()
    {
        return redirect()->route('accounts.index');
    }

    public function store(Request $request)
    {
        $validated = $this->validatedAccount($request);

        Account::create($validated);

        return redirect()->route('accounts.index')
            ->with('success', 'Account created successfully.');
    }

    public function quickStore(Request $request)
    {
        $validated = $this->validatedAccount($request);

        $account = Account::create($validated);
        $account->load('bank');

        $number = trim((string) ($account->account_number ?? ''));
        $label = $account->name.($number !== '' ? ' ('.$number.')' : '');

        return response()->json([
            'id' => $account->id,
            'label' => $label,
            'bank_id' => $account->bank_id,
            'bank_name' => $account->bank?->name ?? '',
            'name' => $account->name,
            'account_number' => $account->account_number,
        ]);
    }

    public function edit(Account $account)
    {
        $banks = Bank::query()->orderBy('name')->get();

        return view('accounts.edit', compact('account', 'banks'));
    }

    public function update(Request $request, Account $account)
    {
        $validated = $this->validatedAccount($request, $account);

        $account->update($validated);

        return redirect()->route('accounts.index')
            ->with('success', 'Account updated successfully.');
    }

    public function destroy(Account $account)
    {
        $account->delete();

        return redirect()->route('accounts.index')
            ->with('success', 'Account deleted successfully.');
    }

    /**
     * @return array{bank_id: int, name: string, account_number: ?string}
     */
    private function validatedAccount(Request $request, ?Account $account = null): array
    {
        $validated = $request->validate([
            'bank_id' => ['required', 'integer', 'exists:banks,id'],
            'name' => ['required', 'string', 'max:160', 'regex:/^[\p{L}\s]+$/u'],
            'account_number' => [
                'nullable',
                'string',
                'max:64',
                Rule::unique('accounts', 'account_number')
                    ->where(fn ($q) => $q->where('bank_id', $request->input('bank_id')))
                    ->ignore($account?->id),
            ],
        ], [
            'bank_id.required' => 'Please choose a bank.',
            'bank_id.exists' => 'The selected bank is invalid.',
            'name.regex' => 'Account name may only contain letters and spaces.',
        ]);

        $accountNumber = isset($validated['account_number']) ? trim((string) $validated['account_number']) : '';
        $validated['account_number'] = $accountNumber !== '' ? $accountNumber : null;

        return $validated;
    }
}
