<?php

namespace App\Http\Requests\Pricing;

use App\Enums\PriceChangeMethod;
use App\Enums\PriceType;
use App\Services\Pricing\PriceChangeItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ApplyPricesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('prices.update');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'method' => ['sometimes', Rule::enum(PriceChangeMethod::class)],
            'method_value' => ['nullable', 'decimal:0,4'],
            'reason' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.product_unit_id' => ['required', 'integer', 'exists:product_units,id'],
            'items.*.type' => ['required', Rule::enum(PriceType::class)],
            // نص عشري بمنزلتين كحد أقصى؛ لا نقبل float من JSON حتى لا يدخل خطأ تقريب
            'items.*.price' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'items.*.price.regex' => 'السعر يجب أن يكون رقماً موجباً بمنزلتين عشريتين كحد أقصى.',
        ];
    }

    /** @return list<PriceChangeItem> */
    public function priceItems(): array
    {
        return collect($this->validated('items'))
            ->map(fn (array $item) => new PriceChangeItem(
                (int) $item['product_unit_id'],
                PriceType::from($item['type']),
                (string) $item['price'],
            ))
            ->values()
            ->all();
    }

    public function changeMethod(): PriceChangeMethod
    {
        return PriceChangeMethod::from($this->validated('method', PriceChangeMethod::BulkManual->value));
    }
}
