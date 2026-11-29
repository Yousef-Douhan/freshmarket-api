<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Cash\CloseShiftRequest;
use App\Http\Requests\Cash\OpenShiftRequest;
use App\Http\Resources\CashShiftResource;
use App\Models\CashAccount;
use App\Models\CashShift;
use App\Services\Cash\CashShiftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CashShiftController extends Controller
{
    /** GET /api/v1/cash-shifts?status=open|closed&device_id=  (cash.manage أو reports.financial) */
    public function index(Request $request): AnonymousResourceCollection
    {
        abort_unless($request->user()->canAny(['cash.manage', 'reports.financial']), 403);
        $request->validate([
            'status' => ['nullable', 'in:open,closed'],
            'device_id' => ['nullable', 'integer'],
        ]);

        return CashShiftResource::collection(
            CashShift::query()
                ->with(['cashAccount', 'openedBy'])
                ->where('branch_id', $request->user()->branch_id)
                ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
                ->when($request->filled('device_id'), fn ($q) => $q->where('device_id', $request->integer('device_id')))
                ->orderByDesc('opened_at')
                ->paginate(30)
        );
    }

    /** POST /api/v1/cash-shifts  Body: { uuid?, opening_amount, cash_account_id?, notes? } */
    public function store(OpenShiftRequest $request, CashShiftService $service): JsonResponse
    {
        $uuid = $request->validated('uuid');
        $alreadyExists = $uuid !== null && CashShift::query()->where('uuid', $uuid)->exists();

        $shift = $service->open(
            $request->user(),
            $request->attributes->get('device'),
            (string) $request->validated('opening_amount'),
            $request->filled('cash_account_id') ? CashAccount::query()->findOrFail($request->integer('cash_account_id')) : null,
            $uuid,
            $request->validated('notes'),
        );

        return CashShiftResource::make($shift->load(['cashAccount', 'openedBy']))
            ->withSummary($service->summary($shift))
            ->response()
            ->setStatusCode($alreadyExists ? 200 : 201);
    }

    /** GET /api/v1/cash-shifts/current - الوردية المفتوحة على هذا الجهاز، أو data: null. */
    public function current(Request $request, CashShiftService $service): JsonResponse
    {
        $shift = CashShift::query()
            ->with(['cashAccount', 'openedBy'])
            ->where('device_id', $request->attributes->get('device')->id)
            ->where('status', 'open')
            ->first();

        if ($shift === null) {
            return response()->json(['data' => null]);
        }

        return CashShiftResource::make($shift)->withSummary($service->summary($shift))->response();
    }

    /** GET /api/v1/cash-shifts/{id} - مع الملخص حسب نوع الحركة. */
    public function show(Request $request, CashShift $cashShift, CashShiftService $service): CashShiftResource
    {
        $this->authorizeView($request, $cashShift);

        return CashShiftResource::make($cashShift->load(['cashAccount', 'openedBy']))
            ->withSummary($service->summary($cashShift));
    }

    /** POST /api/v1/cash-shifts/{id}/close  Body: { counted_amount, notes? } */
    public function close(CloseShiftRequest $request, CashShift $cashShift, CashShiftService $service): CashShiftResource
    {
        abort_unless($cashShift->branch_id === $request->user()->branch_id, 404);

        $shift = $service->close(
            $request->user(),
            $cashShift,
            (string) $request->validated('counted_amount'),
            $request->validated('notes'),
        );

        return CashShiftResource::make($shift->load(['cashAccount', 'openedBy']))
            ->withSummary($service->summary($shift));
    }

    private function authorizeView(Request $request, CashShift $shift): void
    {
        $user = $request->user();
        abort_unless($shift->branch_id === $user->branch_id, 404);
        abort_unless($shift->opened_by === $user->id || $user->canAny(['cash.manage', 'reports.financial']), 403);
    }
}
