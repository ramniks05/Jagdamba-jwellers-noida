@extends('layouts.app')

@section('title', 'Customers')

@section('content')
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h1 class="page-title h3 mb-0">Customers</h1>
        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-outline-secondary" href="{{ route('customers.qr') }}">Customer QR</a>
            <a class="btn btn-outline-secondary" href="{{ route('customer-intakes.index') }}">Waiting approval</a>
            @can('customers.message')
                <a class="btn btn-success" href="{{ route('whatsapp-campaigns.create', array_filter(['search' => $search, 'society' => $societyUuid, 'premium' => $premium])) }}"><i class="bi bi-whatsapp"></i> WhatsApp message</a>
            @endcan
            @can('create', App\Models\Customer::class)
                <a class="btn btn-primary" href="{{ route('customers.create') }}"><i class="bi bi-person-plus"></i> Add customer</a>
            @endcan
        </div>
    </div>
    @include('commerce.partials.kpis')
    <form class="list-toolbar" method="GET" action="{{ route('customers.index') }}">
        <div class="sales-search-box">
            <i class="bi bi-search" aria-hidden="true"></i>
            <input class="form-control" name="search" value="{{ $search }}" placeholder="Name, code, or mobile" aria-label="Name, code, or mobile">
        </div>
        <select class="form-select" name="society" aria-label="Society">
            <option value="">All societies</option>
            @foreach ($societies as $society)
                <option value="{{ $society->uuid }}" @selected($societyUuid === $society->uuid)>{{ $society->name }}</option>
            @endforeach
        </select>
        <select class="form-select" name="premium" aria-label="Premium">
            <option value="" @selected($premium === '')>All customers</option>
            <option value="yes" @selected($premium === 'yes')>Premium only</option>
            <option value="no" @selected($premium === 'no')>Not premium</option>
        </select>
        <button class="btn btn-primary" type="submit"><i class="bi bi-funnel"></i> Filter</button>
        @if ($search !== '' || $societyUuid !== '' || $premium !== '')
            <a class="btn btn-outline-secondary" href="{{ route('customers.index') }}"><i class="bi bi-x-lg"></i> Clear</a>
        @endif
    </form>
    <div class="card sales-list">
        <div class="table-responsive">
            <table class="table mb-0 sales-table">
                <thead><tr><th>Code</th><th>Name</th><th>Mobile</th><th>Society</th><th>Type</th><th></th></tr></thead>
                <tbody>
                    @forelse ($customers as $customer)
                        @php($initials = collect(preg_split('/\s+/', trim((string) $customer->name)))->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode(''))
                        <tr>
                            <td>{{ $customer->code }}</td>
                            <td>
                                <div class="sales-customer">
                                    <span class="sales-avatar">{{ $initials ?: '?' }}</span>
                                    <span class="sales-customer-name">{{ $customer->name }}</span>
                                    @if ($customer->is_premium)
                                        <span class="badge text-bg-warning">Premium</span>
                                    @endif
                                </div>
                            </td>
                            <td>{{ $customer->mobile }}</td>
                            <td>{{ $customer->society?->name ?: '—' }}</td>
                            <td>{{ $customer->customer_type->label() }}</td>
                            <td class="text-end"><a href="{{ route('customers.show', $customer) }}">Open</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="6">No customers yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="mt-3">{{ $customers->links() }}</div>
@endsection
