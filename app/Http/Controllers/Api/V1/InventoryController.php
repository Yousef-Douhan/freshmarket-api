<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\WastageReason;
use App\Http\Controllers\Controller;
use App\Http\Resources\StockMovementResource;
use App\Http\Resources\WastageResource;
use App\Models\Product;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Services\Inventory\StockAdjustmentService;
use App\Services\Inventory\WastageService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class InventoryController extends Controller
{
    /**
     * GET /api/v1/stock?search=&category_id=&status=low|out|negative
     * المنتجات النشطة مع الكمية والحد الأدنى والحالة والقيمة بالتكلفة.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorizeStock($request);
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:low,out,negative'],
            'per_page' => ['nullable', 'integer', 'between:1,500'],
        ]);

        $branchId = $request->user()->branch_id;
        $qty = 'COALESCE(stock_levels.quantity, 0)';

        $page = Product::query()
            ->leftJoin('stock_levels', fn ($j) => $j->on('stock_levels.product_id', '=', 'products.id')->where('stock_levels.branch_id', $branchId))
            ->leftJoin('units', 'units.id', '=', 'products.base_unit_id')
            ->where('products.branch_id', $branchId)
            ->whereNull('products.deleted_at')
            ->where('products.is_active', true)
            ->select([
                'products.id', 'products.name_ar', 'products.name_en', 'products.category_id', 'products.min_stock_qty',
                'units.code as unit_code',
                DB::raw("{$qty} as quantity"),
                DB::raw('COALESCE(stock_levels.avg_cost, 0) as avg_cost'),
                DB::raw('COALESCE(stock_levels.stock_value, 0) as stock_value'),
            ])
            ->when($request->filled('search'), fn ($q) => $q->where('products.name_ar', 'like', '%'.$request->input('search').'%'))
            ->when($request->filled('category_id'), fn ($q) => $q->where('products.category_id', $request->integer('category_id')))
            ->when($request->input('status') === 'low', fn ($q) => $q->where('products.min_stock_qty', '>', 0)->whereRaw("{$qty} <= products.min_stock_qty"))
            ->when($request->input('status') === 'out', fn ($q) => $q->whereRaw("{$qty} = 0"))
            ->when($request->input('status') === 'negative', fn ($q) => $q->whereRaw("{$qty} < 0"))
            ->orderBy('products.name_ar')
            ->paginate($request->integer('per_page', 100));

        $rows = collect($page->items())->map(function ($p): array {
            $quantity = Money::of((string) $p->quantity);
            $minimum = Money::of((string) $p->min_stock_qty);

            return [
                'product_id' => $p->id,
                'name_ar' => $p->name_ar,
                'name_en' => $p->name_en,
                'category_id' => $p->category_id,
                'unit_code' => $p->unit_code,
                'quantity' => Money::str($quantity, 3),
                'min_stock_qty' => Money::str($minimum, 3),
                'avg_cost' => Money::str(Money::of((string) $p->avg_cost), 4),
                'stock_value' => Money::str(Money::of((string) $p->stock_value)),
                'status' => match (true) {
                    $quantity->isNegative() => 'negative',
                    $quantity->isZero() => 'out',
                    $minimum->isPositive() && $quantity->isLessThanOrEqualTo($minimum) => 'low',
                    default => 'ok',
                },
            ];
        });

        $totalValue = DB::table('stock_levels')->where('branch_id', $branchId)->where('quantity', '>', 0)->sum('stock_value');

        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'total_stock_value' => Money::str(Money::of((string) $totalValue)),
            ],
        ]);
    }

    /** GET /api/v1/stock/{product}/movements */
    public function movements(Request $request, Product $product): AnonymousResourceCollection
    {
        $this->authorizeStock($request);
        abort_if($product->branch_id !== $request->user()->branch_id, 404);

        return StockMovementResource::collection(
            StockMovement::query()->where('product_id', $product->id)->orderByDesc('moved_at')->orderByDesc('id')->paginate(50)
        );
    }

    /** POST /api/v1/stock/wastage  Body: { product_id, quantity (بالوحدة الأساسية), reason, notes?, batch_id? } */
    public function wastage(Request $request, WastageService $service): JsonResponse
    {
        abort_unless($request->user()->can('stock.wastage'), 403);
        $data = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('branch_id', $request->user()->branch_id)],
            'quantity' => ['required', 'regex:/^\d{1,9}(\.\d{1,3})?$/'],
            'reason' => ['required', Rule::enum(WastageReason::class)->except([WastageReason::ReturnedDamaged])],
            'notes' => ['nullable', 'string', 'max:255'],
            'batch_id' => ['nullable', 'integer'],
        ]);

        $record = $service->record(
            $request->user(),
            $request->attributes->get('device'),
            Product::query()->findOrFail($data['product_id']),
            (string) $data['quantity'],
            WastageReason::from($data['reason']),
            $data['notes'] ?? null,
            isset($data['batch_id']) ? (int) $data['batch_id'] : null,
        );

        return WastageResource::make($record->load(['product', 'recordedBy']))->response()->setStatusCode(201);
    }

    /** POST /api/v1/stock/adjustments  Body: { product_id, quantity (الكمية الصحيحة الآن), reason } */
    public function adjust(Request $request, StockAdjustmentService $service): JsonResponse
    {
        abort_unless($request->user()->can('stock.adjust'), 403);
        $data = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('branch_id', $request->user()->branch_id)],
            'quantity' => ['required', 'regex:/^\d{1,9}(\.\d{1,3})?$/'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $movement = $service->setQuantity(
            $request->user(),
            $request->attributes->get('device'),
            Product::query()->findOrFail($data['product_id']),
            (string) $data['quantity'],
            $data['reason'],
        );

        return response()->json([
            'data' => $movement ? StockMovementResource::make($movement) : null,
            'message' => $movement ? 'تمت التسوية.' : 'الكمية مطابقة، لا حاجة للتسوية.',
        ], $movement ? 201 : 200);
    }

    /** GET /api/v1/stock/expiring?days=3 */
    public function expiring(Request $request): JsonResponse
    {
        $this->authorizeStock($request);
        $request->validate(['days' => ['nullable', 'integer', 'between:0,60']]);
        $days = $request->integer('days', 3);

        $batches = StockBatch::query()
            ->with('product:id,name_ar')
            ->where('branch_id', $request->user()->branch_id)
            ->where('status', 'active')
            ->where('remaining_qty', '>', 0)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<=', now()->addDays($days)->toDateString())
            ->orderBy('expiry_date')
            ->get();

        return response()->json(['data' => $batches->map(fn ($b) => [
            'batch_id' => $b->id,
            'product_id' => $b->product_id,
            'product_name_ar' => $b->product->name_ar,
            'remaining_qty' => $b->remaining_qty,
            'expiry_date' => $b->expiry_date->toDateString(),
            'days_left' => (int) now()->startOfDay()->diffInDays($b->expiry_date, false),
            'value' => Money::str(Money::of($b->remaining_qty)->multipliedBy(Money::of($b->unit_cost))),
        ])->values()]);
    }

    private function authorizeStock(Request $request): void
    {
        $user = $request->user();
        abort_unless($user->can('reports.stock') || $user->can('products.manage'), 403);
    }
}
