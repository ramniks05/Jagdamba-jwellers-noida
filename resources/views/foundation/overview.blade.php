@extends('layouts.app')

@section('title', 'Dashboard')

@section('content')
    @php
        $hour = (int) $now->format('G');
        $greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
        $salesLink = fn (string $from, string $to) => route('sales.index', ['from' => $from, 'to' => $to]);
        $trendMax = max(1, (float) $trend->max('amount'));
        $receivedMax = $received ? max(1, (float) $received['methods']->max('amount')) : 1;
        $categoryMax = max(1, (float) $topCategories->max('amount'));
        $work = collect();
        foreach ($orders['rows'] ?? [] as $order) {
            $work->push(['kind' => 'Order', 'icon' => 'bi-journal-bookmark', 'url' => route('orders.show', $order), 'who' => $order->customer?->name, 'what' => $order->description, 'date' => $order->due_on, 'ready' => $order->status === 'ready', 'status' => $order->statusLabel()]);
        }
        foreach ($repairs['rows'] ?? [] as $repair) {
            $work->push(['kind' => 'Repair', 'icon' => 'bi-tools', 'url' => route('repairs.show', $repair), 'who' => $repair->customer?->name, 'what' => $repair->description, 'date' => $repair->expected_on, 'ready' => $repair->status === 'ready', 'status' => $repair->statusLabel()]);
        }
        $work = $work->sortBy(fn (array $row) => $row['date']?->toDateString() ?? '9999-12-31')->take(6)->values();
    @endphp

    <section class="dash-hero">
        <div class="dash-hero-top">
            <div>
                <div class="dash-hello">{{ $greeting }}, {{ auth()->user()->name }}</div>
                <h1 class="dash-shop">{{ $company->displayName() }}</h1>
                <div class="dash-meta">
                    <span><i class="bi bi-calendar3"></i> {{ $now->format('l, d M Y') }}</span>
                    <span><i class="bi bi-person-badge"></i> {{ auth()->user()->roles->pluck('name')->join(', ') ?: 'No role assigned' }}</span>
                    <span><i class="bi bi-journal-text"></i> {{ $year->name ?? 'Financial year not opened' }}</span>
                </div>
            </div>
            <div class="dash-hero-actions">
                @if ($currentBranch)
                    <button class="dash-chip" type="button" data-bs-toggle="modal" data-bs-target="#branch-modal"><i class="bi bi-geo-alt"></i> {{ $currentBranch->name }}</button>
                @endif
                @can('create', App\Models\Sale::class)
                    <a class="btn dash-new-bill" href="{{ route('sales.create') }}"><i class="bi bi-plus-lg"></i> New bill</a>
                @endcan
            </div>
        </div>
        <nav class="dash-periods" aria-label="Period">
            @foreach ($periods as $key => $label)
                <a class="{{ $period === $key ? 'is-active' : '' }}" href="{{ route('overview', $key === 'today' ? [] : ['period' => $key]) }}">{{ $label }}</a>
            @endforeach
        </nav>
    </section>

    @if ($can['rates'])
        <section class="dash-rates">
            <div class="dash-rates-title"><i class="bi bi-graph-up-arrow"></i> Today's rates</div>
            @forelse ($rateGroups as $metal => $rates)
                @php($headline = $rates->first())
                <button class="dash-rate" type="button" data-bs-toggle="modal" data-bs-target="#rate-modal-{{ $loop->index }}">
                    <span>{{ $metal }} <small>{{ $headline->purity?->name }}</small></span>
                    <strong>{{ $money((string) $headline->rate_per_gram) }}</strong>
                    <em>{{ $headline->effective_at?->timezone($timezone)->isToday() ? 'Today' : $headline->effective_at?->timezone($timezone)->format('d M') }}</em>
                </button>
            @empty
                <span class="text-secondary small">No rate saved yet.</span>
            @endforelse
            <a class="report-link ms-auto" href="{{ route('rates.index') }}"><i class="bi bi-pencil"></i> Change rates</a>
        </section>
    @endif

    @if ($sales)
        <div class="dash-kpis">
            <a class="dash-kpi is-maroon" href="{{ $salesLink($from, $today) }}">
                <span class="dash-kpi-icon"><i class="bi bi-receipt"></i></span>
                <span class="dash-kpi-label">Sales {{ $periodWord }}</span>
                <strong>{{ $money($sales['amount']) }}</strong>
                <span class="dash-kpi-foot">
                    {{ $sales['bills'] }} {{ $sales['bills'] === 1 ? 'bill' : 'bills' }}
                    @if ($sales['bills'] > 0) · Avg {{ $money($sales['average']) }} @endif
                    @if ($salesChange !== null)
                        <span class="dash-change {{ $salesChange >= 0 ? 'is-up' : 'is-down' }}"><i class="bi {{ $salesChange >= 0 ? 'bi-arrow-up-right' : 'bi-arrow-down-right' }}"></i> {{ abs($salesChange) }}%</span>
                    @endif
                </span>
            </a>
            <div class="dash-kpi is-green">
                <span class="dash-kpi-icon"><i class="bi bi-graph-up"></i></span>
                <span class="dash-kpi-label">Net sell {{ $periodWord }}</span>
                <strong>{{ $money($netSell['net']) }}</strong>
                <span class="dash-kpi-lines">
                    <span>Bills {{ $money($netSell['bills']) }}</span>
                    <span>Old gold paid {{ $money($netSell['old_gold_paid']) }}</span>
                    <span>Credit used {{ $money($netSell['credit_used']) }}</span>
                    @if ((float) $netSell['old_gold_cash_in'] > 0)
                        <span>Old gold recovered {{ $money($netSell['old_gold_cash_in']) }}</span>
                    @endif
                </span>
            </div>
            <div class="dash-kpi is-blue">
                <span class="dash-kpi-icon"><i class="bi bi-wallet2"></i></span>
                <span class="dash-kpi-label">Money received</span>
                <strong>{{ $money($received['total']) }}</strong>
                <span class="dash-kpi-lines">
                    @forelse ($received['methods'] as $method)
                        <span class="dash-mix"><em>{{ $method['label'] }}</em><i style="width: {{ round((float) $method['amount'] * 100 / $receivedMax) }}%"></i><b>{{ $money($method['amount']) }}</b></span>
                    @empty
                        <span>No payment received {{ $periodWord }}.</span>
                    @endforelse
                </span>
            </div>
            @if ($cashOut)
                <div class="dash-kpi is-amber">
                    <span class="dash-kpi-icon"><i class="bi bi-cash-stack"></i></span>
                    <span class="dash-kpi-label">Cash out {{ $periodWord }}</span>
                    <strong>{{ $money($cashOut['total']) }}</strong>
                    <span class="dash-kpi-lines">
                        @if ($can['purchase'])<span>Purchases {{ $money($cashOut['purchases']) }}</span>@endif
                        <span>Old gold {{ $money($cashOut['old_gold']) }}</span>
                        @if ((float) $cashOut['girvi'] > 0)<span>Girvi {{ $money($cashOut['girvi']) }}</span>@endif
                    </span>
                </div>
            @endif
            @if ($cash)
                <a class="dash-kpi {{ (float) $cash['total']['balance'] < 0 ? 'is-amber' : 'is-green' }}" href="{{ route('cash.index') }}">
                    <span class="dash-kpi-icon"><i class="bi bi-safe2"></i></span>
                    <span class="dash-kpi-label">Cash in shop now</span>
                    <strong>{{ $money($cash['total']['balance']) }}</strong>
                    <span class="dash-kpi-lines">
                        <span>Cash taken {{ $periodWord }} {{ $money($cash['period']['in']) }}</span>
                        <span>Cash paid out {{ $money($cash['period']['out']) }}</span>
                        <span>Put in bank {{ $money($cash['period']['deposited']) }}</span>
                    </span>
                </a>
            @endif
        </div>

        <div class="row g-3 mb-3">
            <div class="col-xl-8">
                <section class="dash-panel h-100">
                    <header class="dash-panel-head">
                        <h2><i class="bi bi-bar-chart"></i> Sales {{ $trendMonthly ? 'by month' : 'by day' }}</h2>
                        <span class="text-secondary small">{{ $trend->first()['hint'] ?? '' }} – {{ $trend->last()['hint'] ?? '' }} · {{ $money((string) $trend->sum('amount')) }}</span>
                    </header>
                    <div class="dash-chart">
                        @foreach ($trend as $bar)
                            <a class="dash-bar {{ $bar['to'] === $today ? 'is-today' : '' }}" href="{{ $salesLink($bar['from'], $bar['to']) }}" title="{{ $bar['hint'] }}: {{ $money((string) $bar['amount']) }} · {{ $bar['bills'] }} {{ $bar['bills'] === 1 ? 'bill' : 'bills' }}">
                                <span class="dash-bar-fill" style="height: {{ $bar['amount'] > 0 ? max(3, round($bar['amount'] * 100 / $trendMax)) : 0 }}%"></span>
                                <span class="dash-bar-label">{{ $bar['label'] }}</span>
                            </a>
                        @endforeach
                    </div>
                    <div class="dash-chart-foot">
                        <span>Best {{ $trendMonthly ? 'month' : 'day' }}: <strong>{{ $money((string) $trend->max('amount')) }}</strong></span>
                        <span>Tap a bar to see its bills</span>
                    </div>
                </section>
            </div>
            <div class="col-xl-4">
                <section class="dash-panel h-100">
                    <header class="dash-panel-head">
                        <h2><i class="bi bi-gem"></i> Sold {{ $periodWord }}</h2>
                        @if ($can['reports'])<a class="dash-more" href="{{ route('reports.sales', ['from' => $from, 'to' => $today]) }}">Report <i class="bi bi-arrow-right"></i></a>@endif
                    </header>
                    <div class="dash-metal-sold">
                        @forelse ($metalSold as $row)
                            <div><span>{{ $row['metal'] }}</span><strong>{{ $weight($row['grams']) }}</strong><em>{{ $row['pieces'] }} {{ $row['pieces'] === 1 ? 'pc' : 'pcs' }}</em></div>
                        @empty
                            <p class="text-secondary small mb-0">Nothing sold {{ $periodWord }}.</p>
                        @endforelse
                    </div>
                    @if ($topCategories->isNotEmpty())
                        <div class="dash-sub">Top categories</div>
                        @foreach ($topCategories as $row)
                            <div class="dash-rank">
                                <div class="dash-rank-line"><span>{{ $row['name'] }}</span><strong>{{ $money($row['amount']) }}</strong></div>
                                <div class="dash-rank-bar"><i style="width: {{ round((float) $row['amount'] * 100 / $categoryMax) }}%"></i></div>
                                <div class="dash-rank-note">{{ $row['pieces'] }} {{ $row['pieces'] === 1 ? 'pc' : 'pcs' }} · {{ $weight($row['grams']) }}</div>
                            </div>
                        @endforeach
                    @endif
                    @if ($sales['not_sent'] > 0)
                        <a class="dash-alert" href="{{ route('sales.index', ['from' => $from, 'to' => $today, 'whatsapp' => 'not-sent']) }}">
                            <i class="bi bi-whatsapp"></i> {{ $sales['not_sent'] }} {{ $sales['not_sent'] === 1 ? 'bill' : 'bills' }} not sent on WhatsApp <i class="bi bi-arrow-right ms-auto"></i>
                        </a>
                    @endif
                </section>
            </div>
        </div>
    @endif

    <div class="row g-3 mb-3">
        @if ($stock)
            <div class="col-lg-6 col-xl-4">
                <section class="dash-panel h-100">
                    <header class="dash-panel-head">
                        <h2><i class="bi bi-box-seam"></i> Stock in shop</h2>
                        <a class="dash-more" href="{{ route('items.index') }}">Pieces <i class="bi bi-arrow-right"></i></a>
                    </header>
                    <div class="dash-big">
                        <strong>{{ $stock['pieces'] }}</strong> <span>pieces · Net {{ $weight($stock['grams']) }}</span>
                    </div>
                    <div class="dash-list">
                        @forelse ($stock['metals'] as $row)
                            <a href="{{ route('items.index', array_filter(['metal' => $row['metal_uuid'], 'purity' => $row['purity_uuid']])) }}">
                                <span>{{ $row['metal'] }} {{ $row['purity'] }}</span>
                                <em>{{ $row['pieces'] }} pcs</em>
                                <strong>{{ $weight($row['grams']) }}</strong>
                            </a>
                        @empty
                            <p class="text-secondary small mb-0">No piece in stock.</p>
                        @endforelse
                    </div>
                    @if ($stock['categories']->isNotEmpty())
                        <div class="dash-sub">By category</div>
                        <div class="dash-tags">
                            @foreach ($stock['categories'] as $row)
                                <a href="{{ route('items.index', ['category' => $row['uuid'] ?? 'none']) }}">{{ $row['name'] }} <b>{{ $row['in_stock'] }}</b></a>
                            @endforeach
                        </div>
                    @endif
                </section>
            </div>
        @endif

        @if ($oldGold || $girvi || $purchases)
            <div class="col-lg-6 col-xl-4">
                <section class="dash-panel h-100">
                    <header class="dash-panel-head">
                        <h2><i class="bi bi-arrow-repeat"></i> Old gold, girvi and purchase</h2>
                    </header>
                    @if ($oldGold)
                        <a class="dash-tile" href="{{ route('old-gold.index') }}">
                            <span class="dash-tile-icon is-amber"><i class="bi bi-arrow-repeat"></i></span>
                            <span class="dash-tile-body">
                                <span>Old gold taken {{ $periodWord }}</span>
                                <strong>{{ $weight($oldGold['grams']) }}</strong>
                                <em>{{ $oldGold['count'] }} {{ $oldGold['count'] === 1 ? 'exchange' : 'exchanges' }} · {{ $money($oldGold['value']) }}</em>
                            </span>
                        </a>
                        @if ($oldGoldStock->isNotEmpty())
                            <div class="dash-tags mb-2">
                                @foreach ($oldGoldStock as $row)
                                    <span title="{{ $row['metal']->name }} {{ $row['purity']->name }} old gold in stock">{{ $row['metal']->name }} {{ $row['purity']->name }} <b>{{ $weight($row['free']) }}</b></span>
                                @endforeach
                            </div>
                        @endif
                    @endif
                    @if ($girvi)
                        <a class="dash-tile" href="{{ route('girvi.index') }}">
                            <span class="dash-tile-icon is-blue"><i class="bi bi-safe"></i></span>
                            <span class="dash-tile-body">
                                <span>Open girvi</span>
                                <strong>{{ $money($girvi['principal']) }}</strong>
                                <em>{{ $girvi['count'] }} {{ $girvi['count'] === 1 ? 'pledge' : 'pledges' }} · {{ $weight($girvi['grams']) }} held</em>
                            </span>
                        </a>
                    @endif
                    @if ($purchases)
                        <a class="dash-tile" href="{{ route('purchases.index') }}">
                            <span class="dash-tile-icon is-green"><i class="bi bi-truck"></i></span>
                            <span class="dash-tile-body">
                                <span>Purchases {{ $periodWord }}</span>
                                <strong>{{ $money($purchases['amount']) }}</strong>
                                <em>{{ $purchases['count'] }} {{ $purchases['count'] === 1 ? 'purchase' : 'purchases' }}</em>
                            </span>
                        </a>
                    @endif
                </section>
            </div>
        @endif

        @if ($collect || $pay)
            <div class="col-lg-12 col-xl-4">
                <section class="dash-panel h-100">
                    <header class="dash-panel-head">
                        <h2><i class="bi bi-wallet2"></i> Money outside</h2>
                    </header>
                    @if ($collect)
                        <a class="dash-money is-collect" href="{{ $can['reports'] ? route('reports.outstanding') : route('customers.index') }}">
                            <span>To collect from customers</span>
                            <strong>{{ $money($collect['total']) }}</strong>
                            <em>{{ $collect['count'] }} {{ $collect['count'] === 1 ? 'customer' : 'customers' }}</em>
                        </a>
                        <div class="dash-list">
                            @foreach ($collect['rows'] as $row)
                                <a href="{{ route('customers.show', $row['party']) }}" title="{{ $row['party']->mobile }}"><span>{{ $row['party']->name }}</span><em></em><strong>{{ $money($row['amount']) }}</strong></a>
                            @endforeach
                        </div>
                    @endif
                    @if ($pay)
                        <a class="dash-money is-pay mt-2" href="{{ $can['reports'] ? route('reports.suppliers') : route('suppliers.index') }}">
                            <span>To pay suppliers</span>
                            <strong>{{ $money($pay['total']) }}</strong>
                            <em>{{ $pay['count'] }} {{ $pay['count'] === 1 ? 'supplier' : 'suppliers' }}</em>
                        </a>
                        <div class="dash-list">
                            @foreach ($pay['rows']->take(3) as $row)
                                <a href="{{ route('suppliers.show', $row['party']) }}"><span>{{ $row['party']->name }}</span><em></em><strong>{{ $money($row['amount']) }}</strong></a>
                            @endforeach
                        </div>
                    @endif
                </section>
            </div>
        @endif
    </div>

    <div class="row g-3 mb-3">
        @if ($orders || $repairs || $installments)
            <div class="col-xl-6">
                <section class="dash-panel h-100">
                    <header class="dash-panel-head">
                        <h2><i class="bi bi-hourglass-split"></i> Work in the shop</h2>
                    </header>
                    <div class="dash-work-tiles">
                        @if ($orders)
                            <a href="{{ route('orders.index') }}">
                                <span><i class="bi bi-journal-bookmark"></i> Orders</span>
                                <strong>{{ $orders['open'] }}</strong>
                                <em>{{ $orders['ready'] }} ready @if ($orders['late']) · <b class="is-late">{{ $orders['late'] }} late</b>@endif</em>
                            </a>
                        @endif
                        @if ($repairs)
                            <a href="{{ route('repairs.index') }}">
                                <span><i class="bi bi-tools"></i> Repairs</span>
                                <strong>{{ $repairs['open'] }}</strong>
                                <em>{{ $repairs['ready'] }} ready @if ($repairs['late']) · <b class="is-late">{{ $repairs['late'] }} late</b>@endif</em>
                            </a>
                        @endif
                        @if ($installments)
                            <a href="{{ route('schemes.index') }}">
                                <span><i class="bi bi-piggy-bank"></i> Schemes</span>
                                <strong>{{ $installments['count'] }}</strong>
                                <em>{{ $installments['count'] === 1 ? 'installment' : 'installments' }} due · {{ $schemeMembers }} members</em>
                            </a>
                        @endif
                    </div>
                    <div class="dash-sub">Coming up</div>
                    <div class="dash-list">
                        @forelse ($work as $row)
                            <a href="{{ $row['url'] }}">
                                <span><i class="bi {{ $row['icon'] }} me-1"></i>{{ $row['who'] ?? $row['kind'] }} <small class="text-secondary">· {{ \Illuminate\Support\Str::limit((string) $row['what'], 28) }}</small></span>
                                <em class="{{ $row['ready'] ? 'is-ready' : ($row['date'] && $row['date']->toDateString() < $today ? 'is-late' : '') }}">{{ $row['ready'] ? $row['status'] : ($row['date']?->format('d M') ?? 'No date') }}</em>
                                <strong></strong>
                            </a>
                        @empty
                            <p class="text-secondary small mb-0">No order or repair is waiting.</p>
                        @endforelse
                        @foreach (($installments['rows'] ?? collect())->take(3) as $installment)
                            <a href="{{ route('enrollments.show', $installment->enrollment) }}">
                                <span><i class="bi bi-piggy-bank me-1"></i>{{ $installment->enrollment?->customer?->name }} <small class="text-secondary">· {{ $installment->enrollment?->scheme?->name }}</small></span>
                                <em class="{{ $installment->due_on->toDateString() < $today ? 'is-late' : '' }}">{{ $installment->due_on->format('d M') }}</em>
                                <strong>{{ $money((string) $installment->amount) }}</strong>
                            </a>
                        @endforeach
                    </div>
                </section>
            </div>
        @endif

        @if ($can['sales'])
            <div class="col-xl-6">
                <section class="dash-panel h-100">
                    <header class="dash-panel-head">
                        <h2><i class="bi bi-clock-history"></i> Latest bills</h2>
                        <a class="dash-more" href="{{ route('sales.index') }}">All bills <i class="bi bi-arrow-right"></i></a>
                    </header>
                    <div class="dash-list dash-bills">
                        @forelse ($recentBills as $bill)
                            @php($due = (float) $bill->balanceDue() > 0)
                            @php($sent = $bill->whatsappMessages->contains(fn ($message) => $message->status !== 'failed'))
                            <a href="{{ route('sales.show', $bill) }}">
                                <span>
                                    {{ $bill->customer?->name ?? 'Walk-in' }}
                                    <small class="d-block text-secondary">{{ $bill->number }} · {{ $bill->sold_at->timezone($timezone)->format('d M, h:i A') }}</small>
                                </span>
                                <em>
                                    <i class="bi bi-whatsapp {{ $sent ? 'text-success' : 'text-body-tertiary' }}" title="{{ $sent ? 'Sent on WhatsApp' : 'Not sent on WhatsApp' }}"></i>
                                    <span class="badge {{ $due ? 'text-bg-warning' : 'text-bg-success' }}">{{ $due ? 'Due' : 'Paid' }}</span>
                                </em>
                                <strong>{{ $money((string) $bill->total) }}</strong>
                            </a>
                        @empty
                            <p class="text-secondary small mb-0">No bill yet.</p>
                        @endforelse
                    </div>
                </section>
            </div>
        @endif
    </div>

    <div class="home-note">
        <span>Next bill {{ $invoicePreview ?: 'not ready' }}</span>
        <span>{{ $company->gstin ? 'GSTIN '.$company->gstin : 'GSTIN not set' }}</span>
    </div>

    <div class="modal fade" id="branch-modal" tabindex="-1" aria-labelledby="branch-modal-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title h5" id="branch-modal-title">Branches</h2>
                    <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    @forelse ($branches as $branch)
                        <div class="branch-line">
                            <div>
                                <strong>{{ $branch->name }}</strong>
                                @if ($branch->is_head_office)
                                    <span class="badge text-bg-warning">Head office</span>
                                @endif
                                <div class="small text-secondary">{{ $branch->code }} · {{ $branch->status->label() }}</div>
                            </div>
                            <div class="small">{{ collect([$branch->address_line1, $branch->city, $branch->phone])->filter()->implode(' · ') }}</div>
                        </div>
                    @empty
                        <p class="mb-0">No branch is set up.</p>
                    @endforelse
                </div>
            </div>
        </div>
    </div>

    @foreach ($rateGroups as $metal => $rates)
        <div class="modal fade" id="rate-modal-{{ $loop->index }}" tabindex="-1" aria-labelledby="rate-title-{{ $loop->index }}" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h2 class="modal-title h5" id="rate-title-{{ $loop->index }}">{{ $metal }} rates</h2>
                        <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body p-0">
                        <table class="table mb-0">
                            <thead>
                                <tr>
                                    <th>Purity</th>
                                    <th class="num">Rate / g</th>
                                    <th>Saved</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rates as $rate)
                                    <tr>
                                        <td>{{ $rate->purity?->name }}</td>
                                        <td class="num">{{ $money((string) $rate->rate_per_gram) }}</td>
                                        <td>{{ $rate->effective_at?->timezone($timezone)->format('d M Y, h:i A') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    @endforeach
@endsection
