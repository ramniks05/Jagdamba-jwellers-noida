@extends('layouts.app')

@section('title', 'Cash in shop')

@section('content')
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h1 class="page-title h3 mb-0">Cash in shop</h1>
    </div>

    <div class="dash-kpis">
        <div class="dash-kpi {{ (float) $total['balance'] < 0 ? 'is-amber' : 'is-green' }}">
            <span class="dash-kpi-icon"><i class="bi bi-safe2"></i></span>
            <span class="dash-kpi-label">Cash in shop now</span>
            <strong id="cash-balance">{{ $money($total['balance']) }}</strong>
            <span class="dash-kpi-lines">
                <span>Cash taken {{ $money($total['in']) }}</span>
                <span>Cash paid out {{ $money($total['out']) }}</span>
                <span>Put in bank {{ $money($total['deposited']) }}</span>
            </span>
        </div>
        <div class="dash-kpi is-blue">
            <span class="dash-kpi-icon"><i class="bi bi-cash-coin"></i></span>
            <span class="dash-kpi-label">Cash today</span>
            <strong>{{ $money($today['balance']) }}</strong>
            <span class="dash-kpi-lines">
                <span>Cash taken {{ $money($today['in']) }}</span>
                <span>Cash paid out {{ $money($today['out']) }}</span>
                <span>Put in bank {{ $money($today['deposited']) }}</span>
            </span>
        </div>
    </div>

    <div class="row g-3">
        @if ($canDeposit)
            <div class="col-lg-4">
                <div class="card">
                    <div class="card-body">
                        <div class="weigh-section-title"><i class="bi bi-bank"></i> Cash deposited in bank</div>
                        <form method="POST" action="{{ route('cash.deposits.store') }}">
                            @csrf
                            <div class="row g-2">
                                <div class="col-6">
                                    <label class="form-label" for="deposit-amount">Amount</label>
                                    <input class="form-control @error('amount') is-invalid @enderror" id="deposit-amount" name="amount" value="{{ old('amount') }}" inputmode="decimal" required>
                                    @error('amount')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                                <div class="col-6">
                                    <label class="form-label" for="deposit-date">Deposited on</label>
                                    <input class="form-control @error('deposited_on') is-invalid @enderror" id="deposit-date" name="deposited_on" type="date" value="{{ old('deposited_on', $todayDate) }}" max="{{ $todayDate }}" required>
                                    @error('deposited_on')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                                <div class="col-12">
                                    <label class="form-label" for="deposit-bank">Bank</label>
                                    <input class="form-control @error('bank') is-invalid @enderror" id="deposit-bank" name="bank" value="{{ old('bank', $banks->first()) }}" list="deposit-banks" placeholder="SBI current account" required>
                                    <datalist id="deposit-banks">
                                        @foreach ($banks as $bank)
                                            <option value="{{ $bank }}"></option>
                                        @endforeach
                                    </datalist>
                                    @error('bank')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                                <div class="col-12">
                                    <label class="form-label" for="deposit-reference">Slip / reference no.</label>
                                    <input class="form-control @error('reference') is-invalid @enderror" id="deposit-reference" name="reference" value="{{ old('reference') }}">
                                    @error('reference')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                                <div class="col-12">
                                    <label class="form-label" for="deposit-note">Note</label>
                                    <input class="form-control @error('note') is-invalid @enderror" id="deposit-note" name="note" value="{{ old('note') }}" placeholder="Who deposited, branch, etc.">
                                    @error('note')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                            </div>
                            <button class="btn btn-primary w-100 mt-2" type="submit"><i class="bi bi-check2"></i> Save deposit</button>
                        </form>
                    </div>
                </div>
            </div>
        @endif
        <div class="{{ $canDeposit ? 'col-lg-8' : 'col-12' }}">
            <div class="card sales-list">
                <div class="table-responsive">
                    <table class="table mb-0 sales-table">
                        <thead><tr><th>Date</th><th>Bank</th><th>Slip / reference</th><th>Note</th><th>By</th><th class="num">Amount</th>@if ($canDeposit)<th></th>@endif</tr></thead>
                        <tbody>
                            @forelse ($deposits as $deposit)
                                <tr>
                                    <td class="text-nowrap">{{ $deposit->deposited_on->format('d M Y') }}</td>
                                    <td>{{ $deposit->bank }}</td>
                                    <td>{{ $deposit->reference ?: '—' }}</td>
                                    <td>{{ $deposit->note ?: '—' }}</td>
                                    <td>{{ $deposit->user?->name ?: '—' }}</td>
                                    <td class="num"><strong>{{ $money((string) $deposit->amount) }}</strong></td>
                                    @if ($canDeposit)
                                        <td class="text-end">
                                            <form method="POST" action="{{ route('cash.deposits.destroy', $deposit) }}" onsubmit="return confirm('Remove this bank deposit? The amount goes back into cash in shop.')">
                                                @csrf
                                                @method('DELETE')
                                                <button class="btn btn-sm btn-outline-danger" type="submit" title="Remove deposit"><i class="bi bi-trash"></i></button>
                                            </form>
                                        </td>
                                    @endif
                                </tr>
                            @empty
                                <tr><td colspan="{{ $canDeposit ? 7 : 6 }}" class="sales-empty">No cash deposited in the bank yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="mt-3">{{ $deposits->links() }}</div>
        </div>
    </div>
@endsection
