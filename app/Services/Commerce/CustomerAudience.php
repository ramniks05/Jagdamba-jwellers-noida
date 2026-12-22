<?php

namespace App\Services\Commerce;

use App\Enums\CustomerType;
use App\Enums\PartyType;
use App\Models\Customer;
use App\Models\LedgerEntry;
use App\Models\Sale;
use App\Models\SchemeEnrollment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Picks the customers a WhatsApp message goes to, from the filters on the send page.
 */
class CustomerAudience
{
    public const KEYS = [
        'search', 'society', 'premium', 'type', 'city', 'birthday', 'anniversary',
        'bought_from', 'bought_to', 'idle_days', 'min_spend', 'owes', 'scheme', 'joined_from', 'joined_to',
    ];

    /**
     * @return array<string, string>
     */
    public function filters(Request $request): array
    {
        $filters = [];

        foreach (self::KEYS as $key) {
            $value = trim((string) $request->input($key, ''));

            if ($value !== '') {
                $filters[$key] = $value;
            }
        }

        foreach (['bought_from', 'bought_to', 'joined_from', 'joined_to'] as $key) {
            if (isset($filters[$key]) && ! $this->date($filters[$key])) {
                unset($filters[$key]);
            }
        }

        foreach (['birthday', 'anniversary'] as $key) {
            if (isset($filters[$key]) && ! ($filters[$key] === 'this' || (ctype_digit($filters[$key]) && (int) $filters[$key] >= 1 && (int) $filters[$key] <= 12))) {
                unset($filters[$key]);
            }
        }

        foreach (['idle_days', 'min_spend'] as $key) {
            if (isset($filters[$key]) && (! is_numeric($filters[$key]) || (float) $filters[$key] <= 0)) {
                unset($filters[$key]);
            }
        }

        return $filters;
    }

    /**
     * Customers that match, with a usable mobile, never the walk-in account.
     *
     * @param  array<string, string>  $filters
     * @return Builder<Customer>
     */
    public function query(array $filters): Builder
    {
        $today = now()->timezone(config('app.timezone'));
        $posted = fn () => Sale::query()->where('status', 'posted');

        return Customer::query()
            ->with('society:id,name')
            ->where('is_system', false)
            ->where('is_active', true)
            ->whereNotNull('mobile')
            ->where('mobile', '!=', '')
            ->when($filters['search'] ?? null, function (Builder $query, string $search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn (Builder $query) => $query->where('name', 'like', $like)->orWhere('code', 'like', $like)->orWhere('mobile', 'like', $like));
            })
            ->when($filters['society'] ?? null, function (Builder $query, string $society) {
                $society === 'none'
                    ? $query->whereNull('society_id')
                    : $query->whereHas('society', fn (Builder $query) => $query->where('uuid', $society));
            })
            ->when(($filters['premium'] ?? null) === 'yes', fn (Builder $query) => $query->where('is_premium', true))
            ->when(($filters['premium'] ?? null) === 'no', fn (Builder $query) => $query->where('is_premium', false))
            ->when(CustomerType::tryFrom($filters['type'] ?? ''), fn (Builder $query, CustomerType $type) => $query->where('customer_type', $type->value))
            ->when($filters['city'] ?? null, fn (Builder $query, string $city) => $query->where('city', 'like', '%'.addcslashes($city, '%_\\').'%'))
            ->when($filters['birthday'] ?? null, fn (Builder $query, string $month) => $query->whereMonth('dob', $month === 'this' ? $today->month : (int) $month))
            ->when($filters['anniversary'] ?? null, fn (Builder $query, string $month) => $query->whereMonth('anniversary', $month === 'this' ? $today->month : (int) $month))
            ->when(isset($filters['bought_from']) || isset($filters['bought_to']), function (Builder $query) use ($filters, $posted) {
                $query->whereIn('id', $posted()
                    ->when($filters['bought_from'] ?? null, fn ($sales, string $from) => $sales->whereDate('sold_at', '>=', $from))
                    ->when($filters['bought_to'] ?? null, fn ($sales, string $to) => $sales->whereDate('sold_at', '<=', $to))
                    ->select('customer_id'));
            })
            ->when($filters['idle_days'] ?? null, function (Builder $query, string $days) use ($posted, $today) {
                $query->whereNotIn('id', $posted()->whereDate('sold_at', '>=', $today->copy()->subDays((int) $days)->toDateString())->whereNotNull('customer_id')->select('customer_id'));
            })
            ->when($filters['min_spend'] ?? null, function (Builder $query, string $amount) use ($posted) {
                $query->whereIn('id', $posted()->whereNotNull('customer_id')->groupBy('customer_id')->havingRaw('sum(total) >= ?', [$amount])->select('customer_id'));
            })
            ->when(($filters['owes'] ?? null) === 'yes', function (Builder $query) {
                $query->whereIn('id', LedgerEntry::query()
                    ->where('party_type', PartyType::Customer->value)
                    ->groupBy('party_id')
                    ->havingRaw("sum(case when direction = 'debit' then amount else -amount end) > 0")
                    ->select('party_id'));
            })
            ->when(($filters['scheme'] ?? null) === 'yes', fn (Builder $query) => $query->whereIn('id', SchemeEnrollment::query()->where('status', 'active')->select('customer_id')))
            ->when(($filters['scheme'] ?? null) === 'no', fn (Builder $query) => $query->whereNotIn('id', SchemeEnrollment::query()->where('status', 'active')->select('customer_id')))
            ->when($filters['joined_from'] ?? null, fn (Builder $query, string $from) => $query->whereDate('created_at', '>=', $from))
            ->when($filters['joined_to'] ?? null, fn (Builder $query, string $to) => $query->whereDate('created_at', '<=', $to))
            ->orderBy('name');
    }

    private function date(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false;
    }
}
