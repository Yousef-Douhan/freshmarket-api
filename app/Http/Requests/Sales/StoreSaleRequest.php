<?php

namespace App\Http\Requests\Sales;

use App\Enums\DiscountType;
use App\Services\Sales\SaleInput;
use App\Services\Sales\SaleItemInput;
use App\Services\Sales\SalePaymentInput;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/sales
 *
 * المبالغ والكميات نصوص عشرية ("2.350"). الحقول sold_at و invoice_no و list_price
 * تُقبل فقط مع created_offline = true (فاتورة صدرت على الجهاز دون إنترنت).
 * approval: موافقة المدير. أثناء الاتصال تحتاج pin يتحقق منه الخادم.
 */
class StoreSaleRequest extends FormRequest
{
    private const MONEY = 'regex:/^\d{1,12}(\.\d{1,2})?$/';

    private const QTY = 'regex:/^\d{1,9}(\.\d{1,3})?$/';

    public function authorize(): bool
    {
        return $this->user()->can('sales.create');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $offline = $this->boolean('created_offline');

        return [
            'uuid' => ['nullable', 'uuid'],
            'created_offline' => ['boolean'],
            'invoice_no' => [Rule::prohibitedIf(! $offline), 'nullable', 'string', 'max:30'],
            'sold_at' => [Rule::prohibitedIf(! $offline), 'nullable', 'date', 'before_or_equal:'.now()->addMinutes(10)->toIso8601String()],
            'customer_id' => ['nullable', 'integer'],
            'discount_type' => ['nullable', Rule::enum(DiscountType::class)],
            'discount_value' => ['nullable', self::MONEY],
            'notes' => ['nullable', 'string', 'max:255'],

            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.uuid' => ['nullable', 'uuid'],
            'items.*.product_unit_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', self::QTY],
            'items.*.unit_price' => ['nullable', self::MONEY],
            'items.*.list_price' => [Rule::prohibitedIf(! $offline), 'nullable', self::MONEY],
            'items.*.override_reason' => ['nullable', 'string', 'max:255'],
            'items.*.discount_amount' => ['nullable', self::MONEY],

            'payments' => ['nullable', 'array', 'max:5'],
            'payments.*.uuid' => ['nullable', 'uuid'],
            'payments.*.payment_method_id' => ['required', 'integer'],
            'payments.*.amount' => ['required', self::MONEY],

            'approval' => ['nullable', 'array'],
            'approval.user_id' => ['required_with:approval', 'integer'],
            'approval.pin' => [Rule::requiredIf(! $offline && $this->has('approval')), 'nullable', 'digits_between:4,6'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'items.*.quantity.regex' => 'الكمية يجب أن تكون رقماً بثلاث منازل عشرية كحد أقصى.',
            '*.regex' => 'المبلغ يجب أن يكون رقماً موجباً بمنزلتين عشريتين كحد أقصى.',
            'items.*.unit_price.regex' => 'السعر يجب أن يكون رقماً موجباً بمنزلتين عشريتين كحد أقصى.',
        ];
    }

    public function toInput(?int $verifiedApproverId): SaleInput
    {
        $data = $this->validated();
        $offline = (bool) ($data['created_offline'] ?? false);
        $approverId = $verifiedApproverId ?? (isset($data['approval']['user_id']) ? (int) $data['approval']['user_id'] : null);

        return new SaleInput(
            items: array_map(fn (array $i) => new SaleItemInput(
                productUnitId: (int) $i['product_unit_id'],
                quantity: (string) $i['quantity'],
                unitPrice: isset($i['unit_price']) ? (string) $i['unit_price'] : null,
                overrideReason: $i['override_reason'] ?? null,
                discountAmount: (string) ($i['discount_amount'] ?? '0'),
                listPrice: isset($i['list_price']) ? (string) $i['list_price'] : null,
                uuid: $i['uuid'] ?? null,
            ), $data['items']),
            payments: array_map(fn (array $p) => new SalePaymentInput(
                paymentMethodId: (int) $p['payment_method_id'],
                amount: (string) $p['amount'],
                uuid: $p['uuid'] ?? null,
            ), $data['payments'] ?? []),
            customerId: isset($data['customer_id']) ? (int) $data['customer_id'] : null,
            discountType: DiscountType::from($data['discount_type'] ?? DiscountType::None->value),
            discountValue: (string) ($data['discount_value'] ?? '0'),
            uuid: $data['uuid'] ?? null,
            invoiceNo: $data['invoice_no'] ?? null,
            soldAt: isset($data['sold_at']) ? CarbonImmutable::parse($data['sold_at'])->utc() : null,
            createdOffline: $offline,
            approvedBy: $approverId,
            notes: $data['notes'] ?? null,
            approvalVerified: $approverId === null || $verifiedApproverId !== null,
        );
    }
}
