@extends('layouts.app')

@section('title', 'Pieces')

@section('content')
    @php
        $pill = fn (string $value) => match ($value) {
            'available' => 'is-ready',
            'reserved' => 'is-booked',
            'repair' => 'is-repairing',
            'damaged', 'lost' => 'is-cancelled',
            default => 'is-delivered',
        };
        $short = fn (string $value) => match ($value) {
            'available' => 'A',
            'sold' => 'S',
            'reserved' => 'R',
            'repair' => 'RP',
            'damaged' => 'D',
            'lost' => 'L',
            'transferred' => 'T',
            'returned' => 'RT',
            'sent_back' => 'SB',
            default => '?',
        };
        $tabs = ['available' => 'In stock', 'reserved' => 'Reserved', 'repair' => 'At repair', 'sold' => 'Sold'];
        foreach (App\Enums\ItemStatus::cases() as $case) {
            if (! isset($tabs[$case->value]) && (($counts[$case->value] ?? 0) > 0 || $status === $case->value)) {
                $tabs[$case->value] = $case->label();
            }
        }
        $tabs[''] = 'All';
        $link = fn (array $change = []) => route('items.index', ['status' => $change['status'] ?? $status] + array_filter(array_merge($filters, $change), fn ($value) => $value !== null && $value !== ''));
        $f = fn (string $key) => $filters[$key] ?? '';
        $moreOpen = collect(['location', 'huid', 'min', 'max', 'from', 'to'])->contains(fn ($key) => isset($filters[$key]));
        $moreCount = collect(['location', 'huid', 'min', 'max', 'from', 'to'])->filter(fn ($key) => isset($filters[$key]))->count();
    @endphp
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h1 class="page-title h3 mb-0">Jewellery pieces</h1>
        @can('create', App\Models\Item::class)
            <a class="btn btn-primary" href="{{ route('items.create') }}"><i class="bi bi-plus-lg"></i> Add piece</a>
        @endcan
    </div>
    @if ($categorySummary->isNotEmpty())
        <section class="category-summary" aria-label="In stock by category">
            <div class="category-summary-head">
                <div class="weigh-section-title mb-0"><i class="bi bi-tags"></i> Pieces by category · {{ $categorySummary->sum('in_stock') }} left of {{ $categorySummary->sum('total') }} pcs · {{ $categorySummary->sum('sold') }} sold</div>
                @can('reports.view')
                    <a class="report-link" href="{{ route('reports.categories') }}"><i class="bi bi-bar-chart-line"></i> Pieces by category report <i class="bi bi-arrow-right"></i></a>
                @endcan
            </div>
            <div class="category-tiles">
                @foreach ($categorySummary as $row)
                    @php($key = $row['uuid'] ?? 'none')
                    <a class="category-tile {{ $f('category') === $key ? 'is-active' : '' }}" href="{{ $link(['category' => $f('category') === $key ? null : $key]) }}">
                        <div class="category-tile-name" title="{{ $row['name'] }}">{{ $row['name'] }}</div>
                        <div class="category-tile-count">{{ $row['in_stock'] }} <small>left of {{ $row['total'] }} pcs</small></div>
                        <div class="category-tile-weight">Sold {{ $row['sold'] }}@if ($row['reserved'] + $row['repair'] > 0) · On hold {{ $row['reserved'] + $row['repair'] }}@endif · Net {{ $weight($row['net']) }}</div>
                    </a>
                @endforeach
            </div>
        </section>
    @endif
    <form class="filter-bar piece-filters" method="GET" action="{{ route('items.index') }}" id="piece-filters">
        <input type="hidden" name="status" value="{{ $status }}">
        <div class="row g-2 align-items-end">
            <div class="col-12 col-lg-3">
                <label class="form-label" for="piece-search">Find</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input class="form-control" id="piece-search" name="search" value="{{ $f('search') }}" placeholder="Code, name, barcode, HUID">
                </div>
            </div>
            <div class="col-6 col-md-3 col-lg">
                <label class="form-label" for="piece-category">Category</label>
                <select class="form-select" id="piece-category" name="category" data-auto-submit>
                    <option value="">All</option>
                    @foreach ($categorySummary as $row)
                        <option value="{{ $row['uuid'] ?? 'none' }}" @selected($f('category') === ($row['uuid'] ?? 'none'))>{{ $row['name'] }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-3 col-lg">
                <label class="form-label" for="piece-metal">Metal</label>
                <select class="form-select" id="piece-metal" name="metal" data-auto-submit>
                    <option value="">All</option>
                    @foreach ($metals as $metal)
                        <option value="{{ $metal->uuid }}" @selected($f('metal') === $metal->uuid)>{{ $metal->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-3 col-lg">
                <label class="form-label" for="piece-purity">Purity</label>
                <select class="form-select" id="piece-purity" name="purity" data-auto-submit>
                    <option value="">All</option>
                    @foreach ($purities as $purity)
                        <option value="{{ $purity->uuid }}" @selected($f('purity') === $purity->uuid)>{{ $purity->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-3 col-lg">
                <label class="form-label" for="piece-sort">Sort</label>
                <select class="form-select" id="piece-sort" name="sort" data-auto-submit>
                    <option value="">Newest first</option>
                    <option value="old" @selected($f('sort') === 'old')>Oldest first</option>
                    <option value="heavy" @selected($f('sort') === 'heavy')>Heaviest first</option>
                    <option value="light" @selected($f('sort') === 'light')>Lightest first</option>
                    <option value="code" @selected($f('sort') === 'code')>Code A–Z</option>
                </select>
            </div>
            <div class="col-12 col-lg-auto d-flex gap-2">
                <button class="btn btn-primary" type="submit">Apply</button>
                <button class="btn btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#piece-more" aria-expanded="{{ $moreOpen ? 'true' : 'false' }}" aria-controls="piece-more">
                    <i class="bi bi-sliders"></i> More @if ($moreCount)<span class="badge text-bg-primary">{{ $moreCount }}</span>@endif
                </button>
            </div>
        </div>
        <div class="collapse {{ $moreOpen ? 'show' : '' }}" id="piece-more">
            <div class="row g-2 align-items-end pt-2 mt-2 border-top">
                @if ($locations->count() > 1 || $f('location') !== '')
                    <div class="col-6 col-md-3 col-lg-2">
                        <label class="form-label" for="piece-location">Kept at</label>
                        <select class="form-select" id="piece-location" name="location" data-auto-submit>
                            <option value="">All</option>
                            @foreach ($locations as $location)
                                <option value="{{ $location->uuid }}" @selected($f('location') === $location->uuid)>{{ $location->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div class="col-6 col-md-3 col-lg-2">
                    <label class="form-label" for="piece-huid">HUID</label>
                    <select class="form-select" id="piece-huid" name="huid" data-auto-submit>
                        <option value="">All</option>
                        <option value="with" @selected($f('huid') === 'with')>With HUID</option>
                        <option value="without" @selected($f('huid') === 'without')>Without HUID</option>
                    </select>
                </div>
                <div class="col-12 col-md-6 col-lg-4">
                    <label class="form-label" for="piece-min">Net weight (g)</label>
                    <div class="input-group">
                        <input class="form-control" id="piece-min" name="min" type="number" min="0" step="0.001" inputmode="decimal" value="{{ $f('min') }}" placeholder="From" aria-label="Net weight from">
                        <span class="input-group-text">to</span>
                        <input class="form-control" name="max" type="number" min="0" step="0.001" inputmode="decimal" value="{{ $f('max') }}" placeholder="To" aria-label="Net weight to">
                    </div>
                </div>
                <div class="col-12 col-md-6 col-lg-4">
                    <label class="form-label" for="piece-from">Added on</label>
                    <div class="input-group">
                        <input class="form-control" id="piece-from" name="from" type="date" value="{{ $f('from') }}" aria-label="Added from">
                        <span class="input-group-text">to</span>
                        <input class="form-control" name="to" type="date" value="{{ $f('to') }}" aria-label="Added to">
                    </div>
                </div>
            </div>
        </div>
    </form>
    <div class="piece-toolbar">
        <nav class="piece-tabs" aria-label="Piece status">
            @foreach ($tabs as $key => $label)
                <a class="piece-tab {{ $status === $key ? 'is-active' : '' }}" href="{{ $link(['status' => $key]) }}">
                    @if ($key !== '')<span class="order-status piece-status {{ $pill($key) }}">{{ $short($key) }}</span>@endif
                    {{ $label }} <span class="piece-tab-count">{{ $key === '' ? $counts->sum() : ($counts[$key] ?? 0) }}</span>
                </a>
            @endforeach
        </nav>
        <div class="piece-found"><strong>{{ $found }}</strong> {{ $found === 1 ? 'piece' : 'pieces' }} · Net {{ $weight($foundNet) }}</div>
    </div>
    @if ($chips !== [])
        <div class="piece-chips">
            @foreach ($chips as $key => $label)
                <a class="piece-chip" href="{{ $link([$key => null]) }}" title="Remove this filter">{{ $label }} <i class="bi bi-x"></i></a>
            @endforeach
            <a class="piece-chip-clear" href="{{ route('items.index', ['status' => $status]) }}">Clear all</a>
        </div>
    @endif
    @php($canPrint = auth()->user()->can('inventory.print'))
    @php($canRemove = auth()->user()->can('items.delete'))
    @php($canPick = $canPrint || $canRemove)
    @if ($canPick && $items->isNotEmpty())
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2" id="tag-batch">
            @if ($canPrint)
                <button class="btn btn-sm btn-outline-secondary" type="button" id="tag-batch-print" disabled><i class="bi bi-upc-scan"></i> Print tags <span id="tag-batch-count">(0)</span></button>
            @endif
            @if ($canRemove)
                <form method="POST" action="{{ route('items.destroy-many') }}" id="remove-batch">
                    @csrf
                    <button class="btn btn-sm btn-outline-danger" type="submit" id="remove-batch-button" title="Only unused in-stock pieces are removed" disabled><i class="bi bi-trash"></i> Remove selected <span id="remove-batch-count">(0)</span></button>
                </form>
            @endif
            @if ($canPrint)
                <a class="report-link" href="{{ route('labels.settings.edit') }}"><i class="bi bi-gear"></i> Tag settings</a>
                <span class="small" id="tag-batch-result" role="status" aria-live="polite"></span>
            @endif
        </div>
    @endif
    <div class="card">
        <div class="table-responsive">
            <table class="table mb-0">
                <thead>
                    <tr>
                        @if ($canPick)
                            <th><input class="form-check-input item-pick" type="checkbox" id="tag-pick-all" aria-label="Pick every piece on this page"></th>
                        @endif
                        <th>Code</th>
                        <th>Piece</th>
                        <th>Metal</th>
                        <th class="num">Gross</th>
                        <th class="num">Net</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($items as $item)
                        <tr>
                            @if ($canPick)
                                <td><input class="form-check-input item-pick" type="checkbox" value="{{ $item->uuid }}" data-tag-pick data-code="{{ $item->item_code }}" aria-label="Pick {{ $item->item_code }}"></td>
                            @endif
                            <td class="text-nowrap"><a href="{{ route('items.show', $item) }}">{{ $item->item_code }}</a> <span class="order-status piece-status {{ $pill($item->status->value) }}" title="{{ $item->status->label() }}" aria-label="{{ $item->status->label() }}">{{ $short($item->status->value) }}</span></td>
                            <td>{{ $item->name }}@if ($item->category)<div class="small text-secondary">{{ $item->category->name }}</div>@endif</td>
                            <td class="text-nowrap">{{ $item->metalType?->name }} {{ $item->purity?->name }}</td>
                            <td class="num">{{ $weight((string) $item->gross_weight) }}</td>
                            <td class="num">{{ $weight((string) $item->net_weight) }}</td>
                            <td class="text-end text-nowrap">
                                @if ($canPrint)
                                    <button class="btn btn-sm btn-link p-0 me-2" type="button" data-tag-print="{{ route('items.label.zpl', $item) }}" data-tag-code="{{ $item->item_code }}" title="Print tag for {{ $item->item_code }}" aria-label="Print tag for {{ $item->item_code }}"><i class="bi bi-printer"></i></button>
                                @endif
                                <a href="{{ route('items.show', $item) }}">Open</a>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ $canPick ? 7 : 6 }}">{{ $filters !== [] ? 'No piece matches these filters.' : 'No pieces here yet.' }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="mt-3">{{ $items->links() }}</div>
@endsection

@push('scripts')
    <script>
        document.querySelectorAll('#piece-filters [data-auto-submit]').forEach(function (select) {
            select.addEventListener('change', function () {
                if (select.name === 'metal') {
                    document.getElementById('piece-purity').value = '';
                }
                select.form.requestSubmit();
            });
        });
        document.getElementById('piece-filters').addEventListener('submit', function (event) {
            event.target.querySelectorAll('input, select').forEach(function (field) {
                if (field.value === '' && field.name !== 'status') {
                    field.disabled = true;
                }
            });
        });
        window.addEventListener('pageshow', function () {
            document.querySelectorAll('#piece-filters [disabled]').forEach(function (field) { field.disabled = false; });
        });
    </script>
@endpush

@if ($canRemove && $items->isNotEmpty())
    @push('scripts')
        <script>
            (function () {
                const picks = Array.from(document.querySelectorAll('[data-tag-pick]'));
                const all = document.getElementById('tag-pick-all');
                const form = document.getElementById('remove-batch');
                const button = document.getElementById('remove-batch-button');
                const count = document.getElementById('remove-batch-count');

                const chosen = function () {
                    return picks.filter(function (box) { return box.checked; });
                };

                const refresh = function () {
                    const total = chosen().length;
                    count.textContent = '(' + total + ')';
                    button.disabled = total === 0;
                    all.checked = total > 0 && total === picks.length;
                };

                picks.forEach(function (box) { box.addEventListener('change', refresh); });
                all.addEventListener('change', function () {
                    picks.forEach(function (box) { box.checked = all.checked; });
                    refresh();
                });

                form.addEventListener('submit', function (event) {
                    const boxes = chosen();
                    const codes = boxes.map(function (box) { return box.dataset.code; });

                    if (boxes.length === 0 || !window.confirm('Remove ' + boxes.length + ' piece' + (boxes.length === 1 ? '' : 's') + ' (' + codes.join(', ') + ')? This cannot be undone.')) {
                        event.preventDefault();
                        return;
                    }

                    form.querySelectorAll('input[name="items[]"]').forEach(function (input) { input.remove(); });
                    boxes.forEach(function (box) {
                        const input = document.createElement('input');
                        input.type = 'hidden';
                        input.name = 'items[]';
                        input.value = box.value;
                        form.appendChild(input);
                    });
                    button.disabled = true;
                });
            })();
        </script>
    @endpush
@endif

@if ($canPrint && $items->isNotEmpty())
    @push('scripts')
        <script src="{{ asset('vendor/qz-tray/qz-tray.js') }}?v={{ filemtime(public_path('vendor/qz-tray/qz-tray.js')) }}"></script>
        <script src="{{ asset('js/jewellery-label-printer.js') }}?v={{ filemtime(public_path('js/jewellery-label-printer.js')) }}"></script>
        <script>
            (function () {
                const printer = window.JewelleryLabelPrinter;
                const picks = Array.from(document.querySelectorAll('[data-tag-pick]'));
                const all = document.getElementById('tag-pick-all');
                const button = document.getElementById('tag-batch-print');
                const count = document.getElementById('tag-batch-count');
                const result = document.getElementById('tag-batch-result');
                const limit = {{ App\Http\Controllers\Web\Commerce\ItemLabelController::BATCH_LIMIT }};

                const show = function (tone, text) {
                    result.className = 'small text-' + tone;
                    result.textContent = text;
                };

                const chosen = function () {
                    return picks.filter(function (box) { return box.checked; }).map(function (box) { return box.value; });
                };

                const refresh = function () {
                    const total = chosen().length;
                    count.textContent = '(' + total + ')';
                    button.disabled = total === 0 || printer.isBusy();
                    all.checked = total > 0 && total === picks.length;
                };

                if (!printer) {
                    show('danger', 'The printing helper did not load. Refresh the page.');
                    return;
                }

                printer.configure({
                    printerName: @json((string) app(App\Services\Foundation\SettingService::class)->get('label.printer_name')),
                    certificateUrl: @json(route('labels.qz.certificate')),
                    signUrl: @json(route('labels.qz.sign')),
                    csrf: @json(csrf_token()),
                });

                document.querySelectorAll('[data-tag-print]').forEach(function (single) {
                    single.addEventListener('click', function () {
                        if (printer.isBusy()) {
                            show('warning', 'A print is already running. Wait for it to finish.');
                            return;
                        }

                        show('secondary', 'Sending ' + single.dataset.tagCode + ' to the printer…');
                        printer.printUrl(single.dataset.tagPrint + '?copies=1')
                            .then(function (name) { show('success', 'Tag ' + single.dataset.tagCode + ' sent to ' + name + '.'); })
                            .catch(function (error) { show('danger', error.message); })
                            .finally(refresh);
                    });
                });

                picks.forEach(function (box) { box.addEventListener('change', refresh); });
                all.addEventListener('change', function () {
                    picks.forEach(function (box) { box.checked = all.checked; });
                    refresh();
                });

                button.addEventListener('click', function () {
                    const items = chosen();

                    if (items.length > limit) {
                        show('danger', 'Print at most ' + limit + ' tags at a time.');
                        return;
                    }

                    if (items.length >= 10 && !window.confirm('Print ' + items.length + ' tags?')) {
                        return;
                    }

                    button.disabled = true;
                    show('secondary', 'Sending tags to the printer…');

                    printer.printBatch(@json(route('labels.batch')), items, 1, function (done, total) {
                        show('secondary', 'Sent ' + done + ' of ' + total + '…');
                    })
                        .then(function (outcome) {
                            if (outcome.failed.length === 0) {
                                show('success', outcome.printed.length + ' tag' + (outcome.printed.length === 1 ? '' : 's') + ' sent to ' + outcome.printer + '.');
                                return;
                            }

                            const lines = outcome.failed.map(function (row) { return row.code + ': ' + row.message; }).join(' ');
                            show(outcome.printed.length ? 'warning' : 'danger', outcome.printed.length + ' sent, ' + outcome.failed.length + ' not printed. ' + lines);
                        })
                        .catch(function (error) { show('danger', error.message); })
                        .finally(refresh);
                });
            })();
        </script>
    @endpush
@endif
