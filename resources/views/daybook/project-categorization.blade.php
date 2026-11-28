@extends('layouts.app')

@section('title', 'Project categorization')

@section('main_class', 'container-fluid px-3 pb-4 pt-0')

@push('head')
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.css">
    <style>
        .cat-stat-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
            gap: 0.75rem;
        }
        .cat-stat {
            display: block;
            border: 1px solid #e2e8f0;
            border-radius: 0.5rem;
            padding: 0.85rem 1rem;
            background: #f8fafc;
            text-decoration: none;
            color: inherit;
            transition: border-color 0.15s ease, box-shadow 0.15s ease, background 0.15s ease;
            cursor: pointer;
        }
        .cat-stat:hover {
            border-color: #94a3b8;
            box-shadow: 0 1px 4px rgba(15, 23, 42, 0.08);
            background: #fff;
        }
        .cat-stat:focus-visible {
            outline: 2px solid #0c1929;
            outline-offset: 2px;
        }
        .cat-stat.is-active {
            border-color: #0c1929;
            background: #fff;
            box-shadow: 0 0 0 1px #0c1929;
        }
        .cat-stat__label {
            display: block;
            font-size: 0.75rem;
            color: #64748b;
            margin-bottom: 0.25rem;
        }
        .cat-stat__value {
            font-size: 1.35rem;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
            color: #0f172a;
            line-height: 1.2;
        }
        .cat-stat.is-warn {
            background: #fffbeb;
            border-color: rgba(217, 119, 6, 0.35);
        }
        .cat-stat.is-warn:hover {
            background: #fff7ed;
            border-color: rgba(217, 119, 6, 0.55);
        }
        .cat-stat.is-warn.is-active {
            border-color: #b45309;
            box-shadow: 0 0 0 1px #b45309;
            background: #fff7ed;
        }
        .cat-stat.is-warn .cat-stat__value {
            color: #b45309;
        }
        .cat-stat.is-ok {
            background: #f0fdf4;
            border-color: rgba(22, 163, 74, 0.3);
        }
        .cat-stat.is-ok:hover {
            background: #ecfdf5;
            border-color: rgba(22, 163, 74, 0.5);
        }
        .cat-stat.is-ok.is-active {
            border-color: #15803d;
            box-shadow: 0 0 0 1px #15803d;
            background: #ecfdf5;
        }
        .cat-stat.is-ok .cat-stat__value {
            color: #15803d;
        }
        .cat-stat.is-danger {
            background: #fef2f2;
            border-color: rgba(220, 38, 38, 0.3);
        }
        .cat-stat.is-danger:hover {
            background: #fee2e2;
            border-color: rgba(220, 38, 38, 0.5);
        }
        .cat-stat.is-danger.is-active {
            border-color: #b91c1c;
            box-shadow: 0 0 0 1px #b91c1c;
            background: #fee2e2;
        }
        .cat-stat.is-danger .cat-stat__value {
            color: #b91c1c;
        }
        .cat-hint-list {
            margin: 0;
            padding-left: 1.1rem;
            font-size: 0.75rem;
            color: #475569;
        }
        .cat-hint-list li + li {
            margin-top: 0.15rem;
        }
        .cat-stat__hint {
            display: block;
            margin-top: 0.35rem;
            font-size: 0.68rem;
            color: #94a3b8;
        }
    </style>
@endpush

@section('content')
@php
    $report_ready = $report_ready ?? false;
    $from_input = $from_input ?? '';
    $to_input = $to_input ?? '';
    $totals = $totals ?? null;
    $detailView = $detailView ?? 'total';
    $detailTitle = $detailTitle ?? 'All entries';
    $detailRows = $detailRows ?? collect();
    $detailPaginator = $detailPaginator ?? null;
    $detailTotal = $detailTotal ?? $detailRows->count();
    $srStart = (int) ($srStart ?? 1);
    $showAll = (bool) ($showAll ?? false);
    $baseQuery = array_filter([
        '_report' => 1,
        'from' => $from_input !== '' ? $from_input : null,
        'to' => $to_input !== '' ? $to_input : null,
        'all' => $showAll ? 1 : null,
    ], fn ($v) => $v !== null && $v !== '');
    $showSuggestions = in_array($detailView, ['project_missing', 'neither'], true);
    $colspan = ($showSuggestions ? 10 : 9) + 1;
    $showAllQuery = $baseQuery + ['view' => $detailView, 'all' => 1];
    $paginateQuery = array_filter(
        $baseQuery + ['view' => $detailView],
        fn ($v, $k) => $k !== 'all',
        ARRAY_FILTER_USE_BOTH
    );
@endphp

<div class="no-print mb-3">
    <div class="d-flex flex-wrap align-items-end gap-3">
        <form method="get" action="{{ route('daybook.project-categorization') }}" class="d-flex flex-wrap align-items-end gap-3 flex-grow-1" id="project-categorization-form">
            <input type="hidden" name="_report" value="1">
            <input type="hidden" name="view" value="{{ $detailView }}">
            @if($showAll)
                <input type="hidden" name="all" value="1">
            @endif
            <div>
                <label for="project-cat-from" class="form-label small text-muted mb-0">From <span class="fw-normal">(optional)</span></label>
                <input type="text" name="from" id="project-cat-from" class="form-control form-control-theme" value="{{ old('from', $from_input) }}" placeholder="Earliest entry" autocomplete="off">
            </div>
            <div>
                <label for="project-cat-to" class="form-label small text-muted mb-0">To <span class="fw-normal">(optional)</span></label>
                <input type="text" name="to" id="project-cat-to" class="form-control form-control-theme" value="{{ old('to', $to_input) }}" placeholder="Today" autocomplete="off">
            </div>
            <button type="submit" class="btn btn-theme">Show report</button>
            <a href="{{ route('daybook.project-categorization') }}" class="btn btn-outline-theme">Clear</a>
        </form>
        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-outline-theme" href="{{ route('daybook.ledger-summary') }}">Ledger summary</a>
            <a class="btn btn-outline-theme" href="{{ route('daybook.index') }}">Daybook</a>
        </div>
    </div>
</div>

<div class="card card-theme mb-4">
    <div class="card-body">
        <h1 class="h5 mb-2">Project categorization report</h1>
        @if($report_ready && $from && $to)
            <p class="text-muted small mb-0">
                {{ $from->format('j M Y') }} — {{ $to->format('j M Y') }}
                · all daybook entries in range
                · click a widget to show its details below
            </p>
        @else
            <p class="text-muted small mb-0">
                Choose a date range (or leave blank for all history), then Show report.
            </p>
        @endif
    </div>
</div>

@if(! $report_ready)
    <div class="card card-theme">
        <div class="card-body">
            <p class="text-muted small mb-0">No report loaded yet.</p>
        </div>
    </div>
@else
    <div class="card card-theme mb-4">
        <div class="card-body">
            <h2 class="h6 mb-3">Overview</h2>
            <div class="cat-stat-grid mb-3">
                <a
                    class="cat-stat {{ $detailView === 'total' ? 'is-active' : '' }}"
                    href="{{ route('daybook.project-categorization', $baseQuery + ['view' => 'total']) }}#cat-details"
                    aria-current="{{ $detailView === 'total' ? 'true' : 'false' }}"
                >
                    <span class="cat-stat__label">Total</span>
                    <span class="cat-stat__value">{{ number_format($totals['total']) }}</span>
                    <span class="cat-stat__hint">All entries</span>
                </a>
                <a
                    class="cat-stat is-ok {{ $detailView === 'complete' ? 'is-active' : '' }}"
                    href="{{ route('daybook.project-categorization', $baseQuery + ['view' => 'complete']) }}#cat-details"
                    aria-current="{{ $detailView === 'complete' ? 'true' : 'false' }}"
                >
                    <span class="cat-stat__label">Complete</span>
                    <span class="cat-stat__value">{{ number_format($totals['complete']) }}</span>
                    <span class="cat-stat__hint">Project + file</span>
                </a>
                <a
                    class="cat-stat is-warn {{ $detailView === 'project_missing' ? 'is-active' : '' }}"
                    href="{{ route('daybook.project-categorization', $baseQuery + ['view' => 'project_missing']) }}#cat-details"
                    aria-current="{{ $detailView === 'project_missing' ? 'true' : 'false' }}"
                >
                    <span class="cat-stat__label">Project</span>
                    <span class="cat-stat__value">{{ number_format($totals['project_missing']) }}</span>
                    <span class="cat-stat__hint">Project missing</span>
                </a>
                <a
                    class="cat-stat is-warn {{ $detailView === 'file_missing' ? 'is-active' : '' }}"
                    href="{{ route('daybook.project-categorization', $baseQuery + ['view' => 'file_missing']) }}#cat-details"
                    aria-current="{{ $detailView === 'file_missing' ? 'true' : 'false' }}"
                >
                    <span class="cat-stat__label">File</span>
                    <span class="cat-stat__value">{{ number_format($totals['file_missing']) }}</span>
                    <span class="cat-stat__hint">File missing</span>
                </a>
                <a
                    class="cat-stat is-warn {{ $detailView === 'neither' ? 'is-active' : '' }}"
                    href="{{ route('daybook.project-categorization', $baseQuery + ['view' => 'neither']) }}#cat-details"
                    aria-current="{{ $detailView === 'neither' ? 'true' : 'false' }}"
                >
                    <span class="cat-stat__label">No project + file</span>
                    <span class="cat-stat__value">{{ number_format($totals['neither']) }}</span>
                    <span class="cat-stat__hint">Neither assigned</span>
                </a>
                <a
                    class="cat-stat is-danger {{ $detailView === 'double' ? 'is-active' : '' }}"
                    href="{{ route('daybook.project-categorization', $baseQuery + ['view' => 'double']) }}#cat-details"
                    aria-current="{{ $detailView === 'double' ? 'true' : 'false' }}"
                >
                    <span class="cat-stat__label">Double entry</span>
                    <span class="cat-stat__value">{{ number_format($totals['double']) }}</span>
                    <span class="cat-stat__hint">Same party, date, amount</span>
                </a>
            </div>
            <p class="small text-muted mb-0">
                <strong>Complete</strong> = project and file both set.
                <strong>Project</strong> / <strong>File</strong> = that field is missing.
                <strong>No project + file</strong> = both missing.
                <strong>Double entry</strong> = same party + same date + same amount.
            </p>
        </div>
    </div>

    <div class="card card-theme mb-4" id="cat-details">
        <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <h2 class="h6 mb-0">{{ $detailTitle }}</h2>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="small text-muted">
                        {{ number_format($detailTotal) }} row{{ $detailTotal === 1 ? '' : 's' }}
                        @if($showAll)
                            · showing all
                        @elseif($detailPaginator && $detailPaginator->lastPage() > 1)
                            · page {{ $detailPaginator->currentPage() }} of {{ $detailPaginator->lastPage() }}
                        @endif
                    </span>
                    @if($detailTotal > 50 || $showAll)
                        @if($showAll)
                            <a class="btn btn-sm btn-outline-theme" href="{{ route('daybook.project-categorization', $paginateQuery) }}#cat-details">Paginate (50)</a>
                        @else
                            <a class="btn btn-sm btn-theme" href="{{ route('daybook.project-categorization', $showAllQuery) }}#cat-details">Show all</a>
                        @endif
                    @endif
                </div>
            </div>

            <div class="table-responsive">
                <table class="table table-bordered table-sm mb-0 align-middle">
                    <thead class="text-nowrap">
                        <tr class="table-dark">
                            <th scope="col" class="text-end" style="width:4%">Sr#</th>
                            <th scope="col">Date</th>
                            <th scope="col">Voucher</th>
                            <th scope="col">Type</th>
                            <th scope="col" class="text-end">Amount</th>
                            <th scope="col">Linked to</th>
                            <th scope="col">Project</th>
                            <th scope="col">File</th>
                            <th scope="col">Description</th>
                            @if($showSuggestions)
                                <th scope="col">Suggested project</th>
                            @endif
                            <th scope="col" class="no-print">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($detailRows as $index => $row)
                            <tr>
                                <td class="text-end font-monospace">{{ $srStart + $index }}</td>
                                <td class="text-nowrap">{{ $row['entry_date'] ? \Carbon\Carbon::parse($row['entry_date'])->format('j M Y') : '—' }}</td>
                                <td class="font-monospace">{{ $row['voucher_no'] ?? '—' }}</td>
                                <td>
                                    <span class="{{ $row['type'] === 'cash_in' ? 'text-success' : 'text-danger' }}">
                                        {{ $row['type_label'] }}
                                    </span>
                                </td>
                                <td class="text-end font-monospace text-nowrap">Rs {{ number_format($row['amount'], 0) }}</td>
                                <td>
                                    {{ $row['link_label'] }}
                                    @if($showSuggestions && ! empty($row['linked_projects']))
                                        <div class="small text-muted mt-1">
                                            Party projects:
                                            {{ collect($row['linked_projects'])->pluck('project_name')->implode(', ') }}
                                        </div>
                                    @endif
                                </td>
                                <td>
                                    @if($row['project_name'])
                                        <x-project-name :name="$row['project_name']" :is-dha="$row['project_is_dha']" />
                                    @else
                                        <span class="text-muted">No project</span>
                                    @endif
                                </td>
                                <td>{{ $row['file_name'] ?: '—' }}</td>
                                <td style="max-width: 12rem;">
                                    {{ $row['description'] !== '' ? $row['description'] : '—' }}
                                </td>
                                @if($showSuggestions)
                                    <td>
                                        @if($row['suggested_project_name'])
                                            <x-project-name :name="$row['suggested_project_name']" :is-dha="$row['suggested_project_is_dha']" />
                                            @if(! empty($row['daybook_hints']) && count($row['daybook_hints']) > 1)
                                                <ul class="cat-hint-list mt-1">
                                                    @foreach(array_slice($row['daybook_hints'], 0, 3) as $hint)
                                                        <li>{{ $hint['project_name'] }} ({{ $hint['entries_count'] }})</li>
                                                    @endforeach
                                                </ul>
                                            @elseif(! empty($row['daybook_hints']))
                                                <div class="small text-muted mt-1">
                                                    Based on {{ $row['daybook_hints'][0]['entries_count'] }} other entr{{ $row['daybook_hints'][0]['entries_count'] === 1 ? 'y' : 'ies' }} for this party
                                                </div>
                                            @else
                                                <div class="small text-muted mt-1">Only linked project for this party</div>
                                            @endif
                                        @else
                                            <span class="text-muted">Manual review</span>
                                        @endif
                                    </td>
                                @endif
                                <td class="no-print text-nowrap">
                                    <a class="btn btn-sm btn-outline-theme" href="{{ $row['edit_url'] }}">Edit</a>
                                    @if($row['party_id'])
                                        <a
                                            class="btn btn-sm btn-pink"
                                            href="{{ route('daybook.ledger-summary', ['_summary' => 1, 'party_id' => $row['party_id'], 'project_id' => $row['project_id'] ?: 0, 'from' => $from_input !== '' ? $from_input : $from?->toDateString(), 'to' => $to_input !== '' ? $to_input : $to?->toDateString()]) }}"
                                        >Ledger</a>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ $colspan }}" class="text-muted text-center py-4">
                                    @if($detailView === 'double')
                                        No double entries found for the selected range.
                                    @elseif(in_array($detailView, ['project_missing', 'neither'], true))
                                        No unassigned entries in this category for the selected range.
                                    @else
                                        No entries in this category for the selected range.
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if(! $showAll && $detailPaginator && $detailPaginator->hasPages())
                <div class="mt-3 d-flex flex-wrap justify-content-center align-items-center gap-2">
                    {{ $detailPaginator->fragment('cat-details')->links() }}
                    <a class="btn btn-sm btn-theme" href="{{ route('daybook.project-categorization', $showAllQuery) }}#cat-details">Show all</a>
                </div>
            @endif
        </div>
    </div>
@endif
@endsection

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.js"></script>
<script>
(function () {
    if (typeof flatpickr !== 'undefined') {
        var opts = { dateFormat: 'Y-m-d', allowInput: true, disableMobile: true };
        flatpickr('#project-cat-from', opts);
        flatpickr('#project-cat-to', opts);
    }
    if (window.location.hash === '#cat-details') {
        var el = document.getElementById('cat-details');
        if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
})();
</script>
@endpush
