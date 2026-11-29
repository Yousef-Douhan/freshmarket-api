<?php

namespace App\Http\Requests\Purchases;

use App\Services\Purchases\PurchaseInput;
use App\Services\Purchases\PurchaseItemInput;
use App\Services\Sales\SalePaymentInput;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/v1/purchases
 * unit_cost = سعر وحدة الشراء كما في فاتورة المورد (مثلاً سعر الصندوق).
 */
class StorePurchaseRequest extends FormRequest
{
    private const MONEY = 'regex:/^\d{1,12}(\.\d{1,2})?$/';

    public function authorize(): bool
    {
        return $this->user()->can('purchases.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'uuid' => ['nullable', 'uuid'],
            'supplier_id' => ['required', 'integer'],
            'supplier_invoice_no' => ['nullable', 'string', 'max:40'],
            'purchased_at' => ['nullable', 'date', 'before_or_equal:now'],
            'discount_amount' => ['nullable', self::MONEY],
            'extra_costs' => ['nullable', self::MONEY],
            'update_purchase_prices' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:255'],

            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_unit_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'regex:/^\d{1,9}(\.\d{1,3})?$/'],
            'items.*.unit_cost' => ['required', self::MONEY],
            'items.*.discount_amount' => ['nullable', self::MONEY],
            'items.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],

            'payments' => ['nullable', 'array', 'max:5'],
            'payments.*.uuid' => ['nullable', 'uuid'],
            'payments.*.payment_method_id' => ['required', 'integer'],
            'payments.*.amount' => ['required', self::MONEY],
        ];
    }

    public function toInput(): PurchaseInput
    {
        $data = $this->validated();

        return new PurchaseInput(
            supplierId: (int) $data['supplier_id'],
            items: array_map(fn (array $i) => new PurchaseItemInput(
                productUnitId: (int) $i['product_unit_id'],
                quantity: (string) $i['quantity'],
                unitCost: (string) $i['unit_cost'],
                discountAmount: (string) ($i['discount_amount'] ?? '0'),
                expiryDate: $i['expiry_date'] ?? null,
            ), $data['items']),
            payments: array_map(fn (array $p) => new SalePaymentInput((int) $p['payment_method_id'], (string) $p['amount'], $p['uuid'] ?? null), $data['payments'] ?? []),
            discountAmount: (string) ($data['discount_amount'] ?? '0'),
            extraCosts: (string) ($data['extra_costs'] ?? '0'),
            supplierInvoiceNo: $data['supplier_invoice_no'] ?? null,
            purchasedAt: isset($data['purchased_at']) ? CarbonImmutable::parse($data['purchased_at'])->utc() : null,
            updatePurchasePrices: (bool) ($data['update_purchase_prices'] ?? false),
            notes: $data['notes'] ?? null,
            uuid: $data['uuid'] ?? null,
        );
    }
}
