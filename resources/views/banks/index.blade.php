@extends('layouts.app')

@section('title', 'Banks')

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
    <h1 class="mb-0">Banks</h1>
    <a href="{{ route('banks.create') }}" class="btn btn-pink">Add bank</a>
</div>

@if(session('error'))
    <div class="alert alert-theme-danger alert-dismissible fade show" role="alert">
        {{ session('error') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
@endif

<div class="card card-theme mb-4">
    <div class="card-body">
        <form method="get" action="{{ route('banks.index') }}" class="row g-2 align-items-end">
            <div class="col-md-9 col-lg-10">
                <label for="q" class="form-label">Search banks</label>
                <input type="search" name="q" id="q" class="form-control form-control-theme" value="{{ $search ?? '' }}" placeholder="Bank name…" autocomplete="off">
            </div>
            <div class="col-md-3 col-lg-2 d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-pink flex-grow-1">Search</button>
                @if(($search ?? '') !== '')
                    <a href="{{ route('banks.index') }}" class="btn btn-outline-theme">Clear</a>
                @endif
            </div>
        </form>
    </div>
</div>

<div class="card card-theme">
    <div class="card-body">
        <table class="table table-striped table-theme">
            <thead>
                <tr>
                    <th style="width: 56px;">#</th>
                    <th>Name</th>
                    <th style="width: 120px;">Accounts</th>
                    <th width="200">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($banks as $bank)
                    <tr>
                        <td>{{ $banks->firstItem() + $loop->index }}</td>
                        <td>{{ $bank->name }}</td>
                        <td>{{ $bank->accounts_count }}</td>
                        <td>
                            <a href="{{ route('banks.edit', $bank) }}" class="btn btn-sm btn-outline-theme">Edit</a>
                            <form action="{{ route('banks.destroy', $bank) }}" method="POST" class="d-inline">
                                @csrf
                                @method('DELETE')
                                <button type="button" class="btn btn-sm btn-danger-theme btn-delete-confirm" data-title="Delete bank?" data-text="Are you sure you want to delete &quot;{{ $bank->name }}&quot;? This action cannot be undone.">Delete</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="text-center">
                            @if(($search ?? '') !== '')
                                No banks match “{{ $search }}”. <a href="{{ route('banks.index') }}">Clear search</a>.
                            @else
                                No banks yet. <a href="{{ route('banks.create') }}">Create one</a>.
                            @endif
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        @if($banks->hasPages())
            <div class="pagination-wrapper">
                {{ $banks->onEachSide(1)->links() }}
            </div>
        @endif
    </div>
</div>
@endsection
