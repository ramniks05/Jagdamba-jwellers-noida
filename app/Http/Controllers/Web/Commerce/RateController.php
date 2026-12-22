<?php

namespace App\Http\Controllers\Web\Commerce;

use App\Http\Controllers\Controller;
use App\Http\Requests\Commerce\RateRequest;
use App\Http\Requests\Commerce\TodayRateRequest;
use App\Models\Branch;
use App\Models\MetalRate;
use App\Models\MetalType;
use App\Models\Purity;
use App\Services\Commerce\RateBook;
use App\Services\Foundation\NumberFormatService;
use App\Support\CompanyContext;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class RateController extends Controller
{
    public function index(Request $request, RateBook $rates, NumberFormatService $format, CompanyContext $context): View
    {
        $this->authorize('viewAny', MetalRate::class);
        $view = $request->query('view') === 'history' ? 'history' : 'current';
        $purities = Purity::query()->with('metalType')->active()->whereHas('metalType', fn ($metals) => $metals->active())->orderBy('name')->get();
        $filter = [
            'purity' => (string) $request->query('purity', ''),
            'from' => $this->dateQuery($request->query('from')),
            'to' => $this->dateQuery($request->query('to')),
        ];

        return view('commerce.rates.index', [
            'money' => fn (string $amount) => $format->money($amount, $context->company()),
            'view' => $view,
            'filter' => $filter,
            'today' => $this->todayRows($purities, $rates),
            'current' => $view === 'current' ? $this->currentRates() : collect(),
            'rates' => $view === 'history' ? $this->history($filter) : null,
            'metals' => MetalType::query()->active()->orderBy('name')->get(),
            'purities' => $purities,
            'branches' => Branch::query()->visibleTo(auth()->user())->orderBy('name')->get(),
            'canEnter' => auth()->user()->can('create', MetalRate::class),
        ]);
    }

    public function storeToday(TodayRateRequest $request, RateBook $rates, CompanyContext $context): RedirectResponse
    {
        $entered = collect($request->validated('rates'))->filter(fn (mixed $rate) => $rate !== null);
        $purities = Purity::query()->with('metalType')->whereIn('uuid', $entered->keys())->get()->keyBy('uuid');
        $saved = 0;

        foreach ($entered as $uuid => $rate) {
            $purity = $purities->get($uuid);

            if (! $purity || ! $purity->metalType) {
                continue;
            }

            $now = $rates->current((int) $purity->metal_type_id, (int) $purity->id, null);

            if ($now && BigDecimal::of((string) $now->rate_per_gram)->isEqualTo(BigDecimal::of((string) $rate))) {
                continue;
            }

            $rates->record($context->company(), [
                'metal_uuid' => $purity->metalType->uuid,
                'purity_uuid' => $purity->uuid,
                'rate_per_gram' => (string) $rate,
                'source' => 'manual',
            ], $request->user()?->id);
            $saved++;
        }

        return redirect()->route('rates.index')->with('status', $saved === 0
            ? 'No rate was changed.'
            : $saved.' '.($saved === 1 ? 'rate' : 'rates').' saved. New bills use them from now.');
    }

    public function store(RateRequest $request, RateBook $rates, CompanyContext $context): RedirectResponse
    {
        $rates->record($context->company(), $request->validated(), $request->user()?->id);

        return redirect()->route('rates.index')->with('status', 'Rate saved. Older rates stay as they were.');
    }

    /**
     * One row per purity with the whole-shop rate in force now. Gold first, then silver, then other metals; finest first.
     *
     * @param  Collection<int, Purity>  $purities
     * @return Collection<string, Collection<int, array{purity: Purity, rate: ?MetalRate}>>
     */
    private function todayRows(Collection $purities, RateBook $rates): Collection
    {
        $order = ['GOLD' => 0, 'SILVER' => 1, 'PLATINUM' => 2];

        return $purities
            ->reject(fn (Purity $purity) => $purity->code === 'OTHERS' || $purity->metalType?->code === 'OTHER')
            ->sortBy([
                fn (Purity $a, Purity $b) => ($order[$a->metalType?->code] ?? 9) <=> ($order[$b->metalType?->code] ?? 9),
                fn (Purity $a, Purity $b) => (float) $b->fineness <=> (float) $a->fineness,
            ])
            ->map(fn (Purity $purity) => [
                'purity' => $purity,
                'rate' => $rates->current((int) $purity->metal_type_id, (int) $purity->id, null),
            ])
            ->groupBy(fn (array $row) => (string) $row['purity']->metalType?->name);
    }

    /**
     * The rate in force now for each metal, purity and branch, which is what bills use.
     *
     * @return Collection<int, MetalRate>
     */
    private function currentRates(): Collection
    {
        return MetalRate::query()
            ->with(['metalType', 'purity', 'branch'])
            ->inForce()
            ->orderByDesc('effective_at')
            ->orderByDesc('id')
            ->get()
            ->unique(fn (MetalRate $rate) => $rate->metal_type_id.'|'.$rate->purity_id.'|'.($rate->branch_id ?? 'shop'))
            ->sortBy([
                fn (MetalRate $a, MetalRate $b) => strcmp((string) $a->metalType?->name, (string) $b->metalType?->name),
                fn (MetalRate $a, MetalRate $b) => (float) $b->purity?->fineness <=> (float) $a->purity?->fineness,
                fn (MetalRate $a, MetalRate $b) => strcmp((string) $a->branch?->name, (string) $b->branch?->name),
            ])
            ->values();
    }

    /**
     * @param  array{purity: string, from: ?string, to: ?string}  $filter
     */
    private function history(array $filter): LengthAwarePaginator
    {
        return MetalRate::query()
            ->with(['metalType', 'purity', 'branch'])
            ->when($filter['purity'] !== '', fn ($query) => $query->whereHas('purity', fn ($purities) => $purities->where('uuid', $filter['purity'])))
            ->when($filter['from'], fn ($query, $from) => $query->whereDate('effective_at', '>=', $from))
            ->when($filter['to'], fn ($query, $to) => $query->whereDate('effective_at', '<=', $to))
            ->orderByDesc('effective_at')
            ->orderByDesc('id')
            ->paginate(30)
            ->withQueryString();
    }

    private function dateQuery(mixed $value): ?string
    {
        $date = trim((string) $value);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null;
    }
}
