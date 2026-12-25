<?php

namespace App\Services\Commerce;

use App\Enums\PaymentMethod;
use App\Models\CashDeposit;
use App\Models\Payment;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;

class CashBook
{
    /**
     * Cash taken in, less cash paid out, less cash deposited in the bank, from the first entry until now.
     *
     * @return array{balance: string, in: string, out: string, deposited: string}
     */
    public function balance(): array
    {
        return $this->totals(null, null);
    }

    /**
     * @return array{balance: string, in: string, out: string, deposited: string}
     */
    public function between(string $from, string $to): array
    {
        return $this->totals($from, $to);
    }

    /**
     * @return array{balance: string, in: string, out: string, deposited: string}
     */
    private function totals(?string $from, ?string $to): array
    {
        $in = $this->sum($this->cash($from, $to)->where('direction', 'in'));
        $out = $this->sum($this->cash($from, $to)->where('direction', 'out'));
        $deposited = (string) (CashDeposit::query()
            ->when($from, fn (Builder $query) => $query->whereDate('deposited_on', '>=', $from))
            ->when($to, fn (Builder $query) => $query->whereDate('deposited_on', '<=', $to))
            ->sum('amount') ?: '0');

        return [
            'balance' => (string) BigDecimal::of($in)->minus($out)->minus($deposited)->toScale(2),
            'in' => $in,
            'out' => $out,
            'deposited' => (string) BigDecimal::of($deposited)->toScale(2),
        ];
    }

    /**
     * Cash payments, leaving out money on cancelled bills because that cash was handed back.
     *
     * @return Builder<Payment>
     */
    private function cash(?string $from, ?string $to): Builder
    {
        return Payment::query()
            ->where('method', PaymentMethod::Cash->value)
            ->where(fn (Builder $query) => $query
                ->whereNull('sale_id')
                ->orWhereHas('sale', fn (Builder $sales) => $sales->where('status', '!=', 'cancelled')))
            ->when($from, fn (Builder $query) => $query->whereDate('received_at', '>=', $from))
            ->when($to, fn (Builder $query) => $query->whereDate('received_at', '<=', $to));
    }

    /**
     * @param  Builder<Payment>  $query
     */
    private function sum(Builder $query): string
    {
        return (string) BigDecimal::of((string) ($query->sum('amount') ?: '0'))->toScale(2);
    }
}
