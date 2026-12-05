<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\AuditActions;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** سجل النشاط للمدير (audit.view): قراءة فقط، الأحدث أولاً. */
class AuditLogController extends Controller
{
    /** GET /api/v1/audit-logs?from=&to=&user_id=&category=&search=&page= */
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('audit.view'), 403);
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'user_id' => ['nullable', 'integer'],
            'category' => ['nullable', 'in:'.implode(',', array_keys(AuditActions::CATEGORIES))],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $tz = $request->user()->branch?->timezone ?? 'Asia/Hebron';

        $logs = AuditLog::query()
            ->where('branch_id', $request->user()->branch_id)
            ->with(['user:id,name', 'device:id,code'])
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', CarbonImmutable::parse($request->input('from'), $tz)->startOfDay()->utc()))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<', CarbonImmutable::parse($request->input('to'), $tz)->addDay()->startOfDay()->utc()))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            ->when($request->filled('category'), fn ($q) => $q->where('category', $request->input('category')))
            ->when($request->filled('search'), fn ($q) => $q->where('reference', 'like', '%'.$request->string('search')->trim().'%'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 50));

        return response()->json([
            'data' => $logs->getCollection()->map(fn (AuditLog $l) => [
                'id' => $l->id,
                'action' => $l->action,
                'label' => AuditActions::label($l->action),
                'category' => $l->category,
                'subject_type' => $l->subject_type,
                'subject_id' => $l->subject_id,
                'reference' => $l->reference,
                'properties' => $l->properties,
                'user' => $l->user ? ['id' => $l->user->id, 'name' => $l->user->name] : null,
                'device_code' => $l->device?->code,
                'ip' => $l->ip,
                'created_at' => $l->created_at?->toIso8601ZuluString('millisecond'),
            ])->values(),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'total' => $logs->total(),
                'categories' => AuditActions::CATEGORIES,
            ],
        ]);
    }
}
