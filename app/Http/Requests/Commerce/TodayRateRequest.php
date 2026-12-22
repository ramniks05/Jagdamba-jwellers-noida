<?php

namespace App\Http\Requests\Commerce;

use App\Models\MetalRate;
use App\Support\Limits;
use Illuminate\Foundation\Http\FormRequest;

class TodayRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('create', MetalRate::class);
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'rates' => collect($this->input('rates', []))
                ->map(fn (mixed $rate) => is_string($rate) ? trim(str_replace(',', '', $rate)) : $rate)
                ->map(fn (mixed $rate) => $rate === '' ? null : $rate)
                ->all(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'rates' => ['required', 'array'],
            'rates.*' => ['nullable', 'numeric', 'gt:0', Limits::RATE],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'rates.*.numeric' => 'Type the rate as a number.',
            'rates.*.gt' => 'The rate must be more than zero.',
            'rates.*.max' => 'That rate looks too high. Check for an extra zero.',
        ];
    }
}
