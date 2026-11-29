<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payments\StorePaymentRequest;
use App\Http\Resources\PaymentMethodResource;
use App\Http\Resources\PaymentResource;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Services\Payments\PaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PaymentController extends Controller
{
    /** GET /api/v1/payment-methods */
    public function methods(Request $request): AnonymousResourceCollection
    {
        return PaymentMethodResource::collection(
            PaymentMethod::query()
                ->where('branch_id', $request->user()->branch_id)
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->get()
        );
    }

    /**
     * POST /api/v1/payments - استلام دفعة من عميل.
     * Body: { uuid?, customer_id, payment_method_id, amount: "30.00", allocations?: [{sale_id, amount}], paid_at?, reference?, notes? }
     * بدون allocations تُوزَّع الدفعة على الفواتير الأقدم أولاً.
     */
    public function store(StorePaymentRequest $request, PaymentService $service): JsonResponse
    {
        $uuid = $request->validated('uuid');
        $alreadyExists = $uuid !== null && Payment::query()->where('uuid', $uuid)->exists();

        $payment = $service->receiveFromCustomer(
            $request->user(),
            $request->attributes->get('device'),
            Customer::query()->findOrFail($request->integer('customer_id')),
            (string) $request->validated('amount'),
            PaymentMethod::query()->findOrFail($request->integer('payment_method_id')),
            $request->allocationMap(),
            $uuid,
            $request->filled('paid_at') ? CarbonImmutable::parse($request->input('paid_at'))->utc() : null,
            $request->validated('notes'),
            $request->validated('reference'),
        );

        return PaymentResource::make($payment->load(['allocations', 'method', 'customer']))
            ->response()
            ->setStatusCode($alreadyExists ? 200 : 201);
    }
}
