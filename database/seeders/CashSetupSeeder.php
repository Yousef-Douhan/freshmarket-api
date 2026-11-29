<?php

namespace Database\Seeders;

use App\Enums\CashAccountType;
use App\Models\CashAccount;
use App\Models\Customer;
use App\Models\PaymentMethod;
use Illuminate\Database\Seeder;

/**
 * حسابات النقد الثلاثة، وطرق الدفع المرتبطة بها، و«العميل النقدي».
 * يحتاج BranchSeeder قبله.
 */
class CashSetupSeeder extends Seeder
{
    public function run(): void
    {
        $cash = CashAccount::firstOrCreate(
            ['branch_id' => 1, 'name_ar' => 'الصندوق النقدي'],
            ['name_en' => 'Cash drawer', 'type' => CashAccountType::Cash]
        );
        $bank = CashAccount::firstOrCreate(
            ['branch_id' => 1, 'name_ar' => 'الحساب البنكي'],
            ['name_en' => 'Bank account', 'type' => CashAccountType::Bank]
        );
        $wallet = CashAccount::firstOrCreate(
            ['branch_id' => 1, 'name_ar' => 'المحفظة الإلكترونية'],
            ['name_en' => 'E-wallet', 'type' => CashAccountType::Wallet]
        );

        $methods = [
            [PaymentMethod::CASH, 'نقداً', 'Cash', $cash, 1],
            [PaymentMethod::BANK_TRANSFER, 'تحويل بنكي', 'Bank transfer', $bank, 2],
            [PaymentMethod::WALLET, 'محفظة إلكترونية', 'E-wallet', $wallet, 3],
        ];

        foreach ($methods as [$code, $ar, $en, $account, $order]) {
            PaymentMethod::firstOrCreate(
                ['branch_id' => 1, 'code' => $code],
                ['name_ar' => $ar, 'name_en' => $en, 'cash_account_id' => $account->id, 'sort_order' => $order]
            );
        }

        if (! Customer::where('branch_id', 1)->where('is_walk_in', true)->exists()) {
            $walkIn = new Customer(['branch_id' => 1, 'name' => 'عميل نقدي']);
            $walkIn->is_walk_in = true; // ليس ضمن Fillable عمداً
            $walkIn->save();
        }
    }
}
