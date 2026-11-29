<?php

namespace Tests\Feature\Sales;

use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\Auth\PinService;
use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AuthenticatesApi;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

class SaleApiTest extends TestCase
{
    use AuthenticatesApi, BuildsCatalog, RefreshDatabase;

    private User $manager;

    private Product $tomato;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBasics();
        $this->travelTo('2026-11-29 10:00:00');

        $this->manager = $this->admin();
        app(PinService::class)->set($this->manager, '4826');

        $this->tomato = $this->product('طماطم', '5.00', '3.00');
        $this->stockIn($this->tomato, '100', '3.00');

        $this->actingAsRole(Roles::CASHIER);
    }

    #[Test]
    public function a_cashier_sells_for_cash(): void
    {
        $response = $this->postJson('/api/v1/sales', [
            'items' => [['product_unit_id' => $this->unitOf($this->tomato)->id, 'quantity' => '2.350']],
            'payments' => [['payment_method_id' => $this->cashMethod()->id, 'amount' => '11.75']],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.total', '11.75')
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.customer.is_walk_in', true)
            ->assertJsonPath('data.items.0.product_name_ar', 'طماطم')
            ->assertJsonPath('data.items.0.quantity', '2.350')
            ->assertJsonPath('data.payments.0.allocated', '11.75')
            ->assertJsonMissingPath('data.cost_total')
            ->assertJsonMissingPath('data.items.0.unit_cost');

        $this->assertMatchesRegularExpression('/^A\d{2}-2611-\d{6}$/', $response->json('data.invoice_no'));
    }

    #[Test]
    public function a_partly_paid_sale_to_a_customer_leaves_a_debt(): void
    {
        $customer = $this->customer();

        $this->postJson('/api/v1/sales', [
            'customer_id' => $customer->id,
            'items' => [['product_unit_id' => $this->unitOf($this->tomato)->id, 'quantity' => '20']],
            'payments' => [['payment_method_id' => $this->cashMethod()->id, 'amount' => '40']],
        ])->assertCreated()
            ->assertJsonPath('data.total', '100.00')
            ->assertJsonPath('data.paid_amount', '40.00')
            ->assertJsonPath('data.balance_due', '60.00')
            ->assertJsonPath('data.payment_status', 'partial')
            ->assertJsonPath('data.customer.name', 'أبو محمد');

        $this->assertSame('60.00', $customer->fresh()->balance);
    }

    #[Test]
    public function resending_the_same_sale_returns_200_and_records_nothing_new(): void
    {
        $payload = [
            'uuid' => (string) Str::uuid(),
            'items' => [['product_unit_id' => $this->unitOf($this->tomato)->id, 'quantity' => '1']],
            'payments' => [['payment_method_id' => $this->cashMethod()->id, 'amount' => '5']],
        ];

        $first = $this->postJson('/api/v1/sales', $payload)->assertCreated();
        $second = $this->postJson('/api/v1/sales', $payload)->assertOk();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, Sale::count());
    }

    #[Test]
    public function a_special_price_needs_the_managers_correct_pin(): void
    {
        $payload = fn (string $pin) => [
            'items' => [[
                'product_unit_id' => $this->unitOf($this->tomato)->id,
                'quantity' => '10',
                'unit_price' => '4.50',
                'override_reason' => 'عميل جملة',
            ]],
            'payments' => [['payment_method_id' => $this->cashMethod()->id, 'amount' => '45']],
            'approval' => ['user_id' => $this->manager->id, 'pin' => $pin],
        ];

        $this->postJson('/api/v1/sales', $payload('1111'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('approval.pin');
        $this->assertSame(0, Sale::count());

        $this->postJson('/api/v1/sales', $payload('4826'))
            ->assertCreated()
            ->assertJsonPath('data.items.0.price_overridden', true)
            ->assertJsonPath('data.items.0.list_price', '5.00')
            ->assertJsonPath('data.items.0.unit_price', '4.50');
    }

    #[Test]
    public function an_online_approval_without_pin_is_rejected(): void
    {
        $this->postJson('/api/v1/sales', [
            'items' => [['product_unit_id' => $this->unitOf($this->tomato)->id, 'quantity' => '1', 'unit_price' => '4', 'override_reason' => 'x']],
            'payments' => [['payment_method_id' => $this->cashMethod()->id, 'amount' => '4']],
            'approval' => ['user_id' => $this->manager->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('approval.pin');
    }

    #[Test]
    public function offline_only_fields_are_refused_for_an_online_sale(): void
    {
        $this->postJson('/api/v1/sales', [
            'sold_at' => '2026-11-28T08:00:00Z',
            'invoice_no' => 'A01-2611-000099',
            'items' => [['product_unit_id' => $this->unitOf($this->tomato)->id, 'quantity' => '1', 'list_price' => '1.00']],
        ])->assertUnprocessable()->assertJsonValidationErrors(['sold_at', 'invoice_no', 'items.0.list_price']);
    }

    #[Test]
    public function an_offline_sale_with_a_device_approval_is_accepted_and_flagged(): void
    {
        $device = $this->postJson('/api/v1/sales', [
            'items' => [['product_unit_id' => $this->unitOf($this->tomato)->id, 'quantity' => '1']],
            'payments' => [['payment_method_id' => $this->cashMethod()->id, 'amount' => '5']],
        ])->json('data.invoice_no');
        $code = substr($device, 0, 3);

        $this->postJson('/api/v1/sales', [
            'uuid' => (string) Str::uuid(),
            'created_offline' => true,
            'sold_at' => '2026-11-29T10:05:00Z',
            'invoice_no' => "{$code}-2611-000050",
            'items' => [['product_unit_id' => $this->unitOf($this->tomato)->id, 'quantity' => '2', 'unit_price' => '4.00', 'list_price' => '5.00', 'override_reason' => 'جملة']],
            'payments' => [['payment_method_id' => $this->cashMethod()->id, 'amount' => '8']],
            'approval' => ['user_id' => $this->manager->id],
        ])->assertCreated()
            ->assertJsonPath('data.invoice_no', "{$code}-2611-000050")
            ->assertJsonPath('data.review_required', true);

        $reasons = Sale::where('invoice_no', "{$code}-2611-000050")->sole()->review_reasons;
        $this->assertSame(['unverified_approval'], array_column($reasons, 'code'));
    }

    #[Test]
    public function sales_can_be_listed_filtered_and_shown(): void
    {
        $customer = $this->customer('سامي');
        $unit = $this->unitOf($this->tomato)->id;
        $cash = $this->cashMethod()->id;

        $this->postJson('/api/v1/sales', ['items' => [['product_unit_id' => $unit, 'quantity' => '1']], 'payments' => [['payment_method_id' => $cash, 'amount' => '5']]])->assertCreated();
        $credit = $this->postJson('/api/v1/sales', ['customer_id' => $customer->id, 'items' => [['product_unit_id' => $unit, 'quantity' => '2']]])->assertCreated();

        $this->getJson('/api/v1/sales')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/sales?payment_status=unpaid')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.customer.name', 'سامي');
        $this->getJson('/api/v1/sales?search=سامي')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/sales?from=2026-11-29&to=2026-11-29')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/sales?from=2026-11-30')->assertOk()->assertJsonCount(0, 'data');

        $this->getJson('/api/v1/sales/'.$credit->json('data.id'))
            ->assertOk()
            ->assertJsonPath('data.balance_due', '10.00')
            ->assertJsonCount(1, 'data.items');
    }

    #[Test]
    public function a_manager_sees_the_cost_of_a_sale(): void
    {
        $this->actingAsDevice($this->manager);

        $this->postJson('/api/v1/sales', [
            'items' => [['product_unit_id' => $this->unitOf($this->tomato)->id, 'quantity' => '2']],
            'payments' => [['payment_method_id' => $this->cashMethod()->id, 'amount' => '10']],
        ])->assertCreated()
            ->assertJsonPath('data.cost_total', '6.00')
            ->assertJsonPath('data.items.0.unit_cost', '3.0000');
    }
}
