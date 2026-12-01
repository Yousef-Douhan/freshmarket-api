import type { ApiClient } from '../lib/api';
import { db, type OutboxStatus } from '../db/db';

const BATCH = 50; // الحد الأقصى في SyncPushService::MAX_OPERATIONS

interface PushResult {
  operation_uuid: string;
  status: OutboxStatus | 'failed';
  server_id?: number | string | null;
  error?: { code?: string; message?: string } | null;
}

/**
 * يرفع العمليات المعلقة بترتيب إنشائها، 50 في كل طلب، حتى لا يبقى ما يمكن تقدّمه.
 * applied / rejected / conflict نهائية. deferred تنتظر مستنداً آخر، و failed خطأ مؤقت في الخادم: تُعاد لاحقاً.
 */
export async function push(api: ApiClient): Promise<void> {
  for (;;) {
    const ops = (await db.outbox.where('status').anyOf('pending', 'deferred').sortBy('client_seq')).slice(0, BATCH);
    if (ops.length === 0) return;

    const body = await api.post<{ results?: PushResult[] }>('/sync/push', {
      operations: ops.map((op) => ({
        operation_uuid: op.operation_uuid,
        entity: op.entity,
        action: op.action,
        entity_uuid: op.entity_uuid,
        client_seq: op.client_seq,
        client_created_at: op.created_at,
        payload: op.payload,
      })),
    });

    const byUuid = new Map(ops.map((op) => [op.operation_uuid, op]));
    const now = new Date().toISOString();
    let progressed = false;

    await db.transaction('rw', db.outbox, async () => {
      for (const r of body.results ?? []) {
        const op = byUuid.get(r.operation_uuid);
        if (!op?.client_seq) continue;
        if (r.status !== 'deferred' && r.status !== 'failed') progressed = true;
        await db.outbox.update(op.client_seq, {
          status: r.status === 'failed' ? 'pending' : r.status,
          attempts: op.attempts + 1,
          last_error: r.error?.message ?? null,
          server_id: r.server_id != null ? String(r.server_id) : null,
          updated_at: now,
        });
      }
    });

    if (!progressed) return;
  }
}
