<?php

namespace App\Http\Requests\Pricing;

use App\Enums\PriceType;
use App\Services\Pricing\PricePreviewService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PreviewPricesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('prices.update');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(PriceType::class)],
            'method' => ['required', Rule::in([
                PricePreviewService::METHOD_PERCENT,
                PricePreviewService::METHOD_AMOUNT,
                PricePreviewService::METHOD_COST_MARGIN,
            ])],
            'value' => ['required', 'regex:/^-?\d{1,6}(\.\d{1,4})?$/'],
            'round_step' => ['nullable', Rule::in(['0.01', '0.10', '0.50', '1'])],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'product_unit_ids' => ['nullable', 'array', 'max:500'],
            'product_unit_ids.*' => ['integer'],
        ];
    }
}
