<?php

namespace Database\Seeders;

use App\Models\Branch;
use Illuminate\Database\Seeder;

class BranchSeeder extends Seeder
{
    public function run(): void
    {
        Branch::firstOrCreate(
            ['id' => 1],
            [
                'name_ar' => 'فريش ماركت',
                'name_en' => 'FreshMarket',
                'currency_code' => 'ILS',
                'timezone' => 'Asia/Hebron',
                'invoice_footer' => 'شكراً لزيارتكم',
            ]
        );
    }
}
