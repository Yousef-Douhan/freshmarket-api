<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PaymentStatus;
use App\Enums\SaleStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\StoreSaleRequest;
use App\Http\Requests\Sales\StoreSaleReturnRequest;
use App\Http\Requests\Sales\VoidSaleRequest;
use App\Http\Resources\SaleReturnResource;
use App\Models\SaleReturn;
use App\Services\Sales\SaleReturnService;
use App\Services\Sales\SaleVoidService;
use App\Http\Resources\SaleResource;
use App\Models\Sale;
use App\Services\Auth\PinService;
use App\Services\Sales\SaleService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class SaleController extends Controller
{
    /**
     * GET /api/v1/sales?search=&from=&to=&payment_status=&status=&customer_id=&review_required=
     * search: رقم الفاتورة أو اسم العميل. التواريخ بتوقيت الفرع.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'payment_status' => ['nullable', Rule::enum(PaymentStatus::class)],
            'status' => ['nullable', Rule::enum(SaleStatus::class)],
            'customer_id' => ['nullable', 'integer'],
            'review_required' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $tz = $request->user()->branch?->timezone ?? 'Asia/Hebron';

        $sales = Sale::query()
            ->with('cashier:id,name')
            ->where('branch_id', $request->user()->branch_id)
            ->when($request->filled('search'), function ($q) use ($request): void {
                $term = $request->string('search')->trim()->toString();
                $q->where(fn ($w) => $w->where('invoice_no', 'like', "%{$term}%")->orWhere('customer_name_snapshot', 'like', "%{$term}%"));
            })
            ->when($request->filled('from'), fn ($q) => $q->where('sold_at', '>=', CarbonImmutable::parse($request->input('from'), $tz)->startOfDay()->utc()))
            ->when($request->filled('to'), fn ($q) => $q->where('sold_at', '<=', CarbonImmutable::parse($request->input('to'), $tz)->endOfDay()->utc()))
            ->when($request->filled('payment_status'), fn ($q) => $q->where('payment_status', $request->input('payment_status')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('customer_id'), fn ($q) => $q->where('customer_id', $request->integer('customer_id')))
            ->when($request->has('review_required'), fn ($q) => $q->where('review_required', $request->boolean('review_required')))
            ->orderByDesc('sold_at')
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 30));

        return SaleResource::collection($sales);
    }

    /** GET /api/v1/sales/{sale} */
    public function show(Request $request, Sale $sale): SaleResource
    {
        abort_if($sale->branch_id !== $request->user()->branch_id, 404);

        return SaleResource::make($sale->load(['items', 'payments', 'returns', 'cashier:id,name']));
    }

    /**
     * POST /api/v1/sales/{sale}/void
     * Body: { reason, refund_method: cash|account }
     */
    public function void(VoidSaleRequest $request, Sale $sale, SaleVoidService $service): SaleResource
    {
        abort_if($sale->branch_id !== $request->user()->branch_id, 404);

        $voided = $service->void(
            $request->user(),
            $request->attributes->get('device'),
            $sale,
            $request->validated('reason'),
            $request->validated('refund_method'),
        );

        return SaleResource::make($voided->load(['items', 'payments', 'cashier:id,name']));
    }

    /**
     * POST /api/v1/sales/{sale}/returns
     * Body: { uuid?, reason, refund_method: cash|account, payment_method_id?, items: [{ sale_item_id, quantity, condition: resellable|damaged }] }
     */
    public function storeReturn(StoreSaleReturnRequest $request, Sale $sale, SaleReturnService $service): JsonResponse
    {
        abort_if($sale->branch_id !== $request->user()->branch_id, 404);

        $uuid = $request->validated('uuid');
        $alreadyExists = $uuid !== null && SaleReturn::query()->where('uuid', $uuid)->exists();

        $return = $service->create(
            $request->user(),
            $request->attributes->get('device'),
            $sale,
            $request->validated('items'),
            $request->validated('reason'),
            $request->validated('refund_method'),
            $request->filled('payment_method_id') ? $request->integer('payment_method_id') : null,
            $uuid,
        );

        return SaleReturnResource::make($return->load(['items', 'sale.items']))
            ->response()
            ->setStatusCode($alreadyExists ? 200 : 201);
    }

    /**
     * POST /api/v1/sales
     * 201 = فاتورة جديدة. 200 = نفس uuid وصل سابقاً (إعادة إرسال آمنة بعد انقطاع).
     */
    public function store(StoreSaleRequest $request, SaleService $service, PinService $pins): JsonResponse
    {
        $uuid = $request->validated('uuid');
        $alreadyExists = $uuid !== null && Sale::query()->where('uuid', $uuid)->exists();

        $approverId = null;
        if (! $alreadyExists && $request->filled('approval.pin')) {
            $approverId = $pins->verifyApprover(
                $request->integer('approval.user_id'),
                (string) $request->input('approval.pin'),
                $request->user()->branch_id,
            )->id;
        }

        $sale = $service->create($request->user(), $request->attributes->get('device'), $request->toInput($approverId));

        return SaleResource::make($sale->load(['items', 'payments', 'cashier:id,name']))
            ->response()
            ->setStatusCode($alreadyExists ? 200 : 201);
    }
}
