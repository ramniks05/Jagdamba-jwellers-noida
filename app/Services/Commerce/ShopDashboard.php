<?php

namespace App\Services\Commerce;

use App\Enums\ItemStatus;
use App\Enums\PartyType;
use App\Enums\PaymentMethod;
use App\Models\AdvanceOrder;
use App\Models\Customer;
use App\Models\Item;
use App\Models\LedgerEntry;
use App\Models\OldGoldExchange;
use App\Models\Payment;
use App\Models\Purchase;
use App\Models\RepairOrder;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\SchemeInstallment;
use App\Models\Supplier;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ShopDashboard
{
    public function __construct(private readonly PieceCategorySummary $categories) {}

    /**
     * @return Builder<Sale>
     */
    private function bills(string $from, string $to): Builder
    {
        return Sale::query()
            ->where('status', 'posted')
            ->whereDate('sold_at', '>=', $from)
            ->whereDate('sold_at', '<=', $to);
    }

    /**
     * @return array{amount: string, bills: int, average: string, not_sent: int}
     */
    public function sales(string $from, string $to): array
    {
        $amount = (string) ($this->bills($from, $to)->sum('total') ?: '0');
        $bills = $this->bills($from, $to)->count();
        $notSent = $this->bills($from, $to)
            ->whereDoesntHave('whatsappMessages', fn ($messages) => $messages->where('status', '!=', 'failed'))
            ->count();

        return [
            'amount' => $amount,
            'bills' => $bills,
            'average' => $bills > 0 ? (string) BigDecimal::of($amount)->dividedBy($bills, 2, RoundingMode::HalfUp) : '0',
            'not_sent' => $notSent,
        ];
    }

    /**
     * Bill totals less money paid out for old gold and bill credit used.
     *
     * @return array{net: string, bills: string, old_gold_paid: string, credit_used: string, old_gold_cash_in: string}
     */
    public function netSell(string $from, string $to): array
    {
        $bills = (string) ($this->bills($from, $to)->sum('total') ?: '0');
        $credit = (string) ($this->bills($from, $to)->sum('credit_amount') ?: '0');
        $oldGoldPaid = $this->paidOut('old_gold_exchange_id', $from, $to);
        $cashIn = (string) ($this->payments($from, $to)->where('direction', 'in')->whereNotNull('old_gold_movement_id')->sum('amount') ?: '0');

        return [
            'net' => (string) BigDecimal::of($bills)->minus($oldGoldPaid)->minus($credit),
            'bills' => $bills,
            'old_gold_paid' => $oldGoldPaid,
            'credit_used' => $credit,
            'old_gold_cash_in' => $cashIn,
        ];
    }

    /**
     * @return array{total: string, purchases: string, old_gold: string, girvi: string}
     */
    public function cashOut(string $from, string $to): array
    {
        $purchases = $this->paidOut('purchase_id', $from, $to);
        $oldGold = $this->paidOut('old_gold_exchange_id', $from, $to);
        $girvi = $this->paidOut('girvi_pledge_id', $from, $to);

        return [
            'total' => (string) BigDecimal::of($purchases)->plus($oldGold)->plus($girvi),
            'purchases' => $purchases,
            'old_gold' => $oldGold,
            'girvi' => $girvi,
        ];
    }

    /**
     * @return array{total: string, methods: Collection<int, array{label: string, amount: string}>}
     */
    public function received(string $from, string $to): array
    {
        $rows = $this->payments($from, $to)
            ->where('direction', 'in')
            ->selectRaw('method, sum(amount) as amount')
            ->groupBy('method')
            ->pluck('amount', 'method');

        $methods = collect(PaymentMethod::cases())
            ->map(fn (PaymentMethod $method) => ['label' => $method->label(), 'amount' => (string) ($rows[$method->value] ?? '0')])
            ->filter(fn (array $row) => (float) $row['amount'] > 0)
            ->sortByDesc(fn (array $row) => (float) $row['amount'])
            ->values();

        return [
            'total' => (string) $methods->reduce(fn (BigDecimal $carry, array $row) => $carry->plus($row['amount']), BigDecimal::zero()),
            'methods' => $methods,
        ];
    }

    /**
     * @return Collection<int, array{metal: string, grams: string, pieces: int}>
     */
    public function metalSold(string $from, string $to): Collection
    {
        return SaleLine::query()
            ->whereHas('sale', fn ($sales) => $sales->where('status', 'posted')->whereDate('sold_at', '>=', $from)->whereDate('sold_at', '<=', $to))
            ->selectRaw('metal_name, sum(net_weight) as grams, count(*) as pieces')
            ->groupBy('metal_name')
            ->orderByDesc('grams')
            ->get()
            ->map(fn ($row) => ['metal' => (string) ($row->metal_name ?: 'Other'), 'grams' => (string) $row->grams, 'pieces' => (int) $row->pieces])
            ->values();
    }

    /**
     * @return Collection<int, array{name: string, uuid: ?string, pieces: int, grams: string, amount: string}>
     */
    public function topCategories(string $from, string $to, int $limit = 5): Collection
    {
        return SaleLine::query()
            ->join('sales', 'sales.id', '=', 'sale_lines.sale_id')
            ->leftJoin('items', 'items.id', '=', 'sale_lines.item_id')
            ->leftJoin('categories', 'categories.id', '=', 'items.category_id')
            ->where('sales.status', 'posted')
            ->whereDate('sales.sold_at', '>=', $from)
            ->whereDate('sales.sold_at', '<=', $to)
            ->selectRaw('categories.name as name, categories.uuid as uuid, count(*) as pieces, sum(sale_lines.net_weight) as grams, sum(sale_lines.line_amount) as amount')
            ->groupBy('categories.name', 'categories.uuid')
            ->orderByDesc('amount')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'name' => (string) ($row->name ?: 'No category'),
                'uuid' => $row->uuid,
                'pieces' => (int) $row->pieces,
                'grams' => (string) $row->grams,
                'amount' => (string) $row->amount,
            ]);
    }

    /**
     * @return array{count: int, grams: string, value: string}
     */
    public function oldGold(string $from, string $to): array
    {
        $query = fn () => OldGoldExchange::query()->whereDate('exchanged_at', '>=', $from)->whereDate('exchanged_at', '<=', $to);

        return [
            'count' => $query()->count(),
            'grams' => (string) ($query()->sum('net_weight') ?: '0'),
            'value' => (string) ($query()->sum('exchange_value') ?: '0'),
        ];
    }

    /**
     * @return array{count: int, amount: string}
     */
    public function purchases(string $from, string $to): array
    {
        $query = fn () => Purchase::query()->whereDate('purchased_at', '>=', $from)->whereDate('purchased_at', '<=', $to);

        return [
            'count' => $query()->count(),
            'amount' => (string) ($query()->sum('total') ?: '0'),
        ];
    }

    /**
     * Daily (or monthly) bill totals for the sales chart.
     *
     * @return Collection<int, array{label: string, hint: string, from: string, to: string, amount: float, bills: int}>
     */
    public function trend(CarbonImmutable $from, CarbonImmutable $to, bool $monthly): Collection
    {
        $rows = $this->bills($from->toDateString(), $to->toDateString())->get(['sold_at', 'total']);
        $buckets = collect();
        $cursor = $monthly ? $from->startOfMonth() : $from;

        while ($cursor->lte($to)) {
            $end = $monthly ? $cursor->endOfMonth()->min($to) : $cursor;
            $start = $cursor->max($from);
            $hits = $rows->filter(fn (Sale $sale) => $sale->sold_at->toDateString() >= $start->toDateString() && $sale->sold_at->toDateString() <= $end->toDateString());
            $buckets->push([
                'label' => $monthly ? $cursor->format('M') : $cursor->format('j'),
                'hint' => $monthly ? $cursor->format('M Y') : $cursor->format('D, d M'),
                'from' => $start->toDateString(),
                'to' => $end->toDateString(),
                'amount' => (float) $hits->sum(fn (Sale $sale) => (float) $sale->total),
                'bills' => $hits->count(),
            ]);
            $cursor = $monthly ? $cursor->addMonthNoOverflow()->startOfMonth() : $cursor->addDay();
        }

        return $buckets;
    }

    /**
     * @return array{pieces: int, grams: string, metals: Collection<int, array{metal: string, metal_uuid: ?string, purity: string, purity_uuid: ?string, pieces: int, grams: string}>, categories: Collection<int, array<string, mixed>>}
     */
    public function stock(): array
    {
        $rows = Item::query()
            ->where('own_gold', false)
            ->where('status', ItemStatus::Available)
            ->with(['metalType:id,uuid,name', 'purity:id,uuid,name,fineness'])
            ->selectRaw('metal_type_id, purity_id, count(*) as pieces, sum(net_weight) as grams')
            ->groupBy('metal_type_id', 'purity_id')
            ->get()
            ->map(fn (Item $row) => [
                'metal' => (string) ($row->metalType?->name ?? 'Metal'),
                'metal_uuid' => $row->metalType?->uuid,
                'purity' => (string) ($row->purity?->name ?? ''),
                'purity_uuid' => $row->purity?->uuid,
                'fineness' => (float) ($row->purity?->fineness ?? 0),
                'pieces' => (int) $row->getAttribute('pieces'),
                'grams' => (string) $row->getAttribute('grams'),
            ])
            ->sortBy([['metal', 'asc'], ['fineness', 'desc']])
            ->values();

        return [
            'pieces' => (int) $rows->sum('pieces'),
            'grams' => (string) $rows->reduce(fn (BigDecimal $carry, array $row) => $carry->plus($row['grams'] ?: '0'), BigDecimal::zero()),
            'metals' => $rows,
            'categories' => $this->categories->rows()
                ->filter(fn (array $row) => $row['in_stock'] > 0)
                ->sortByDesc('in_stock')
                ->take(6)
                ->values(),
        ];
    }

    /**
     * @return array{total: string, count: int, rows: Collection<int, array{party: Customer, amount: string}>}
     */
    public function toCollect(int $limit = 5): array
    {
        return $this->balances(PartyType::Customer, 'debit', Customer::class, $limit);
    }

    /**
     * @return array{total: string, count: int, rows: Collection<int, array{party: Supplier, amount: string}>}
     */
    public function toPay(int $limit = 5): array
    {
        return $this->balances(PartyType::Supplier, 'credit', Supplier::class, $limit);
    }

    /**
     * @return array{open: int, ready: int, late: int, rows: Collection<int, AdvanceOrder>}
     */
    public function orders(string $today, int $limit = 5): array
    {
        $open = fn () => AdvanceOrder::query()->whereIn('status', AdvanceOrder::OPEN);

        return [
            'open' => $open()->count(),
            'ready' => $open()->where('status', 'ready')->count(),
            'late' => $open()->where('status', 'booked')->whereDate('due_on', '<', $today)->count(),
            'rows' => $open()->with('customer:id,uuid,name')->orderByRaw('due_on is null')->orderBy('due_on')->limit($limit)->get(),
        ];
    }

    /**
     * @return array{open: int, ready: int, late: int, rows: Collection<int, RepairOrder>}
     */
    public function repairs(string $today, int $limit = 5): array
    {
        $open = fn () => RepairOrder::query()->whereIn('status', RepairOrder::OPEN);

        return [
            'open' => $open()->count(),
            'ready' => $open()->where('status', 'ready')->count(),
            'late' => $open()->where('status', '!=', 'ready')->whereDate('expected_on', '<', $today)->count(),
            'rows' => $open()->with('customer:id,uuid,name')->orderByRaw('expected_on is null')->orderBy('expected_on')->limit($limit)->get(),
        ];
    }

    /**
     * @return array{count: int, amount: string, rows: Collection<int, SchemeInstallment>}
     */
    public function installmentsDue(string $today, int $limit = 5): array
    {
        $due = fn () => SchemeInstallment::query()->whereNull('paid_at')->whereDate('due_on', '<=', $today);

        return [
            'count' => $due()->count(),
            'amount' => (string) ($due()->sum('amount') ?: '0'),
            'rows' => $due()->with(['enrollment.customer', 'enrollment.scheme'])->orderBy('due_on')->limit($limit)->get(),
        ];
    }

    /**
     * @return Collection<int, Sale>
     */
    public function recentBills(int $limit = 6): Collection
    {
        return Sale::query()
            ->where('status', 'posted')
            ->with(['customer:id,uuid,name,mobile', 'whatsappMessages:id,sale_id,status'])
            ->latest('sold_at')
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    private function payments(string $from, string $to): Builder
    {
        return Payment::query()->whereDate('received_at', '>=', $from)->whereDate('received_at', '<=', $to);
    }

    private function paidOut(string $column, string $from, string $to): string
    {
        return (string) ($this->payments($from, $to)->where('direction', 'out')->whereNotNull($column)->sum('amount') ?: '0');
    }

    /**
     * @param  class-string<Customer|Supplier>  $model
     * @return array{total: string, count: int, rows: Collection<int, array{party: Customer|Supplier, amount: string}>}
     */
    private function balances(PartyType $party, string $owedSide, string $model, int $limit): array
    {
        $sign = $owedSide === 'debit' ? "case when direction = 'debit' then amount else -amount end" : "case when direction = 'credit' then amount else -amount end";
        $balances = LedgerEntry::query()
            ->select('party_id')
            ->selectRaw("sum({$sign}) as balance")
            ->where('party_type', $party->value)
            ->groupBy('party_id')
            ->having('balance', '>', 0)
            ->get();
        $parties = $model::query()->whereIn('id', $balances->pluck('party_id'))->get()->keyBy('id');
        $rows = $balances
            ->map(fn ($row) => $parties->has($row->party_id) ? ['party' => $parties->get($row->party_id), 'amount' => (string) $row->balance] : null)
            ->filter()
            ->sort(fn (array $left, array $right) => BigDecimal::of($right['amount'])->compareTo($left['amount']))
            ->values();

        return [
            'total' => (string) $rows->reduce(fn (BigDecimal $carry, array $row) => $carry->plus($row['amount']), BigDecimal::zero()),
            'count' => $rows->count(),
            'rows' => $rows->take($limit)->values(),
        ];
    }
}
