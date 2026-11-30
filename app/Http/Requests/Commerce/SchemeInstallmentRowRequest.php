<?php

namespace App\Http\Requests\Commerce;

/**
 * One passbook row saved on its own. The date is always sent from that row, so it is required here.
 */
class SchemeInstallmentRowRequest extends SchemeInstallmentRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'paid_on' => ['required', 'date'],
        ]);
    }
}
