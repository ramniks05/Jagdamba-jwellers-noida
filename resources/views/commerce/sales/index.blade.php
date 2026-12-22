@extends('layouts.app')

@section('title', 'Sales')

@section('content')
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h1 class="page-title h3 mb-0">Sales</h1>
        @can('create', App\Models\Sale::class)
            <a class="btn btn-primary" href="{{ route('sales.create') }}"><i class="bi bi-plus-lg"></i> New bill</a>
        @endcan
    </div>
    <form class="filter-bar" method="GET" action="{{ route('sales.index') }}">
        <div class="row g-2 align-items-end">
            <div class="col-lg-3">
                <label class="form-label" for="bill-search">Invoice, customer, or mobile</label>
                <input class="form-control" id="bill-search" name="search" value="{{ $search }}" placeholder="INV-2026 or a mobile number">
            </div>
            <div class="col-md-2">
                <label class="form-label" for="bill-order">Order no.</label>
                <input class="form-control" id="bill-order" name="order" value="{{ $orderSearch }}" placeholder="ORD-2026-27-0002">
            </div>
            <div class="col-md-2">
                <label class="form-label" for="bill-from">From</label>
                <input class="form-control" id="bill-from" type="date" name="from" value="{{ $from }}">
            </div>
            <div class="col-md-2">
                <label class="form-label" for="bill-to">To</label>
                <input class="form-control" id="bill-to" type="date" name="to" value="{{ $to }}">
            </div>
            <div class="col-md-2">
                <label class="form-label" for="bill-status">Payment</label>
                <select class="form-select" id="bill-status" name="status">
                    <option value="all" @selected($status === 'all')>All bills</option>
                    <option value="paid" @selected($status === 'paid')>Paid</option>
                    <option value="due" @selected($status === 'due')>Balance due</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="bill-whatsapp">WhatsApp</label>
                <select class="form-select" id="bill-whatsapp" name="whatsapp">
                    <option value="all" @selected($whatsapp === 'all')>All bills</option>
                    <option value="sent" @selected($whatsapp === 'sent')>Sent on WhatsApp</option>
                    <option value="not-sent" @selected($whatsapp === 'not-sent')>Not sent</option>
                </select>
            </div>
            <div class="col-auto d-flex gap-2">
                <button class="btn btn-outline-secondary" type="submit"><i class="bi bi-funnel"></i> Filter</button>
                @if ($search !== '' || $orderSearch !== '' || $from !== '' || $to !== '' || $status !== 'all' || $whatsapp !== 'all')
                    <a class="btn btn-outline-secondary" href="{{ route('sales.index') }}">Clear</a>
                @endif
            </div>
        </div>
    </form>
    @include('commerce.partials.weight-summary')
    <div class="row g-3 mb-3">
        <div class="col-md-3"><div class="card stat-card h-100"><div class="card-body"><div class="stat-label"><i class="bi bi-receipt"></i> Bills</div><div class="stat-value">{{ $billCount }}</div>@if ($billRange !== '')<div class="small text-secondary">{{ $billRange }}</div>@endif</div></div></div>
        <div class="col-md-3"><div class="card stat-card h-100"><div class="card-body"><div class="stat-label"><i class="bi bi-cash"></i> Billed</div><div class="stat-value">{{ $billed }}</div></div></div></div>
        <div class="col-md-3"><div class="card stat-card h-100"><div class="card-body"><div class="stat-label"><i class="bi bi-check2-circle"></i> Received</div><div class="stat-value">{{ $received }}</div></div></div></div>
        <div class="col-md-3"><div class="card stat-card h-100"><div class="card-body"><div class="stat-label"><i class="bi bi-hourglass-split"></i> Balance due</div><div class="stat-value">{{ $due }}</div></div></div></div>
    </div>
    <div class="card">
        <div class="table-responsive table-fit-screen">
            <table class="table mb-0">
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
                        <tr>
                            <td>{{ $sale->number }}@if ($sale->advanceOrder)<div class="small text-secondary">Order {{ $sale->advanceOrder->number }}</div>@endif</td>
                            <td>
                                <div>{{ $sale->customer?->name }}</div>
                                <div class="small text-secondary">{{ $sale->customer?->mobile }}</div>
                            </td>
                            <td>@include('commerce.partials.sale-items', ['sale' => $sale])</td>
                            <td>{{ $sale->sold_at->timezone(config('app.timezone'))->format('d M Y H:i') }}</td>
                            <td class="num">{{ $weight((string) ($sale->net_weight ?? '0')) }}<div class="small text-secondary">Gross {{ $weight((string) ($sale->gross_weight ?? '0')) }}</div></td>
                            <td class="num">{{ $money((string) $sale->total) }}</td>
                            <td class="num">{{ $money((string) $sale->paid_amount) }}</td>
                            <td class="num">{{ $money($sale->balanceDue()) }}</td>
                            <td>
                                @if ($sale->isCancelled())
                                    <span class="badge text-bg-secondary">Cancelled</span>
                                @elseif ((float) $sale->balanceDue() > 0)
                                    <span class="badge text-bg-warning">Due</span>
                                @else
                                    <span class="badge text-bg-success">Paid</span>
                                @endif
                            </td>
                            <td>
                                @php($sent = $sale->whatsappBill())
                                @if ($sent === null)
                                    <span class="wa-status wa-none" title="Bill not sent on WhatsApp">Not sent</span>
                                @elseif ($sent->status === 'failed')
                                    <span class="wa-status wa-failed" title="{{ $sent->error }}"><i class="bi bi-x-circle"></i> Failed</span>
                                @else
                                    <span class="wa-status wa-sent" title="Sent to +{{ $sent->recipient }} on {{ $sent->created_at->timezone(config('app.timezone'))->format('d M Y, h:i A') }}"><i class="bi bi-whatsapp"></i> {{ $sent->status === 'read' ? 'Read' : 'Sent' }}</span>
                                    <div class="small text-secondary">{{ $sent->created_at->timezone(config('app.timezone'))->format('d M, h:i A') }}</div>
                                @endif
                            </td>
                            <td class="text-end"><a href="{{ route('sales.show', $sale) }}">Invoice</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="11">No bills match this filter.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="mt-3">{{ $sales->links() }}</div>
@endsection
