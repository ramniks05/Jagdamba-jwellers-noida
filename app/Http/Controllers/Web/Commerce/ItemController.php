<?php

namespace App\Http\Controllers\Web\Commerce;

use App\Enums\InventoryMovement;
use App\Enums\ItemStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Commerce\ItemRequest;
use App\Models\Category;
use App\Models\ChargeMethod;
use App\Models\Collection;
use App\Models\Design;
use App\Models\Item;
use App\Models\MetalRate;
use App\Models\MetalType;
use App\Models\OldGoldExchange;
use App\Models\Purity;
use App\Models\StockLocation;
use App\Models\StoneType;
use App\Services\Commerce\InventoryService;
use App\Services\Commerce\ItemService;
use App\Services\Commerce\JewelleryPricer;
use App\Services\Commerce\OldGoldStockService;
use App\Services\Commerce\PieceCategorySummary;
use App\Services\Commerce\RateBook;
use App\Services\Foundation\NumberFormatService;
use App\Support\CompanyContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ItemController extends Controller
{
    public function index(Request $request, NumberFormatService $format, CompanyContext $context, PieceCategorySummary $summary): View
    {
        $this->authorize('viewAny', Item::class);
        $status = $request->has('status') ? (string) $request->query('status', '') : ItemStatus::Available->value;
        $status = $status === '' || ItemStatus::tryFrom($status) ? $status : ItemStatus::Available->value;
        $filters = $this->pieceFilters($request);
        $base = $this->filteredPieces($filters);
        $listed = (clone $base)->when($status !== '', fn ($query) => $query->where('status', $status));
        $sorts = [
            'new' => ['id', 'desc'],
            'old' => ['id', 'asc'],
            'heavy' => ['net_weight', 'desc'],
            'light' => ['net_weight', 'asc'],
            'code' => ['item_code', 'asc'],
        ];
        [$column, $direction] = $sorts[$filters['sort'] ?? 'new'];

        $used = Item::query()->where('own_gold', false)->toBase()->distinct()->get(['metal_type_id', 'purity_id']);
        $metals = MetalType::query()->whereIn('id', $used->pluck('metal_type_id')->filter())->orderBy('name')->get(['id', 'uuid', 'name']);
        $purities = Purity::query()
            ->whereIn('id', $used->pluck('purity_id')->filter())
            ->when($filters['metal'] ?? null, fn ($query, $uuid) => $query->whereIn('metal_type_id', $metals->where('uuid', $uuid)->pluck('id')))
            ->orderByDesc('fineness')
            ->get(['id', 'uuid', 'name', 'metal_type_id']);
        $categorySummary = $summary->rows()->filter(fn (array $row) => $row['total'] > 0)->values();
        $locations = StockLocation::query()->where('is_active', true)->orderBy('name')->get(['id', 'uuid', 'name']);

        return view('commerce.items.index', [
            'items' => $listed->with(['metalType', 'purity', 'category'])->orderBy($column, $direction)->orderByDesc('id')->paginate(20)->withQueryString(),
            'found' => (clone $listed)->count(),
            'foundNet' => (string) ((clone $listed)->sum('net_weight') ?: '0'),
            'filters' => $filters,
            'status' => $status,
            'counts' => (clone $base)->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
            'categorySummary' => $categorySummary,
            'metals' => $metals,
            'purities' => $purities,
            'locations' => $locations,
            'chips' => $this->filterChips($filters, $categorySummary, $metals, $purities, $locations),
            'weight' => fn (string $amount) => $format->weight($amount, $context->company()),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function pieceFilters(Request $request): array
    {
        $text = fn (string $key) => trim((string) $request->query($key, ''));
        $date = fn (string $key) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $text($key)) === 1 ? $text($key) : '';
        $grams = fn (string $key) => is_numeric($text($key)) && (float) $text($key) >= 0 ? $text($key) : '';

        return array_filter([
            'search' => $text('search'),
            'category' => $text('category'),
            'metal' => $text('metal'),
            'purity' => $text('purity'),
            'location' => $text('location'),
            'huid' => in_array($text('huid'), ['with', 'without'], true) ? $text('huid') : '',
            'min' => $grams('min'),
            'max' => $grams('max'),
            'from' => $date('from'),
            'to' => $date('to'),
            'sort' => in_array($text('sort'), ['old', 'heavy', 'light', 'code'], true) ? $text('sort') : '',
        ], fn (string $value) => $value !== '');
    }

    /**
     * @param  array<string, string>  $filters
     * @return Builder<Item>
     */
    private function filteredPieces(array $filters): Builder
    {
        $byUuid = fn (string $model, string $key) => isset($filters[$key]) ? ($model::query()->where('uuid', $filters[$key])->value('id') ?? 0) : null;
        $metalId = $byUuid(MetalType::class, 'metal');
        $purityId = $byUuid(Purity::class, 'purity');
        $locationId = $byUuid(StockLocation::class, 'location');
        $category = $filters['category'] ?? null;

        return Item::query()
            ->where('own_gold', false)
            ->matching($filters['search'] ?? '')
            ->when($category === 'none', fn ($query) => $query->whereNull('category_id'))
            ->when($category !== null && $category !== 'none', fn ($query) => $query->where('category_id', Category::withTrashed()->where('uuid', $category)->value('id') ?? 0))
            ->when($metalId !== null, fn ($query) => $query->where('metal_type_id', $metalId))
            ->when($purityId !== null, fn ($query) => $query->where('purity_id', $purityId))
            ->when($locationId !== null, fn ($query) => $query->where('stock_location_id', $locationId))
            ->when(($filters['huid'] ?? null) === 'with', fn ($query) => $query->whereNotNull('huid')->where('huid', '!=', ''))
            ->when(($filters['huid'] ?? null) === 'without', fn ($query) => $query->where(fn ($rows) => $rows->whereNull('huid')->orWhere('huid', '')))
            ->when($filters['min'] ?? null, fn ($query, $min) => $query->where('net_weight', '>=', $min))
            ->when($filters['max'] ?? null, fn ($query, $max) => $query->where('net_weight', '<=', $max))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->whereDate('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->whereDate('created_at', '<=', $to));
    }

    /**
     * @param  array<string, string>  $filters
     * @return array<string, string>
     */
    private function filterChips(array $filters, SupportCollection $categories, EloquentCollection $metals, EloquentCollection $purities, EloquentCollection $locations): array
    {
        $chips = [];

        foreach ($filters as $key => $value) {
            $chips[$key] = match ($key) {
                'search' => 'Find: '.$value,
                'category' => 'Category: '.($categories->firstWhere('uuid', $value === 'none' ? null : $value)['name'] ?? '?'),
                'metal' => 'Metal: '.($metals->firstWhere('uuid', $value)?->name ?? '?'),
                'purity' => 'Purity: '.($purities->firstWhere('uuid', $value)?->name ?? Purity::query()->where('uuid', $value)->value('name') ?? '?'),
                'location' => 'Kept at: '.($locations->firstWhere('uuid', $value)?->name ?? '?'),
                'huid' => $value === 'with' ? 'With HUID' : 'Without HUID',
                'min' => 'Net from '.$value.' g',
                'max' => 'Net up to '.$value.' g',
                'from' => 'Added from '.date('d M Y', (int) strtotime($value)),
                'to' => 'Added till '.date('d M Y', (int) strtotime($value)),
                'sort' => null,
            };
        }

        return array_filter($chips);
    }

    public function create(Request $request, ItemService $items, OldGoldStockService $oldGold): View
    {
        $this->authorize('create', Item::class);
        $item = new Item(['item_code' => $items->nextCode()]);
        $like = $request->filled('like')
            ? Item::query()->with(['metalType', 'purity', 'category', 'location', 'makingMethod', 'wastageMethod'])->where('uuid', $request->query('like'))->first()
            : null;

        if ($like) {
            $item->fill(['making_value' => $like->making_value, 'wastage_value' => $like->wastage_value]);

            foreach (['metalType', 'purity', 'category', 'location', 'makingMethod', 'wastageMethod'] as $relation) {
                $item->setRelation($relation, $like->{$relation});
            }
        } else {
            $gold = MetalType::query()->where('code', 'GOLD')->first();
            $item->setRelation('metalType', $gold);
            $item->setRelation('purity', $gold ? Purity::query()->where('metal_type_id', $gold->id)->where('code', '22K')->first() : null);
            $item->setRelation('makingMethod', ChargeMethod::query()->where('applies_to', 'making')->where('code', 'per_gram')->where('is_active', true)->first());
            $item->setRelation('wastageMethod', ChargeMethod::query()->where('applies_to', 'wastage')->where('code', 'fixed')->where('is_active', true)->first());
        }

        $ownJewellery = $request->boolean('own');

        return view('commerce.items.form', $this->formData($item) + [
            'like' => $like,
            'ownJewellery' => $ownJewellery,
            'oldGoldFree' => $ownJewellery ? collect() : $oldGold->balances()->filter(fn (array $row) => (float) $row['free'] > 0)->values(),
        ]);
    }

    public function store(ItemRequest $request, ItemService $items, CompanyContext $context): RedirectResponse
    {
        $attributes = $request->validated();
        $own = $request->boolean('own');
        $fromOldGold = ! $own && $request->boolean('from_old_gold');

        if ($fromOldGold) {
            $this->authorize('create', OldGoldExchange::class);
        }

        $attributes['from_old_gold'] = $fromOldGold;
        $attributes['image_path'] = $request->hasFile('image')
            ? $request->file('image')->store('items/'.$context->company()->uuid, 'public')
            : null;

        if ($own) {
            $attributes['own_gold'] = true;
        }

        $item = $items->create($context->company(), $attributes, $request->user()?->id, InventoryMovement::Opening);

        $status = $fromOldGold
            ? 'Piece '.$item->item_code.' saved from old gold. Its old gold stays in old gold stock, tagged as this piece, until the piece is sold.'
            : ($own
                ? 'Own jewellery '.$item->item_code.' saved. It stays off the stock page.'
                : 'Piece '.$item->item_code.' saved and added to stock.');

        if ($request->input('next') === 'another') {
            return redirect()->route('items.create', array_filter([
                'like' => $item->uuid,
                'own' => $own ? 1 : null,
            ]))->with('status', $status.' Add the next one.');
        }

        return redirect()->route('items.show', $item)->with('status', $status);
    }

    public function show(Item $item, RateBook $rates, JewelleryPricer $pricer, NumberFormatService $format, CompanyContext $context): View
    {
        $this->authorize('view', $item);
        $item->load(['metalType', 'purity', 'category.parent', 'brand', 'collection', 'design', 'location.branch', 'makingMethod', 'wastageMethod', 'stones']);
        $rate = $rates->current((int) $item->metal_type_id, (int) $item->purity_id, $item->branch_id ? (int) $item->branch_id : null);

        return view('commerce.items.show', [
            'item' => $item,
            'movements' => $item->movements()->orderByDesc('occurred_at')->orderByDesc('id')->get(),
            'rate' => $rate,
            'price' => $rate ? $pricer->line(
                (string) $item->net_weight,
                (string) $rate->rate_per_gram,
                $item->wastageMethod?->code ?? 'fixed',
                (string) ($item->wastage_value ?? '0'),
                $item->makingMethod?->code ?? 'fixed',
                (string) ($item->making_value ?? '0'),
                (string) ($item->stone_value ?? '0'),
            ) : null,
            'money' => fn (string $amount) => $format->money($amount, $context->company()),
            'weight' => fn (string $amount) => $format->weight($amount, $context->company()),
        ]);
    }

    public function photo(Item $item): StreamedResponse
    {
        $this->authorize('view', $item);
        abort_unless($item->image_path && Storage::disk('public')->exists($item->image_path), 404);

        return Storage::disk('public')->response($item->image_path);
    }

    public function edit(Item $item): View
    {
        $this->authorize('update', $item);

        return view('commerce.items.form', $this->formData($item->load(['category', 'brand', 'collection', 'design', 'metalType', 'purity', 'location', 'makingMethod', 'wastageMethod', 'stones'])));
    }

    public function destroy(Item $item, ItemService $items): RedirectResponse
    {
        $this->authorize('delete', $item);
        $code = $item->item_code;
        $items->delete($item);

        return redirect()->route('items.index')->with('status', 'Piece '.$code.' removed.');
    }

    public function destroyMany(Request $request, ItemService $items): RedirectResponse
    {
        $this->authorize('items.delete');
        $chosen = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*' => ['required', 'string', 'distinct'],
        ])['items'];

        $removed = [];
        $skipped = [];

        foreach (Item::query()->whereIn('uuid', $chosen)->orderBy('item_code')->get() as $item) {
            $this->authorize('delete', $item);

            try {
                $items->delete($item);
                $removed[] = $item->item_code;
            } catch (ValidationException $exception) {
                $skipped[] = $item->item_code.': '.collect($exception->errors())->flatten()->first();
            }
        }

        $response = back();

        if ($removed !== []) {
            $response->with('status', count($removed).' '.Str::plural('piece', count($removed)).' removed: '.implode(', ', $removed).'.');
        }

        return $skipped === [] ? $response : $response->withErrors(['record' => $skipped]);
    }

    public function update(ItemRequest $request, Item $item, ItemService $items, CompanyContext $context): RedirectResponse
    {
        $attributes = $request->validated();

        if ($request->hasFile('image')) {
            $attributes['image_path'] = $request->file('image')->store('items/'.$context->company()->uuid, 'public');
        }

        $items->update($item, $attributes);

        return redirect()->route('items.show', $item)->with('status', 'Piece saved.');
    }

    public function damage(Item $item, InventoryService $inventory): RedirectResponse
    {
        $this->authorize('inventory.adjust');
        $inventory->apply($item, InventoryMovement::Damage, null, null, null, 'Marked damaged', auth()->id());

        return back()->with('status', 'Piece marked damaged.');
    }

    public function lost(Item $item, InventoryService $inventory): RedirectResponse
    {
        $this->authorize('inventory.adjust');
        $inventory->apply($item, InventoryMovement::Lost, null, null, null, 'Marked lost', auth()->id());

        return back()->with('status', 'Piece marked lost.');
    }

    public function reserve(Item $item, InventoryService $inventory): RedirectResponse
    {
        $this->authorize('inventory.adjust');
        $inventory->apply($item, InventoryMovement::Reserve, null, null, null, 'Reserved', auth()->id());

        return back()->with('status', 'Piece reserved.');
    }

    public function release(Item $item, InventoryService $inventory): RedirectResponse
    {
        $this->authorize('inventory.adjust');
        $inventory->apply($item, InventoryMovement::Release, null, null, null, 'Reservation released', auth()->id());

        return back()->with('status', 'Piece is available again.');
    }

    public function restore(Item $item, InventoryService $inventory): RedirectResponse
    {
        $this->authorize('inventory.adjust');
        $inventory->apply($item, InventoryMovement::AdjustmentIn, null, null, null, 'Back in stock', auth()->id());

        return back()->with('status', 'Piece is back in stock.');
    }

    /**
     * @return array<string, mixed>
     */
    private function formData(Item $item): array
    {
        return [
            'item' => $item,
            'sourceEditable' => ! $item->exists || app(ItemService::class)->sourceEditable($item),
            'categories' => Category::query()->with('parent')->where(fn ($rows) => $rows->active()->orWhere('id', $item->category_id))->orderBy('sort_order')->orderBy('name')->get(),
            'collections' => Collection::query()->where(fn ($rows) => $rows->active()->orWhere('id', $item->collection_id))->orderBy('name')->get(),
            'designs' => Design::query()->where(fn ($rows) => $rows->active()->orWhere('id', $item->design_id))->orderBy('name')->get(),
            'metals' => MetalType::query()
                ->with(['purities' => fn ($purities) => $purities->where(fn ($rows) => $rows->active()->orWhere('id', $item->purity_id))])
                ->where(fn ($rows) => $rows->active()->orWhere('id', $item->metal_type_id))
                ->orderBy('name')
                ->get(),
            'locations' => StockLocation::query()->with('branch')->where('is_active', true)->orderBy('name')->get(),
            'stoneTypes' => StoneType::query()->active()->orderBy('sort_order')->orderBy('name')->pluck('name'),
            'makingMethods' => ChargeMethod::query()->where('applies_to', 'making')->where('is_active', true)->orderBy('sort_order')->get(),
            'wastageMethods' => ChargeMethod::query()->where('applies_to', 'wastage')->where('is_active', true)->orderBy('sort_order')->get(),
            'rates' => MetalRate::query()->inForce()->orderByDesc('effective_at')->orderByDesc('id')->get(['metal_type_id', 'purity_id', 'branch_id', 'rate_per_gram']),
        ];
    }
}
