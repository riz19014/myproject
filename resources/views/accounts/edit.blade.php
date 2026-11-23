@extends('layouts.app')

@section('title', 'Edit account')

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1>Edit account</h1>
    <a href="{{ route('accounts.index') }}" class="btn btn-outline-theme">Back to list</a>
</div>

<div class="card card-theme">
    <div class="card-body">
        <form action="{{ route('accounts.update', $account) }}" method="POST">
            @csrf
            @method('PUT')

            <div class="mb-3">
                <label for="name" class="form-label">Account name</label>
                <input type="text" class="form-control form-control-theme @error('name') is-invalid @enderror" id="name" name="name" value="{{ old('name', $account->name) }}" required maxlength="160" inputmode="text" pattern="[A-Za-z\s]+" title="Letters and spaces only">
                @error('name')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>

            <div class="mb-3">
                <label for="bank_id" class="form-label">Bank</label>
                <select id="bank_id" name="bank_id" class="form-select form-select-theme @error('bank_id') is-invalid @enderror" required>
                    <option value="">Select bank…</option>
                    @foreach($banks as $bank)
                        <option value="{{ $bank->id }}" @selected((string) old('bank_id', $account->bank_id) === (string) $bank->id)>{{ $bank->name }}</option>
                    @endforeach
                </select>
                @error('bank_id')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>

            <div class="mb-3">
                <label for="account_number" class="form-label">Account number <span class="text-muted fw-normal">(optional)</span></label>
                <input type="text" class="form-control form-control-theme @error('account_number') is-invalid @enderror" id="account_number" name="account_number" value="{{ old('account_number', $account->account_number) }}" placeholder="Account number" maxlength="64" autocomplete="off">
                @error('account_number')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>

            <button type="submit" class="btn btn-pink">Update</button>
        </form>
    </div>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    var nameInput = document.getElementById('name');
    if (!nameInput) return;
    nameInput.addEventListener('input', function () {
        var cleaned = (nameInput.value || '').replace(/[^\p{L}\s]/gu, '');
        if (cleaned !== nameInput.value) nameInput.value = cleaned;
    });
});
</script>
@endpush
