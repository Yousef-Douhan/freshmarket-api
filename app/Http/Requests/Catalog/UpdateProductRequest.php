<?php

namespace App\Http\Requests\Catalog;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * تعديل جزئي: كل الحقول اختيارية (sometimes).
 * base_unit_id غير قابل للتعديل لأن كميات المخزون كلها مخزّنة بها.
 * الأسعار غير قابلة للتعديل من هنا إلا لوحدة جديدة تُضاف.
 */
class UpdateProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('products.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $branchId = $this->user()->branch_id;
        /** @var Product $product */
        $product = $this->route('product');

        return [
            'name_ar' => ['sometimes', 'required', 'string', 'max:120',
                Rule::unique('products')->where('branch_id', $branchId)->whereNull('deleted_at')->ignore($product->id)],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:120'],
            'sku' => ['sometimes', 'required', 'string', 'max:40',
                Rule::unique('products')->where('branch_id', $branchId)->ignore($product->id)],
            'category_id' => ['sometimes', 'required', 'integer',
                Rule::exists('categories', 'id')->where('branch_id', $branchId)->whereNull('deleted_at')],
            'min_stock_qty' => ['sometimes', 'decimal:0,3', 'min:0'],
            'default_supplier_id' => ['sometimes', 'nullable', 'integer',
                Rule::exists('suppliers', 'id')->where('branch_id', $branchId)->whereNull('deleted_at')],
            'track_batches' => ['sometimes', 'boolean'],
            'shelf_life_days' => ['sometimes', 'nullable', 'integer', 'between:1,365'],
            'is_active' => ['sometimes', 'boolean'],

            'units' => ['sometimes', 'array', 'min:1', 'max:5'],
            'units.*.unit_id' => ['required', 'integer', 'distinct', 'exists:units,id'],
            'units.*.conversion_factor' => ['required', 'decimal:0,6', 'gt:0'],
            'units.*.barcode' => ['nullable', 'string', 'max:40', 'distinct',
                Rule::unique('product_units', 'barcode')->where(fn ($q) => $q->where('product_id', '!=', $product->id))],
            'units.*.is_default_sale' => ['boolean'],
            'units.*.is_default_purchase' => ['boolean'],
            'units.*.is_active' => ['boolean'],
            'units.*.sale_price' => ['nullable', 'decimal:0,2', 'min:0'],
            'units.*.purchase_price' => ['nullable', 'decimal:0,2', 'min:0'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                /** @var Product $product */
                $product = $this->route('product');
                $base = collect($this->input('units', []))->firstWhere('unit_id', $product->base_unit_id);

                if ($base !== null) {
                    if ((float) ($base['conversion_factor'] ?? 0) !== 1.0) {
                        $validator->errors()->add('units', 'معامل تحويل الوحدة الأساسية يجب أن يساوي 1.');
                    }
                    if (array_key_exists('is_active', $base) && ! $base['is_active']) {
                        $validator->errors()->add('units', 'لا يمكن تعطيل الوحدة الأساسية.');
                    }
                }
            },
        ];
    }
}
