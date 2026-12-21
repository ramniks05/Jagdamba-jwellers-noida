<?php

namespace App\Services\Commerce;

use App\Enums\DocumentType;
use App\Enums\ItemSource;
use App\Enums\ItemStatus;
use App\Enums\PaymentMethod;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Item;
use App\Models\MetalType;
use App\Models\OldGoldExchange;
use App\Models\OldGoldMovement;
use App\Models\Payment;
use App\Models\Purity;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Services\Foundation\DocumentNumberService;
use App\Support\CompanyContext;
use App\Support\PaymentDate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OldGoldStockService
{
    public function __construct(
        private readonly CompanyContext $context,
        private readonly DocumentNumberService $numbers,
    ) {}

    public function receive(OldGoldExchange $exchange, ?int $userId = null): OldGoldMovement
    {
        return OldGoldMovement::query()->create([
            'company_id' => $exchange->company_id,
            'branch_id' => $exchange->branch_id,
            'metal_type_id' => $exchange->metal_type_id,
            'purity_id' => $exchange->purity_id,
            'direction' => 'in',
            'kind' => 'exchange',
            'gross_weight' => $exchange->gross_weight,
            'fine_weight' => $exchange->melted_weight,
            'value' => $exchange->exchange_value,
            'old_gold_exchange_id' => $exchange->id,
            'moved_at' => $exchange->exchanged_at ?? now(),
            'user_id' => $userId,
        ]);
    }

    /**
     * @return Collection<int, array{metal: MetalType, purity: Purity, gross: string, fine: string, value: string, tagged: string, free: string, free_fine: string}>
     */
    public function balances(): Collection
    {
        $rows = OldGoldMovement::query()
            ->select(['metal_type_id', 'purity_id', 'direction'])
            ->selectRaw('sum(gross_weight) as gross, sum(fine_weight) as fine, sum(value) as value')
            ->groupBy(['metal_type_id', 'purity_id', 'direction'])
            ->get();
        $metals = MetalType::query()->whereIn('id', $rows->pluck('metal_type_id'))->get()->keyBy('id');
        $purities = Purity::query()->whereIn('id', $rows->pluck('purity_id'))->get()->keyBy('id');
        $tagged = $this->tagged();

        return $rows->groupBy(fn ($row) => $row->metal_type_id.'-'.$row->purity_id)
            ->map(function (Collection $group, string $key) use ($metals, $purities, $tagged) {
                $sum = fn (string $field) => $group->reduce(
                    fn (BigDecimal $total, $row) => $row->direction === 'in'
                        ? $total->plus((string) $row->{$field})
                        : $total->minus((string) $row->{$field}),
                    BigDecimal::zero(),
                );
                $first = $group->first();
                $gross = $sum('gross')->toScale(3, RoundingMode::HalfUp);
                $fine = $sum('fine')->toScale(3, RoundingMode::HalfUp);
                $reserved = BigDecimal::of($tagged[$key] ?? '0')->toScale(3, RoundingMode::HalfUp);
                $free = $gross->minus($reserved);
                $free = $free->isNegative() ? BigDecimal::zero()->toScale(3) : $free;

                return [
                    'metal' => $metals[$first->metal_type_id],
                    'purity' => $purities[$first->purity_id],
                    'gross' => (string) $gross,
                    'fine' => (string) $fine,
                    'value' => (string) $sum('value')->toScale(2, RoundingMode::HalfUp),
                    'tagged' => (string) $reserved,
                    'free' => (string) $free,
                    'free_fine' => (string) ($free->isEqualTo($gross) || ! $gross->isPositive()
                        ? $fine
                        : $fine->multipliedBy($free)->dividedBy($gross, 3, RoundingMode::HalfUp)),
                ];
            })
            ->filter(fn (array $row) => (float) $row['gross'] > 0 || (float) $row['fine'] > 0)
            ->sortBy([
                fn (array $a, array $b) => strcmp($a['metal']->name, $b['metal']->name),
                fn (array $a, array $b) => (float) $b['purity']->fineness <=> (float) $a['purity']->fineness,
            ])
            ->values();
    }

    /**
     * Gross weight of unsold pieces tagged from old gold, keyed "metal-purity". Their old gold stays in stock until the bill.
     *
     * @return Collection<string, string>
     */
    public function tagged(?int $exceptItemId = null): Collection
    {
        return $this->taggedQuery()
            ->when($exceptItemId, fn ($query) => $query->whereKeyNot($exceptItemId))
            ->groupBy(['metal_type_id', 'purity_id'])
            ->selectRaw('metal_type_id, purity_id, sum(gross_weight) as gross')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->metal_type_id.'-'.$row->purity_id => (string) $row->gross]);
    }

    /**
     * @return Collection<int, Item>
     */
    public function taggedPieces(): Collection
    {
        return $this->taggedQuery()
            ->with(['metalType', 'purity'])
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @return Builder<Item>
     */
    private function taggedQuery(): Builder
    {
        return Item::query()
            ->where('source', ItemSource::OldGold->value)
            ->where('own_gold', false)
            ->where('status', '!=', ItemStatus::Sold->value)
            ->whereNotIn('id', OldGoldMovement::query()->where('kind', 'piece')->whereNotNull('item_id')->select('item_id'));
    }

    /**
     * A piece ticked "From old gold" needs that much untagged old gold of the same metal and purity.
     */
    public function ensureTaggable(int $metalId, int $purityId, string $grossWeight, ?int $exceptItemId = null): void
    {
        $gross = BigDecimal::of($grossWeight === '' ? '0' : $grossWeight)->toScale(3, RoundingMode::HalfUp);
        $have = $this->inHand($metalId, $purityId)['gross'];
        $reserved = BigDecimal::of($this->tagged($exceptItemId)[$metalId.'-'.$purityId] ?? '0');
        $free = $have->minus($reserved);

        if ($gross->isGreaterThan($free)) {
            $purity = Purity::query()->with('metalType')->find($purityId);
            $name = trim(($purity?->name ?? '').' '.($purity?->metalType?->name ?? ''));
            $free = $free->isNegative() ? BigDecimal::zero() : $free;

            throw ValidationException::withMessages([
                'gross_weight' => 'Only '.$free->toScale(3).' g of '.$name.' old gold is free to tag (in hand '.$have->toScale(3).' g, already tagged as pieces '.$reserved->toScale(3).' g). Untick “From old gold” or check the metal, purity and weight.',
            ]);
        }
    }

    /**
     * A tagged piece leaves old gold stock when it is billed, at the average cost per gram of that old gold.
     */
    public function sellPiece(Item $item, SaleLine $line, Sale $sale, ?int $userId = null): ?OldGoldMovement
    {
        if ($item->source !== ItemSource::OldGold || $item->own_gold || $this->madeBeforeTagging($item)) {
            return null;
        }

        $have = $this->inHand((int) $item->metal_type_id, (int) $item->purity_id, lock: true);

        if (! $have['gross']->isPositive()) {
            return null;
        }

        $gross = BigDecimal::of((string) $item->gross_weight)->toScale(3, RoundingMode::HalfUp);

        if ($gross->isGreaterThanOrEqualTo($have['gross'])) {
            $gross = $have['gross']->toScale(3);
            $fine = $have['fine']->toScale(3, RoundingMode::HalfUp);
            $value = $have['value']->toScale(2, RoundingMode::HalfUp);
        } else {
            $fine = $have['fine']->multipliedBy($gross)->dividedBy($have['gross'], 3, RoundingMode::HalfUp);
            $value = $have['fine']->isZero()
                ? BigDecimal::zero()->toScale(2)
                : $have['value']->multipliedBy($fine)->dividedBy($have['fine'], 2, RoundingMode::HalfUp);
        }

        return OldGoldMovement::query()->create([
            'company_id' => $item->company_id,
            'branch_id' => $sale->branch_id,
            'metal_type_id' => $item->metal_type_id,
            'purity_id' => $item->purity_id,
            'direction' => 'out',
            'kind' => 'sold',
            'gross_weight' => (string) $gross,
            'fine_weight' => (string) $fine,
            'value' => (string) $value,
            'party' => $sale->number,
            'notes' => $item->item_code,
            'item_id' => $item->id,
            'sale_line_id' => $line->id,
            'moved_at' => $sale->sold_at ?? now(),
            'user_id' => $userId,
        ]);
    }

    /**
     * Puts back exactly what the bill took for this piece.
     */
    public function returnPiece(SaleLine $line, string $creditNote, ?int $userId = null): ?OldGoldMovement
    {
        $sold = OldGoldMovement::query()
            ->where('sale_line_id', $line->id)
            ->where('kind', 'sold')
            ->first();

        if (! $sold || OldGoldMovement::query()->where('sale_line_id', $line->id)->where('kind', 'returned')->exists()) {
            return null;
        }

        return OldGoldMovement::query()->create([
            'company_id' => $sold->company_id,
            'branch_id' => $sold->branch_id,
            'metal_type_id' => $sold->metal_type_id,
            'purity_id' => $sold->purity_id,
            'direction' => 'in',
            'kind' => 'returned',
            'gross_weight' => $sold->gross_weight,
            'fine_weight' => $sold->fine_weight,
            'value' => $sold->value,
            'party' => $creditNote,
            'notes' => $sold->notes,
            'item_id' => $sold->item_id,
            'sale_line_id' => $line->id,
            'moved_at' => now(),
            'user_id' => $userId,
        ]);
    }

    /**
     * Pieces made under the old "Make a stock piece" button already left old gold stock when they were made.
     */
    public function madeBeforeTagging(Item $item): bool
    {
        return OldGoldMovement::query()->where('item_id', $item->id)->where('kind', 'piece')->exists();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function send(Company $company, array $attributes, ?int $userId = null): OldGoldMovement
    {
        return DB::transaction(function () use ($company, $attributes, $userId) {
            $this->context->ensureId((int) $company->id);
            $purity = Purity::query()->where('uuid', $attributes['purity_uuid'])->first();
            $metal = $purity?->metalType;

            if (! $purity || ! $metal) {
                throw ValidationException::withMessages(['purity_uuid' => 'Choose which old gold to send.']);
            }

            $gross = BigDecimal::of((string) $attributes['gross_weight'])->toScale(3, RoundingMode::HalfUp);
            $fine = BigDecimal::of((string) $attributes['fine_weight'])->toScale(3, RoundingMode::HalfUp);
            $out = $this->takeOut((int) $metal->id, (int) $purity->id, $gross, $fine);
            $received = trim((string) ($attributes['amount_received'] ?? ''));
            $notes = trim((string) ($attributes['notes'] ?? ''));

            if (! $out['fine']->isEqualTo($fine)) {
                $notes = trim('Tested fine '.$fine.' g. '.$notes);
            }

            $branchId = $this->headOffice();
            $amountReceived = $received === ''
                ? null
                : (string) BigDecimal::of($received)->toScale(2, RoundingMode::HalfUp);
            $party = trim((string) ($attributes['party'] ?? '')) ?: null;

            $movement = OldGoldMovement::query()->create([
                'company_id' => $company->id,
                'branch_id' => $branchId,
                'metal_type_id' => $metal->id,
                'purity_id' => $purity->id,
                'direction' => 'out',
                'kind' => $attributes['kind'],
                'gross_weight' => (string) $gross,
                'fine_weight' => (string) $out['fine'],
                'value' => $out['value'],
                'amount_received' => $amountReceived,
                'party' => $party,
                'notes' => $notes ?: null,
                'moved_at' => PaymentDate::resolve($attributes['moved_on'] ?? null),
                'user_id' => $userId,
            ]);

            if ($amountReceived !== null && BigDecimal::of($amountReceived)->isPositive()) {
                $this->payment($company, $branchId, $movement, 'in', $amountReceived, $attributes, 'Old gold '.$movement->kindLabel().($party ? ' · '.$party : ''), $userId);
            }

            return $movement;
        });
    }

    /**
     * Old gold goes out to be melted and the metal that comes back joins old gold stock at its new purity.
     * The cost of the old gold plus any charges moves onto the metal received.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{out: OldGoldMovement, in: OldGoldMovement, loss: string}
     */
    public function melt(Company $company, array $attributes, ?int $userId = null): array
    {
        return DB::transaction(function () use ($company, $attributes, $userId) {
            $this->context->ensureId((int) $company->id);
            $purity = Purity::query()->with('metalType')->where('uuid', $attributes['purity_uuid'])->first();
            $received = Purity::query()->with('metalType')->where('uuid', $attributes['received_purity_uuid'])->first();

            if (! $purity || ! $purity->metalType) {
                throw ValidationException::withMessages(['purity_uuid' => 'Choose which old gold was melted.']);
            }

            if (! $received || (int) $received->metal_type_id !== (int) $purity->metal_type_id) {
                throw ValidationException::withMessages(['received_purity_uuid' => 'The metal received must be the same metal as the old gold ('.$purity->metalType->name.').']);
            }

            $gross = BigDecimal::of((string) $attributes['gross_weight'])->toScale(3, RoundingMode::HalfUp);
            $fine = BigDecimal::of((string) $attributes['fine_weight'])->toScale(3, RoundingMode::HalfUp);
            $weight = BigDecimal::of((string) $attributes['received_weight'])->toScale(3, RoundingMode::HalfUp);
            $charges = BigDecimal::of((string) ($attributes['charges'] ?? '') === '' ? '0' : (string) $attributes['charges'])->toScale(2, RoundingMode::HalfUp);
            $out = $this->takeOut((int) $purity->metal_type_id, (int) $purity->id, $gross, $fine);
            $loss = $out['fine']->multipliedBy((string) $purity->fineness)
                ->minus($weight->multipliedBy((string) $received->fineness))
                ->toScale(3, RoundingMode::HalfUp);
            $party = trim((string) ($attributes['party'] ?? '')) ?: null;
            $notes = trim((string) ($attributes['notes'] ?? ''));
            $branchId = $this->headOffice();
            $lossText = 'Melting loss '.$loss.' g pure.';
            $movedAt = PaymentDate::resolve($attributes['moved_on'] ?? null);

            $outMovement = OldGoldMovement::query()->create([
                'company_id' => $company->id,
                'branch_id' => $branchId,
                'metal_type_id' => $purity->metal_type_id,
                'purity_id' => $purity->id,
                'direction' => 'out',
                'kind' => 'melted',
                'gross_weight' => (string) $gross,
                'fine_weight' => (string) $out['fine'],
                'value' => $out['value'],
                'party' => $party,
                'notes' => trim('Got back '.$weight.' g '.$received->name.'. '.$lossText.' '.$notes),
                'moved_at' => $movedAt,
                'user_id' => $userId,
            ]);

            $inMovement = OldGoldMovement::query()->create([
                'company_id' => $company->id,
                'branch_id' => $branchId,
                'metal_type_id' => $received->metal_type_id,
                'purity_id' => $received->id,
                'direction' => 'in',
                'kind' => 'refined',
                'gross_weight' => (string) $weight,
                'fine_weight' => (string) $weight,
                'value' => (string) BigDecimal::of($out['value'])->plus($charges)->toScale(2, RoundingMode::HalfUp),
                'party' => $party,
                'notes' => trim('From '.$gross.' g '.$purity->name.' old gold. '.$lossText.($charges->isPositive() ? ' Charges ₹'.$charges.'.' : '')),
                'moved_at' => $movedAt,
                'user_id' => $userId,
            ]);

            if ($charges->isPositive()) {
                $this->payment($company, $branchId, $inMovement, 'out', (string) $charges, $attributes, 'Melting charges'.($party ? ' · '.$party : ''), $userId);
            }

            return ['out' => $outMovement, 'in' => $inMovement, 'loss' => (string) $loss];
        });
    }

    /**
     * Checks the untagged stock in hand and returns the fine weight and cost that leave, at the average cost per fine gram.
     * Sending out all the gross clears the line, so test differences do not linger as stray fine grams.
     *
     * @return array{fine: BigDecimal, value: string}
     */
    private function takeOut(int $metalId, int $purityId, BigDecimal $gross, BigDecimal $fine): array
    {
        if ($gross->isNegativeOrZero() || $fine->isNegative() || $fine->isGreaterThan($gross)) {
            throw ValidationException::withMessages(['gross_weight' => 'Enter the gross weight, and a fine weight no more than the gross.']);
        }

        $have = $this->inHand($metalId, $purityId, lock: true);
        $haveGross = $have['gross'];
        $haveFine = $have['fine'];
        $haveValue = $have['value'];
        $reserved = BigDecimal::of($this->tagged()[$metalId.'-'.$purityId] ?? '0');
        $free = $haveGross->minus($reserved);

        if ($gross->isGreaterThan($free)) {
            throw ValidationException::withMessages([
                'gross_weight' => $reserved->isPositive()
                    ? 'Only '.($free->isNegative() ? BigDecimal::zero() : $free)->toScale(3).' g of this old gold is free. '.$reserved->toScale(3).' g is tagged as pieces for sale and leaves when those pieces are sold.'
                    : 'Only '.$haveGross->toScale(3).' g gross ('.$haveFine->toScale(3).' g fine) of this old gold is in stock.',
            ]);
        }

        if ($gross->isEqualTo($haveGross)) {
            return ['fine' => $haveFine->toScale(3), 'value' => (string) $haveValue->toScale(2, RoundingMode::HalfUp)];
        }

        if ($fine->isGreaterThan($haveFine)) {
            throw ValidationException::withMessages([
                'fine_weight' => 'Only '.$haveFine->toScale(3).' g fine of this old gold is in stock.',
            ]);
        }

        return [
            'fine' => $fine,
            'value' => $haveFine->isZero() ? '0.00' : (string) $haveValue->multipliedBy($fine)->dividedBy($haveFine, 2, RoundingMode::HalfUp),
        ];
    }

    /**
     * @return array{gross: BigDecimal, fine: BigDecimal, value: BigDecimal}
     */
    private function inHand(int $metalId, int $purityId, bool $lock = false): array
    {
        $rows = OldGoldMovement::query()
            ->where('metal_type_id', $metalId)
            ->where('purity_id', $purityId)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get(['direction', 'gross_weight', 'fine_weight', 'value']);
        $sum = fn (string $field) => $rows->reduce(
            fn (BigDecimal $total, OldGoldMovement $row) => $row->direction === 'in' ? $total->plus((string) $row->{$field}) : $total->minus((string) $row->{$field}),
            BigDecimal::zero(),
        );

        return ['gross' => $sum('gross_weight'), 'fine' => $sum('fine_weight'), 'value' => $sum('value')];
    }

    private function headOffice(): ?int
    {
        return Branch::query()->where('is_head_office', true)->value('id')
            ?? Branch::query()->orderBy('id')->value('id');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function payment(Company $company, ?int $branchId, OldGoldMovement $movement, string $direction, string $amount, array $attributes, string $narration, ?int $userId): void
    {
        $voucher = $this->numbers->issue($this->numbers->for(DocumentType::Payment, Branch::query()->find($branchId)));
        Payment::query()->create([
            'company_id' => $company->id,
            'branch_id' => $branchId,
            'old_gold_movement_id' => $movement->id,
            'number' => $voucher->number,
            'direction' => $direction,
            'method' => PaymentMethod::tryFrom((string) ($attributes['method'] ?? '')) ?? PaymentMethod::Cash,
            'amount' => $amount,
            'reference' => trim((string) ($attributes['reference'] ?? '')) ?: null,
            'narration' => trim($narration),
            'received_at' => $movement->moved_at ?? now(),
            'user_id' => $userId,
        ]);
    }
}
