<?php

namespace Tests\Feature\Customers;

use App\Models\Customer;
use App\Models\Device;
use App\Models\PartyLedgerEntry;
use App\Models\Product;
use App\Models\User;
use App\Services\Sales\SaleInput;
use App\Services\Sales\SaleItemInput;
use App\Services\Sales\SaleService;
use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AuthenticatesApi;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

class CustomerApiTest extends TestCase
{
    use AuthenticatesApi, BuildsCatalog, RefreshDatabase;

    private User $manager;

    private Product $apples;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBasics();
        $this->travelTo('2026-11-01 08:00:00');

        $this->manager = $this->admin();
        $this->apples = $this->product('تفاح', '10.00', '6.00');
    }

    #[Test]
    public function a_cashier_adds_a_customer_but_cannot_set_credit_terms(): void
    {
        $this->actingAsRole(Roles::CASHIER);

        $this->postJson('/api/v1/customers', ['name' => 'أم أحمد', 'phone' => '0599111222'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'أم أحمد')
            ->assertJsonPath('data.balance', '0.00');

        $this->postJson('/api/v1/customers', ['name' => 'سامي', 'credit_limit' => '500'])->assertForbidden();
        $this->postJson('/api/v1/customers', ['name' => 'سامي', 'opening_balance' => '50'])->assertForbidden();
        $this->postJson('/api/v1/customers', ['name' => 'تكرار', 'phone' => '0599111222'])
            ->assertUnprocessable()->assertJsonValidationErrors('phone');
    }

    #[Test]
    public function an_opening_balance_is_recorded_in_the_ledger(): void
    {
        $this->actingAsDevice($this->manager);

        $id = $this->postJson('/api/v1/customers', ['name' => 'أبو خالد', 'credit_limit' => '500', 'opening_balance' => '200'])
            ->assertCreated()
            ->assertJsonPath('data.balance', '200.00')
            ->assertJsonPath('data.credit_limit', '500.00')
            ->json('data.id');

        $entry = PartyLedgerEntry::where('customer_id', $id)->sole();
        $this->assertSame('opening', $entry->source_type->value);
        $this->assertSame('200.00', $entry->debit);
    }

    #[Test]
    public function customers_with_debt_are_listed_with_the_total(): void
    {
        $this->actingAsDevice($this->manager);
        $this->postJson('/api/v1/customers', ['name' => 'أ', 'opening_balance' => '120'])->assertCreated();
        $this->postJson('/api/v1/customers', ['name' => 'ب', 'opening_balance' => '30'])->assertCreated();
        $this->postJson('/api/v1/customers', ['name' => 'ج'])->assertCreated();

        $this->getJson('/api/v1/customers')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson('/api/v1/customers?with_debt=1')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'أ')
            ->assertJsonPath('meta.total_debt', '150.00');
    }

    #[Test]
    public function a_payment_without_allocations_settles_the_oldest_invoices_first(): void
    {
        $customer = $this->customer();
        $first = $this->creditSale($customer, '3');   // 30
        $this->travel(1)->days();
        $second = $this->creditSale($customer, '5');  // 50

        $this->actingAsRole(Roles::CASHIER);
        $this->postJson('/api/v1/payments', [
            'customer_id' => $customer->id,
            'payment_method_id' => $this->cashMethod()->id,
            'amount' => '45',
        ])->assertCreated()
            ->assertJsonPath('data.allocated_amount', '45.00')
            ->assertJsonPath('data.allocations.0.sale_id', $first->id)
            ->assertJsonPath('data.allocations.0.amount', '30.00')
            ->assertJsonPath('data.allocations.1.amount', '15.00')
            ->assertJsonPath('data.customer_balance_after', '35.00');

        $this->assertSame('paid', $first->fresh()->payment_status->value);
        $this->assertSame('35.00', $second->fresh()->balance_due);
    }

    #[Test]
    public function an_overpayment_stays_as_credit_for_the_customer(): void
    {
        $customer = $this->customer();
        $this->creditSale($customer, '2'); // 20

        $this->actingAsRole(Roles::CASHIER);
        $this->postJson('/api/v1/payments', [
            'customer_id' => $customer->id,
            'payment_method_id' => $this->cashMethod()->id,
            'amount' => '50',
        ])->assertCreated()
            ->assertJsonPath('data.allocated_amount', '20.00')
            ->assertJsonPath('data.unallocated_amount', '30.00')
            ->assertJsonPath('data.customer_balance_after', '-30.00');
    }

    #[Test]
    public function a_payment_cannot_be_allocated_to_another_customers_invoice(): void
    {
        $owner = $this->customer('صاحب الفاتورة');
        $other = $this->customer('عميل آخر');
        $sale = $this->creditSale($owner, '2');

        $this->actingAsRole(Roles::CASHIER);
        $this->postJson('/api/v1/payments', [
            'customer_id' => $other->id,
            'payment_method_id' => $this->cashMethod()->id,
            'amount' => '20',
            'allocations' => [['sale_id' => $sale->id, 'amount' => '20']],
        ])->assertUnprocessable()->assertJsonPath('code', 'business_rule');

        $this->assertSame('20.00', $sale->fresh()->balance_due);
    }

    #[Test]
    public function the_statement_shows_the_previous_balance_and_the_period_movements(): void
    {
        $this->actingAsDevice($this->manager);
        $id = $this->postJson('/api/v1/customers', ['name' => 'أبو محمد', 'opening_balance' => '50'])->json('data.id');
        $customer = Customer::find($id);

        $this->travelTo('2026-11-10 09:00:00');
        $this->creditSale($customer, '10'); // 100

        $this->travelTo('2026-11-20 09:00:00');
        $this->postJson('/api/v1/payments', [
            'customer_id' => $id, 'payment_method_id' => $this->cashMethod()->id, 'amount' => '30',
        ])->assertCreated();

        $this->getJson("/api/v1/customers/{$id}/statement?from=2026-11-05&to=2026-11-15")
            ->assertOk()
            ->assertJsonPath('data.opening_balance', '50.00')
            ->assertJsonPath('data.total_debit', '100.00')
            ->assertJsonPath('data.total_credit', '0.00')
            ->assertJsonPath('data.closing_balance', '150.00')
            ->assertJsonCount(1, 'data.entries');

        $this->getJson("/api/v1/customers/{$id}/statement?from=2026-11-01&to=2026-11-30")
            ->assertOk()
            ->assertJsonPath('data.opening_balance', '0.00')
            ->assertJsonPath('data.closing_balance', '120.00')
            ->assertJsonCount(3, 'data.entries');
    }

    #[Test]
    public function only_a_manager_can_edit_a_customer(): void
    {
        $customer = $this->customer();

        $this->actingAsRole(Roles::CASHIER);
        $this->patchJson("/api/v1/customers/{$customer->id}", ['credit_limit' => '1000'])->assertForbidden();

        $this->actingAsDevice($this->manager);
        $this->patchJson("/api/v1/customers/{$customer->id}", ['credit_limit' => '1000'])
            ->assertOk()
            ->assertJsonPath('data.credit_limit', '1000.00')
            ->assertJsonPath('data.version', 2);
    }

    private function creditSale(Customer $customer, string $kg)
    {
        $device = Device::first() ?? $this->deviceFor($this->manager);

        return app(SaleService::class)->create($this->manager, $device, new SaleInput(
            items: [new SaleItemInput($this->unitOf($this->apples)->id, $kg)],
            customerId: $customer->id,
        ));
    }
}
