<?php

namespace App\Http\Requests\Commerce;

use App\Models\Sale;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

class SalePaymentRequest extends ReceiptRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return parent::rules() + [
            'paid_on' => ['required', 'date'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || ! $this->filled('paid_on')) {
                return;
            }

            $sale = $this->route('sale');
            $paid = Carbon::parse((string) $this->input('paid_on'), config('app.timezone'))->startOfDay();
            $today = now(config('app.timezone'))->startOfDay();

            if ($paid->gt($today)) {
                $validator->errors()->add('paid_on', 'Paid date cannot be in the future.');
            }

            if ($sale instanceof Sale && $sale->sold_at !== null && $paid->lt($sale->sold_at->copy()->timezone(config('app.timezone'))->startOfDay())) {
                $validator->errors()->add(
                    'paid_on',
                    'Paid date cannot be before the bill date ('.$sale->sold_at->timezone(config('app.timezone'))->format('d-m-Y').').',
                );
            }
        });
    }
}
