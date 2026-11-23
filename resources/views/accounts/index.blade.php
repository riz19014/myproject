@extends('layouts.app')

@section('title', 'Accounts')

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
    <h1 class="mb-0">Accounts</h1>
    <button type="button" class="btn btn-pink" data-bs-toggle="modal" data-bs-target="#accountCreateModal">Add account</button>
</div>

<div class="card card-theme">
    <div class="card-body">
        <table class="table table-striped table-theme">
            <thead>
                <tr>
                    <th style="width: 56px;">#</th>
                    <th>Name</th>
                    <th>Bank</th>
                    <th>Account #</th>
                    <th width="200">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($accounts as $account)
                    <tr>
                        <td>{{ $accounts->firstItem() + $loop->index }}</td>
                        <td>{{ $account->name }}</td>
                        <td>{{ $account->bank?->name ?? '—' }}</td>
                        <td class="font-monospace">{{ $account->account_number ?: '—' }}</td>
                        <td>
                            <a href="{{ route('accounts.edit', $account) }}" class="btn btn-sm btn-outline-theme">Edit</a>
                            <form action="{{ route('accounts.destroy', $account) }}" method="POST" class="d-inline">
                                @csrf
                                @method('DELETE')
                                <button type="button" class="btn btn-sm btn-danger-theme btn-delete-confirm" data-title="Delete account?" data-text="Are you sure you want to delete &quot;{{ $account->name }}&quot;? This action cannot be undone.">Delete</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="text-center">No accounts yet. <button type="button" class="btn btn-link p-0 align-baseline" data-bs-toggle="modal" data-bs-target="#accountCreateModal">Create one</button>.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        @if($accounts->hasPages())
            <div class="pagination-wrapper">
                {{ $accounts->onEachSide(1)->links() }}
            </div>
        @endif
    </div>
</div>
@endsection

@push('modals')
<style>
    #accountCreateModal .modal-content {
        overflow: visible;
    }
    #accountCreateModal .modal-body {
        overflow: visible;
    }
    #accountCreateModal .daybook-form-combo.is-open {
        z-index: 1060;
    }
</style>
<div class="modal fade" id="accountCreateModal" tabindex="-1" aria-labelledby="accountCreateModalLabel" aria-hidden="true" data-bs-focus="false">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="background: var(--card-bg); border: 1px solid var(--border-dark); color: var(--text-dark);">
            <form action="{{ route('accounts.store') }}" method="POST" id="accountCreateForm">
                @csrf
                <div class="modal-header border-secondary">
                    <h2 class="modal-title fs-5" id="accountCreateModalLabel">Add account</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="account_modal_name" class="form-label">Account name</label>
                        <input
                            type="text"
                            class="form-control form-control-theme @error('name') is-invalid @enderror"
                            id="account_modal_name"
                            name="name"
                            value="{{ old('name') }}"
                            placeholder="e.g. Bao Munir Masih"
                            required
                            maxlength="160"
                            autocomplete="off"
                            inputmode="text"
                            pattern="[A-Za-z\s]+"
                            title="Letters and spaces only"
                        >
                        @error('name')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="mb-3">
                        <label for="account_modal_bank_search" class="form-label">Bank</label>
                        <div class="daybook-form-combo @error('bank_id') is-invalid @enderror">
                            <input type="hidden" name="bank_id" id="account_modal_bank_id" value="{{ old('bank_id') }}">
                            <input
                                type="text"
                                class="form-control form-control-theme @error('bank_id') is-invalid @enderror"
                                id="account_modal_bank_search"
                                placeholder="Search bank…"
                                autocomplete="off"
                                role="combobox"
                                aria-expanded="false"
                                aria-controls="account_modal_bank_listbox"
                                aria-autocomplete="list"
                            >
                            <ul class="daybook-form-combo-list d-none" id="account_modal_bank_listbox" role="listbox" hidden></ul>
                        </div>
                        @error('bank_id')
                            <div class="invalid-feedback d-block">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="mb-0">
                        <label for="account_modal_account_number" class="form-label">Account number <span class="text-muted fw-normal">(optional)</span></label>
                        <input
                            type="text"
                            class="form-control form-control-theme @error('account_number') is-invalid @enderror"
                            id="account_modal_account_number"
                            name="account_number"
                            value="{{ old('account_number') }}"
                            placeholder="Account number"
                            maxlength="64"
                            autocomplete="off"
                        >
                        @error('account_number')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                </div>
                <div class="modal-footer border-secondary">
                    <button type="button" class="btn btn-outline-theme" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-pink">Create</button>
                </div>
            </form>
        </div>
    </div>
</div>
<script type="application/json" id="account-modal-banks-json">@json($banks->map(fn ($b) => ['id' => $b->id, 'label' => $b->name])->values())</script>
@endpush

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    var modalEl = document.getElementById('accountCreateModal');
    var hidden = document.getElementById('account_modal_bank_id');
    var search = document.getElementById('account_modal_bank_search');
    var list = document.getElementById('account_modal_bank_listbox');
    var wrap = search ? search.closest('.daybook-form-combo') : null;
    var jsonEl = document.getElementById('account-modal-banks-json');
    var form = document.getElementById('accountCreateForm');
    if (!hidden || !search || !list || !jsonEl) return;

    var bankRows = [];
    try {
        bankRows = JSON.parse(jsonEl.textContent) || [];
    } catch (e) {
        bankRows = [];
    }

    function hideBankList() {
        list.classList.add('d-none');
        list.setAttribute('hidden', '');
        search.setAttribute('aria-expanded', 'false');
        if (wrap) wrap.classList.remove('is-open');
    }

    function showBankList() {
        list.classList.remove('d-none');
        list.removeAttribute('hidden');
        search.setAttribute('aria-expanded', 'true');
        if (wrap) wrap.classList.add('is-open');
    }

    function filterBankRows(q) {
        var nq = (q || '').toLowerCase().trim();
        if (!nq) return bankRows.slice();
        return bankRows.filter(function (row) {
            return (row.label || '').toLowerCase().indexOf(nq) !== -1;
        });
    }

    function renderBankList(rows) {
        list.innerHTML = '';
        if (!rows.length) {
            var li0 = document.createElement('li');
            li0.className = 'daybook-form-combo-empty';
            li0.setAttribute('role', 'presentation');
            li0.textContent = bankRows.length ? 'No banks match.' : 'No banks configured.';
            list.appendChild(li0);
            showBankList();
            return;
        }
        rows.forEach(function (row) {
            var li = document.createElement('li');
            li.setAttribute('role', 'none');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.setAttribute('role', 'option');
            btn.textContent = row.label;
            btn.addEventListener('mousedown', function (e) {
                e.preventDefault();
            });
            btn.addEventListener('click', function () {
                hidden.value = String(row.id);
                search.value = row.label;
                hideBankList();
            });
            li.appendChild(btn);
            list.appendChild(li);
        });
        showBankList();
    }

    function openFilteredBankList() {
        renderBankList(filterBankRows(search.value));
    }

    function syncBankSearchFromHidden() {
        if (!hidden.value) {
            search.value = '';
            return;
        }
        var match = bankRows.find(function (r) {
            return String(r.id) === String(hidden.value);
        });
        search.value = match ? match.label : '';
    }

    syncBankSearchFromHidden();

    search.addEventListener('focus', openFilteredBankList);
    search.addEventListener('input', function () {
        hidden.value = '';
        openFilteredBankList();
    });
    search.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            e.stopPropagation();
            hideBankList();
        }
    });

    document.addEventListener('click', function (e) {
        if (!wrap || wrap.contains(e.target)) return;
        hideBankList();
    });

    if (form) {
        form.addEventListener('submit', function (e) {
            if (!hidden.value) {
                e.preventDefault();
                search.classList.add('is-invalid');
                openFilteredBankList();
                search.focus();
            }
        });
    }

    var nameInput = document.getElementById('account_modal_name');
    if (nameInput) {
        nameInput.addEventListener('input', function () {
            var cleaned = (nameInput.value || '').replace(/[^\p{L}\s]/gu, '');
            if (cleaned !== nameInput.value) nameInput.value = cleaned;
        });
    }

    if (modalEl) {
        modalEl.addEventListener('shown.bs.modal', function () {
            syncBankSearchFromHidden();
            if (nameInput && !nameInput.value) nameInput.focus();
        });
        modalEl.addEventListener('hidden.bs.modal', function () {
            hideBankList();
        });
    }

    @if($errors->any())
    if (modalEl && typeof bootstrap !== 'undefined') {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }
    @endif
});
</script>
@endpush
