<?php

namespace App\Http\Requests\Commerce;

use App\Models\OldGoldExchange;
use App\Models\OldGoldMovement;
use App\Support\Limits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OldGoldSendRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('create', OldGoldExchange::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $shop = fn ($query) => $query->where('company_id', $this->user()->company_id)->whereNull('deleted_at');

        return [
            'purity_uuid' => ['required', 'uuid', Rule::exists('purities', 'uuid')->where($shop)],
            'kind' => ['required', Rule::in(array_keys(OldGoldMovement::SEND_KINDS))],
            'gross_weight' => ['required', 'numeric', 'gt:0', Limits::WEIGHT],
            'fine_weight' => ['required', 'numeric', 'gte:0', Limits::WEIGHT],
            'party' => ['nullable', 'string', 'max:120'],
            'amount_received' => ['nullable', 'numeric', 'gte:0', Limits::MONEY],
            'notes' => ['nullable', 'string', 'max:1000'],
            'moved_on' => ['nullable', 'date', 'before_or_equal:today'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'moved_on.before_or_equal' => 'The date cannot be in the future.',
        ];
    }
}
