@extends('layouts.app')

@section('title', $enrollment->number)

@php
    $total = $enrollment->installments->count();
    $remaining = $total - $paidCount;
    $open = $enrollment->status === 'active';
    $fixed = $enrollment->scheme?->installment_mode === 'fixed';
@endphp

@section('content')
    @php
        $daysLeft = $open && $nextInstallment ? (int) now()->startOfDay()->diffInDays($nextInstallment->due_on->copy()->startOfDay(), false) : null;
        $dueNote = match (true) {
            ! $open => 'Matured on '.$enrollment->matured_at?->timezone(config('app.timezone'))->format('d-m-Y'),
            $nextInstallment === null => 'Every month paid · ready to mature',
            $daysLeft > 1 => 'Month '.$nextMonth.' due '.$nextInstallment->due_on->format('d-m-Y').' · in '.$daysLeft.' days',
            $daysLeft === 1 => 'Month '.$nextMonth.' due tomorrow',
            $daysLeft === 0 => 'Month '.$nextMonth.' due today',
            default => 'Month '.$nextMonth.' is '.abs($daysLeft).' '.(abs($daysLeft) === 1 ? 'day' : 'days').' late',
        };
        $dueTone = $daysLeft !== null ? ($daysLeft < 0 ? 'is-late' : ($daysLeft <= 1 ? 'is-soon' : '')) : '';
        $statusClass = ! $open ? 'is-matured' : ($nextInstallment ? 'is-active' : 'is-ready');
        $statusLabel = ! $open ? 'Matured' : ($nextInstallment ? 'Paying' : 'Ready to mature');
        $lastPaid = $enrollment->installments->whereNotNull('paid_at')->last()?->paid_at?->timezone(config('app.timezone'))->format('d-m-Y');
        $steps = [
            ['Joined', $enrollment->started_on?->format('d-m-Y'), 'done'],
            ['Paying '.$paidCount.' of '.$total, $lastPaid, $paidCount > 0 ? 'done' : 'next'],
            ['Every month paid', $nextInstallment === null ? $lastPaid : null, $nextInstallment === null ? 'done' : ($paidCount > 0 ? 'next' : '')],
            ['Matured', $enrollment->matured_at?->timezone(config('app.timezone'))->format('d-m-Y'), $open ? ($nextInstallment === null ? 'next' : '') : 'done'],
        ];
        $gets = $enrollment->status === 'matured' ? (string) $enrollment->maturity_amount : ($closing ?? $maturity);
    @endphp
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 no-print">
        @if ($enrollment->scheme)
            <a href="{{ route('schemes.show', $enrollment->scheme) }}"><i class="bi bi-arrow-left"></i> {{ $enrollment->scheme->name }}</a>
        @else
            <a href="{{ route('schemes.index') }}"><i class="bi bi-arrow-left"></i> All schemes</a>
        @endif
        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-outline-secondary" href="{{ $shareUrl }}" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i> Send to customer</a>
            <button class="btn btn-outline-primary" type="button" onclick="window.print()"><i class="bi bi-printer"></i> Print passbook</button>
            @can('create', App\Models\Sale::class)
                @if ($enrollment->customer)
                    <a class="btn {{ $enrollment->status === 'matured' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('sales.create', ['customer' => $enrollment->customer->uuid]) }}"><i class="bi bi-receipt"></i> Make the bill</a>
                @endif
            @endcan
            @can('update', $enrollment)
                @if ($open && $paidCount === 0)
                    <form method="POST" action="{{ route('enrollments.destroy', $enrollment) }}" onsubmit="return confirm(@js('Remove '.($enrollment->customer?->name ?? 'this member').' from this scheme? Passbook '.$enrollment->number.' will be deleted.'));">
                        @csrf
                        @method('DELETE')
                        <button class="btn btn-outline-danger" type="submit"><i class="bi bi-trash"></i> Remove member</button>
                    </form>
                @endif
            @endcan
        </div>
    </div>

    <div class="card order-panel mb-3 no-print">
        <div class="card-body">
            <div class="order-panel-head">
                <div>
                    <div class="stat-label">Passbook {{ $enrollment->number }} · {{ $enrollment->scheme?->name }}</div>
                    <div class="order-panel-title">
                        {{ $enrollment->customer?->name }}
                        <span class="order-status {{ $statusClass }}">{{ $statusLabel }}</span>
                    </div>
                    <div class="text-secondary small">{{ $enrollment->customer?->mobile ?: 'Mobile not recorded' }} · started {{ $enrollment->started_on?->format('d-m-Y') }} · {{ $total }} months @if ($fixed) · {{ $money((string) $enrollment->scheme->monthly_amount) }} each month @endif</div>
                </div>
                <div class="order-due {{ $dueTone }}"><i class="bi bi-calendar-event"></i> {{ $dueNote }}</div>
            </div>
            <ol class="order-steps">
                @foreach ($steps as [$label, $date, $state])
                    <li class="{{ $state ? 'is-'.$state : '' }}">
                        <span class="order-step-dot"></span>
                        <strong>{{ $label }}</strong>
                        <small>{{ $date ?? ($state === 'next' ? 'Next' : '—') }}</small>
                    </li>
                @endforeach
            </ol>
            <div class="customer-stats mb-0">
                <div class="customer-stat"><div class="stat-label">Collected · {{ $paidCount }} of {{ $total }}</div><div>{{ $money($collected) }}</div></div>
                <div class="customer-stat"><div class="stat-label">Still to pay</div><div>{{ $remaining }} {{ $remaining === 1 ? 'month' : 'months' }}@if ($fixed && $remaining > 0) · {{ $money(number_format($remaining * (float) $enrollment->scheme->monthly_amount, 2, '.', '')) }}@endif</div></div>
                <div class="customer-stat is-due"><div class="stat-label">{{ $open ? 'Customer gets at the end' : 'Credited to customer' }}</div><div>{{ $gets !== null ? $money($gets) : 'After every month is paid' }}</div></div>
            </div>
        </div>
    </div>

    @if ($open && $nextInstallment)
        @can('create', App\Models\GoldScheme::class)
            <form class="card due-pay mb-3 no-print" method="POST" action="{{ route('enrollments.installments.store', $enrollment) }}">
                @csrf
                <div class="card-body">
                    <div class="due-pay-head">
                        <div>
                            <div class="stat-label">Collect month {{ $nextMonth }} of {{ $total }}</div>
                            <div class="text-secondary small">Due {{ $nextInstallment->due_on->format('d-m-Y') }}@if ($fixed) · this scheme collects {{ $money((string) $enrollment->scheme->monthly_amount) }} each month @endif</div>
                        </div>
                        @if ($fixed)
                            <div class="due-pay-amount">{{ $money((string) $enrollment->scheme->monthly_amount) }}</div>
                        @endif
                    </div>
                    <div class="due-pay-row">
                        <div>
                            <label class="form-label" for="paid-on">Paid on</label>
                            <input class="form-control @error('paid_on') is-invalid @enderror" id="paid-on" name="paid_on" type="date" value="{{ old('paid_on', now()->toDateString()) }}" min="{{ $enrollment->started_on?->toDateString() }}" max="{{ now()->toDateString() }}">
                            @error('paid_on')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div>
                            <label class="form-label" for="amount">Amount ₹</label>
                            <input class="form-control @error('amount') is-invalid @enderror" id="amount" name="amount" value="{{ old('amount', $fixed ? $enrollment->scheme?->monthly_amount : null) }}" inputmode="decimal" placeholder="Amount" @readonly($fixed) required>
                            @error('amount')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div>
                            <label class="form-label" for="method">Paid by</label>
                            <select class="form-select" id="method" name="method">
                                @foreach ($methods as $method)
                                    <option value="{{ $method->value }}" @selected(old('method') === $method->value)>{{ $method->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="form-label" for="reference">Reference</label>
                            <input class="form-control" id="reference" name="reference" value="{{ old('reference') }}" maxlength="80" placeholder="UPI ref, cheque no.">
                        </div>
                        <button class="btn btn-primary" type="submit"><i class="bi bi-cash-coin"></i> Save installment</button>
                    </div>
                </div>
            </form>
        @endcan
    @endif

    @if ($open && ! $nextInstallment)
        @can('update', $enrollment)
            <form class="card due-pay mb-3 no-print" method="POST" action="{{ route('enrollments.mature', $enrollment) }}">
                @csrf
                <div class="card-body">
                    <div class="due-pay-head mb-0">
                        <div>
                            <div class="stat-label">Every month is paid</div>
                            <div class="text-secondary small">Maturing credits this amount to the customer’s account. Then use Make the bill to take jewellery against that credit.</div>
                        </div>
                        <div class="d-flex align-items-center gap-3">
                            <div class="due-pay-amount">{{ $money($closing ?? $collected) }}</div>
                            <button class="btn btn-primary" type="submit"><i class="bi bi-check2-circle"></i> Mature scheme</button>
                        </div>
                    </div>
                    @error('scheme')
                        <div class="text-danger small mt-2">{{ $message }}</div>
                    @enderror
                </div>
            </form>
        @endcan
    @endif

    @if ($enrollment->status === 'matured' && $enrollment->customer)
        @can('create', App\Models\Sale::class)
            <div class="card due-pay mb-3 no-print">
                <div class="card-body">
                    <div class="due-pay-head mb-0">
                        <div>
                            <div class="stat-label">Credit is on the customer’s account</div>
                            <div class="text-secondary small">Open a bill for {{ $enrollment->customer->name }}. Scheme maturity credit can be used on that bill.</div>
                        </div>
                        <a class="btn btn-primary" href="{{ route('sales.create', ['customer' => $enrollment->customer->uuid]) }}"><i class="bi bi-receipt"></i> Make the bill</a>
                    </div>
                </div>
            </div>
        @endcan
    @endif

    @can('create', App\Models\GoldScheme::class)
        <div class="card mb-3 no-print">
            <div class="card-header bg-white">Months <span class="text-secondary small">· save each month on its own row</span></div>
            @if ($errors->any())
                <div class="card-body pb-0">
                    <div class="alert alert-danger py-2 mb-2">
                        @foreach ($errors->all() as $message)
                            <div>{{ $message }}</div>
                        @endforeach
                    </div>
                </div>
            @endif
            {{-- Each row has its own form. The inputs in the row point at it with the form attribute, so saving one row leaves the others alone. --}}
            @foreach ($enrollment->installments as $row)
                <form id="row-{{ $row->id }}" method="POST" action="{{ route('enrollments.installments.row', [$enrollment, $row]) }}">
                    @csrf
                    @method('PUT')
                </form>
                @if ($open && $row->paid_at !== null)
                    <form id="reverse-{{ $row->id }}" method="POST" action="{{ route('enrollments.installments.reverse', [$enrollment, $row]) }}" onsubmit="return confirm('Reverse the payment for month {{ $loop->iteration }}? Its receipt is removed and the month is due again.');">
                        @csrf
                        @method('DELETE')
                    </form>
                @endif
            @endforeach
            <div class="table-responsive">
                <table class="table mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>Month</th>
                            <th>Due</th>
                            <th class="num">Amount ₹</th>
                            <th>Paid on</th>
                            <th>Paid by</th>
                            <th>Reference</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($enrollment->installments as $row)
                            @php
                                $paid = $row->paid_at !== null;
                                // Months are paid in order: a paid month can be corrected, only the oldest unpaid month can be recorded.
                                $waiting = ! $paid && $row->id !== $nextInstallment?->id;
                                $editable = $paid || ($open && ! $waiting);
                                $amountEditable = $editable && $open && ! $fixed;
                                $payment = $row->payment;
                                $formId = 'row-'.$row->id;
                            @endphp
                            <tr id="month-{{ $row->id }}">
                                <td>{{ $loop->iteration }}</td>
                                <td class="text-nowrap">{{ $row->due_on->format('d-m-Y') }}</td>
                                <td class="num">
                                    @if ($amountEditable)
                                        <input class="form-control form-control-sm text-end" style="min-width: 7rem" name="amount" form="{{ $formId }}" value="{{ $paid ? number_format((float) $row->amount, 2, '.', '') : '' }}" inputmode="decimal" placeholder="Amount" aria-label="Amount for month {{ $loop->iteration }}" required>
                                    @else
                                        {{ $paid || $fixed ? $money((string) $row->amount) : '—' }}
                                        @if ($editable)
                                            <input type="hidden" name="amount" form="{{ $formId }}" value="{{ number_format((float) ($paid ? $row->amount : $enrollment->scheme?->monthly_amount), 2, '.', '') }}">
                                        @endif
                                    @endif
                                </td>
                                <td>
                                    <input class="form-control form-control-sm" type="date" name="paid_on" form="{{ $formId }}" value="{{ $paid ? $row->paid_at->timezone(config('app.timezone'))->format('Y-m-d') : now()->toDateString() }}" min="{{ $enrollment->started_on?->toDateString() }}" max="{{ now()->toDateString() }}" aria-label="Paid on for month {{ $loop->iteration }}" @disabled(! $editable) required>
                                </td>
                                <td>
                                    <select class="form-select form-select-sm" name="method" form="{{ $formId }}" aria-label="Paid by for month {{ $loop->iteration }}" @disabled(! $editable)>
                                        @foreach ($methods as $method)
                                            <option value="{{ $method->value }}" @selected(($payment?->method?->value ?? 'cash') === $method->value)>{{ $method->label() }}</option>
                                        @endforeach
                                    </select>
                                </td>
                                <td>
                                    <input class="form-control form-control-sm" name="reference" form="{{ $formId }}" value="{{ $payment?->reference }}" maxlength="80" placeholder="UPI ref, cheque no." aria-label="Reference for month {{ $loop->iteration }}" @disabled(! $editable)>
                                </td>
                                <td class="text-end text-nowrap">
                                    @if ($editable)
                                        <button class="btn btn-sm {{ $paid ? 'btn-outline-primary' : 'btn-primary' }}" type="submit" form="{{ $formId }}">
                                            <i class="bi bi-check-lg"></i> {{ $paid ? 'Save row' : 'Record payment' }}
                                        </button>
                                        @if ($paid && $open)
                                            <button class="btn btn-sm btn-outline-danger" type="submit" form="reverse-{{ $row->id }}">
                                                <i class="bi bi-arrow-counterclockwise"></i> Reverse
                                            </button>
                                        @endif
                                    @elseif ($waiting && $open)
                                        <span class="small text-secondary"><i class="bi bi-lock"></i> Pay month {{ $nextMonth }} first</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="card-body small text-secondary">
                Months are paid in order: the next month opens when the one before it is paid. A paid month can have its date, paid by and reference corrected here; the receipt changes with it. The amount of a paid month can change only while the scheme is open, and only for a scheme with a changing monthly amount. A month paid by mistake can be reversed while the scheme is open: its receipt is removed and the month is due again. A member added by mistake can be removed once no month is paid.
            </div>
        </div>
    @endcan

    <article class="invoice-sheet">
        @include('commerce.partials.shop-document-head', ['kicker' => 'Scheme passbook'])
        <table class="invoice-parties">
            <tbody>
                <tr>
                    <th>Customer</th>
                    <th>Scheme</th>
                </tr>
                <tr>
                    <td>
                        <strong>{{ $enrollment->customer?->name }}</strong>
                        <div>{{ $enrollment->customer?->mobile ?: 'Mobile not recorded' }}</div>
                    </td>
                    <td>
                        <div><span>Number</span><strong>{{ $enrollment->number }}</strong></div>
                        <div><span>Scheme</span><strong>{{ $enrollment->scheme?->name }}</strong></div>
                        <div><span>Started</span>{{ $enrollment->started_on?->format('d-m-Y') }}</div>
                        <div><span>Status</span>{{ $open ? 'Open' : 'Matured' }}</div>
                    </td>
                </tr>
            </tbody>
        </table>
        <table class="invoice-table">
            <thead>
                <tr>
                    <th>Month</th>
                    <th>Due</th>
                    <th class="num">Amount</th>
                    <th>Paid on</th>
                    <th>Paid by</th>
                    <th>Reference</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($enrollment->installments as $installment)
                    <tr>
                        <td>{{ $loop->iteration }}</td>
                        <td>{{ $installment->due_on->format('d-m-Y') }}</td>
                        <td class="num">{{ $installment->paid_at || $fixed ? $money((string) $installment->amount) : '—' }}</td>
                        <td>{{ $installment->paid_at ? $installment->paid_at->timezone(config('app.timezone'))->format('d-m-Y') : 'Due' }}</td>
                        <td>{{ $installment->payment?->method?->label() ?? '—' }}</td>
                        <td>{{ $installment->payment?->reference ?: '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <div class="invoice-bottom">
            <div class="invoice-words">
                <div class="invoice-kicker">Customer gets</div>
                <p>{{ $getsWords ?? 'The closing amount is known after every month is paid.' }}</p>
                <div>{{ $enrollment->scheme?->duration_months }} months @if ($enrollment->scheme?->monthly_amount !== null) · {{ $money((string) $enrollment->scheme->monthly_amount) }} each month @endif</div>
            </div>
            <table class="invoice-totals">
                <tr><td>Customer pays</td><td>{{ $payable !== null ? $money($payable) : 'Each month' }}</td></tr>
                <tr><td>Paid</td><td>{{ $paidCount }} of {{ $total }}</td></tr>
                <tr><td>Collected</td><td>{{ $money($collected) }}</td></tr>
                <tr class="invoice-grand">
                    <td>Customer gets</td>
                    <td>{{ $gets !== null ? $money($gets) : 'At the end' }}</td>
                </tr>
            </table>
        </div>
        <footer class="invoice-foot">
            <div class="invoice-terms">
                <p>This passbook is for the customer. The maturity amount is credited only when every month is paid, and it can be used on a bill.</p>
                @if ($footer !== '')
                    <p class="thanks">{{ $footer }}</p>
                @endif
            </div>
            <div class="invoice-sign">
                <div>For {{ $company->displayName() }}</div>
                <img src="{{ $company->brandSignatureUrl() }}" alt="Authorised signature">
                <span>Authorised signatory</span>
            </div>
        </footer>
    </article>
@endsection
