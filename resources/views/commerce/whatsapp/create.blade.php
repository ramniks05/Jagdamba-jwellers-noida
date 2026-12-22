@extends('layouts.app')

@section('title', 'WhatsApp message')

@section('content')
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h1 class="page-title h3 mb-0">WhatsApp message</h1>
        <a class="btn btn-outline-secondary" href="{{ route('whatsapp-campaigns.index') }}"><i class="bi bi-clock-history"></i> Sent messages</a>
    </div>

    @unless ($configured)
        <div class="alert alert-warning">WhatsApp is not set up on this shop yet, so messages cannot go out.</div>
    @endunless

    <form class="sales-filter wa-filter" method="GET" action="{{ route('whatsapp-campaigns.create') }}">
        <div class="sales-filter-search">
            <label class="form-label" for="f-search">Name, code or mobile</label>
            <div class="sales-search-box">
                <i class="bi bi-search" aria-hidden="true"></i>
                <input class="form-control" id="f-search" name="search" value="{{ $filters['search'] ?? '' }}" placeholder="Search customers">
            </div>
        </div>
        <div>
            <label class="form-label" for="f-society">Society</label>
            <select class="form-select" id="f-society" name="society">
                <option value="">All</option>
                <option value="none" @selected(($filters['society'] ?? '') === 'none')>No society</option>
                @foreach ($societies as $society)
                    <option value="{{ $society->uuid }}" @selected(($filters['society'] ?? '') === $society->uuid)>{{ $society->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="form-label" for="f-premium">Premium</label>
            <select class="form-select" id="f-premium" name="premium">
                <option value="">All</option>
                <option value="yes" @selected(($filters['premium'] ?? '') === 'yes')>Premium only</option>
                <option value="no" @selected(($filters['premium'] ?? '') === 'no')>Not premium</option>
            </select>
        </div>
        <div>
            <label class="form-label" for="f-type">Type</label>
            <select class="form-select" id="f-type" name="type">
                <option value="">All</option>
                @foreach ($types as $type)
                    <option value="{{ $type->value }}" @selected(($filters['type'] ?? '') === $type->value)>{{ $type->label() }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="form-label" for="f-city">City</label>
            <input class="form-control" id="f-city" name="city" value="{{ $filters['city'] ?? '' }}" placeholder="Any">
        </div>
        <div>
            <label class="form-label" for="f-birthday">Birthday in</label>
            <select class="form-select" id="f-birthday" name="birthday">
                <option value="">Any month</option>
                <option value="this" @selected(($filters['birthday'] ?? '') === 'this')>This month</option>
                @foreach ($months as $number => $month)
                    <option value="{{ $number }}" @selected(($filters['birthday'] ?? '') === (string) $number)>{{ $month }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="form-label" for="f-anniversary">Anniversary in</label>
            <select class="form-select" id="f-anniversary" name="anniversary">
                <option value="">Any month</option>
                <option value="this" @selected(($filters['anniversary'] ?? '') === 'this')>This month</option>
                @foreach ($months as $number => $month)
                    <option value="{{ $number }}" @selected(($filters['anniversary'] ?? '') === (string) $number)>{{ $month }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="form-label" for="f-bought-from">Bought from</label>
            <input class="form-control" id="f-bought-from" type="date" name="bought_from" value="{{ $filters['bought_from'] ?? '' }}">
        </div>
        <div>
            <label class="form-label" for="f-bought-to">Bought to</label>
            <input class="form-control" id="f-bought-to" type="date" name="bought_to" value="{{ $filters['bought_to'] ?? '' }}">
        </div>
        <div>
            <label class="form-label" for="f-idle">No bill in last</label>
            <select class="form-select" id="f-idle" name="idle_days">
                <option value="">Any</option>
                @foreach ([30 => '1 month', 90 => '3 months', 180 => '6 months', 365 => '1 year'] as $days => $label)
                    <option value="{{ $days }}" @selected(($filters['idle_days'] ?? '') === (string) $days)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="form-label" for="f-spend">Spent at least ₹</label>
            <input class="form-control" id="f-spend" type="number" min="0" step="1000" name="min_spend" value="{{ $filters['min_spend'] ?? '' }}" placeholder="Any">
        </div>
        <div>
            <label class="form-label" for="f-owes">Balance due</label>
            <select class="form-select" id="f-owes" name="owes">
                <option value="">All</option>
                <option value="yes" @selected(($filters['owes'] ?? '') === 'yes')>Owes money</option>
            </select>
        </div>
        <div>
            <label class="form-label" for="f-scheme">Scheme</label>
            <select class="form-select" id="f-scheme" name="scheme">
                <option value="">All</option>
                <option value="yes" @selected(($filters['scheme'] ?? '') === 'yes')>In a scheme</option>
                <option value="no" @selected(($filters['scheme'] ?? '') === 'no')>Not in a scheme</option>
            </select>
        </div>
        <div>
            <label class="form-label" for="f-joined-from">Added from</label>
            <input class="form-control" id="f-joined-from" type="date" name="joined_from" value="{{ $filters['joined_from'] ?? '' }}">
        </div>
        <div>
            <label class="form-label" for="f-joined-to">Added to</label>
            <input class="form-control" id="f-joined-to" type="date" name="joined_to" value="{{ $filters['joined_to'] ?? '' }}">
        </div>
        <div class="sales-filter-actions">
            <button class="btn btn-primary" type="submit"><i class="bi bi-funnel"></i> Filter</button>
            @if ($filters !== [])
                <a class="btn btn-outline-secondary" href="{{ route('whatsapp-campaigns.create') }}"><i class="bi bi-x-lg"></i> Clear</a>
            @endif
        </div>
    </form>

    <form method="POST" action="{{ route('whatsapp-campaigns.store') }}" id="wa-send-form">
        @csrf
        @foreach ($filters as $key => $value)
            <input type="hidden" name="{{ $key }}" value="{{ $value }}">
        @endforeach

        <div class="wa-compose">
            <div class="card wa-card">
                <div class="card-body">
                    <h2 class="h6 wa-card-title"><i class="bi bi-whatsapp"></i> Template</h2>
                    <div class="row g-2">
                        <div class="col-sm-8">
                            <label class="form-label" for="wa-template">Template name</label>
                            <input class="form-control @error('template') is-invalid @enderror" id="wa-template" name="template" list="wa-templates" value="{{ old('template') }}" placeholder="diwali_offer" required autocomplete="off">
                            <datalist id="wa-templates">
                                @foreach ($templates as $template)
                                    <option value="{{ $template->template }}">{{ $template->language }}</option>
                                @endforeach
                            </datalist>
                            @error('template')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label" for="wa-language">Language</label>
                            <input class="form-control @error('language') is-invalid @enderror" id="wa-language" name="language" list="wa-languages" value="{{ old('language', 'en') }}" required>
                            <datalist id="wa-languages"><option value="en"><option value="hi"><option value="en_US"><option value="en_GB"></datalist>
                            @error('language')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>

                    <div class="wa-vars mt-3" id="wa-vars">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <span class="form-label mb-0">Variables</span>
                            <button class="btn btn-sm btn-outline-secondary" type="button" id="wa-add-var"><i class="bi bi-plus-lg"></i> Add</button>
                        </div>
                        @php($fields = old('fields', ['{name}']))
                        @foreach ($fields as $index => $field)
                            <div class="input-group input-group-sm mb-2 wa-var">
                                <span class="input-group-text">&#123;&#123;{{ $index + 1 }}&#125;&#125;</span>
                                <input class="form-control" name="fields[]" value="{{ $field }}">
                                <button class="btn btn-outline-secondary wa-remove-var" type="button" aria-label="Remove"><i class="bi bi-x-lg"></i></button>
                            </div>
                        @endforeach
                        @error('fields')<div class="text-danger small">{{ $message }}</div>@enderror
                        <div class="wa-tags">
                            @foreach (['{name}', '{first_name}', '{mobile}', '{code}', '{shop}'] as $tag)
                                <button class="wa-tag" type="button" data-tag="{{ $tag }}">{{ $tag }}</button>
                            @endforeach
                        </div>
                    </div>

                    <div class="mt-3">
                        <label class="form-label" for="wa-button">Button link value</label>
                        <input class="form-control" id="wa-button" name="button" value="{{ old('button') }}" placeholder="Only if the template has a link button">
                    </div>

                    <div class="wa-test mt-3">
                        <label class="form-label" for="wa-test-number">Send a test first</label>
                        <div class="input-group">
                            <input class="form-control @error('test_number') is-invalid @enderror" id="wa-test-number" name="test_number" value="{{ old('test_number') }}" placeholder="Your mobile number" inputmode="tel">
                            <button class="btn btn-outline-secondary" type="submit" formaction="{{ route('whatsapp-campaigns.test') }}" formnovalidate data-test><i class="bi bi-send"></i> Test</button>
                            @error('test_number')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>
                </div>
            </div>

            <div class="card sales-list wa-people">
                <div class="wa-people-head">
                    <label class="form-check mb-0">
                        <input class="form-check-input" type="checkbox" id="wa-all" checked>
                        <span class="form-check-label"><strong id="wa-count">{{ $customers->count() }}</strong> of {{ $customers->count() }} customers selected</span>
                    </label>
                    @if ($skipped > 0)
                        <span class="text-secondary small">{{ $skipped }} without a valid mobile left out</span>
                    @endif
                    @error('customers')<span class="text-danger small">{{ $message }}</span>@enderror
                </div>
                <div class="table-responsive wa-people-list">
                    <table class="table mb-0 sales-table">
                        <thead><tr><th></th><th>Customer</th><th>Mobile</th><th>Society</th><th>City</th></tr></thead>
                        <tbody>
                            @forelse ($customers as $customer)
                                @php($initials = collect(preg_split('/\s+/', trim((string) $customer->name)))->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode(''))
                                <tr>
                                    <td><input class="form-check-input wa-pick" type="checkbox" name="customers[]" value="{{ $customer->uuid }}" checked aria-label="Send to {{ $customer->name }}"></td>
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
                                    <td>{{ $customer->city ?: '—' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="sales-empty">No customers match these filters.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="wa-people-foot">
                    <button class="btn btn-success" type="submit" id="wa-send" @disabled(! $configured || $customers->isEmpty())>
                        <i class="bi bi-whatsapp"></i> Send to <span id="wa-send-count">{{ $customers->count() }}</span> customers
                    </button>
                </div>
            </div>
        </div>
    </form>

    <script>
        (() => {
            const form = document.getElementById('wa-send-form');
            const vars = document.getElementById('wa-vars');
            const all = document.getElementById('wa-all');
            const picks = () => [...form.querySelectorAll('.wa-pick')];
            let lastInput = null;

            const renumber = () => vars.querySelectorAll('.wa-var').forEach((row, index) => {
                row.querySelector('.input-group-text').textContent = '{' + '{' + (index + 1) + '}' + '}';
            });
            const count = () => {
                const ticked = picks().filter((box) => box.checked).length;
                document.getElementById('wa-count').textContent = ticked;
                document.getElementById('wa-send-count').textContent = ticked;
                all.checked = ticked === picks().length && ticked > 0;
                all.indeterminate = ticked > 0 && ticked < picks().length;
            };

            document.getElementById('wa-add-var').addEventListener('click', () => {
                const rows = vars.querySelectorAll('.wa-var');
                const row = rows[rows.length - 1]?.cloneNode(true);
                if (!row || rows.length >= 10) return;
                row.querySelector('input').value = '';
                rows[rows.length - 1].after(row);
                renumber();
                row.querySelector('input').focus();
            });
            vars.addEventListener('click', (event) => {
                const remove = event.target.closest('.wa-remove-var');
                if (remove && vars.querySelectorAll('.wa-var').length > 1) {
                    remove.closest('.wa-var').remove();
                    renumber();
                }
                const tag = event.target.closest('.wa-tag');
                if (tag) {
                    const input = lastInput || vars.querySelector('.wa-var input');
                    input.value = (input.value + ' ' + tag.dataset.tag).trim();
                    input.focus();
                }
            });
            vars.addEventListener('focusin', (event) => {
                if (event.target.matches('.wa-var input')) lastInput = event.target;
            });

            all.addEventListener('change', () => {
                picks().forEach((box) => { box.checked = all.checked; });
                count();
            });
            form.addEventListener('change', (event) => {
                if (event.target.classList.contains('wa-pick')) count();
            });
            form.addEventListener('submit', (event) => {
                if (event.submitter?.hasAttribute('data-test')) return;
                const ticked = picks().filter((box) => box.checked).length;
                if (!confirm('Send "' + document.getElementById('wa-template').value + '" to ' + ticked + ' customers on WhatsApp?')) {
                    event.preventDefault();
                }
            });
        })();
    </script>
@endsection
