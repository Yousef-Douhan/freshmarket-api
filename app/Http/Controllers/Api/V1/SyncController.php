<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Sync\SyncPullService;
use App\Services\Sync\SyncPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * المزامنة مع تطبيق الجوال الذي يعمل دون إنترنت (القسم 10 من وثيقة التحليل).
 * الترتيب على الجهاز: push أولاً حتى يفرغ الصندوق الصادر، ثم pull.
 */
class SyncController extends Controller
{
    /**
     * POST /api/v1/sync/push
     * Body: { operations: [ { operation_uuid, entity, action, entity_uuid?, client_seq, client_created_at?, payload: {...} } ] }
     * حتى 50 عملية. الرد 200 دائماً ما دام الطلب سليماً، وحالة كل عملية في results:
     * applied | rejected | conflict | deferred | failed (انظر SyncPushService). العمليات المدعومة في SyncOperationTypes.
     */
    public function push(Request $request, SyncPushService $service): JsonResponse
    {
        $data = $request->validate([
            'operations' => ['required', 'array', 'min:1', 'max:'.SyncPushService::MAX_OPERATIONS],
            'operations.*.operation_uuid' => ['required', 'uuid', 'distinct'],
            'operations.*.entity' => ['required', 'string', 'max:40'],
            'operations.*.action' => ['required', 'string', 'max:20'],
            'operations.*.entity_uuid' => ['nullable', 'uuid'],
            'operations.*.client_seq' => ['required', 'integer', 'min:0'],
            'operations.*.client_created_at' => ['nullable', 'date'],
            'operations.*.payload' => ['present', 'array'],
        ]);

        $results = $service->push($request->user(), $request->attributes->get('device'), $data['operations']);

        return response()->json([
            'results' => $results,
            'summary' => array_count_values(array_column($results, 'status')),
            'server_time' => now()->toIso8601ZuluString('millisecond'),
        ]);
    }

    /**
     * GET /api/v1/sync/pull?cursor=&page_size=
     * بدون cursor = تحميل أولي كامل. الرد: { changes: {table: [rows]}, cursor, has_more, server_time, me, device? }
     */
    public function pull(Request $request, SyncPullService $service): JsonResponse
    {
        $data = $request->validate([
            'cursor' => ['nullable', 'string', 'max:4000'],
            'page_size' => ['nullable', 'integer', 'min:1', 'max:'.SyncPullService::PAGE_SIZE],
        ]);

        return response()->json($service->pull(
            $request->user(),
            $request->attributes->get('device'),
            $data['cursor'] ?? null,
            (int) ($data['page_size'] ?? SyncPullService::PAGE_SIZE),
        ));
    }
}
