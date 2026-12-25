<?php

namespace App\Http\Requests\Commerce;

use App\Support\Limits;
use Illuminate\Foundation\Http\FormRequest;

class CashDepositRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('cash.deposit');
    }

    protected function prepareForValidation(): void
    {
        foreach (['reference', 'note'] as $field) {
            if (trim((string) $this->input($field)) === '') {
                $this->merge([$field => null]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'deposited_on' => ['required', 'date', 'before_or_equal:today'],
            'amount' => ['required', 'numeric', 'gt:0', Limits::MONEY],
            'bank' => ['required', 'string', 'max:120'],
            'reference' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'deposited_on.before_or_equal' => 'The deposit date cannot be in the future.',
            'bank.required' => 'Enter the bank the cash went into.',
        ];
    }
}
