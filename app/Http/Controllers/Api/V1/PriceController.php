<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PriceType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Pricing\ApplyPricesRequest;
use App\Http\Requests\Pricing\PreviewPricesRequest;
use App\Http\Resources\PriceChangeBatchResource;
use App\Http\Resources\PriceHistoryResource;
use App\Models\ProductUnit;
use App\Services\Pricing\PricePreviewService;
use App\Services\Pricing\PriceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class PriceController extends Controller
{
    /**
     * POST /api/v1/prices/preview
     * Body: { type: sale|purchase, method: percent|amount|cost_margin, value: "10", round_step?: "0.10", category_id?, product_unit_ids? }
     */
    public function preview(PreviewPricesRequest $request, PricePreviewService $service): JsonResponse
    {
        $rows = $service->preview(
            $request->user()->branch_id,
            PriceType::from($request->validated('type')),
            $request->validated('method'),
            (string) $request->validated('value'),
            $request->validated('round_step') ?? '0.01',
            $request->filled('category_id') ? $request->integer('category_id') : null,
            $request->filled('product_unit_ids') ? array_map('intval', $request->validated('product_unit_ids')) : null,
        );

        return response()->json(['data' => $rows]);
    }

    /**
     * POST /api/v1/prices
     * Body: { method?, method_value?, reason?, items: [{ product_unit_id, type, price: "7.50" }] }
     */
    public function apply(ApplyPricesRequest $request, PriceService $service): JsonResponse
    {
        $batch = $service->apply(
            $request->user(),
            $request->priceItems(),
            $request->changeMethod(),
            $request->validated('reason'),
            $request->attributes->get('device'),
            $request->validated('method_value') !== null ? (string) $request->validated('method_value') : null,
        );

        return PriceChangeBatchResource::make($batch)->response()->setStatusCode(201);
    }

    /** GET /api/v1/product-units/{productUnit}/price-history?type=sale */
    public function history(Request $request, ProductUnit $productUnit): AnonymousResourceCollection
    {
        abort_if($productUnit->product()->value('branch_id') !== $request->user()->branch_id, 404);

        $request->validate(['type' => ['nullable', Rule::enum(PriceType::class)]]);

        $rows = $productUnit->priceHistory()
            ->with('changedBy:id,name')
            ->when($request->filled('type'), fn ($q) => $q->where('price_type', $request->input('type')))
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->paginate(50);

        return PriceHistoryResource::collection($rows);
    }
}
