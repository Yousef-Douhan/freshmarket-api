<?php

namespace Database\Seeders;

use App\Models\ExpenseCategory;
use Illuminate\Database\Seeder;

/** أنواع المصروفات من المتطلبات (القسم 9). */
class ExpenseCategorySeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            ['أجرة المحل', 'Rent'],
            ['الكهرباء', 'Electricity'],
            ['النقل والمواصلات', 'Transport'],
            ['أجور العمال', 'Wages'],
            ['أكياس التعبئة والتغليف', 'Packaging'],
            ['مصاريف أخرى', 'Other'],
        ];

        foreach ($categories as $i => [$ar, $en]) {
            ExpenseCategory::firstOrCreate(['branch_id' => 1, 'name_ar' => $ar], ['name_en' => $en, 'sort_order' => $i + 1]);
        }
    }
}
