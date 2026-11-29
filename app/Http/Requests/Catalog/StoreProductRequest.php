<?php

namespace App\Http\Requests\Catalog;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('products.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $branchId = $this->user()->branch_id;

        return [
            'name_ar' => ['required', 'string', 'max:120',
                Rule::unique('products')->where('branch_id', $branchId)->whereNull('deleted_at')],
            'name_en' => ['nullable', 'string', 'max:120'],
            'sku' => ['nullable', 'string', 'max:40',
                Rule::unique('products')->where('branch_id', $branchId)],
            'category_id' => ['required', 'integer',
                Rule::exists('categories', 'id')->where('branch_id', $branchId)->whereNull('deleted_at')],
            'base_unit_id' => ['required', 'integer', 'exists:units,id'],
            'min_stock_qty' => ['nullable', 'decimal:0,3', 'min:0'],
            'default_supplier_id' => ['nullable', 'integer',
                Rule::exists('suppliers', 'id')->where('branch_id', $branchId)->whereNull('deleted_at')],
            'track_batches' => ['boolean'],
            'shelf_life_days' => ['nullable', 'integer', 'between:1,365'],
            'is_active' => ['boolean'],

            'units' => ['required', 'array', 'min:1', 'max:5'],
            'units.*.unit_id' => ['required', 'integer', 'distinct', 'exists:units,id'],
            'units.*.conversion_factor' => ['required', 'decimal:0,6', 'gt:0'],
            'units.*.barcode' => ['nullable', 'string', 'max:40', 'distinct', 'unique:product_units,barcode'],
            'units.*.is_default_sale' => ['boolean'],
            'units.*.is_default_purchase' => ['boolean'],
            'units.*.sale_price' => ['nullable', 'decimal:0,2', 'min:0'],
            'units.*.purchase_price' => ['nullable', 'decimal:0,2', 'min:0'],
        ];
    }

    /** قواعد تحتاج النظر لكل الوحدات معاً. */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $units = collect($this->input('units', []));
                $baseUnitId = (int) $this->input('base_unit_id');
                $base = $units->firstWhere('unit_id', $baseUnitId);

                if ($base === null) {
                    $validator->errors()->add('units', 'يجب أن تتضمن الوحدات الوحدة الأساسية للمنتج.');
                } elseif ((float) ($base['conversion_factor'] ?? 0) !== 1.0) {
                    $validator->errors()->add('units', 'معامل تحويل الوحدة الأساسية يجب أن يساوي 1.');
                }

                foreach (['is_default_sale', 'is_default_purchase'] as $flag) {
                    if ($units->filter(fn ($u) => ! empty($u[$flag]))->count() > 1) {
                        $validator->errors()->add('units', 'وحدة افتراضية واحدة فقط مسموحة.');
                    }
                }
            },
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'name_ar' => 'الاسم بالعربية',
            'sku' => 'الكود',
            'category_id' => 'التصنيف',
            'base_unit_id' => 'الوحدة الأساسية',
            'min_stock_qty' => 'الحد الأدنى للمخزون',
            'units.*.unit_id' => 'الوحدة',
            'units.*.conversion_factor' => 'معامل التحويل',
            'units.*.barcode' => 'الباركود',
            'units.*.sale_price' => 'سعر البيع',
            'units.*.purchase_price' => 'سعر الشراء',
        ];
    }
}
