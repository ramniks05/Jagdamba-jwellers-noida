<?php

namespace App\Http\Controllers\Web;

use App\Enums\DocumentType;
use App\Http\Controllers\Controller;
use App\Models\AdvanceOrder;
use App\Models\Branch;
use App\Models\DocumentSequence;
use App\Models\FinancialYear;
use App\Models\GirviPledge;
use App\Models\GoldScheme;
use App\Models\MetalRate;
use App\Models\OldGoldExchange;
use App\Models\Purchase;
use App\Models\RepairOrder;
use App\Models\SchemeEnrollment;
use App\Models\Supplier;
use App\Services\Commerce\CashBook;
use App\Services\Commerce\OldGoldStockService;
use App\Services\Commerce\ShopDashboard;
use App\Services\Foundation\DocumentNumberService;
use App\Services\Foundation\NumberFormatService;
use App\Services\Foundation\SettingService;
use App\Support\CompanyContext;
use App\Support\TenantScopeKey;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class OverviewController extends Controller
{
    public const PERIODS = ['today' => 'Today', 'week' => 'This week', 'month' => 'This month', 'year' => 'This year'];

    public function index(
        Request $request,
        CompanyContext $context,
        DocumentNumberService $numbers,
        NumberFormatService $format,
        SettingService $settings,
        ShopDashboard $dashboard,
        OldGoldStockService $oldGoldStock,
        CashBook $cashBook,
    ): View {
        $company = $context->company();
        $this->authorize('dashboard', $company);
        $user = $request->user();

        $branches = Branch::query()->visibleTo($user)->orderByDesc('is_head_office')->orderBy('name')->get();
        $year = FinancialYear::query()->where('is_current', true)->first();
        $timezone = (string) $settings->get('datetime.timezone', $company);
        $now = CarbonImmutable::now($timezone);
        $today = $now->toDateString();
        $period = array_key_exists((string) $request->query('period'), self::PERIODS) ? (string) $request->query('period') : 'today';
        [$from, $previousFrom, $previousTo] = $this->range($period, $now, $year);

        $can = [
            'sales' => $user->can('sales.view'),
            'purchase' => $user->can('viewAny', Purchase::class),
            'stock' => $user->can('inventory.view'),
            'oldGold' => $user->can('viewAny', OldGoldExchange::class),
            'orders' => $user->can('viewAny', AdvanceOrder::class),
            'repairs' => $user->can('viewAny', RepairOrder::class),
            'girvi' => $user->can('viewAny', GirviPledge::class),
            'schemes' => $user->can('viewAny', GoldScheme::class),
            'suppliers' => $user->can('viewAny', Supplier::class),
            'reports' => $user->can('reports.view'),
            'rates' => $user->can('viewAny', MetalRate::class),
            'cash' => $user->can('cash.view'),
        ];
        $range = [$from->toDateString(), $today];
        $sales = $can['sales'] ? $dashboard->sales(...$range) : null;
        $previous = $can['sales'] ? $dashboard->sales($previousFrom->toDateString(), $previousTo->toDateString()) : null;
        $monthly = $period === 'year';
        $trendFrom = match ($period) {
            'today', 'week' => $now->subDays(13),
            default => $from,
        };

        return view('foundation.overview', [
            'company' => $company,
            'branches' => $branches,
            'currentBranch' => $branches->firstWhere('is_head_office', true) ?? $branches->first(),
            'year' => $year,
            'invoicePreview' => $this->invoicePreview($numbers),
            'period' => $period,
            'periods' => self::PERIODS,
            'periodWord' => $period === 'today' ? 'today' : mb_strtolower(self::PERIODS[$period]),
            'from' => $range[0],
            'today' => $today,
            'now' => $now,
            'can' => $can,
            'rateGroups' => $can['rates'] ? $this->todayRates() : collect(),
            'sales' => $sales,
            'salesChange' => $sales && $previous ? $this->change($sales['amount'], $previous['amount']) : null,
            'netSell' => $can['sales'] ? $dashboard->netSell(...$range) : null,
            'cashOut' => ($can['sales'] || $can['purchase']) ? $dashboard->cashOut(...$range) : null,
            'received' => $can['sales'] ? $dashboard->received(...$range) : null,
            'cash' => $can['cash'] ? ['total' => $cashBook->balance(), 'period' => $cashBook->between(...$range)] : null,
            'metalSold' => $can['sales'] ? $dashboard->metalSold(...$range) : collect(),
            'topCategories' => $can['sales'] ? $dashboard->topCategories(...$range) : collect(),
            'trend' => $can['sales'] ? $dashboard->trend($trendFrom->startOfDay(), $now->startOfDay(), $monthly) : collect(),
            'trendMonthly' => $monthly,
            'oldGold' => $can['oldGold'] ? $dashboard->oldGold(...$range) : null,
            'purchases' => $can['purchase'] ? $dashboard->purchases(...$range) : null,
            'stock' => $can['stock'] ? $dashboard->stock() : null,
            'oldGoldStock' => $can['oldGold'] ? $oldGoldStock->balances()->filter(fn (array $row) => (float) $row['free'] > 0)->values() : collect(),
            'collect' => $can['sales'] ? $dashboard->toCollect() : null,
            'pay' => $can['suppliers'] ? $dashboard->toPay() : null,
            'orders' => $can['orders'] ? $dashboard->orders($today) : null,
            'repairs' => $can['repairs'] ? $dashboard->repairs($today) : null,
            'installments' => $can['schemes'] ? $dashboard->installmentsDue($today) : null,
            'schemeMembers' => $can['schemes'] ? SchemeEnrollment::query()->where('status', 'active')->count() : null,
            'girvi' => $can['girvi'] ? [
                'count' => GirviPledge::query()->where('status', 'open')->count(),
                'principal' => (string) (GirviPledge::query()->where('status', 'open')->sum('principal') ?: '0'),
                'grams' => (string) (GirviPledge::query()->where('status', 'open')->sum('net_weight') ?: '0'),
            ] : null,
            'recentBills' => $can['sales'] ? $dashboard->recentBills() : collect(),
            'money' => fn (string $amount) => $format->money($amount, $company),
            'weight' => fn (string $amount) => $format->weight($amount, $company),
            'timezone' => $timezone,
        ]);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: CarbonImmutable}
     */
    private function range(string $period, CarbonImmutable $now, ?FinancialYear $year): array
    {
        $today = $now->startOfDay();

        return match ($period) {
            'week' => [$today->startOfWeek(), $today->startOfWeek()->subWeek(), $today->subWeek()],
            'month' => [$today->startOfMonth(), $today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()],
            'year' => (function () use ($today, $year) {
                $start = $year?->start_date ? CarbonImmutable::parse($year->start_date)->startOfDay() : $today->startOfYear();
                $start = $start->gt($today) ? $today->startOfYear() : $start;

                return [$start, $start->subYear(), $today->subYear()];
            })(),
            default => [$today, $today->subDay(), $today->subDay()],
        };
    }

    private function change(string $current, string $previous): ?float
    {
        $before = (float) $previous;

        return $before > 0 ? round(((float) $current - $before) * 100 / $before, 1) : null;
    }

    private function invoicePreview(DocumentNumberService $numbers): ?string
    {
        $invoice = DocumentSequence::query()
            ->where('document_type', DocumentType::Invoice)
            ->where('scope_key', TenantScopeKey::COMPANY)
            ->first();

        try {
            return $invoice ? $numbers->preview($invoice) : null;
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * @return Collection<string, Collection<int, MetalRate>>
     */
    private function todayRates(): Collection
    {
        return MetalRate::query()
            ->with(['metalType', 'purity'])
            ->inForce()
            ->orderByDesc('effective_at')
            ->orderByDesc('id')
            ->get()
            ->unique(fn (MetalRate $rate) => $rate->metal_type_id.'-'.$rate->purity_id)
            ->sortByDesc(fn (MetalRate $rate) => (string) ($rate->purity?->fineness ?? '0'))
            ->groupBy(fn (MetalRate $rate) => $rate->metalType?->name ?? 'Metal');
    }
}
