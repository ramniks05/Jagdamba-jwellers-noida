@extends('layouts.app')

@section('title', 'Sales')

@section('content')
    @php
        $filtered = $search !== '' || $orderSearch !== '' || $from !== '' || $to !== '' || $status !== 'all' || $whatsapp !== 'all';
        $tz = config('app.timezone');
    @endphp
    <div class="sales-head">
        <div>
            <h1 class="page-title h3 mb-0">Sales</h1>
            @if ($billRange !== '')
                <div class="sales-head-meta">{{ $billRange }}</div>
            @endif
        </div>
        @can('create', App\Models\Sale::class)
            <a class="btn btn-primary" href="{{ route('sales.create') }}"><i class="bi bi-plus-lg"></i> New bill</a>
        @endcan
    </div>

    <form class="sales-filter" method="GET" action="{{ route('sales.index') }}">
        <div class="sales-filter-search">
            <label class="form-label" for="bill-search">Invoice, customer, or mobile</label>
            <div class="sales-search-box">
                <i class="bi bi-search" aria-hidden="true"></i>
                <input class="form-control" id="bill-search" name="search" value="{{ $search }}" placeholder="INV-2026 or a mobile number">
            </div>
        </div>
        <div>
            <label class="form-label" for="bill-order">Order no.</label>
            <input class="form-control" id="bill-order" name="order" value="{{ $orderSearch }}" placeholder="ORD-…">
        </div>
        <div>
            <label class="form-label" for="bill-from">From</label>
            <input class="form-control" id="bill-from" type="date" name="from" value="{{ $from }}">
        </div>
        <div>
            <label class="form-label" for="bill-to">To</label>
            <input class="form-control" id="bill-to" type="date" name="to" value="{{ $to }}">
        </div>
        <div>
            <label class="form-label" for="bill-status">Payment</label>
            <select class="form-select" id="bill-status" name="status">
                <option value="all" @selected($status === 'all')>All bills</option>
                <option value="paid" @selected($status === 'paid')>Paid</option>
                <option value="due" @selected($status === 'due')>Balance due</option>
            </select>
        </div>
        <div>
            <label class="form-label" for="bill-whatsapp">WhatsApp</label>
            <select class="form-select" id="bill-whatsapp" name="whatsapp">
                <option value="all" @selected($whatsapp === 'all')>All bills</option>
                <option value="sent" @selected($whatsapp === 'sent')>Sent on WhatsApp</option>
                <option value="not-sent" @selected($whatsapp === 'not-sent')>Not sent</option>
            </select>
        </div>
        <div class="sales-filter-actions">
            <button class="btn btn-primary" type="submit"><i class="bi bi-funnel"></i> Filter</button>
            @if ($filtered)
                <a class="btn btn-outline-secondary" href="{{ route('sales.index') }}" title="Clear filters"><i class="bi bi-x-lg"></i> Clear</a>
            @endif
        </div>
    </form>

    <div class="dash-kpis is-compact">
        <div class="dash-kpi">
            <span class="dash-kpi-icon"><i class="bi bi-receipt"></i></span>
            <span class="dash-kpi-label">Bills</span>
            <strong>{{ $billCount }}</strong>
            <span class="dash-kpi-foot">{{ $filtered ? 'Matching the filter' : 'All bills' }}</span>
        </div>
        <div class="dash-kpi is-blue">
            <span class="dash-kpi-icon"><i class="bi bi-cash-stack"></i></span>
            <span class="dash-kpi-label">Billed</span>
            <strong>{{ $billed }}</strong>
            <span class="dash-kpi-foot">Bill total with GST</span>
        </div>
        <div class="dash-kpi is-green">
            <span class="dash-kpi-icon"><i class="bi bi-check2-circle"></i></span>
            <span class="dash-kpi-label">Received</span>
            <strong>{{ $received }}</strong>
            <span class="sales-collect" title="{{ $collected }}% collected"><span style="width: {{ $collected }}%"></span></span>
            <span class="dash-kpi-foot">{{ $collected }}% collected</span>
        </div>
        <a class="dash-kpi {{ $hasDue ? 'is-red' : 'is-amber' }}" href="{{ route('sales.index', array_merge(request()->except(['status', 'page']), ['status' => 'due'])) }}">
            <span class="dash-kpi-icon"><i class="bi bi-hourglass-split"></i></span>
            <span class="dash-kpi-label">Balance due</span>
            <strong>{{ $due }}</strong>
            <span class="dash-kpi-foot">{{ $hasDue ? 'See bills with balance' : 'Nothing pending' }} <i class="bi bi-arrow-right"></i></span>
        </a>
    </div>

    @include('commerce.partials.weight-summary')

    <div class="card sales-list">
        <div class="table-responsive table-fit-screen">
            <table class="table mb-0 sales-table">
                <thead>
                    <tr>
                        <th>Invoice</th>
                        <th>Customer</th>
                        <th>Item</th>
                        <th>When</th>
                        <th class="num">Weight</th>
                        <th class="num">Total</th>
                        <th class="num">Paid</th>
                        <th class="num">Balance</th>
                        <th>Status</th>
                        <th>WhatsApp</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($sales as $sale)
                        @php
                            $balance = $sale->balanceDue();
                            $name = trim((string) $sale->customer?->name);
                            $initials = collect(preg_split('/\s+/', $name))->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');
                            $soldAt = $sale->sold_at->timezone($tz);
                        @endphp
                        <tr class="{{ $sale->isCancelled() ? 'is-cancelled' : '' }}">
                            <td>
                                <a class="sales-number" href="{{ route('sales.show', $sale) }}">{{ $sale->number }}</a>
                                @if ($sale->advanceOrder)<div class="sales-sub"><i class="bi bi-journal-bookmark"></i> Order {{ $sale->advanceOrder->number }}</div>@endif
                            </td>
                            <td>
                                <div class="sales-customer">
                                    <span class="sales-avatar">{{ $initials ?: '?' }}</span>
                                    <div>
                                        <div class="sales-customer-name">{{ $sale->customer?->name }}</div>
                                        <div class="sales-sub">{{ $sale->customer?->mobile }}</div>
                                    </div>
                                </div>
                            </td>
                            <td>@include('commerce.partials.sale-items', ['sale' => $sale])</td>
                            <td class="text-nowrap">
                                <div>{{ $soldAt->format('d M Y') }}</div>
                                <div class="sales-sub">{{ $soldAt->format('H:i') }}</div>
                            </td>
                            <td class="num">{{ $weight((string) ($sale->net_weight ?? '0')) }}<div class="sales-sub">Gross {{ $weight((string) ($sale->gross_weight ?? '0')) }}</div></td>
                            <td class="num"><strong>{{ $money((string) $sale->total) }}</strong></td>
                            <td class="num">{{ $money((string) $sale->paid_amount) }}</td>
                            <td class="num {{ (float) $balance > 0 && ! $sale->isCancelled() ? 'sales-balance' : 'sales-zero' }}">{{ $money($balance) }}</td>
                            <td>
                                @if ($sale->isCancelled())
                                    <span class="bill-pill is-cancelled">Cancelled</span>
                                @elseif ((float) $balance > 0)
                                    <span class="bill-pill is-due">Due</span>
                                @else
                                    <span class="bill-pill is-paid">Paid</span>
                                @endif
                            </td>
                            <td>
                                @php($sent = $sale->whatsappBill())
                                @if ($sent === null)
                                    <span class="wa-status wa-none" title="Bill not sent on WhatsApp">Not sent</span>
                                @elseif ($sent->status === 'failed')
                                    <span class="wa-status wa-failed" title="{{ $sent->error }}"><i class="bi bi-x-circle"></i> Failed</span>
                                @else
                                    <span class="wa-status wa-sent" title="Sent to +{{ $sent->recipient }} on {{ $sent->created_at->timezone($tz)->format('d M Y, h:i A') }}"><i class="bi bi-whatsapp"></i> {{ $sent->status === 'read' ? 'Read' : 'Sent' }}</span>
                                    <div class="sales-sub">{{ $sent->created_at->timezone($tz)->format('d M, h:i A') }}</div>
                                @endif
                            </td>
                            <td class="text-end"><a class="sales-open" href="{{ route('sales.show', $sale) }}">Invoice <i class="bi bi-chevron-right"></i></a></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="11" class="sales-empty">
                                <i class="bi bi-receipt"></i>
                                <div>No bills match this filter.</div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="mt-3">{{ $sales->links() }}</div>
@endsection
