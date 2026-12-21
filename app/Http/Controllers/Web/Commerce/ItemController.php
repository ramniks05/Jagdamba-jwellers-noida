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
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');
        $categoryUuid = trim((string) $request->query('category', ''));
        $category = $categoryUuid === '' || $categoryUuid === 'none' ? null : Category::withTrashed()->where('uuid', $categoryUuid)->first();

        $status = $request->has('status') ? $status : ItemStatus::Available->value;

        $items = Item::query()
            ->where('own_gold', false)
            ->with(['metalType', 'purity', 'category'])
            ->matching($search)
            ->when(ItemStatus::tryFrom($status), fn ($query, $parsed) => $query->where('status', $parsed))
            ->when($categoryUuid === 'none', fn ($query) => $query->whereNull('category_id'))
            ->when($categoryUuid !== '' && $categoryUuid !== 'none', fn ($query) => $query->where('category_id', $category?->id ?? 0))
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        return view('commerce.items.index', [
            'items' => $items,
            'search' => $search,
            'status' => $status,
            'statuses' => ItemStatus::cases(),
            'categoryUuid' => $categoryUuid,
            'categoryName' => $categoryUuid === 'none' ? 'No category' : $category?->name,
            'categorySummary' => $summary->rows()->filter(fn (array $row) => $row['total'] > 0)->values(),
            'counts' => Item::query()->where('own_gold', false)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
            'weight' => fn (string $amount) => $format->weight($amount, $context->company()),
        ]);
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
