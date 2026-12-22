@extends('layouts.app')

@section('title', 'Pieces by category report')

@section('content')
    @php
        $allPieces = $totals['in_stock'] + $totals['reserved'] + $totals['repair'] + $totals['sold'];
        $share = fn (int $part, int $whole) => $whole > 0 ? round($part * 100 / $whole, 1) : 0;
        $piecesLink = fn (array $row, string $status) => route('items.index', ['status' => $status, 'category' => $row['uuid'] ?? 'none'] + array_filter(['metal' => $filters['metal'], 'location' => $filters['location']]));
    @endphp
    @include('commerce.reports.partials.head', ['title' => 'Pieces by category report'])
    <form class="filter-bar no-print" method="GET" action="{{ route('reports.categories') }}" id="category-report-filters">
        <div class="row g-2 align-items-end">
            <div class="col-lg-3 col-md-4 col-6">
                <label class="form-label" for="category-metal">Metal</label>
                <select class="form-select" id="category-metal" name="metal" onchange="this.form.submit()">
                    <option value="">All metals</option>
                    @foreach ($metals as $option)
                        <option value="{{ $option->uuid }}" @selected($filters['metal'] === $option->uuid)>{{ $option->name }}</option>
                    @endforeach
                </select>
            </div>
            @if ($locations->count() > 1 || $filters['location'] !== '')
                <div class="col-lg-3 col-md-4 col-6">
                    <label class="form-label" for="category-location">Kept at</label>
                    <select class="form-select" id="category-location" name="location" onchange="this.form.submit()">
                        <option value="">All places</option>
                        @foreach ($locations as $option)
                            <option value="{{ $option->uuid }}" @selected($filters['location'] === $option->uuid)>{{ $option->label() }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            @if ($filters['metal'] !== '' || $filters['location'] !== '')
                <div class="col-auto">
                    <a class="btn btn-outline-secondary" href="{{ route('reports.categories') }}">Clear</a>
                </div>
            @endif
        </div>
    </form>

    <div class="cat-stats">
        <div class="cat-stat">
            <span><i class="bi bi-collection"></i> All pieces</span>
            <strong>{{ $allPieces }}</strong>
            <small>{{ $rows->count() }} {{ $rows->count() === 1 ? 'category' : 'categories' }}</small>
        </div>
        <div class="cat-stat is-stock">
            <span><i class="bi bi-box-seam"></i> In stock</span>
            <strong>{{ $totals['in_stock'] }}</strong>
            <small>Net {{ $weight($totals['net']) }} · Gross {{ $weight($totals['gross']) }}</small>
        </div>
        <div class="cat-stat is-hold">
            <span><i class="bi bi-pause-circle"></i> On hold</span>
            <strong>{{ $totals['reserved'] + $totals['repair'] }}</strong>
            <small>Reserved {{ $totals['reserved'] }} · At repair {{ $totals['repair'] }}</small>
        </div>
        <div class="cat-stat is-sold">
            <span><i class="bi bi-bag-check"></i> Sold</span>
            <strong>{{ $totals['sold'] }}</strong>
            <small>{{ $share($totals['sold'], $allPieces) }}% of all pieces</small>
        </div>
    </div>

    <article class="report-sheet">
        <header class="report-head">
            <div>
                <div class="invoice-kicker">Pieces by category</div>
                <h2>{{ $company->displayName() }}</h2>
                <p>{{ now()->timezone(config('app.timezone'))->format('d M Y') }}</p>
            </div>
            <div class="cat-legend">
                <strong>{{ $totals['in_stock'] }} pcs in stock · Net {{ $weight($totals['net']) }}</strong>
                <div class="d-flex gap-3">
                    <span><i class="cat-dot is-stock"></i> In stock</span>
                    <span><i class="cat-dot is-hold"></i> On hold</span>
                    <span><i class="cat-dot is-sold"></i> Sold</span>
                </div>
            </div>
        </header>
        <div class="table-responsive">
            <table class="table mb-0 cat-table">
                <thead>
                    <tr>
                        <th>Category</th>
                        <th class="cat-bar-col">Stock left</th>
                        <th class="num">In stock</th>
                        <th class="num">Gross</th>
                        <th class="num">Net</th>
                        <th class="num">Reserved</th>
                        <th class="num">At repair</th>
                        <th class="num">Sold</th>
                        <th class="num">Total</th>
                        <th class="no-print"></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        @php($hold = $row['reserved'] + $row['repair'])
                        <tr class="{{ $row['in_stock'] === 0 ? 'is-empty' : '' }}">
                            <td class="fw-semibold">{{ $row['name'] }}</td>
                            <td class="cat-bar-col">
                                <div class="cat-bar" title="{{ $row['in_stock'] }} in stock, {{ $hold }} on hold, {{ $row['sold'] }} sold">
                                    <span class="is-stock" style="width: {{ $share($row['in_stock'], $row['total']) }}%"></span>
                                    <span class="is-hold" style="width: {{ $share($hold, $row['total']) }}%"></span>
                                    <span class="is-sold" style="width: {{ $share($row['sold'], $row['total']) }}%"></span>
                                </div>
                                <div class="cat-bar-text">{{ $row['in_stock'] }} left of {{ $row['total'] }}</div>
                            </td>
                            <td class="num"><span class="cat-count {{ $row['in_stock'] > 0 ? 'is-stock' : '' }}">{{ $row['in_stock'] }}</span></td>
                            <td class="num">{{ $weight($row['gross']) }}</td>
                            <td class="num">{{ $weight($row['net']) }}</td>
                            <td class="num">{{ $row['reserved'] ?: '—' }}</td>
                            <td class="num">{{ $row['repair'] ?: '—' }}</td>
                            <td class="num">{{ $row['sold'] ?: '—' }}</td>
                            <td class="num fw-semibold">{{ $row['total'] }}</td>
                            <td class="text-end text-nowrap no-print">
                                <a href="{{ $piecesLink($row, $row['in_stock'] > 0 ? 'available' : '') }}">Pieces</a>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="10">No pieces yet.</td></tr>
                    @endforelse
                </tbody>
                @if ($rows->isNotEmpty())
                    <tfoot>
                        <tr>
                            <td>Total</td>
                            <td class="cat-bar-col">
                                <div class="cat-bar">
                                    <span class="is-stock" style="width: {{ $share($totals['in_stock'], $allPieces) }}%"></span>
                                    <span class="is-hold" style="width: {{ $share($totals['reserved'] + $totals['repair'], $allPieces) }}%"></span>
                                    <span class="is-sold" style="width: {{ $share($totals['sold'], $allPieces) }}%"></span>
                                </div>
                                <div class="cat-bar-text">{{ $totals['in_stock'] }} left of {{ $allPieces }}</div>
                            </td>
                            <td class="num">{{ $totals['in_stock'] }}</td>
                            <td class="num">{{ $weight($totals['gross']) }}</td>
                            <td class="num">{{ $weight($totals['net']) }}</td>
                            <td class="num">{{ $totals['reserved'] }}</td>
                            <td class="num">{{ $totals['repair'] }}</td>
                            <td class="num">{{ $totals['sold'] }}</td>
                            <td class="num">{{ $allPieces }}</td>
                            <td class="no-print"></td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    </article>
@endsection
