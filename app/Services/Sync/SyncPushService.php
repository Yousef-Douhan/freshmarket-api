<?php

namespace App\Services\Sync;

use App\Exceptions\BusinessRuleException;
use App\Exceptions\NoPriceChangesException;
use App\Http\Resources\CustomerResource;
use App\Models\Customer;
use App\Models\Device;
use App\Models\SyncOperation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * POST /sync/push (القسم 10.3): كل عملية في Transaction مستقلة وبترتيب client_seq.
 *
 *   applied   طُبّقت (أو أُعيدت نتيجتها المحفوظة: replayed = true)
 *   rejected  مرفوضة نهائياً (تحقق، صلاحية، قاعدة عمل، already_voided ...): لا يعيد الجهاز إرسالها
 *   conflict  تعارض مع بيانات على الخادم (تكرار فريد): تُعرض للمراجعة
 *   deferred  تعتمد على مستند لم يصل بعد: لا تُحفظ، والجهاز يعيدها لاحقاً
 *   failed    خطأ في الخادم: لا تُحفظ، والجهاز يعيد المحاولة
 */
class SyncPushService
{
    public const MAX_OPERATIONS = 50;

    /** فرق ساعة الجهاز عن الخادم الذي نعلّم بعده العملية (القسم 10.7). */
    private const CLOCK_SKEW_MINUTES = 10;

    public function __construct(
        private readonly UuidResolver $resolver,
        private readonly SyncDispatcher $dispatcher,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $operations
     * @return list<array<string, mixed>>
     */
    public function push(User $user, Device $device, array $operations): array
    {
        usort($operations, fn (array $a, array $b) => ((int) $a['client_seq']) <=> ((int) $b['client_seq']));

        $results = [];
        foreach ($operations as $operation) {
            $results[] = $this->one($user, $device, $operation);
        }

        $device->forceFill(['last_push_at' => now()])->save();

        return $results;
    }

    /** @param array<string, mixed> $op */
    private function one(User $user, Device $device, array $op): array
    {
        $payload = (array) ($op['payload'] ?? []);
        $hash = self::hash($payload);
        $receivedAt = CarbonImmutable::now();
        $clientAt = isset($op['client_created_at']) ? CarbonImmutable::parse($op['client_created_at'])->utc() : null;

        $meta = [
            'operation_uuid' => $op['operation_uuid'],
            'branch_id' => $user->branch_id,
            'device_id' => $device->id,
            'user_id' => $user->id,
            'entity' => $op['entity'],
            'action' => $op['action'],
            'entity_uuid' => $op['entity_uuid'] ?? null,
            'payload_hash' => $hash,
            'client_seq' => (int) $op['client_seq'],
            'client_created_at' => $clientAt,
            'received_at' => $receivedAt,
            'clock_skew' => $clientAt !== null && $clientAt->greaterThan($receivedAt->addMinutes(self::CLOCK_SKEW_MINUTES)),
        ];

        if (($existing = SyncOperation::query()->where('operation_uuid', $meta['operation_uuid'])->first()) !== null) {
            return $this->replay($existing, $hash, $device);
        }

        $type = SyncOperationTypes::find($meta['entity'], $meta['action']);
        if ($type === null) {
            return $this->reject($meta, 'unknown_operation', "العملية {$meta['entity']}.{$meta['action']} غير مدعومة.", 422);
        }

        // المستند الجديد يحمل uuid العملية نفسه: هذا ما يجعل إعادة الإنشاء آمنة على مستوى المستند أيضاً
        if (! empty($type['create'])) {
            if (! isset($payload['uuid']) && $meta['entity_uuid'] !== null) {
                $payload['uuid'] = $meta['entity_uuid'];
            }
            $meta['entity_uuid'] ??= $payload['uuid'] ?? null;
        }

        try {
            return DB::transaction(fn () => $this->apply($user, $device, $type, $payload, $meta));
        } catch (MissingDependency $e) {
            return $this->transient($meta, 'deferred', 'missing_dependency', $e->getMessage(), ['reference' => $e->reference, 'uuid' => $e->uuid]);
        } catch (ValidationException $e) {
            return $this->reject($meta, 'validation', $e->getMessage(), 422, ['errors' => $e->errors()]);
        } catch (AuthorizationException $e) {
            return $this->reject($meta, 'forbidden', $e->getMessage() ?: 'ليست لديك صلاحية لهذه العملية.', 403);
        } catch (AlreadyVoided $e) {
            return $this->reject($meta, 'already_voided', $e->getMessage(), 409);
        } catch (BusinessRuleException $e) {
            return $this->reject($meta, 'business_rule', $e->getMessage(), 422);
        } catch (NoPriceChangesException $e) {
            return $this->reject($meta, 'no_price_changes', $e->getMessage(), 422);
        } catch (ModelNotFoundException $e) {
            return $this->reject($meta, 'not_found', 'المستند المطلوب غير موجود.', 404);
        } catch (UniqueConstraintViolationException $e) {
            // نفس العملية وصلت في طلب متزامن آخر؟
            if (($saved = SyncOperation::query()->where('operation_uuid', $meta['operation_uuid'])->first()) !== null) {
                return $this->replay($saved, $hash, $device);
            }

            return $this->reject($meta, 'duplicate', 'تعارض مع بيانات موجودة على الخادم.', 409, status: 'conflict');
        } catch (HttpExceptionInterface $e) {
            $code = match ($e->getStatusCode()) {
                403 => 'forbidden',
                404 => 'not_found',
                default => 'http_'.$e->getStatusCode(),
            };

            return $this->reject($meta, $code, $e->getMessage() ?: 'تعذر تنفيذ العملية.', $e->getStatusCode());
        } catch (Throwable $e) {
            report($e);

            return $this->transient($meta, 'failed', 'server_error', 'خطأ في الخادم، أعد المحاولة لاحقاً.');
        }
    }

    /** يُنفَّذ داخل Transaction: التطبيق وحفظ سجل العملية معاً أو لا شيء. */
    private function apply(User $user, Device $device, array $type, array $payload, array $meta): array
    {
        $resolved = $this->resolver->resolve($payload, $user->branch_id);

        if ($meta['entity'] === 'customer' && ($merged = $this->mergeCustomer($resolved, $user)) !== null) {
            return $this->save($meta, 200, $merged->id, ['data' => CustomerResource::make($merged)->resolve(), 'merged_into' => $merged->id]);
        }

        $parameters = [];
        foreach ($type['bind'] ?? [] as $name => [$model, $key]) {
            $instance = $model::query()->where('branch_id', $user->branch_id)->findOrFail($resolved[$key] ?? 0);
            if (! empty($type['void']) && $instance->isVoided()) {
                throw new AlreadyVoided('المستند ملغى مسبقاً (ربما من جهاز آخر).');
            }
            $parameters[$name] = $instance;
            unset($resolved[$key]);
        }

        [$status, $body] = $this->dispatcher->dispatch($user, $device, $type['controller'], $type['method'], $resolved, $parameters);

        if ($status >= 400) {
            throw new BusinessRuleException($body['message'] ?? 'تعذر تنفيذ العملية.');
        }

        return $this->save($meta, $status, isset($body['data']['id']) ? (int) $body['data']['id'] : null, $body);
    }

    /**
     * عميل جديد من الجهاز بهاتف موجود مسبقاً (أُضيف من جهاز آخر): لا ننشئ نسخة ثانية،
     * بل نربط uuid الجهاز بالعميل الموجود حتى تذهب فواتيره وديونه إليه (القسم 10.5).
     */
    private function mergeCustomer(array $payload, User $user): ?Customer
    {
        if (empty($payload['phone'])) {
            return null;
        }
        if (isset($payload['uuid']) && Customer::query()->where('uuid', $payload['uuid'])->exists()) {
            return null; // نفس العميل: يتولاه التحقق العادي
        }

        return Customer::query()
            ->where('branch_id', $user->branch_id)
            ->where('phone', $payload['phone'])
            ->first();
    }

    private function save(array $meta, int $httpStatus, ?int $resultId, array $body): array
    {
        $op = SyncOperation::create($meta + [
            'status' => 'applied',
            'http_status' => $httpStatus,
            'result_id' => $resultId,
            'result' => $body,
        ]);

        return $this->format($op, false);
    }

    private function reject(array $meta, string $code, string $message, int $httpStatus, array $extra = [], string $status = 'rejected'): array
    {
        $op = SyncOperation::create($meta + [
            'status' => $status,
            'http_status' => $httpStatus,
            'result' => $extra === [] ? null : $extra,
            'error_code' => $code,
            'error_message' => mb_substr($message, 0, 500),
        ]);

        return $this->format($op, false);
    }

    /** نتيجة مؤقتة (deferred / failed): لا تُحفظ حتى يعيد الجهاز الإرسال. */
    private function transient(array $meta, string $status, string $code, string $message, array $extra = []): array
    {
        return [
            'operation_uuid' => $meta['operation_uuid'],
            'entity' => $meta['entity'],
            'action' => $meta['action'],
            'entity_uuid' => $meta['entity_uuid'],
            'status' => $status,
            'replayed' => false,
            'clock_skew' => $meta['clock_skew'],
            'error' => ['code' => $code, 'message' => $message] + $extra,
        ];
    }

    private function replay(SyncOperation $op, string $hash, Device $device): array
    {
        if (! hash_equals($op->payload_hash, $hash)) {
            Log::warning('sync.payload_mismatch', ['operation_uuid' => $op->operation_uuid, 'device_id' => $device->id]);

            return [
                'operation_uuid' => $op->operation_uuid,
                'entity' => $op->entity,
                'action' => $op->action,
                'entity_uuid' => $op->entity_uuid,
                'status' => 'rejected',
                'replayed' => false,
                'clock_skew' => false,
                'error' => ['code' => 'payload_mismatch', 'message' => 'نفس رقم العملية وصل سابقاً بمحتوى مختلف.'],
            ];
        }

        return $this->format($op, true);
    }

    private function format(SyncOperation $op, bool $replayed): array
    {
        $out = [
            'operation_uuid' => $op->operation_uuid,
            'entity' => $op->entity,
            'action' => $op->action,
            'entity_uuid' => $op->entity_uuid,
            'status' => $op->status,
            'replayed' => $replayed,
            'clock_skew' => $op->clock_skew,
            'server_id' => $op->result_id,
        ];

        if ($op->status === 'applied') {
            $out['data'] = $op->result['data'] ?? null;
            if (isset($op->result['merged_into'])) {
                $out['merged_into'] = $op->result['merged_into'];
            }
        } else {
            $out['error'] = ['code' => $op->error_code, 'message' => $op->error_message] + ($op->result ?? []);
        }

        return $out;
    }

    /** SHA-256 لنسخة مرتبة المفاتيح من payload، حتى لا يغيّر ترتيب الحقول البصمة. */
    public static function hash(array $payload): string
    {
        return hash('sha256', json_encode(self::canonical($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($v) => self::canonical($v), $value);
    }
}
