<?php

namespace App\Services\Sync;

use App\Exceptions\BusinessRuleException;
use App\Models\Device;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * GET /sync/pull?cursor= (القسم 10.4): الصفوف المتغيرة منذ المؤشر، مرتبة بـ (updated_at, id) لكل جدول.
 *
 * - بدون cursor = تحميل أولي كامل، ومعه بيانات الجهاز وآخر أرقام مستنداته (لاستعادة الترقيم بعد إعادة التثبيت).
 * - الحذف: الصف المحذوف حذفاً ناعماً يأتي مع deleted_at (شاهد حذف) فيحذفه الجهاز محلياً.
 * - has_more = true ← اسحب فوراً مرة أخرى بالمؤشر الجديد. لا تحفظ المؤشر إلا بعد تطبيق الصفحة محلياً.
 * - نتجاهل آخر ثانيتين (horizon) حتى لا تفوتنا كتابة بدأت قبل السحب ولم تُثبَّت بعد.
 * - الأعمدة المالية الحساسة (تكلفة، سعر شراء) لا تُرسل إلا لمن يملك صلاحيتها.
 */
class SyncPullService
{
    public const PAGE_SIZE = 500;

    private const HORIZON_SECONDS = 2;

    private const EPOCH = '1970-01-01 00:00:00.000';

    private const BOOLEANS = ['allows_fraction', 'track_batches', 'is_walk_in'];

    /** @return array<string, mixed> */
    public function pull(User $user, Device $device, ?string $cursor, int $pageSize = self::PAGE_SIZE): array
    {
        $positions = $cursor === null ? [] : $this->decode($cursor);
        $horizon = CarbonImmutable::now()->subSeconds(self::HORIZON_SECONDS)->format('Y-m-d H:i:s.v');

        $changes = [];
        $next = [];
        $hasMore = false;

        foreach ($this->tables($user) as $name => $spec) {
            [$afterAt, $afterId] = $positions[$name] ?? [self::EPOCH, 0];
            $t = $spec['table'];

            $rows = $spec['query']()
                ->where("{$t}.updated_at", '<=', $horizon)
                ->where(fn (Builder $q) => $q
                    ->where("{$t}.updated_at", '>', $afterAt)
                    ->orWhere(fn (Builder $w) => $w->where("{$t}.updated_at", '=', $afterAt)->where("{$t}.id", '>', $afterId)))
                ->orderBy("{$t}.updated_at")
                ->orderBy("{$t}.id")
                ->limit($pageSize + 1)
                ->get()
                ->all();

            if (count($rows) > $pageSize) {
                $rows = array_slice($rows, 0, $pageSize);
                $last = end($rows);
                $next[$name] = [$last->updated_at, (int) $last->id];
                $hasMore = true;
            } else {
                // كل ما حتى horizon وصل: الصفحة التالية تبدأ بعده
                $next[$name] = [$horizon, PHP_INT_MAX];
            }

            $rows = array_map(fn (object $r) => $this->row((array) $r), $rows);
            if (isset($spec['after'])) {
                $rows = ($spec['after'])($rows);
            }
            $changes[$name] = $rows;
        }

        $device->forceFill(['last_pull_at' => now(), 'pull_cursor' => $horizon])->save();

        $response = [
            'changes' => $changes,
            'cursor' => $this->encode($next),
            'has_more' => $hasMore,
            'server_time' => CarbonImmutable::now()->toIso8601ZuluString('millisecond'),
            'me' => [
                'id' => $user->id,
                'name' => $user->name,
                'roles' => $user->getRoleNames()->values()->all(),
                'permissions' => $user->getAllPermissions()->pluck('name')->sort()->values()->all(),
            ],
        ];

        if ($cursor === null) {
            $response['device'] = $this->deviceInfo($device);
        }

        return $response;
    }

    /** @return array<string, array{table: string, query: callable(): Builder, after?: callable}> */
    private function tables(User $user): array
    {
        $branchId = $user->branch_id;
        $seesCost = $user->can('reports.financial');
        $seesPurchasePrice = $user->canAny(['reports.financial', 'purchases.manage', 'prices.update']);
        $seesSuppliers = $user->canAny(['suppliers.manage', 'purchases.manage', 'suppliers.pay']);

        $tables = [
            'units' => ['table' => 'units', 'query' => fn () => DB::table('units')
                ->select(['id', 'code', 'name_ar', 'name_en', 'measure', 'allows_fraction', 'updated_at'])],

            'categories' => ['table' => 'categories', 'query' => fn () => DB::table('categories')->where('branch_id', $branchId)
                ->select(['id', 'uuid', 'name_ar', 'name_en', 'kind', 'color', 'icon', 'sort_order', 'is_active', 'version', 'updated_at', 'deleted_at'])],

            'products' => ['table' => 'products', 'query' => fn () => DB::table('products')->where('branch_id', $branchId)
                ->select(['id', 'uuid', 'category_id', 'name_ar', 'name_en', 'sku', 'image_path', 'base_unit_id', 'min_stock_qty',
                    'default_supplier_id', 'track_batches', 'shelf_life_days', 'is_active', 'version', 'updated_at', 'deleted_at'])],

            'product_units' => ['table' => 'product_units', 'query' => fn () => DB::table('product_units')
                ->join('products', 'products.id', '=', 'product_units.product_id')
                ->where('products.branch_id', $branchId)
                ->select(array_merge(
                    array_map(fn ($c) => "product_units.{$c}", ['id', 'uuid', 'product_id', 'unit_id', 'conversion_factor', 'barcode',
                        'sale_price', 'price_updated_at', 'is_default_sale', 'is_default_purchase', 'is_active', 'version', 'updated_at']),
                    $seesPurchasePrice ? ['product_units.purchase_price'] : [],
                ))],

            'stock_levels' => ['table' => 'stock_levels', 'query' => fn () => DB::table('stock_levels')->where('branch_id', $branchId)
                ->select(array_merge(['id', 'product_id', 'quantity', 'updated_at'], $seesCost ? ['avg_cost', 'stock_value'] : []))],

            'customers' => ['table' => 'customers', 'query' => fn () => DB::table('customers')->where('branch_id', $branchId)
                ->select(['id', 'uuid', 'name', 'phone', 'address', 'credit_limit', 'is_walk_in', 'balance', 'total_purchases',
                    'total_paid', 'last_activity_at', 'is_active', 'version', 'updated_at', 'deleted_at'])],

            'payment_methods' => ['table' => 'payment_methods', 'query' => fn () => DB::table('payment_methods')->where('branch_id', $branchId)
                ->select(['id', 'code', 'name_ar', 'name_en', 'cash_account_id', 'is_active', 'sort_order', 'updated_at'])],

            'expense_categories' => ['table' => 'expense_categories', 'query' => fn () => DB::table('expense_categories')->where('branch_id', $branchId)
                ->select(['id', 'name_ar', 'name_en', 'is_active', 'sort_order', 'updated_at'])],

            'settings' => ['table' => 'settings', 'query' => fn () => DB::table('settings')->where('branch_id', $branchId)
                ->select(['id', 'key', 'value', 'updated_at']),
                'after' => fn (array $rows) => array_map(fn (array $r) => ['value' => json_decode((string) $r['value'], true)] + $r, $rows)],

            // للدخول السريع وتبديل الكاشير على الجهاز. لا تُرسل كلمات المرور ولا PIN.
            'users' => ['table' => 'users', 'query' => fn () => DB::table('users')->where('branch_id', $branchId)
                ->select(['id', 'name', 'username', 'locale', 'is_active', 'updated_at', 'deleted_at']),
                'after' => fn (array $rows) => $this->withRoles($rows)],
        ];

        if ($seesSuppliers) {
            $tables['suppliers'] = ['table' => 'suppliers', 'query' => fn () => DB::table('suppliers')->where('branch_id', $branchId)
                ->select(['id', 'uuid', 'name', 'phone', 'whatsapp', 'contact_person', 'address', 'balance', 'total_purchases',
                    'total_paid', 'last_activity_at', 'is_active', 'version', 'updated_at', 'deleted_at'])];
        }

        return $tables;
    }

    /** @param array<string, mixed> $r */
    private function row(array $r): array
    {
        foreach ($r as $key => $value) {
            if ($value !== null && (str_ends_with($key, '_at'))) {
                $r[$key] = CarbonImmutable::parse((string) $value, 'UTC')->toIso8601ZuluString('millisecond');
            } elseif (str_starts_with($key, 'is_') || in_array($key, self::BOOLEANS, true)) {
                $r[$key] = (bool) $value;
            }
        }
        if (array_key_exists('image_path', $r)) {
            $r['image_url'] = $r['image_path'] ? asset('storage/'.$r['image_path']) : null;
            unset($r['image_path']);
        }

        return $r;
    }

    /** @param list<array<string, mixed>> $rows */
    private function withRoles(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }

        $roles = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', User::class)
            ->whereIn('model_has_roles.model_id', array_column($rows, 'id'))
            ->get(['model_has_roles.model_id', 'roles.name'])
            ->groupBy('model_id');

        return array_map(fn (array $r) => $r + ['roles' => $roles->get($r['id'], collect())->pluck('name')->values()->all()], $rows);
    }

    /** @return array<string, mixed> */
    private function deviceInfo(Device $device): array
    {
        return [
            'id' => $device->id,
            'uuid' => $device->uuid,
            'code' => $device->code,
            'name' => $device->name,
            'sequences' => DB::table('document_sequences')
                ->where('device_id', $device->id)
                ->orderBy('doc_type')->orderBy('period')
                ->get(['doc_type', 'period', 'last_number'])
                ->map(fn ($s) => ['doc_type' => $s->doc_type, 'period' => $s->period, 'last_number' => (int) $s->last_number])
                ->all(),
        ];
    }

    /** @param array<string, array{0: string, 1: int}> $positions */
    private function encode(array $positions): string
    {
        return rtrim(strtr(base64_encode(json_encode(['v' => 1, 't' => $positions])), '+/', '-_'), '=');
    }

    /** @return array<string, array{0: string, 1: int}> */
    private function decode(string $cursor): array
    {
        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        $data = $json === false ? null : json_decode($json, true);

        if (! is_array($data) || ($data['v'] ?? null) !== 1 || ! is_array($data['t'] ?? null)) {
            throw new BusinessRuleException('مؤشر المزامنة غير صالح. ابدأ تحميلاً كاملاً بدون cursor.');
        }

        $positions = [];
        foreach ($data['t'] as $table => $pos) {
            if (! is_array($pos) || count($pos) !== 2 || ! is_string($pos[0]) || ! is_int($pos[1])
                || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d{1,6})?$/', $pos[0])) {
                throw new BusinessRuleException('مؤشر المزامنة غير صالح. ابدأ تحميلاً كاملاً بدون cursor.');
            }
            $positions[(string) $table] = [$pos[0], $pos[1]];
        }

        return $positions;
    }
}
