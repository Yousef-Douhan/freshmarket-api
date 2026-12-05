<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use App\Models\Device;
use App\Support\AuditActions;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * يسجّل كل عملية كتابة ناجحة (2xx) مذكورة في AuditActions بعد تنفيذها.
 * فشل التسجيل لا يُفشل العملية نفسها: يُكتب في سجل الأخطاء فقط.
 * كلمات المرور ورموز PIN والـ Tokens لا تُحفظ أبداً.
 */
class RecordAuditLog
{
    private const SENSITIVE = ['password', 'token', 'secret'];

    private const REFERENCE_KEYS = ['invoice_no', 'return_no', 'purchase_no', 'count_no', 'expense_no', 'payment_no', 'number', 'code', 'username', 'name_ar', 'name'];

    private const MAX_PROPERTIES = 4000;

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true) || ! $response->isSuccessful()) {
            return $response;
        }

        $action = $this->actionOf($request);
        if ($action === null || AuditActions::category($action) === null) {
            return $response;
        }

        try {
            $this->record($request, $response, $action);
        } catch (Throwable $e) {
            Log::warning('audit log failed', ['action' => $action, 'error' => $e->getMessage()]);
        }

        return $response;
    }

    private function actionOf(Request $request): ?string
    {
        $name = $request->route()?->getName();

        return $name === null ? null : preg_replace('/^api\.v1\./', '', $name);
    }

    private function record(Request $request, Response $response, string $action): void
    {
        $data = $response instanceof JsonResponse ? (array) ($response->getData(true)['data'] ?? []) : [];

        $user = $request->user();
        $device = $request->attributes->get('device');

        // الدخول: المستخدم والجهاز من الرد لأن الطلب نفسه بلا Token
        if ($action === 'auth.login') {
            $user = \App\Models\User::query()->find($data['user']['id'] ?? null);
            $device = Device::query()->where('uuid', $data['device']['uuid'] ?? null)->first();
        }
        if ($user === null) {
            return;
        }

        [$subjectType, $subjectId, $reference] = $this->subject($request, $data);

        AuditLog::query()->create([
            'branch_id' => $user->branch_id,
            'user_id' => $user->id,
            'device_id' => $device?->id,
            'action' => $action,
            'category' => AuditActions::category($action),
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'reference' => $reference !== null ? mb_substr($reference, 0, 120) : null,
            'properties' => $this->properties($request, $action, $data),
            'ip' => $request->ip(),
            'created_at' => now(),
        ]);
    }

    /** @return array{0: ?string, 1: ?int, 2: ?string} */
    private function subject(Request $request, array $data): array
    {
        $model = collect($request->route()?->parameters() ?? [])->first(fn ($p) => $p instanceof Model);

        $type = $model !== null ? class_basename($model) : null;
        $id = $model?->getKey() ?? (isset($data['id']) && is_numeric($data['id']) ? (int) $data['id'] : null);

        $reference = null;
        foreach (self::REFERENCE_KEYS as $key) {
            $value = $data[$key] ?? $model?->getAttribute($key);
            if (is_string($value) && $value !== '') {
                $reference = $value;
                break;
            }
        }

        if ($type === null && $id !== null) {
            $type = $this->typeFromData($request);
        }

        return [$type, $id, $reference];
    }

    private function typeFromData(Request $request): ?string
    {
        $segment = explode('.', (string) $this->actionOf($request))[0];

        return [
            'products' => 'Product', 'customers' => 'Customer', 'sales' => 'Sale', 'payments' => 'Payment',
            'suppliers' => 'Supplier', 'supplier-payments' => 'Payment', 'purchases' => 'Purchase',
            'stock-counts' => 'StockCount', 'cash-shifts' => 'CashShift', 'expenses' => 'Expense', 'users' => 'User',
        ][$segment] ?? null;
    }

    /** @return array<string, mixed>|null */
    private function properties(Request $request, string $action, array $data): ?array
    {
        if ($action === 'sync.push') {
            $ops = $request->input('operations', []);

            return [
                'operations' => is_array($ops) ? count($ops) : 0,
                'types' => is_array($ops) ? array_count_values(array_filter(array_map(fn ($o) => is_array($o) ? ($o['type'] ?? null) : null, $ops), 'is_string')) : [],
            ];
        }

        $input = $this->clean($request->except(['uuid']));
        if ($input === []) {
            return null;
        }

        $json = json_encode($input, JSON_UNESCAPED_UNICODE);

        return $json !== false && strlen($json) <= self::MAX_PROPERTIES ? $input : ['_truncated' => true, 'keys' => array_keys($input)];
    }

    private function clean(array $input): array
    {
        $out = [];
        foreach ($input as $key => $value) {
            if (is_string($key) && $this->isSensitive($key)) {
                continue;
            }
            if ($value instanceof UploadedFile) {
                $out[$key] = '[file]';
            } elseif (is_array($value)) {
                $out[$key] = $this->clean($value);
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    private function isSensitive(string $key): bool
    {
        $key = strtolower($key);
        if ($key === 'pin' || str_starts_with($key, 'pin_') || str_ends_with($key, '_pin')) {
            return true;
        }
        foreach (self::SENSITIVE as $word) {
            if (str_contains($key, $word)) {
                return true;
            }
        }

        return false;
    }
}
