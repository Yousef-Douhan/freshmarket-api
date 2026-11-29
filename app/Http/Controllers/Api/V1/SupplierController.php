<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Suppliers\StoreSupplierPaymentRequest;
use App\Http\Requests\Suppliers\StoreSupplierRequest;
use App\Http\Requests\Suppliers\UpdateSupplierRequest;
use App\Http\Resources\LedgerEntryResource;
use App\Http\Resources\PaymentResource;
use App\Http\Resources\SupplierResource;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Supplier;
use App\Services\Ledger\PartyStatementService;
use App\Services\Payments\SupplierPaymentService;
use App\Services\Suppliers\SupplierService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** الموردون: القراءة لمن يملك suppliers.manage أو purchases.manage، والدفع بـ suppliers.pay. */
class SupplierController extends Controller
{
    /** GET /api/v1/suppliers?search=&with_balance=1 */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorizeRead($request);
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'with_balance' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $branchId = $request->user()->branch_id;

        $suppliers = Supplier::query()
            ->where('branch_id', $branchId)
            ->when($request->filled('search'), function ($q) use ($request): void {
                $term = $request->string('search')->trim()->toString();
                $q->where(fn ($w) => $w->where('name', 'like', "%{$term}%")->orWhere('phone', 'like', "%{$term}%"));
            })
            ->when($request->boolean('with_balance'), fn ($q) => $q->where('balance', '>', 0)->orderByDesc('balance'))
            ->orderBy('name')
            ->paginate($request->integer('per_page', 50));

        return SupplierResource::collection($suppliers)->additional([
            'meta' => ['total_payable' => Supplier::query()->where('branch_id', $branchId)->where('balance', '>', 0)->sum('balance')],
        ]);
    }

    /** POST /api/v1/suppliers */
    public function store(StoreSupplierRequest $request, SupplierService $service): JsonResponse
    {
        return SupplierResource::make($service->create($request->user(), $request->validated(), $request->attributes->get('device')))
            ->response()
            ->setStatusCode(201);
    }

    /** GET /api/v1/suppliers/{supplier} */
    public function show(Request $request, Supplier $supplier): SupplierResource
    {
        $this->authorizeRead($request);
        $this->ensureSameBranch($request, $supplier);

        return SupplierResource::make($supplier);
    }

    /** PATCH /api/v1/suppliers/{supplier} */
    public function update(UpdateSupplierRequest $request, Supplier $supplier, SupplierService $service): SupplierResource
    {
        $this->ensureSameBranch($request, $supplier);

        return SupplierResource::make($service->update($supplier, $request->validated()));
    }

    /** GET /api/v1/suppliers/{supplier}/statement?from=&to= */
    public function statement(Request $request, Supplier $supplier, PartyStatementService $service): JsonResponse
    {
        $this->authorizeRead($request);
        $this->ensureSameBranch($request, $supplier);
        $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $s = $service->build($supplier, $request->input('from'), $request->input('to'), $request->user()->branch?->timezone ?? 'Asia/Hebron');

        return response()->json(['data' => [
            'supplier' => SupplierResource::make($supplier),
            'from' => $s['from']->toDateString(),
            'to' => $s['to']->toDateString(),
            'opening_balance' => $s['opening_balance'],
            'total_debit' => $s['total_debit'],
            'total_credit' => $s['total_credit'],
            'closing_balance' => $s['closing_balance'],
            'entries' => LedgerEntryResource::collection($s['entries']),
        ]]);
    }

    /**
     * POST /api/v1/supplier-payments
     * Body: { uuid?, supplier_id, payment_method_id, amount, allocations?: [{purchase_id, amount}], paid_at?, reference?, notes? }
     */
    public function pay(StoreSupplierPaymentRequest $request, SupplierPaymentService $service): JsonResponse
    {
        $uuid = $request->validated('uuid');
        $alreadyExists = $uuid !== null && Payment::query()->where('uuid', $uuid)->exists();

        $payment = $service->pay(
            $request->user(),
            $request->attributes->get('device'),
            Supplier::query()->findOrFail($request->integer('supplier_id')),
            (string) $request->validated('amount'),
            PaymentMethod::query()->findOrFail($request->integer('payment_method_id')),
            $request->allocationMap(),
            $uuid,
            $request->filled('paid_at') ? CarbonImmutable::parse($request->input('paid_at'))->utc() : null,
            $request->validated('notes'),
            $request->validated('reference'),
        );

        return PaymentResource::make($payment->load(['allocations', 'method']))
            ->response()
            ->setStatusCode($alreadyExists ? 200 : 201);
    }

    private function authorizeRead(Request $request): void
    {
        $user = $request->user();
        abort_unless($user->can('suppliers.manage') || $user->can('purchases.manage') || $user->can('suppliers.pay'), 403);
    }

    private function ensureSameBranch(Request $request, Supplier $supplier): void
    {
        abort_if($supplier->branch_id !== $request->user()->branch_id, 404);
    }
}
