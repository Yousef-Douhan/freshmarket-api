<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\CashMovementType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Cash\StoreCashMovementRequest;
use App\Http\Requests\Cash\TransferRequest;
use App\Http\Resources\CashAccountResource;
use App\Http\Resources\CashMovementResource;
use App\Models\CashAccount;
use App\Models\CashMovement;
use App\Services\Cash\CashOperationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class CashController extends Controller
{
    /** GET /api/v1/cash-accounts - الحسابات وأرصدتها (cash.manage أو reports.financial). */
    public function accounts(Request $request): AnonymousResourceCollection
    {
        $this->authorizeRead($request);

        return CashAccountResource::collection(
            CashAccount::query()->where('branch_id', $request->user()->branch_id)->orderBy('id')->get()
        );
    }

    /** GET /api/v1/cash-movements?cash_account_id=&type=&from=YYYY-MM-DD&to=YYYY-MM-DD&cash_shift_id= */
    public function movements(Request $request): AnonymousResourceCollection
    {
        $this->authorizeRead($request);
        $request->validate([
            'cash_account_id' => ['nullable', 'integer'],
            'cash_shift_id' => ['nullable', 'integer'],
            'type' => ['nullable', Rule::enum(CashMovementType::class)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        return CashMovementResource::collection(
            CashMovement::query()
                ->where('branch_id', $request->user()->branch_id)
                ->when($request->filled('cash_account_id'), fn ($q) => $q->where('cash_account_id', $request->integer('cash_account_id')))
                ->when($request->filled('cash_shift_id'), fn ($q) => $q->where('cash_shift_id', $request->integer('cash_shift_id')))
                ->when($request->filled('type'), fn ($q) => $q->where('movement_type', $request->input('type')))
                ->when($request->filled('from'), fn ($q) => $q->where('moved_at', '>=', CarbonImmutable::parse($request->input('from'))->startOfDay()))
                ->when($request->filled('to'), fn ($q) => $q->where('moved_at', '<=', CarbonImmutable::parse($request->input('to'))->endOfDay()))
                ->orderByDesc('moved_at')
                ->orderByDesc('id')
                ->paginate(50)
        );
    }

    /** POST /api/v1/cash-accounts/transfer  Body: { from_account_id, to_account_id, amount, notes? } */
    public function transfer(TransferRequest $request, CashOperationService $service): JsonResponse
    {
        $result = $service->transfer(
            $request->user(),
            $request->attributes->get('device'),
            CashAccount::query()->findOrFail($request->integer('from_account_id')),
            CashAccount::query()->findOrFail($request->integer('to_account_id')),
            (string) $request->validated('amount'),
            $request->validated('notes'),
        );

        return response()->json([
            'data' => [
                'out' => CashMovementResource::make($result['out']),
                'in' => CashMovementResource::make($result['in']),
            ],
        ], 201);
    }

    /** POST /api/v1/cash-movements  Body: { cash_account_id, type: deposit|withdrawal|owner_draw, amount, notes } */
    public function store(StoreCashMovementRequest $request, CashOperationService $service): JsonResponse
    {
        $movement = $service->record(
            $request->user(),
            $request->attributes->get('device'),
            CashAccount::query()->findOrFail($request->integer('cash_account_id')),
            $request->validated('type'),
            (string) $request->validated('amount'),
            $request->validated('notes'),
        );

        return CashMovementResource::make($movement)->response()->setStatusCode(201);
    }

    private function authorizeRead(Request $request): void
    {
        abort_unless($request->user()->canAny(['cash.manage', 'reports.financial']), 403);
    }
}
