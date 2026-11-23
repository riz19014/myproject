<?php

namespace App\Http\Controllers;

use App\Models\Bank;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BankController extends Controller
{
    public function index(Request $request)
    {
        $search = trim((string) $request->query('q', ''));

        $banks = Bank::query()
            ->withCount('accounts')
            ->when($search !== '', function ($query) use ($search) {
                $query->where('name', 'like', '%'.$search.'%');
            })
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        return view('banks.index', compact('banks', 'search'));
    }

    public function create()
    {
        return view('banks.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120', 'unique:banks,name'],
        ]);

        Bank::create($validated);

        return redirect()->route('banks.index')
            ->with('success', 'Bank created successfully.');
    }

    public function edit(Bank $bank)
    {
        return view('banks.edit', compact('bank'));
    }

    public function update(Request $request, Bank $bank)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('banks', 'name')->ignore($bank->id)],
        ]);

        $bank->update($validated);

        return redirect()->route('banks.index')
            ->with('success', 'Bank updated successfully.');
    }

    public function destroy(Bank $bank)
    {
        if ($bank->accounts()->exists()) {
            return redirect()->route('banks.index')
                ->with('error', 'Cannot delete this bank: one or more accounts use it.');
        }

        $bank->delete();

        return redirect()->route('banks.index')
            ->with('success', 'Bank deleted successfully.');
    }
}
