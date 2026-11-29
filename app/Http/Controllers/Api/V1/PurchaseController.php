<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchases\StorePurchaseRequest;
use App\Http\Requests\Purchases\VoidPurchaseRequest;
use App\Http\Resources\PurchaseResource;
use App\Models\Purchase;
use App\Services\Purchases\PurchaseService;
use App\Services\Purchases\PurchaseVoidService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PurchaseController extends Controller
{
    /** GET /api/v1/purchases?supplier_id=&from=&to=&payment_status=&status= */
    public function index(Request $request): AnonymousResourceCollection
    {
        abort_unless($request->user()->can('purchases.manage') || $request->user()->can('suppliers.pay'), 403);
        $request->validate([
            'supplier_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'payment_status' => ['nullable', 'in:paid,partial,unpaid'],
            'status' => ['nullable', 'in:received,voided'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $tz = $request->user()->branch?->timezone ?? 'Asia/Hebron';

        $purchases = Purchase::query()
            ->with('supplier:id,name')
            ->where('branch_id', $request->user()->branch_id)
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->integer('supplier_id')))
            ->when($request->filled('from'), fn ($q) => $q->where('purchased_at', '>=', CarbonImmutable::parse($request->input('from'), $tz)->startOfDay()->utc()))
            ->when($request->filled('to'), fn ($q) => $q->where('purchased_at', '<=', CarbonImmutable::parse($request->input('to'), $tz)->endOfDay()->utc()))
            ->when($request->filled('payment_status'), fn ($q) => $q->where('payment_status', $request->input('payment_status')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->orderByDesc('purchased_at')
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 30));

        return PurchaseResource::collection($purchases);
    }

    /** GET /api/v1/purchases/{purchase} */
    public function show(Request $request, Purchase $purchase): PurchaseResource
    {
        abort_unless($request->user()->can('purchases.manage') || $request->user()->can('suppliers.pay'), 403);
        abort_if($purchase->branch_id !== $request->user()->branch_id, 404);

        return PurchaseResource::make($purchase->load(['items', 'supplier']));
    }

    /** POST /api/v1/purchases */
    public function store(StorePurchaseRequest $request, PurchaseService $service): JsonResponse
    {
        $uuid = $request->validated('uuid');
        $alreadyExists = $uuid !== null && Purchase::query()->where('uuid', $uuid)->exists();

        $purchase = $service->create($request->user(), $request->attributes->get('device'), $request->toInput());

        return PurchaseResource::make($purchase->load(['items', 'supplier']))
            ->response()
            ->setStatusCode($alreadyExists ? 200 : 201);
    }

    /** POST /api/v1/purchases/{purchase}/void  Body: { reason, refund_method: cash|account } */
    public function void(VoidPurchaseRequest $request, Purchase $purchase, PurchaseVoidService $service): PurchaseResource
    {
        abort_if($purchase->branch_id !== $request->user()->branch_id, 404);

        $voided = $service->void(
            $request->user(),
            $request->attributes->get('device'),
            $purchase,
            $request->validated('reason'),
            $request->validated('refund_method'),
        );

        return PurchaseResource::make($voided->load(['items', 'supplier']));
    }
}
