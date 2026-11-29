<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\StockCountResource;
use App\Models\StockCount;
use App\Services\Inventory\StockCountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StockCountController extends Controller
{
    /** POST /api/v1/stock-counts  Body: { scope: full|category|selected, category_id?, product_ids?, notes? } */
    public function store(Request $request, StockCountService $service): JsonResponse
    {
        abort_unless($request->user()->can('stock.count'), 403);
        $data = $request->validate([
            'scope' => ['required', 'in:full,category,selected'],
            'category_id' => ['required_if:scope,category', 'nullable', 'integer', Rule::exists('categories', 'id')->where('branch_id', $request->user()->branch_id)],
            'product_ids' => ['required_if:scope,selected', 'nullable', 'array', 'max:1000'],
            'product_ids.*' => ['integer'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $count = $service->start(
            $request->user(), $request->attributes->get('device'), $data['scope'],
            isset($data['category_id']) ? (int) $data['category_id'] : null,
            isset($data['product_ids']) ? array_map('intval', $data['product_ids']) : null,
            $data['notes'] ?? null,
        );

        return StockCountResource::make($count)->response()->setStatusCode(201);
    }

    /** GET /api/v1/stock-counts/{stockCount} */
    public function show(Request $request, StockCount $stockCount): StockCountResource
    {
        abort_unless($request->user()->can('stock.count'), 403);
        $this->ensureSameBranch($request, $stockCount);

        return StockCountResource::make($stockCount->load('items.product'));
    }

    /** PATCH /api/v1/stock-counts/{stockCount}/items  Body: { items: [{ product_id, counted_qty }] } */
    public function record(Request $request, StockCount $stockCount, StockCountService $service): StockCountResource
    {
        $this->ensureSameBranch($request, $stockCount);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:1000'],
            'items.*.product_id' => ['required', 'integer', 'distinct'],
            'items.*.counted_qty' => ['present', 'nullable', 'regex:/^\d{1,9}(\.\d{1,3})?$/'],
        ]);

        $counts = collect($data['items'])->mapWithKeys(fn ($i) => [(int) $i['product_id'] => $i['counted_qty'] !== null ? (string) $i['counted_qty'] : null])->all();

        return StockCountResource::make($service->record($request->user(), $stockCount, $counts));
    }

    /** POST /api/v1/stock-counts/{stockCount}/approve */
    public function approve(Request $request, StockCount $stockCount, StockCountService $service): StockCountResource
    {
        $this->ensureSameBranch($request, $stockCount);

        return StockCountResource::make($service->approve($request->user(), $request->attributes->get('device'), $stockCount));
    }

    /** POST /api/v1/stock-counts/{stockCount}/cancel */
    public function cancel(Request $request, StockCount $stockCount, StockCountService $service): StockCountResource
    {
        $this->ensureSameBranch($request, $stockCount);

        return StockCountResource::make($service->cancel($request->user(), $stockCount));
    }

    private function ensureSameBranch(Request $request, StockCount $count): void
    {
        abort_if($count->branch_id !== $request->user()->branch_id, 404);
    }
}
