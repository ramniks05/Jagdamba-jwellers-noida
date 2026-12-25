<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Overview') — {{ config('app.name') }}</title>
    <link rel="icon" href="{{ asset('favicon.png') }}" type="image/png">
    <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">
    <link rel="stylesheet" href="{{ asset('vendor/bootstrap/bootstrap.min.css') }}">
    <link rel="stylesheet" href="{{ asset('vendor/bootstrap-icons/bootstrap-icons.min.css') }}">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ @filemtime(public_path('css/app.css')) }}">
    <script>
        if (localStorage.getItem('sidebar') === 'collapsed') document.documentElement.classList.add('sidebar-collapsed');
    </script>
</head>
<body>
    <div class="app-shell">
        <aside class="offcanvas-lg offcanvas-start app-sidebar" tabindex="-1" id="sidebar">
            <div class="offcanvas-header d-lg-none">
                <div class="brand">{{ config('app.name') }}</div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas" data-bs-target="#sidebar" aria-label="Close"></button>
            </div>
            <div class="offcanvas-body d-flex flex-column p-0">
                <div class="sidebar-brand">
                    <span class="brand-mark"><img src="{{ asset('brand/logo.jpg') }}" alt="JD"></span>
                    <div>
                        <div class="brand">{{ config('app.name') }}</div>
                        <div class="shop-name">{{ $currentCompany->name ?? 'Jewellery shop' }}</div>
                    </div>
                </div>
                <nav class="sidebar-nav nav flex-column">
                    <a class="nav-link {{ request()->routeIs('overview') ? 'active' : '' }}" href="{{ route('overview') }}"><i class="bi bi-grid-1x2"></i><span>Dashboard</span></a>
                    @can('create', App\Models\Sale::class)
                        <a class="nav-bill" href="{{ route('sales.create') }}"><i class="bi bi-plus-lg"></i><span>New bill</span></a>
                    @endcan
                    @if (auth()->user()->can('sales.view') || auth()->user()->can('repairs.view'))
                        <div class="menu-label">Counter</div>
                    @endif
                    @can('sales.view')
                        <a class="nav-link {{ request()->routeIs('sales.*') && ! request()->routeIs('sales.create') ? 'active' : '' }}" href="{{ route('sales.index') }}"><i class="bi bi-receipt"></i><span>Sales</span></a>
                        <a class="nav-link {{ request()->routeIs('orders.*') ? 'active' : '' }}" href="{{ route('orders.index') }}"><i class="bi bi-journal-bookmark"></i><span>Orders</span></a>
                        <a class="nav-link {{ request()->routeIs('old-gold.*') ? 'active' : '' }}" href="{{ route('old-gold.index') }}"><i class="bi bi-arrow-repeat"></i><span>Exchange</span></a>
                    @endcan
                    @can('repairs.view')
                        <a class="nav-link {{ request()->routeIs('repairs.*') ? 'active' : '' }}" href="{{ route('repairs.index') }}"><i class="bi bi-tools"></i><span>Repairs</span></a>
                    @endcan
                    @can('rates.view')
                        <div class="menu-label">Rates</div>
                        <a class="nav-link {{ request()->routeIs('rates.*') ? 'active' : '' }}" href="{{ route('rates.index') }}"><i class="bi bi-graph-up-arrow"></i><span>Metal rates</span></a>
                    @endcan
                    @if (auth()->user()->can('items.view') || auth()->user()->can('purchase.view') || auth()->user()->can('inventory.view') || auth()->user()->can('reports.view'))
                        <div class="menu-label">Stock</div>
                    @endif
                    @can('reports.view')
                        <a class="nav-link {{ request()->routeIs('reports.stock') && ! request()->boolean('report') && ! request()->boolean('grams') ? 'active' : '' }}" href="{{ route('reports.stock') }}"><i class="bi bi-clipboard-data"></i><span>Stock and purchase</span></a>
                    @endcan
                    @can('items.view')
                        <a class="nav-link {{ request()->routeIs('items.*') ? 'active' : '' }}" href="{{ route('items.index') }}"><i class="bi bi-box-seam"></i><span>Pieces</span></a>
                    @endcan
                    @can('purchase.view')
                        <a class="nav-link {{ request()->routeIs('purchases.*') ? 'active' : '' }}" href="{{ route('purchases.index') }}"><i class="bi bi-gem"></i><span>Own gold</span></a>
                    @endcan
                    @can('inventory.view')
                        <a class="nav-link {{ request()->routeIs('locations.*') ? 'active' : '' }}" href="{{ route('locations.index') }}"><i class="bi bi-geo-alt"></i><span>Locations</span></a>
                        <a class="nav-link {{ request()->routeIs('trays.*') ? 'active' : '' }}" href="{{ route('trays.index') }}"><i class="bi bi-inbox"></i><span>Trays</span></a>
                        <a class="nav-link {{ request()->routeIs('retail-products.*') ? 'active' : '' }}" href="{{ route('retail-products.index') }}"><i class="bi bi-basket"></i><span>Other items</span></a>
                    @endcan
                    @if (auth()->user()->can('customers.view') || auth()->user()->can('suppliers.view') || auth()->user()->can('schemes.view') || auth()->user()->can('sales.view') || auth()->user()->can('cash.view'))
                        <div class="menu-label">Accounts</div>
                    @endif
                    @can('cash.view')
                        <a class="nav-link {{ request()->routeIs('cash.*') ? 'active' : '' }}" href="{{ route('cash.index') }}"><i class="bi bi-safe2"></i><span>Cash in shop</span></a>
                    @endcan
                    @can('customers.view')
                        <a class="nav-link {{ request()->routeIs('customers.*') ? 'active' : '' }}" href="{{ route('customers.index') }}"><i class="bi bi-people"></i><span>Customers</span></a>
                    @endcan
                    @can('customers.message')
                        <a class="nav-link {{ request()->routeIs('whatsapp-campaigns.*') ? 'active' : '' }}" href="{{ route('whatsapp-campaigns.create') }}"><i class="bi bi-whatsapp"></i><span>WhatsApp message</span></a>
                    @endcan
                    @can('suppliers.view')
                        <a class="nav-link {{ request()->routeIs('suppliers.*') ? 'active' : '' }}" href="{{ route('suppliers.index') }}"><i class="bi bi-truck"></i><span>Suppliers</span></a>
                    @endcan
                    @can('schemes.view')
                        <a class="nav-link {{ request()->routeIs('schemes.*') || request()->routeIs('enrollments.*') ? 'active' : '' }}" href="{{ route('schemes.index') }}"><i class="bi bi-piggy-bank"></i><span>Schemes</span></a>
                    @endcan
                    @can('sales.view')
                        <a class="nav-link {{ request()->routeIs('girvi.*') ? 'active' : '' }}" href="{{ route('girvi.index') }}"><i class="bi bi-safe"></i><span>Girvi</span></a>
                    @endcan
                    @can('reports.view')
                        <div class="menu-label">Reports</div>
                        <a class="nav-link {{ request()->routeIs('reports.stock') && request()->boolean('grams') ? 'active' : '' }}" href="{{ route('reports.stock', ['grams' => 1]) }}"><i class="bi bi-clipboard-data"></i><span>Stock and purchase report</span></a>
                        <a class="nav-link {{ request()->routeIs('reports.stock') && request()->boolean('report') ? 'active' : '' }}" href="{{ route('reports.stock', ['report' => 1]) }}"><i class="bi bi-box-seam"></i><span>Pieces report</span></a>
                        <a class="nav-link {{ request()->routeIs('reports.categories') ? 'active' : '' }}" href="{{ route('reports.categories') }}"><i class="bi bi-tags"></i><span>Pieces by category report</span></a>
                        <a class="nav-link {{ request()->routeIs('reports.sales') ? 'active' : '' }}" href="{{ route('reports.sales') }}"><i class="bi bi-receipt"></i><span>Sales report</span></a>
                        <a class="nav-link {{ request()->routeIs('reports.outstanding') ? 'active' : '' }}" href="{{ route('reports.outstanding') }}"><i class="bi bi-people"></i><span>Customer dues report</span></a>
                        <a class="nav-link {{ request()->routeIs('reports.suppliers') ? 'active' : '' }}" href="{{ route('reports.suppliers') }}"><i class="bi bi-journal-text"></i><span>Supplier passbook report</span></a>
                        <a class="nav-link {{ request()->routeIs('reports.schemes') ? 'active' : '' }}" href="{{ route('reports.schemes') }}"><i class="bi bi-piggy-bank"></i><span>Scheme report</span></a>
                        <a class="nav-link {{ request()->routeIs('reports.own-gold') ? 'active' : '' }}" href="{{ route('reports.own-gold') }}"><i class="bi bi-gem"></i><span>Own gold report</span></a>
                        <a class="nav-link {{ request()->routeIs('reports.trays') ? 'active' : '' }}" href="{{ route('reports.trays') }}"><i class="bi bi-inbox"></i><span>Tray report</span></a>
                        <a class="nav-link {{ request()->routeIs('reports.other-items') ? 'active' : '' }}" href="{{ route('reports.other-items') }}"><i class="bi bi-basket"></i><span>Other item sales</span></a>
                    @endcan
                    @can('masters.view')
                        <div class="menu-label">Masters</div>
                        <a class="nav-link {{ request()->routeIs('categories.*') ? 'active' : '' }}" href="{{ route('categories.index') }}"><i class="bi bi-tags"></i><span>Categories</span></a>
                        <a class="nav-link {{ request()->routeIs('societies.*') ? 'active' : '' }}" href="{{ route('societies.index') }}"><i class="bi bi-buildings"></i><span>Societies</span></a>
                        <a class="nav-link {{ request()->routeIs('metals.*') ? 'active' : '' }}" href="{{ route('metals.index') }}"><i class="bi bi-circle"></i><span>Metals</span></a>
                        <a class="nav-link {{ request()->routeIs('stones.*', 'stone-types.*', 'stone-grades.*') ? 'active' : '' }}" href="{{ route('stones.index') }}"><i class="bi bi-diamond"></i><span>Stones</span></a>
                    @endcan
                    <div class="menu-label">Setup</div>
                    @can('update', $currentCompany)
                        <a class="nav-link {{ request()->routeIs('company.*') ? 'active' : '' }}" href="{{ route('company.edit') }}"><i class="bi bi-shop"></i><span>Shop profile</span></a>
                    @endcan
                    @can('viewAny', App\Models\Branch::class)
                        <a class="nav-link {{ request()->routeIs('branches.*') ? 'active' : '' }}" href="{{ route('branches.index') }}"><i class="bi bi-buildings"></i><span>Branches</span></a>
                    @endcan
                    @can('viewAny', App\Models\Setting::class)
                        <a class="nav-link {{ request()->routeIs('settings.*', 'charge-methods.*') ? 'active' : '' }}" href="{{ route('settings.edit') }}"><i class="bi bi-sliders"></i><span>Settings</span></a>
                    @endcan
                    @can('viewAny', App\Models\FinancialYear::class)
                        <a class="nav-link {{ request()->routeIs('financial-years.*') ? 'active' : '' }}" href="{{ route('financial-years.index') }}"><i class="bi bi-calendar3"></i><span>Financial years</span></a>
                    @endcan
                    @can('viewAny', App\Models\DocumentSequence::class)
                        <a class="nav-link {{ request()->routeIs('document-sequences.*') ? 'active' : '' }}" href="{{ route('document-sequences.index') }}"><i class="bi bi-hash"></i><span>Document numbers</span></a>
                    @endcan
                    @can('users.view')
                        <a class="nav-link {{ request()->routeIs('users.*') ? 'active' : '' }}" href="{{ route('users.index') }}"><i class="bi bi-person-badge"></i><span>Users</span></a>
                    @endcan
                    @can('roles.view')
                        <a class="nav-link {{ request()->routeIs('roles.*') ? 'active' : '' }}" href="{{ route('roles.index') }}"><i class="bi bi-shield-lock"></i><span>Roles</span></a>
                    @endcan
                    <a class="nav-link {{ request()->routeIs('profile.*') ? 'active' : '' }}" href="{{ route('profile.edit') }}"><i class="bi bi-person"></i><span>Profile</span></a>
                </nav>
                <form class="sidebar-foot" method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="btn btn-outline-light btn-sm w-100" type="submit" title="Log out"><i class="bi bi-box-arrow-right"></i> <span>Log out</span></button>
                </form>
            </div>
        </aside>
        <main class="app-main">
            <header class="app-topbar">
                <button class="btn btn-outline-secondary d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#sidebar" aria-controls="sidebar"><i class="bi bi-list"></i> Menu</button>
                <button class="btn btn-outline-secondary btn-sm d-none d-lg-inline-flex topbar-icon" type="button" id="sidebar-toggle" title="Hide menu" aria-label="Hide menu"><i class="bi bi-layout-sidebar-inset"></i></button>
                @unless (request()->routeIs('overview'))
                    <a class="btn btn-outline-secondary btn-sm topbar-back" href="{{ route('overview') }}" id="page-back"><i class="bi bi-arrow-left"></i> Back</a>
                @endunless
                <div class="topbar-date"><i class="bi bi-calendar-event"></i> {{ now()->timezone(config('app.timezone'))->format('D, d M Y') }}</div>
                @php
                    $initials = collect(preg_split('/\s+/', trim((string) auth()->user()->name)))->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->join('');
                @endphp
                <a class="user-chip" href="{{ route('profile.edit') }}"><span class="user-avatar">{{ $initials }}</span>{{ auth()->user()->name }}</a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="btn btn-outline-secondary btn-sm topbar-icon d-inline-flex" type="submit" title="Log out"><i class="bi bi-box-arrow-right"></i> <span class="d-none d-sm-inline">Log out</span></button>
                </form>
            </header>
            <div class="app-content container-fluid">
                @include('partials.alerts')
                @yield('content')
            </div>
        </main>
    </div>
    <script src="{{ asset('vendor/bootstrap/bootstrap.bundle.min.js') }}"></script>
    <script>
        (() => {
            const root = document.documentElement;
            const toggle = document.getElementById('sidebar-toggle');
            const syncToggle = () => {
                const collapsed = root.classList.contains('sidebar-collapsed');
                toggle.title = collapsed ? 'Show menu' : 'Hide menu';
                toggle.setAttribute('aria-label', toggle.title);
            };
            document.querySelectorAll('#sidebar .nav-link, #sidebar .nav-bill').forEach((link) => {
                link.title = link.textContent.trim();
            });
            toggle.addEventListener('click', () => {
                root.classList.toggle('sidebar-collapsed');
                localStorage.setItem('sidebar', root.classList.contains('sidebar-collapsed') ? 'collapsed' : 'open');
                syncToggle();
            });
            syncToggle();

            document.querySelectorAll('.table-responsive > table').forEach((table) => {
                if (table.closest('.invoice-sheet')) {
                    return;
                }
                const heads = [...table.querySelectorAll('thead th')].map((cell) => cell.textContent.trim());
                if (heads.filter(Boolean).length < 3) {
                    return;
                }
                table.classList.add('stack-table');
                table.querySelectorAll('tbody tr').forEach((row) => {
                    [...row.children].forEach((cell, index) => {
                        if (cell.tagName !== 'TD' || cell.colSpan > 1 || !heads[index]) {
                            return;
                        }
                        cell.dataset.label = heads[index];
                    });
                });
            });

            const back = document.getElementById('page-back');
            if (back) {
                back.addEventListener('click', (event) => {
                    let fromHere = false;
                    try {
                        fromHere = document.referrer !== '' && new URL(document.referrer).origin === location.origin;
                    } catch (error) {
                        fromHere = false;
                    }
                    if (fromHere && history.length > 1) {
                        event.preventDefault();
                        history.back();
                    }
                });
            }
        })();
    </script>
    <script src="{{ asset('js/counter-numeric.js') }}?v={{ @filemtime(public_path('js/counter-numeric.js')) }}"></script>
    @stack('scripts')
</body>
</html>
