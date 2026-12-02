<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreBackingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tier_id' => ['nullable', 'integer', 'exists:campaign_tiers,id'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:10000', 'max:9999999999999.99'],
        ];
    }
}
