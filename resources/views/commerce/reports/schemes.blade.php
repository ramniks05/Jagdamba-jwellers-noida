@extends('layouts.app')

@section('title', 'Scheme report')

@section('content')
    @include('commerce.reports.partials.head', ['title' => 'Scheme report'])
    @php
        $filtered = $filters['search'] !== '' || $filters['scheme'] !== '' || $filters['status'] !== 'all' || $filters['sort'] !== 'number';
        $keep = fn (array $extra = []) => array_filter($extra + [
            'search' => $filters['search'] ?: null,
            'scheme' => $filters['scheme'] ?: null,
            'status' => $filters['status'] !== 'all' ? $filters['status'] : null,
            'sort' => $filters['sort'] !== 'number' ? $filters['sort'] : null,
            'from' => $filters['from'],
            'to' => $filters['to'],
            'per_page' => $perPage,
        ], fn ($value) => $value !== null);
        $chosenScheme = $schemes->firstWhere('uuid', $filters['scheme']);
    @endphp
    <form class="filter-bar no-print" method="GET" action="{{ route('reports.schemes') }}">
        <input type="hidden" name="per_page" value="{{ $perPage }}">
        <div class="row g-2 align-items-end">
            <div class="col-lg-3 col-md-6">
                <label class="form-label" for="scheme-search">Search</label>
                <input class="form-control" id="scheme-search" name="search" value="{{ $filters['search'] }}" placeholder="Passbook, customer, mobile or code">
            </div>
            <div class="col-lg-2 col-md-6">
                <label class="form-label" for="scheme-scheme">Scheme</label>
                <select class="form-select" id="scheme-scheme" name="scheme">
                    <option value="">All schemes</option>
                    @foreach ($schemes as $scheme)
                        <option value="{{ $scheme->uuid }}" @selected($filters['scheme'] === $scheme->uuid)>{{ $scheme->name }}@unless ($scheme->is_active) (closed)@endunless</option>
                    @endforeach
                </select>
            </div>
            <div class="col-lg-2 col-md-4 col-6">
                <label class="form-label" for="scheme-status">Show</label>
                <select class="form-select" id="scheme-status" name="status">
                    <option value="all">All members</option>
                    @foreach ($statuses as $key => $label)
                        <option value="{{ $key }}" @selected($filters['status'] === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-lg-2 col-md-4 col-6">
                <label class="form-label" for="scheme-from">From</label>
                <input class="form-control" id="scheme-from" type="date" name="from" value="{{ $filters['from'] }}">
            </div>
            <div class="col-lg-2 col-md-4 col-6">
                <label class="form-label" for="scheme-to">To</label>
                <input class="form-control" id="scheme-to" type="date" name="to" value="{{ $filters['to'] }}">
            </div>
            <div class="col-lg-2 col-md-4 col-6">
                <label class="form-label" for="scheme-sort">Sort by</label>
                <select class="form-select" id="scheme-sort" name="sort">
                    @foreach ($sorts as $key => $label)
                        <option value="{{ $key }}" @selected($filters['sort'] === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-auto d-flex gap-2">
                <button class="btn btn-outline-secondary" type="submit"><i class="bi bi-funnel"></i> Show</button>
                @if ($filtered)
                    <a class="btn btn-outline-secondary" href="{{ route('reports.schemes', ['from' => $filters['from'], 'to' => $filters['to']]) }}">Clear</a>
                @endif
            </div>
        </div>
        <div class="report-ranges">
            @foreach ($ranges as $label => [$rangeFrom, $rangeTo])
                <a class="btn btn-sm {{ $filters['from'] === $rangeFrom && $filters['to'] === $rangeTo ? 'btn-primary' : 'btn-outline-secondary' }}" href="{{ route('reports.schemes', $keep(['from' => $rangeFrom, 'to' => $rangeTo])) }}">{{ $label }}</a>
            @endforeach
        </div>
    </form>

    <div class="row g-3 mb-3 no-print">
        <div class="col-lg-2 col-md-4 col-6">
            <div class="card stat-card h-100"><div class="card-body"><div class="stat-label">Members</div><div class="fw-semibold fs-5">{{ $memberCount }}</div><div class="small text-secondary">{{ $activeCount }} paying · {{ $maturedCount }} matured</div></div></div>
        </div>
        <div class="col-lg-2 col-md-4 col-6">
            <div class="card stat-card h-100"><div class="card-body"><div class="stat-label">Collected in these dates</div><div class="fw-semibold fs-5">{{ $money($inRange) }}</div><div class="small text-secondary">{{ $inRangeMonths }} {{ $inRangeMonths === 1 ? 'month' : 'months' }} paid</div></div></div>
        </div>
        <div class="col-lg-2 col-md-4 col-6">
            <div class="card stat-card h-100"><div class="card-body"><div class="stat-label">Collected so far</div><div class="fw-semibold fs-5">{{ $money($collected) }}</div><div class="small text-secondary">All months paid by these members</div></div></div>
        </div>
        <div class="col-lg-2 col-md-4 col-6">
            <a class="card stat-card h-100 text-decoration-none" href="{{ route('reports.schemes', $keep(['status' => 'late'])) }}"><div class="card-body"><div class="stat-label">Late</div><div class="fw-semibold fs-5 {{ $lateMembers > 0 ? 'is-late' : '' }}">{{ $lateMembers }} {{ $lateMembers === 1 ? 'member' : 'members' }}</div><div class="small text-secondary">{{ $lateMonths }} {{ $lateMonths === 1 ? 'month' : 'months' }} due
                @if ((float) $lateAmount > 0) · {{ $money($lateAmount) }}@endif</div></div></a>
        </div>
        <div class="col-lg-2 col-md-4 col-6">
            <a class="card stat-card h-100 text-decoration-none" href="{{ route('reports.schemes', $keep(['status' => 'ready'])) }}"><div class="card-body"><div class="stat-label">Ready to mature</div><div class="fw-semibold fs-5">{{ $readyMembers }} {{ $readyMembers === 1 ? 'member' : 'members' }}</div><div class="small text-secondary">Every month paid</div></div></a>
        </div>
        <div class="col-lg-2 col-md-4 col-6">
            <div class="card stat-card h-100"><div class="card-body"><div class="stat-label">Matured in these dates</div><div class="fw-semibold fs-5">{{ $closedCount }} {{ $closedCount === 1 ? 'member' : 'members' }}</div><div class="small text-secondary">{{ $money($closedValue) }} given</div></div></div>
        </div>
    </div>

    @if ($byScheme->isNotEmpty())
        <div class="card mb-3">
            <div class="card-header fw-semibold">By scheme</div>
            <div class="table-responsive">
                <table class="table mb-0">
                    <thead>
                        <tr>
                            <th>Scheme</th>
                            <th class="num">Members</th>
                            <th class="num">Paying</th>
                            <th class="num">Collected in these dates</th>
                            <th class="num">Collected so far</th>
                            <th class="num">Months late</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($byScheme as $row)
                            <tr>
                                <td>{{ $row['scheme']?->name ?? 'Removed scheme' }}@if ($row['scheme'])<div class="small text-secondary">{{ $row['scheme']->code }} · {{ $row['scheme']->monthly_amount !== null ? $money((string) $row['scheme']->monthly_amount).' × '.$row['scheme']->duration_months : $row['scheme']->duration_months.' months, any amount' }}</div>@endif</td>
                                <td class="num">{{ $row['members'] }}</td>
                                <td class="num">{{ $row['active'] }}</td>
                                <td class="num">{{ $money($row['in_range']) }}</td>
                                <td class="num">{{ $money($row['collected']) }}</td>
                                <td class="num {{ $row['late_months'] > 0 ? 'is-late' : '' }}">{{ $row['late_months'] }}</td>
                                <td class="text-end text-nowrap">
                                    @if ($row['scheme'])
                                        <a href="{{ route('reports.schemes', $keep(['scheme' => $row['scheme']->uuid])) }}">Members</a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <article class="report-sheet">
        <header class="report-head">
            <div>
                <div class="invoice-kicker">Scheme report</div>
                <h2>{{ $company->displayName() }}</h2>
                <p>{{ $company->formattedAddress() }}</p>
            </div>
            <div class="text-end">
                <div>{{ \Illuminate\Support\Carbon::parse($filters['from'])->format('d M Y') }} – {{ \Illuminate\Support\Carbon::parse($filters['to'])->format('d M Y') }}</div>
                <div>{{ $chosenScheme?->name ?? 'All schemes' }} · {{ $filters['status'] === 'all' ? 'All members' : $statuses[$filters['status']] }}</div>
                <div>{{ $memberCount }} {{ $memberCount === 1 ? 'member' : 'members' }} · Collected in these dates {{ $money($inRange) }}</div>
            </div>
        </header>
        <div class="table-responsive">
            <table class="table mb-0">
                <thead>
                    <tr>
                        <th>Passbook</th>
                        <th>Customer</th>
                        <th>Scheme</th>
                        <th>Started</th>
                        <th class="num">Paid</th>
                        <th class="num">Collected</th>
                        <th class="num">In these dates</th>
                        <th>Next due</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $enrollment)
                        @php
                            $matured = $enrollment->status === 'matured';
                            $allPaid = ! $matured && $enrollment->paid_count >= $enrollment->installments_count;
                            $nextDue = ! $matured && $enrollment->next_due ? \Illuminate\Support\Carbon::parse($enrollment->next_due) : null;
                        @endphp
                        <tr>
                            <td class="text-nowrap"><a href="{{ route('enrollments.show', $enrollment) }}">{{ $enrollment->number }}</a></td>
                            <td>{{ $enrollment->customer?->name }}@if ($enrollment->customer?->mobile)<div class="small text-secondary">{{ $enrollment->customer->mobile }}</div>@endif</td>
                            <td>{{ $enrollment->scheme?->name }}</td>
                            <td class="text-nowrap">{{ $enrollment->started_on?->format('d-m-Y') }}</td>
                            <td class="num">{{ $enrollment->paid_count }} of {{ $enrollment->installments_count }}</td>
                            <td class="num">{{ $money(number_format((float) $enrollment->collected, 2, '.', '')) }}</td>
                            <td class="num">{{ $money(number_format((float) $enrollment->in_range, 2, '.', '')) }}</td>
                            <td class="text-nowrap">
                                @if ($matured)
                                    {{ $enrollment->matured_at?->timezone(config('app.timezone'))->format('d-m-Y') }}
                                    <div class="small text-secondary">Given {{ $money((string) $enrollment->maturity_amount) }}</div>
                                @elseif ($nextDue)
                                    <span class="{{ $enrollment->late_count > 0 ? 'is-late' : '' }}">{{ $nextDue->format('d-m-Y') }}</span>
                                    @if ($enrollment->late_count > 0)
                                        <div class="small is-late">{{ $enrollment->late_count }} {{ $enrollment->late_count === 1 ? 'month' : 'months' }} late</div>
                                    @endif
                                @else
                                    —
                                @endif
                            </td>
                            <td>
                                @if ($matured)
                                    <span class="order-status is-matured">Matured</span>
                                @elseif ($allPaid)
                                    <span class="order-status is-ready">Ready to mature</span>
                                @elseif ($enrollment->late_count > 0)
                                    <span class="order-status is-late">Late</span>
                                @else
                                    <span class="order-status is-active">Paying</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="9">No scheme members for this filter.</td></tr>
                    @endforelse
                </tbody>
                @if ($memberCount > 0)
                    <tfoot>
                        <tr>
                            <td colspan="5">Total · {{ $memberCount }} {{ $memberCount === 1 ? 'member' : 'members' }}</td>
                            <td class="num">{{ $money($collected) }}</td>
                            <td class="num">{{ $money($inRange) }}</td>
                            <td colspan="2">{{ $lateMonths }} {{ $lateMonths === 1 ? 'month' : 'months' }} late</td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    </article>
    @include('commerce.reports.partials.pager', ['rows' => $rows, 'noun' => 'members'])
@endsection
