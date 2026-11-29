<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * الترتيب مهم: الفرع قبل المستخدمين والتصنيفات، والأدوار قبل حساب المدير.
     */
    public function run(): void
    {
        $this->call([
            BranchSeeder::class,
            UnitSeeder::class,
            CategorySeeder::class,
            CashSetupSeeder::class,
            ExpenseCategorySeeder::class,
            RolesAndPermissionsSeeder::class,
            AdminUserSeeder::class,
        ]);
    }
}
