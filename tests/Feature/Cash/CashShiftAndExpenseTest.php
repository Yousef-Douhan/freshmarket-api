<?php

namespace Tests\Feature\Cash;

use App\Models\CashAccount;
use App\Models\CashMovement;
use App\Models\ExpenseCategory;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AuthenticatesApi;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

class CashShiftAndExpenseTest extends TestCase
{
    use AuthenticatesApi, BuildsCatalog, RefreshDatabase;

    private User $admin;

    private Product $tomato;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBasics();
        $this->travelTo('2026-11-29 08:00:00');

        $this->admin = $this->admin();
        $this->tomato = $this->product('طماطم', '5.00', '3.00');
        $this->stockIn($this->tomato, '100', '3.00');
    }

    private function drawer(): CashAccount
    {
        return CashAccount::where('type', 'cash')->sole();
    }

    private function bank(): CashAccount
    {
        return CashAccount::where('type', 'bank')->sole();
    }

    private function category(string $name = 'الكهرباء'): ExpenseCategory
    {
        return ExpenseCategory::where('name_ar', $name)->sole();
    }

    #[Test]
    public function uc10_a_full_shift_from_opening_to_closing_with_a_shortage(): void
    {
        $cashier = $this->actingAsRole(Roles::CASHIER);
        $customer = $this->customer();
        $kg = $this->unitOf($this->tomato)->id;

        $shiftId = $this->postJson('/api/v1/cash-shifts', ['opening_amount' => '200'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.opening_amount', '200.00')
            ->assertJsonPath('data.summary.expected_amount', '200.00')
            ->json('data.id');

        // بيع نقدي 50
        $this->postJson('/api/v1/sales', [
            'items' => [['product_unit_id' => $kg, 'quantity' => '10']],
            'payments' => [['payment_method_id' => $this->cashMethod()->id, 'amount' => '50']],
        ])->assertCreated();

        // بيع بالدين 30 ثم سداد العميل 30
        $this->postJson('/api/v1/sales', ['customer_id' => $customer->id, 'items' => [['product_unit_id' => $kg, 'quantity' => '6']]])
            ->assertCreated();
        $this->postJson('/api/v1/payments', [
            'customer_id' => $customer->id, 'payment_method_id' => $this->cashMethod()->id, 'amount' => '30',
        ])->assertCreated();

        // مصروف 25 من الصندوق
        $this->postJson('/api/v1/expenses', [
            'expense_category_id' => $this->category('أكياس التعبئة والتغليف')->id,
            'amount' => '25',
            'payment_method_id' => $this->cashMethod()->id,
            'description' => 'أكياس',
        ])->assertCreated()->assertJsonPath('data.cash_shift_id', $shiftId);

        $this->getJson('/api/v1/cash-shifts/current')
            ->assertOk()
            ->assertJsonPath('data.id', $shiftId)
            ->assertJsonPath('data.summary.total_in', '80.00')
            ->assertJsonPath('data.summary.total_out', '25.00')
            ->assertJsonPath('data.summary.expected_amount', '255.00');

        $this->travelTo('2026-11-29 20:00:00');

        $this->postJson("/api/v1/cash-shifts/{$shiftId}/close", ['counted_amount' => '250', 'notes' => 'نهاية اليوم'])
            ->assertOk()
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.expected_amount', '255.00')
            ->assertJsonPath('data.counted_amount', '250.00')
            ->assertJsonPath('data.difference', '-5.00')
            ->assertJsonPath('data.summary.expected_amount', '255.00');

        // الفرق موثق باسم من أغلق، ورصيد النظام = ما في الدرج فعلاً
        $diff = CashMovement::where('movement_type', 'shift_difference')->sole();
        $this->assertSame('out', $diff->direction->value);
        $this->assertSame('5.00', $diff->amount);
        $this->assertSame($cashier->id, $diff->created_by);
        $this->assertSame($shiftId, $diff->cash_shift_id);
        $this->assertSame('250.00', $this->drawer()->fresh()->balance);

        $this->getJson('/api/v1/cash-shifts/current')->assertOk()->assertJsonPath('data', null);
    }

    #[Test]
    public function the_next_shift_opening_with_the_same_cash_posts_no_adjustment(): void
    {
        $this->actingAsRole(Roles::CASHIER);
        $id = $this->postJson('/api/v1/cash-shifts', ['opening_amount' => '100'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/cash-shifts/{$id}/close", ['counted_amount' => '100'])
            ->assertOk()->assertJsonPath('data.difference', '0.00');

        $this->postJson('/api/v1/cash-shifts', ['opening_amount' => '100'])->assertCreated();

        $this->assertSame(1, CashMovement::where('movement_type', 'opening')->count());
        $this->assertSame(0, CashMovement::where('movement_type', 'shift_difference')->count());
        $this->assertSame('100.00', $this->drawer()->fresh()->balance);
    }

    #[Test]
    public function a_second_open_shift_on_the_same_device_is_refused(): void
    {
        $this->actingAsRole(Roles::CASHIER);
        $this->postJson('/api/v1/cash-shifts', ['opening_amount' => '50'])->assertCreated();

        $this->postJson('/api/v1/cash-shifts', ['opening_amount' => '50'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'business_rule');
    }

    #[Test]
    public function resending_the_same_shift_uuid_returns_200(): void
    {
        $this->actingAsRole(Roles::CASHIER);
        $payload = ['uuid' => '0193a1b2-0000-7000-8000-000000000001', 'opening_amount' => '50'];

        $first = $this->postJson('/api/v1/cash-shifts', $payload)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/cash-shifts', $payload)->assertOk()->assertJsonPath('data.id', $first);
    }

    #[Test]
    public function a_cashier_cannot_close_someone_elses_shift(): void
    {
        $this->actingAsRole(Roles::CASHIER);
        $id = $this->postJson('/api/v1/cash-shifts', ['opening_amount' => '50'])->assertCreated()->json('data.id');

        $this->actingAsRole(Roles::CASHIER);
        $this->postJson("/api/v1/cash-shifts/{$id}/close", ['counted_amount' => '50'])->assertForbidden();
        $this->getJson("/api/v1/cash-shifts/{$id}")->assertForbidden();

        $this->actingAsDevice($this->admin);
        $this->postJson("/api/v1/cash-shifts/{$id}/close", ['counted_amount' => '50'])->assertOk();
    }

    #[Test]
    public function an_expense_with_a_receipt_image_is_stored_and_reduces_the_account(): void
    {
        Storage::fake('public');
        $this->actingAsRole(Roles::CASHIER);
        $bankMethod = PaymentMethod::where('code', PaymentMethod::BANK_TRANSFER)->sole();

        $response = $this->post('/api/v1/expenses', [
            'expense_category_id' => $this->category()->id,
            'amount' => '120.50',
            'payment_method_id' => $bankMethod->id,
            'expense_date' => '2026-11-28',
            'description' => 'فاتورة كهرباء نوفمبر',
            'receipt_image' => UploadedFile::fake()->create('receipt.jpg', 300, 'image/jpeg'),
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('data.amount', '120.50')
            ->assertJsonPath('data.category_name_ar', 'الكهرباء')
            ->assertJsonPath('data.expense_date', '2026-11-28')
            ->assertJsonPath('data.cash_shift_id', null);

        $path = \App\Models\Expense::sole()->receipt_image_path;
        $this->assertStringStartsWith('receipts/2026/11/', $path);
        Storage::disk('public')->assertExists($path);
        $this->assertNotNull($response->json('data.receipt_image_url'));
        $this->assertSame('-120.50', $this->bank()->fresh()->balance);
    }

    #[Test]
    public function a_non_image_receipt_is_rejected(): void
    {
        Storage::fake('public');
        $this->actingAsRole(Roles::CASHIER);

        $this->post('/api/v1/expenses', [
            'expense_category_id' => $this->category()->id,
            'amount' => '10',
            'payment_method_id' => $this->cashMethod()->id,
            'receipt_image' => UploadedFile::fake()->create('virus.exe', 10, 'application/x-msdownload'),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('receipt_image');
    }

    #[Test]
    public function only_a_manager_can_void_an_expense_and_the_void_restores_the_cash(): void
    {
        $this->actingAsRole(Roles::CASHIER);
        $expenseId = $this->postJson('/api/v1/expenses', [
            'expense_category_id' => $this->category()->id,
            'amount' => '40',
            'payment_method_id' => $this->cashMethod()->id,
        ])->assertCreated()->json('data.id');
        $this->assertSame('-40.00', $this->drawer()->fresh()->balance);

        $this->postJson("/api/v1/expenses/{$expenseId}/void", ['reason' => 'مسجل بالخطأ'])->assertForbidden();

        $this->actingAsDevice($this->admin);
        $this->postJson("/api/v1/expenses/{$expenseId}/void", ['reason' => 'مسجل بالخطأ'])
            ->assertOk()
            ->assertJsonPath('data.status', 'voided')
            ->assertJsonPath('data.void_reason', 'مسجل بالخطأ');

        $this->assertSame('0.00', $this->drawer()->fresh()->balance);
        $this->postJson("/api/v1/expenses/{$expenseId}/void", ['reason' => 'مرة ثانية'])->assertStatus(422);
    }

    #[Test]
    public function a_cashier_sees_only_own_expenses_and_a_manager_sees_all(): void
    {
        $payload = fn () => [
            'expense_category_id' => $this->category()->id,
            'amount' => '10',
            'payment_method_id' => $this->cashMethod()->id,
        ];

        $this->actingAsRole(Roles::CASHIER);
        $this->postJson('/api/v1/expenses', $payload())->assertCreated();
        $this->actingAsRole(Roles::CASHIER);
        $this->postJson('/api/v1/expenses', $payload())->assertCreated();
        $this->getJson('/api/v1/expenses')->assertOk()->assertJsonCount(1, 'data');

        $this->actingAsDevice($this->admin);
        $this->getJson('/api/v1/expenses')->assertOk()->assertJsonCount(2, 'data');
    }

    #[Test]
    public function a_manager_transfers_cash_to_the_bank(): void
    {
        $this->actingAsDevice($this->admin);
        $this->postJson('/api/v1/cash-movements', [
            'cash_account_id' => $this->drawer()->id, 'type' => 'deposit', 'amount' => '500', 'notes' => 'رأس مال',
        ])->assertCreated();

        $this->postJson('/api/v1/cash-accounts/transfer', [
            'from_account_id' => $this->drawer()->id, 'to_account_id' => $this->bank()->id, 'amount' => '300',
        ])->assertCreated()
            ->assertJsonPath('data.out.direction', 'out')
            ->assertJsonPath('data.in.direction', 'in')
            ->assertJsonPath('data.in.amount', '300.00');

        $this->assertSame('200.00', $this->drawer()->fresh()->balance);
        $this->assertSame('300.00', $this->bank()->fresh()->balance);

        $this->postJson('/api/v1/cash-accounts/transfer', [
            'from_account_id' => $this->drawer()->id, 'to_account_id' => $this->bank()->id, 'amount' => '250',
        ])->assertStatus(422)->assertJsonPath('code', 'business_rule');

        $this->getJson('/api/v1/cash-accounts')->assertOk()->assertJsonPath('data.0.balance', '200.00');
    }

    #[Test]
    public function owner_draw_needs_cash_manage_and_cannot_exceed_the_balance(): void
    {
        $this->actingAsRole(Roles::CASHIER);
        $this->postJson('/api/v1/cash-movements', [
            'cash_account_id' => $this->drawer()->id, 'type' => 'owner_draw', 'amount' => '10', 'notes' => 'سحب',
        ])->assertForbidden();
        $this->getJson('/api/v1/cash-accounts')->assertForbidden();
        $this->postJson('/api/v1/cash-accounts/transfer', [
            'from_account_id' => $this->drawer()->id, 'to_account_id' => $this->bank()->id, 'amount' => '1',
        ])->assertForbidden();

        $this->actingAsDevice($this->admin);
        $this->postJson('/api/v1/cash-movements', [
            'cash_account_id' => $this->drawer()->id, 'type' => 'owner_draw', 'amount' => '10', 'notes' => 'سحب شخصي',
        ])->assertStatus(422);

        $this->postJson('/api/v1/cash-movements', [
            'cash_account_id' => $this->drawer()->id, 'type' => 'deposit', 'amount' => '100', 'notes' => 'إيداع',
        ])->assertCreated();
        $this->postJson('/api/v1/cash-movements', [
            'cash_account_id' => $this->drawer()->id, 'type' => 'owner_draw', 'amount' => '40', 'notes' => 'سحب شخصي',
        ])->assertCreated()->assertJsonPath('data.movement_type', 'owner_draw');

        $this->assertSame('60.00', $this->drawer()->fresh()->balance);
    }

    #[Test]
    public function a_manager_adds_an_expense_category(): void
    {
        $this->actingAsRole(Roles::CASHIER);
        $this->postJson('/api/v1/expense-categories', ['name_ar' => 'صيانة'])->assertForbidden();
        $this->getJson('/api/v1/expense-categories')->assertOk()->assertJsonCount(6, 'data');

        $this->actingAsDevice($this->admin);
        $this->postJson('/api/v1/expense-categories', ['name_ar' => 'صيانة', 'name_en' => 'Maintenance'])
            ->assertCreated()->assertJsonPath('data.name_ar', 'صيانة');
        $this->postJson('/api/v1/expense-categories', ['name_ar' => 'صيانة'])->assertStatus(422);
    }
}
