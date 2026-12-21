@extends('layouts.app')

@section('title', 'Old gold stock')

@section('content')
    @php
        $sendForm = $errors->any() && old('form', 'send') === 'send';
        $meltForm = $errors->any() && old('form') === 'melt';
        $sendOld = fn (string $name, $default = null) => old('form', 'send') === 'send' ? old($name, $default) : $default;
        $meltOld = fn (string $name, $default = null) => old('form') === 'melt' ? old($name, $default) : $default;
    @endphp
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h1 class="page-title h3 mb-0">Exchange</h1>
        @can('create', App\Models\OldGoldExchange::class)
            <a class="btn btn-primary" href="{{ route('old-gold.create') }}"><i class="bi bi-plus-lg"></i> New exchange</a>
        @endcan
    </div>
    @include('commerce.old-gold.tabs', ['active' => 'stock'])

    <div class="card mb-3">
        <div class="card-body">
            <h2 class="h6 mb-1">In hand</h2>
            <p class="small text-secondary">Old gold bought from customers that is still with you. It comes in with every exchange. It goes out when you melt it, send it to a refiner, karigar or dealer, or sell a piece tagged from it. The old gold in hand also shows on Stock and purchase as old gold (cash purchase) and counts in its in hand.</p>
            <p class="small text-secondary">To sell an old piece as it is, add it on Pieces → Add piece and tick “From old gold”. Its weight stays here as “Tagged as pieces” and leaves when the piece is sold on a bill. A sale return or cancelled bill puts it back. Only the free weight can be melted or sent out. Money received from a dealer or refiner is saved as cash in on Overview.</p>
            @if ($balances->isEmpty())
                <p class="mb-0">No old gold in hand.</p>
            @else
                <div class="table-responsive">
                    <table class="table mb-0">
                        <thead>
                            <tr>
                                <th>Metal</th>
                                <th class="num">Gross</th>
                                <th class="num">Fine</th>
                                <th class="num">Tagged as pieces</th>
                                <th class="num">Free gross</th>
                                <th class="num">Cost</th>
                                <th class="num">Cost / fine g</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($balances as $row)
                                <tr>
                                    <td class="text-nowrap"><strong>{{ $row['metal']->name }} {{ $row['purity']->name }}</strong></td>
                                    <td class="num">{{ $weight($row['gross']) }}</td>
                                    <td class="num"><strong>{{ $weight($row['fine']) }}</strong></td>
                                    <td class="num">@if ((float) $row['tagged'] > 0)<a href="#tagged-pieces">{{ $weight($row['tagged']) }}</a>@else — @endif</td>
                                    <td class="num">{{ $weight($row['free']) }}</td>
                                    <td class="num">{{ $money($row['value']) }}</td>
                                    <td class="num">{{ (float) $row['fine'] > 0 ? $money(number_format((float) $row['value'] / (float) $row['fine'], 2, '.', '')) : '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    @if ($taggedPieces->isNotEmpty())
        <div class="card mb-3" id="tagged-pieces">
            <div class="card-body pb-0">
                <h2 class="h6 mb-1">Tagged as pieces</h2>
                <p class="small text-secondary">Pieces added with “From old gold” that are not sold yet. Their weight is still in old gold stock above. It leaves when the piece is sold on a bill, and shows in Movements as “Tagged piece sold on a bill”.</p>
            </div>
            <div class="table-responsive">
                <table class="table mb-0">
                    <thead>
                        <tr>
                            <th>Item code</th>
                            <th>Name</th>
                            <th>Metal</th>
                            <th class="num">Gross</th>
                            <th>Status</th>
                            <th>Tagged on</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($taggedPieces as $piece)
                            <tr>
                                <td><a href="{{ route('items.show', $piece) }}">{{ $piece->item_code }}</a></td>
                                <td>{{ $piece->name }}</td>
                                <td class="text-nowrap">{{ $piece->metalType?->name }} {{ $piece->purity?->name }}</td>
                                <td class="num">{{ $weight((string) $piece->gross_weight) }}</td>
                                <td>{{ $piece->status->label() }}</td>
                                <td class="text-nowrap">{{ $piece->created_at?->timezone(config('app.timezone'))->format('d-m-Y') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @can('create', App\Models\OldGoldExchange::class)
        @if ($meltable->isNotEmpty())
            <details class="card mb-3 old-gold-send" @if ($meltForm) open @endif>
                <summary class="card-body fw-semibold"><i class="bi bi-fire"></i> Melted / refined</summary>
                <div class="card-body pt-0">
                    <form method="POST" action="{{ route('old-gold.stock.melt') }}" autocomplete="off">
                        @csrf
                        <input type="hidden" name="form" value="melt">
                        <div class="row g-2">
                            <div class="col-md-4">
                                <label class="form-label" for="melt-purity">Old gold melted</label>
                                <select class="form-select old-gold-pick" id="melt-purity" name="purity_uuid" data-gross="melt-gross" data-fine="melt-fine" required>
                                    @foreach ($meltable as $row)
                                        <option value="{{ $row['purity']->uuid }}" data-metal="{{ $row['metal']->id }}" data-gross="{{ $row['free'] }}" data-fine="{{ $row['free_fine'] }}" @selected($meltOld('purity_uuid') === $row['purity']->uuid)>{{ $row['metal']->name }} {{ $row['purity']->name }} · {{ $weight($row['free']) }} free</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label" for="melt-gross">Gross out g</label>
                                <div class="input-group">
                                    <input class="form-control" id="melt-gross" name="gross_weight" value="{{ $meltOld('gross_weight') }}" inputmode="decimal" required>
                                    <button class="btn btn-outline-secondary old-gold-all" type="button" data-for="melt-purity">All</button>
                                </div>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label" for="melt-fine">Fine out g</label>
                                <input class="form-control" id="melt-fine" name="fine_weight" value="{{ $meltOld('fine_weight') }}" inputmode="decimal" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="melt-party">Refiner / melter</label>
                                <input class="form-control" id="melt-party" name="party" value="{{ $meltOld('party') }}" maxlength="120" placeholder="Name">
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label" for="melt-date">Date</label>
                                <input class="form-control" id="melt-date" name="moved_on" type="date" value="{{ $meltOld('moved_on', now()->toDateString()) }}" max="{{ now()->toDateString() }}" required>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label" for="melt-received-purity">Received purity</label>
                                <select class="form-select" id="melt-received-purity" name="received_purity_uuid" required>
                                    @foreach ($receivedPurities as $purity)
                                        <option value="{{ $purity->uuid }}" data-metal="{{ $purity->metal_type_id }}" @selected($meltOld('received_purity_uuid', $receivedPurities->firstWhere('code', '24K')?->uuid) === $purity->uuid)>{{ $purity->metalType?->name }} {{ $purity->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label" for="melt-received">Received weight g</label>
                                <input class="form-control" id="melt-received" name="received_weight" value="{{ $meltOld('received_weight') }}" inputmode="decimal" required>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label" for="melt-charges">Charges ₹</label>
                                <input class="form-control" id="melt-charges" name="charges" value="{{ $meltOld('charges') }}" inputmode="decimal" placeholder="0">
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label" for="melt-method">Paid by</label>
                                <select class="form-select" id="melt-method" name="method">
                                    @foreach ($methods as $method)
                                        <option value="{{ $method->value }}" @selected($meltOld('method', 'cash') === $method->value)>{{ $method->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="melt-notes">Notes</label>
                                <input class="form-control" id="melt-notes" name="notes" value="{{ $meltOld('notes') }}" maxlength="1000" placeholder="Challan no.">
                            </div>
                        </div>
                        <p class="small text-secondary mt-2 mb-2">The old gold goes out and the metal you got back comes into old gold stock at its new purity, carrying the old gold’s cost plus the charges. The melting loss is worked out in pure gold and saved on both lines. Charges are saved as money paid out.</p>
                        <p class="small mb-2" id="melt-loss"></p>
                        <button class="btn btn-primary" type="submit"><i class="bi bi-check-lg"></i> Save melting</button>
                    </form>
                </div>
            </details>

            <details class="card mb-3 old-gold-send" @if ($sendForm) open @endif>
                <summary class="card-body fw-semibold"><i class="bi bi-box-arrow-up-right"></i> Send out old gold</summary>
                <div class="card-body pt-0">
                    <form method="POST" action="{{ route('old-gold.stock.send') }}" autocomplete="off">
                        @csrf
                        <input type="hidden" name="form" value="send">
                        <div class="row g-2">
                            <div class="col-md-4">
                                <label class="form-label" for="send-purity">Which old gold</label>
                                <select class="form-select old-gold-pick" id="send-purity" name="purity_uuid" data-gross="send-gross" data-fine="send-fine" required>
                                    @foreach ($meltable as $row)
                                        <option value="{{ $row['purity']->uuid }}" data-metal="{{ $row['metal']->id }}" data-gross="{{ $row['free'] }}" data-fine="{{ $row['free_fine'] }}" @selected($sendOld('purity_uuid') === $row['purity']->uuid)>{{ $row['metal']->name }} {{ $row['purity']->name }} · {{ $weight($row['free']) }} free</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="send-kind">What happened</label>
                                <select class="form-select" id="send-kind" name="kind" required>
                                    @foreach ($kinds as $key => $label)
                                        <option value="{{ $key }}" @selected($sendOld('kind', 'refiner') === $key)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="send-party">To</label>
                                <input class="form-control" id="send-party" name="party" value="{{ $sendOld('party') }}" maxlength="120" placeholder="Refiner, karigar or dealer name">
                            </div>
                            <div class="col-6 col-md-3">
                                <label class="form-label" for="send-gross">Gross g</label>
                                <div class="input-group">
                                    <input class="form-control" id="send-gross" name="gross_weight" value="{{ $sendOld('gross_weight') }}" inputmode="decimal" required>
                                    <button class="btn btn-outline-secondary old-gold-all" type="button" data-for="send-purity">All</button>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <label class="form-label" for="send-fine">Fine g</label>
                                <input class="form-control" id="send-fine" name="fine_weight" value="{{ $sendOld('fine_weight') }}" inputmode="decimal" required>
                            </div>
                            <div class="col-6 col-md-3">
                                <label class="form-label" for="send-amount">Amount received ₹</label>
                                <input class="form-control" id="send-amount" name="amount_received" value="{{ $sendOld('amount_received') }}" inputmode="decimal" placeholder="If sold">
                            </div>
                            <div class="col-6 col-md-3">
                                <label class="form-label" for="send-notes">Notes</label>
                                <input class="form-control" id="send-notes" name="notes" value="{{ $sendOld('notes') }}" maxlength="1000" placeholder="Challan no.">
                            </div>
                            <div class="col-6 col-md-3">
                                <label class="form-label" for="send-date">Date</label>
                                <input class="form-control" id="send-date" name="moved_on" type="date" value="{{ $sendOld('moved_on', now()->toDateString()) }}" max="{{ now()->toDateString() }}" required>
                            </div>
                        </div>
                        <p class="small text-secondary mt-2 mb-2">Use this when the old gold leaves and no metal comes back here (sold to a dealer, given to a karigar, weight correction). Fine weight fills in from the gross. Change it if it was tested differently.</p>
                        <button class="btn btn-primary" type="submit"><i class="bi bi-check-lg"></i> Send out</button>
                    </form>
                </div>
            </details>
        @endif
    @endcan

    <div class="card">
        <div class="card-body pb-0"><h2 class="h6">Movements</h2></div>
        <div class="table-responsive">
            <table class="table mb-0">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>What</th>
                        <th>Metal</th>
                        <th class="num">In</th>
                        <th class="num">Out</th>
                        <th class="num">Fine</th>
                        <th class="num">Cost</th>
                        <th class="num">Received</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($movements as $movement)
                        @php($in = $movement->direction === 'in')
                        <tr>
                            <td class="text-nowrap">{{ $movement->moved_at?->timezone(config('app.timezone'))->format('d-m-Y') }}</td>
                            <td>
                                <span class="badge {{ $in ? 'text-bg-success' : 'text-bg-danger' }}">{{ $in ? 'In' : 'Out' }}</span>
                                {{ $movement->kindLabel() }}
                                <div class="small text-secondary">
                                    @if ($movement->exchange)
                                        <a href="{{ route('old-gold.show', $movement->exchange) }}">{{ $movement->exchange->number }}</a>@if ($in) · {{ $movement->exchange->customer?->name }}@endif
                                    @endif
                                    @if ($movement->item)
                                        @if ($movement->exchange) · @endif<a href="{{ route('items.show', $movement->item) }}">{{ $movement->item->item_code }}</a>@if (in_array($movement->kind, ['sold', 'returned'], true) && $movement->party) · {{ $movement->party }}@endif
                                    @elseif ($movement->party)
                                        {{ $movement->party }}
                                    @endif
                                    @if ($movement->notes && ! $movement->item)
                                        · {{ $movement->notes }}
                                    @endif
                                </div>
                            </td>
                            <td class="text-nowrap">{{ $movement->metalType?->name }} {{ $movement->purity?->name }}</td>
                            <td class="num">{{ $in ? $weight((string) $movement->gross_weight) : '' }}</td>
                            <td class="num">{{ $in ? '' : $weight((string) $movement->gross_weight) }}</td>
                            <td class="num">{{ $in ? '' : '− ' }}{{ $weight((string) $movement->fine_weight) }}</td>
                            <td class="num">{{ $money((string) $movement->value) }}</td>
                            <td class="num">{{ $movement->amount_received !== null ? $money((string) $movement->amount_received) : '' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8">No old gold yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="mt-3">{{ $movements->links() }}</div>
@endsection

@push('scripts')
    <script>
        (() => {
            document.querySelectorAll('.old-gold-pick').forEach((purity) => {
                const gross = document.getElementById(purity.dataset.gross);
                const fine = document.getElementById(purity.dataset.fine);
                let fineTouched = fine.value !== '';
                const selected = () => purity.options[purity.selectedIndex];
                const fillFine = () => {
                    if (fineTouched) {
                        return;
                    }

                    const option = selected();
                    const haveGross = parseFloat(option.dataset.gross) || 0;
                    const haveFine = parseFloat(option.dataset.fine) || 0;
                    const sent = parseFloat(gross.value);
                    fine.value = haveGross > 0 && sent > 0 ? Math.min(haveFine, sent * haveFine / haveGross).toFixed(3) : '';
                    fine.dispatchEvent(new Event('change'));
                };

                fine.addEventListener('input', () => { fineTouched = fine.value !== ''; });
                gross.addEventListener('input', fillFine);
                purity.addEventListener('change', () => { fineTouched = false; fillFine(); });
                document.querySelector(`.old-gold-all[data-for="${purity.id}"]`).addEventListener('click', () => {
                    const option = selected();
                    gross.value = option.dataset.gross;
                    fine.value = option.dataset.fine;
                    fineTouched = false;
                    fine.dispatchEvent(new Event('change'));
                });
            });

            const melted = document.getElementById('melt-purity');

            if (!melted) {
                return;
            }

            const received = document.getElementById('melt-received-purity');
            const fineOut = document.getElementById('melt-fine');
            const weightIn = document.getElementById('melt-received');
            const loss = document.getElementById('melt-loss');
            const fineness = @json($receivedPurities->mapWithKeys(fn ($purity) => [$purity->uuid => (float) $purity->fineness]));
            const showLoss = () => {
                const out = parseFloat(fineOut.value) || 0;
                const back = parseFloat(weightIn.value) || 0;

                if (out <= 0 || back <= 0) {
                    loss.textContent = '';

                    return;
                }

                const pure = out * (fineness[melted.value] || 0) - back * (fineness[received.value] || 0);
                loss.textContent = `Melting loss ${pure.toFixed(3)} g pure gold.`;
            };
            const matchMetal = () => {
                const metal = melted.options[melted.selectedIndex].dataset.metal;
                let firstMatch = null;

                [...received.options].forEach((option) => {
                    option.hidden = option.dataset.metal !== metal;
                    firstMatch ??= option.hidden ? null : option;
                });

                if (received.options[received.selectedIndex]?.hidden && firstMatch) {
                    received.value = firstMatch.value;
                }

                showLoss();
            };

            melted.addEventListener('change', matchMetal);
            [received, fineOut, weightIn].forEach((field) => {
                field.addEventListener('input', showLoss);
                field.addEventListener('change', showLoss);
            });
            matchMetal();
        })();
    </script>
@endpush
