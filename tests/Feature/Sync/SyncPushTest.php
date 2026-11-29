<?php

namespace Tests\Feature\Sync;

use App\Models\Customer;
use App\Models\Device;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SyncOperation;
use App\Models\User;
use App\Services\Sales\SaleInput;
use App\Services\Sales\SaleItemInput;
use App\Services\Sales\SaleService;
use App\Services\Sales\SaleVoidService;
use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AuthenticatesApi;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

class SyncPushTest extends TestCase
{
    use AuthenticatesApi, BuildsCatalog, RefreshDatabase;

    private User $manager;

    private Product $tomato;

    private Device $device;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBasics();
        $this->travelTo('2026-11-29 10:00:00');

        $this->manager = $this->admin();
        $this->tomato = $this->product('طماطم', '5.00', '3.00');
        $this->stockIn($this->tomato, '100', '3.00');

        $this->actingAsRole(Roles::CASHIER);
        $this->device = Device::query()->latest('id')->first();
    }

    /** عملية بصيغة الصندوق الصادر على الجهاز. */
    private function op(string $entity, string $action, array $payload, ?string $entityUuid = null, ?string $operationUuid = null, ?int $seq = null): array
    {
        return [
            'operation_uuid' => $operationUuid ?? (string) Str::uuid7(),
            'entity' => $entity,
            'action' => $action,
            'entity_uuid' => $entityUuid,
            'client_seq' => $seq ?? ++$this->seq,
            'client_created_at' => now()->subMinutes(30)->toIso8601ZuluString(),
            'payload' => $payload,
        ];
    }

    private function push(array ...$operations): array
    {
        return $this->postJson('/api/v1/sync/push', ['operations' => $operations])->assertOk()->json('results');
    }

    private function offlineSale(string $customerUuid, string $kg, string $number): array
    {
        return [
            'created_offline' => true,
            'invoice_no' => "{$this->device->code}-2611-{$number}",
            'sold_at' => now()->subMinutes(20)->toIso8601ZuluString(),
            'customer_uuid' => $customerUuid,
            'items' => [['product_unit_id' => $this->unitOf($this->tomato)->id, 'quantity' => $kg, 'list_price' => '5.00']],
        ];
    }

    #[Test]
    public function an_offline_day_is_applied_in_order_with_server_ids(): void
    {
        $customer = (string) Str::uuid7();
        $sale = (string) Str::uuid7();
        $expense = (string) Str::uuid7();

        $results = $this->push(
            $this->op('customer', 'create', ['name' => 'أبو خالد', 'phone' => '0599111222'], $customer),
            $this->op('sale', 'create', $this->offlineSale($customer, '4', '000001'), $sale),
            $this->op('payment', 'create', ['customer_uuid' => $customer, 'payment_method_id' => $this->cashMethod()->id, 'amount' => '15']),
            $this->op('expense', 'create', ['expense_category_id' => ExpenseCategory::where('name_ar', 'الكهرباء')->value('id'),
                'amount' => '7', 'payment_method_id' => $this->cashMethod()->id], $expense),
        );

        $this->assertSame(['applied', 'applied', 'applied', 'applied'], array_column($results, 'status'));
        $this->assertSame([false, false, false, false], array_column($results, 'replayed'));

        $saved = Sale::where('uuid', $sale)->sole();
        $this->assertSame($saved->id, $results[1]['server_id']);
        $this->assertSame("{$this->device->code}-2611-000001", $results[1]['data']['invoice_no']);
        $this->assertTrue((bool) $saved->created_offline);
        $this->assertSame('20.00', $saved->total);

        $this->assertSame('5.00', Customer::where('uuid', $customer)->sole()->balance); // 20 − 15
        $this->assertSame(4, SyncOperation::where('status', 'applied')->count());
        $this->assertNotNull($this->device->fresh()->last_push_at);
    }

    #[Test]
    public function resending_the_same_batch_changes_nothing(): void
    {
        $customer = (string) Str::uuid7();
        $batch = [
            $this->op('customer', 'create', ['name' => 'أبو خالد', 'phone' => '0599111222'], $customer),
            $this->op('sale', 'create', $this->offlineSale($customer, '2', '000001'), (string) Str::uuid7()),
        ];

        $first = $this->push(...$batch);
        $second = $this->push(...$batch); // انقطع الاتصال بعد الحفظ وقبل الرد، فأعاد الجهاز الإرسال

        $this->assertSame(['applied', 'applied'], array_column($second, 'status'));
        $this->assertSame([true, true], array_column($second, 'replayed'));
        $this->assertSame(array_column($first, 'server_id'), array_column($second, 'server_id'));
        $this->assertSame(1, Sale::count());
        $this->assertSame(1, Customer::where('uuid', $customer)->count());
        $this->assertSame('10.00', Customer::where('uuid', $customer)->sole()->balance);
    }

    #[Test]
    public function the_same_operation_with_a_different_payload_is_rejected(): void
    {
        $opUuid = (string) Str::uuid7();
        $this->push($this->op('customer', 'create', ['name' => 'أبو خالد', 'phone' => '0599111222'], (string) Str::uuid7(), $opUuid));

        $result = $this->push($this->op('customer', 'create', ['name' => 'اسم آخر', 'phone' => '0599111222'], (string) Str::uuid7(), $opUuid))[0];

        $this->assertSame('rejected', $result['status']);
        $this->assertSame('payload_mismatch', $result['error']['code']);
        $this->assertSame(0, Customer::where('name', 'اسم آخر')->count());
    }

    #[Test]
    public function an_operation_waiting_for_a_document_is_deferred_then_applied(): void
    {
        $customer = (string) Str::uuid7();
        $payment = $this->op('payment', 'create', ['customer_uuid' => $customer, 'payment_method_id' => $this->cashMethod()->id, 'amount' => '10'], seq: 5);

        $deferred = $this->push($payment)[0];
        $this->assertSame('deferred', $deferred['status']);
        $this->assertSame('missing_dependency', $deferred['error']['code']);
        $this->assertSame('customer_uuid', $deferred['error']['reference']);
        $this->assertSame(0, SyncOperation::count()); // المؤجل لا يُحفظ

        // وصل العميل الآن: نفس العملية تُطبَّق (والترتيب بـ client_seq وليس بترتيب المصفوفة)
        $results = $this->push($payment, $this->op('customer', 'create', ['name' => 'أبو خالد', 'phone' => '0599111222'], $customer, seq: 4));

        $this->assertSame(['applied', 'applied'], array_column($results, 'status'));
        $this->assertSame(['customer', 'payment'], array_column($results, 'entity'));
    }

    #[Test]
    public function a_customer_added_on_two_devices_with_the_same_phone_is_merged(): void
    {
        $existing = Customer::create(['branch_id' => 1, 'name' => 'أبو أحمد', 'phone' => '0599888777']);
        $offlineUuid = (string) Str::uuid7();

        $results = $this->push(
            $this->op('customer', 'create', ['name' => 'ابو احمد', 'phone' => '0599888777'], $offlineUuid),
            $this->op('sale', 'create', $this->offlineSale($offlineUuid, '3', '000001'), (string) Str::uuid7()),
        );

        $this->assertSame(['applied', 'applied'], array_column($results, 'status'));
        $this->assertSame($existing->id, $results[0]['merged_into']);
        $this->assertSame($existing->id, $results[0]['server_id']);
        $this->assertSame(1, Customer::where('phone', '0599888777')->count());
        $this->assertSame($existing->id, Sale::sole()->customer_id);
        $this->assertSame('15.00', $existing->fresh()->balance);
    }

    #[Test]
    public function voiding_a_sale_already_voided_on_another_device_is_rejected_without_effect(): void
    {
        $managerDevice = $this->deviceFor($this->manager);
        $uuid = (string) Str::uuid7();
        $sale = app(SaleService::class)->create($this->manager, $managerDevice, new SaleInput(
            items: [new SaleItemInput($this->unitOf($this->tomato)->id, '2')],
            payments: [new \App\Services\Sales\SalePaymentInput($this->cashMethod()->id, '10')],
            uuid: $uuid,
        ));
        app(SaleVoidService::class)->void($this->manager, $managerDevice, $sale, 'خطأ', 'cash');
        $cashBefore = \App\Models\CashAccount::where('type', 'cash')->value('balance');

        $this->actingAsDevice($this->manager);
        $result = $this->push($this->op('sale', 'void', ['sale_uuid' => $uuid, 'reason' => 'خطأ في الإدخال', 'refund_method' => 'cash']))[0];

        $this->assertSame('rejected', $result['status']);
        $this->assertSame('already_voided', $result['error']['code']);
        $this->assertSame($cashBefore, \App\Models\CashAccount::where('type', 'cash')->value('balance'));
    }

    #[Test]
    public function permissions_and_validation_are_the_same_as_the_api(): void
    {
        $results = $this->push(
            $this->op('purchase', 'create', ['supplier_id' => 1, 'items' => []], (string) Str::uuid7()),
            $this->op('sale', 'create', ['items' => []], (string) Str::uuid7()),
            $this->op('banana', 'peel', []),
        );

        $this->assertSame(['rejected', 'rejected', 'rejected'], array_column($results, 'status'));
        $this->assertSame('forbidden', $results[0]['error']['code']); // الكاشير لا يسجل مشتريات
        $this->assertSame('validation', $results[1]['error']['code']);
        $this->assertArrayHasKey('items', $results[1]['error']['errors']);
        $this->assertSame('unknown_operation', $results[2]['error']['code']);

        // المرفوض نهائي: إعادة إرساله تعيد نفس الرفض دون تنفيذ
        $this->assertSame(3, SyncOperation::where('status', 'rejected')->count());
    }

    #[Test]
    public function a_device_clock_far_in_the_future_is_flagged(): void
    {
        $op = $this->op('customer', 'create', ['name' => 'أبو خالد', 'phone' => '0599111222'], (string) Str::uuid7());
        $op['client_created_at'] = now()->addHour()->toIso8601ZuluString();

        $result = $this->push($op)[0];

        $this->assertSame('applied', $result['status']);
        $this->assertTrue($result['clock_skew']);
        $this->assertTrue(SyncOperation::sole()->clock_skew);
    }

    #[Test]
    public function the_envelope_is_validated(): void
    {
        $this->postJson('/api/v1/sync/push', ['operations' => []])->assertStatus(422);

        $many = array_map(fn () => $this->op('customer', 'create', []), range(1, 51));
        $this->postJson('/api/v1/sync/push', ['operations' => $many])->assertStatus(422)->assertJsonValidationErrors('operations');

        $dup = $this->op('customer', 'create', []);
        $this->postJson('/api/v1/sync/push', ['operations' => [$dup, $dup]])
            ->assertStatus(422)->assertJsonValidationErrors('operations.0.operation_uuid');
    }
}
