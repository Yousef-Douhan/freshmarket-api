<?php

namespace Tests\Feature\Sync;

use App\Enums\PriceType;
use App\Models\Device;
use App\Models\Product;
use App\Models\User;
use App\Services\Pricing\PriceChangeItem;
use App\Services\Pricing\PriceService;
use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AuthenticatesApi;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

class SyncPullTest extends TestCase
{
    use AuthenticatesApi, BuildsCatalog, RefreshDatabase;

    private User $manager;

    private Product $tomato;

    protected function setUp(): void
    {
        parent::setUp();
        // الوقت أولاً: بيانات البذر تأخذ updated_at من الساعة، والسحب لا يعيد ما «في المستقبل» بعد نافذة الأمان
        $this->travelTo('2026-11-29 10:00:00');
        $this->seedBasics();

        $this->manager = $this->admin();
        $this->tomato = $this->product('طماطم', '5.00', '3.00');
        $this->product('خيار', '4.00', '2.00');
        $this->stockIn($this->tomato, '100', '3.00');
        $this->customer('أبو محمد');

        $this->travel(5)->seconds(); // بعد نافذة الأمان (ثانيتان)
    }

    #[Test]
    public function the_first_pull_downloads_everything_the_cashier_needs_and_nothing_more(): void
    {
        $cashier = $this->actingAsRole(Roles::CASHIER);
        $this->travel(3)->seconds(); // الكاشير أُنشئ للتو: ننتظر خروجه من نافذة الأمان حتى يظهر في users
        $response = $this->getJson('/api/v1/sync/pull')->assertOk();

        $changes = $response->json('changes');
        foreach (['units', 'categories', 'products', 'product_units', 'stock_levels', 'customers', 'payment_methods', 'expense_categories', 'settings', 'users'] as $table) {
            $this->assertArrayHasKey($table, $changes, $table);
        }
        $this->assertArrayNotHasKey('suppliers', $changes);

        $this->assertCount(2, $changes['products']);
        $this->assertCount(2, $changes['customers']); // العميل النقدي + أبو محمد
        $this->assertArrayNotHasKey('purchase_price', $changes['product_units'][0]);
        $this->assertArrayNotHasKey('avg_cost', $changes['stock_levels'][0]);
        $this->assertSame('100.000', $changes['stock_levels'][0]['quantity']);
        $this->assertIsBool($changes['products'][0]['is_active']);
        $this->assertStringEndsWith('Z', $changes['products'][0]['updated_at']);

        $me = collect($changes['users'])->firstWhere('id', $cashier->id);
        $this->assertSame(['cashier'], $me['roles']);
        $this->assertArrayNotHasKey('password', $me);
        $this->assertArrayNotHasKey('pin_hash', $me);

        $response->assertJsonPath('has_more', false)
            ->assertJsonPath('me.id', $cashier->id)
            ->assertJsonPath('device.code', Device::query()->latest('id')->value('code'));
        $this->assertContains('sales.create', $response->json('me.permissions'));
        $this->assertNotContains('reports.financial', $response->json('me.permissions'));
        $this->assertNotNull($response->json('cursor'));
    }

    #[Test]
    public function a_manager_also_gets_suppliers_and_costs(): void
    {
        $this->actingAsDevice($this->manager);
        $changes = $this->getJson('/api/v1/sync/pull')->assertOk()->json('changes');

        $this->assertArrayHasKey('suppliers', $changes);
        $this->assertArrayHasKey('purchase_price', $changes['product_units'][0]);
        $this->assertSame('3.0000', $changes['stock_levels'][0]['avg_cost']);
    }

    #[Test]
    public function the_next_pull_returns_only_what_changed_including_deletions(): void
    {
        $this->actingAsRole(Roles::CASHIER);
        $cursor = $this->getJson('/api/v1/sync/pull')->assertOk()->json('cursor');

        $this->travel(5)->seconds();
        app(PriceService::class)->apply($this->manager,
            [new PriceChangeItem($this->unitOf($this->tomato)->id, PriceType::Sale, '6.00')], reason: 'السوق');
        $deleted = $this->customer('عميل للحذف');
        $deleted->delete();
        $this->travel(5)->seconds();

        $response = $this->getJson('/api/v1/sync/pull?cursor='.$cursor)->assertOk()->assertJsonMissingPath('device');
        $changes = $response->json('changes');

        $this->assertCount(1, $changes['product_units']);
        $this->assertSame('6.00', $changes['product_units'][0]['sale_price']);
        $this->assertSame([], $changes['stock_levels']);
        $this->assertSame([], $changes['units']);

        $this->assertCount(1, $changes['customers']);
        $this->assertSame($deleted->uuid, $changes['customers'][0]['uuid']);
        $this->assertNotNull($changes['customers'][0]['deleted_at']); // شاهد حذف

        // لا تغيير جديد ← صفحة فارغة
        $this->travel(5)->seconds();
        $empty = $this->getJson('/api/v1/sync/pull?cursor='.$response->json('cursor'))->assertOk()->json('changes');
        $this->assertSame(0, array_sum(array_map('count', $empty)));
    }

    #[Test]
    public function large_tables_are_paged_without_gaps_or_repeats(): void
    {
        $this->actingAsRole(Roles::CASHIER);

        $seen = [];
        $cursor = null;
        $pages = 0;
        do {
            $response = $this->getJson('/api/v1/sync/pull?page_size=1'.($cursor ? '&cursor='.$cursor : ''))->assertOk();
            foreach ($response->json('changes.products') as $p) {
                $seen[] = $p['name_ar'];
            }
            $cursor = $response->json('cursor');
            $pages++;
        } while ($response->json('has_more') && $pages < 20);

        sort($seen);
        $this->assertSame(['خيار', 'طماطم'], $seen);
        $this->assertGreaterThan(1, $pages);
    }

    #[Test]
    public function a_write_inside_the_safety_window_waits_for_the_next_pull(): void
    {
        $this->actingAsRole(Roles::CASHIER);
        $cursor = $this->getJson('/api/v1/sync/pull')->json('cursor');

        $this->travel(5)->seconds();
        $this->customer('عميل جديد'); // كُتب الآن، داخل نافذة الثانيتين

        $now = $this->getJson('/api/v1/sync/pull?cursor='.$cursor)->assertOk();
        $this->assertSame([], $now->json('changes.customers'));

        $this->travel(3)->seconds();
        $later = $this->getJson('/api/v1/sync/pull?cursor='.$now->json('cursor'))->assertOk();
        $this->assertSame(['عميل جديد'], array_column($later->json('changes.customers'), 'name'));
    }

    #[Test]
    public function a_broken_cursor_is_rejected(): void
    {
        $this->actingAsRole(Roles::CASHIER);
        $this->getJson('/api/v1/sync/pull?cursor=not-a-cursor')->assertStatus(422)->assertJsonPath('code', 'business_rule');
    }
}
