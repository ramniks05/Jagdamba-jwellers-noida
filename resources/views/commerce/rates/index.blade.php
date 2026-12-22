@extends('layouts.app')

@section('title', 'Metal rates')

@section('content')
    <h1 class="page-title h3 mb-3">Metal rates</h1>
    <section class="card mb-4 today-rates">
        <div class="today-rates-head">
            <h2>Today's rates</h2>
            <span>Per gram, before GST</span>
        </div>
        @if ($today->isEmpty())
            <div class="card-body">No metal purities are set up yet. Add them in Metals.</div>
        @else
            <form method="POST" action="{{ route('rates.today') }}">
                @csrf
                <div class="today-rates-body">
                    @foreach ($today as $metal => $rows)
                        <div class="today-rate-metal">{{ $metal }}</div>
                        <div class="today-rate-tiles">
                            @foreach ($rows as $row)
                                @php
                                    $uuid = $row['purity']->uuid;
                                @endphp
                                <label class="today-rate-tile" for="rate-{{ $uuid }}">
                                    <span class="today-rate-name">{{ $row['purity']->name }}</span>
                                    <span class="today-rate-field">
                                        <span class="today-rate-symbol">₹</span>
                                        <input class="form-control @error('rates.'.$uuid) is-invalid @enderror" id="rate-{{ $uuid }}" name="rates[{{ $uuid }}]" value="{{ old('rates.'.$uuid) }}" inputmode="decimal" autocomplete="off" placeholder=" " @disabled(! $canEnter)>
                                    </span>
                                    @error('rates.'.$uuid)
                                        <span class="invalid-feedback d-block">{{ $message }}</span>
                                    @enderror
                                </label>
                            @endforeach
                        </div>
                    @endforeach
                </div>
                @if ($canEnter)
                    <div class="today-rates-foot">
                        <span>Fill only the rates that changed. Empty boxes keep their current rate.</span>
                        <button class="btn btn-primary" type="submit"><i class="bi bi-check-lg"></i> Save rates</button>
                    </div>
                @endif
            </form>
        @endif
    </section>
    @if ($canEnter)
        @php
            $counterPurity = $purities->first(fn ($purity) => strtoupper($purity->name) === '22K');
            $pickedPurity = old('purity_uuid', $counterPurity?->uuid);
            $pickedMetal = old('metal_uuid', $counterPurity?->metalType?->uuid);
        @endphp
        <details class="card mb-4" @if ($errors->hasAny(['metal_uuid', 'purity_uuid', 'rate_per_gram', 'branch_uuid', 'effective_at', 'note'])) open @endif>
            <summary class="card-body py-2 text-secondary">More options: rate for one branch or an earlier date</summary>
            <form class="card-body row border-top" method="POST" action="{{ route('rates.store') }}">
                @csrf
                <div class="col-md-3 mb-3">
                    <label class="form-label" for="metal_uuid">Metal</label>
                    <select class="form-select" id="metal_uuid" name="metal_uuid" required>
                        @foreach ($metals as $metal)
                            <option value="{{ $metal->uuid }}" @selected($pickedMetal === $metal->uuid)>{{ $metal->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label" for="purity_uuid">Purity</label>
                    <select class="form-select" id="purity_uuid" name="purity_uuid" required>
                        @foreach ($purities as $purity)
                            <option value="{{ $purity->uuid }}" @selected($pickedPurity === $purity->uuid)>{{ $purity->metalType?->name }} {{ $purity->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2 mb-3">
                    <label class="form-label" for="rate_per_gram">Rate / gram</label>
                    <input class="form-control" id="rate_per_gram" name="rate_per_gram" value="{{ old('rate_per_gram') }}" required>
                </div>
                <div class="col-md-2 mb-3">
                    <label class="form-label" for="branch_uuid">Branch</label>
                    <select class="form-select" id="branch_uuid" name="branch_uuid">
                        <option value="">Whole shop</option>
                        @foreach ($branches as $branch)
                            <option value="{{ $branch->uuid }}" @selected(old('branch_uuid') === $branch->uuid)>{{ $branch->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2 mb-3">
                    <label class="form-label" for="effective_at">From</label>
                    <input class="form-control" id="effective_at" name="effective_at" type="datetime-local" value="{{ old('effective_at') }}">
                </div>
                <div class="col-md-4">
                    <input class="form-control" name="note" value="{{ old('note') }}" placeholder="Note, optional">
                </div>
                <input type="hidden" name="source" value="manual">
                <div class="col-md-2">
                    <button class="btn btn-outline-primary" type="submit">Save rate</button>
                </div>
            </form>
        </details>
    @endif
    <ul class="nav nav-tabs mb-3">
        <li class="nav-item">
            <a class="nav-link {{ $view === 'current' ? 'active' : '' }}" href="{{ route('rates.index') }}">Current rates</a>
        </li>
        <li class="nav-item">
            <a class="nav-link {{ $view === 'history' ? 'active' : '' }}" href="{{ route('rates.index', ['view' => 'history']) }}">History</a>
        </li>
    </ul>
    @if ($view === 'current')
        <div class="card">
            <div class="table-responsive">
                <table class="table mb-0">
                    <thead><tr><th>Metal</th><th>Rate / g</th><th>Branch</th><th>Saved for</th><th>Note</th></tr></thead>
                    <tbody>
                        @forelse ($current as $rate)
                            <tr>
                                <td><strong>{{ $rate->metalType?->name }} {{ $rate->purity?->name }}</strong></td>
                                <td class="num"><strong>{{ $money((string) $rate->rate_per_gram) }}</strong></td>
                                <td>{{ $rate->branch?->name ?: 'Whole shop' }}</td>
                                <td>{{ $rate->effective_at->timezone(config('app.timezone'))->format('d M Y H:i') }}</td>
                                <td>{{ $rate->note }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5">No rates yet. Enter today's rate before billing.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @else
        <form class="row g-2 align-items-end mb-3" method="GET" action="{{ route('rates.index') }}">
            <input type="hidden" name="view" value="history">
            <div class="col-md-4">
                <label class="form-label" for="filter-purity">Purity</label>
                <select class="form-select" id="filter-purity" name="purity">
                    <option value="">All purities</option>
                    @foreach ($purities as $purity)
                        <option value="{{ $purity->uuid }}" @selected($filter['purity'] === $purity->uuid)>{{ $purity->metalType?->name }} {{ $purity->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="filter-from">From</label>
                <input class="form-control" id="filter-from" name="from" type="date" value="{{ $filter['from'] }}">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="filter-to">To</label>
                <input class="form-control" id="filter-to" name="to" type="date" value="{{ $filter['to'] }}">
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button class="btn btn-primary" type="submit">Filter</button>
                <a class="btn btn-outline-secondary" href="{{ route('rates.index', ['view' => 'history']) }}">Clear</a>
            </div>
        </form>
        <div class="card">
            <div class="table-responsive">
                <table class="table mb-0">
                    <thead><tr><th>Effective</th><th>Metal</th><th>Rate / g</th><th>Branch</th><th>Note</th></tr></thead>
                    <tbody>
                        @forelse ($rates as $rate)
                            <tr>
                                <td>{{ $rate->effective_at->timezone(config('app.timezone'))->format('d M Y H:i') }}</td>
                                <td>{{ $rate->metalType?->name }} {{ $rate->purity?->name }}</td>
                                <td class="num">{{ $money((string) $rate->rate_per_gram) }}</td>
                                <td>{{ $rate->branch?->name ?: 'Whole shop' }}</td>
                                <td>{{ $rate->note }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5">No rates match.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        <div class="mt-3">{{ $rates->links() }}</div>
    @endif
@endsection
