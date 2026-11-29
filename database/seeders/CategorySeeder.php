<?php

namespace Database\Seeders;

use App\Enums\CategoryKind;
use App\Models\Category;
use Illuminate\Database\Seeder;

class CategorySeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            ['name_ar' => 'خضروات', 'name_en' => 'Vegetables', 'kind' => CategoryKind::Vegetables, 'color' => '#2E7D32', 'icon' => 'carrot', 'sort_order' => 1],
            ['name_ar' => 'فواكه', 'name_en' => 'Fruits', 'kind' => CategoryKind::Fruits, 'color' => '#F57C00', 'icon' => 'apple', 'sort_order' => 2],
            ['name_ar' => 'ورقيات', 'name_en' => 'Leafy greens', 'kind' => CategoryKind::Leafy, 'color' => '#689F38', 'icon' => 'leaf', 'sort_order' => 3],
            ['name_ar' => 'منتجات أخرى', 'name_en' => 'Other', 'kind' => CategoryKind::Other, 'color' => '#757575', 'icon' => 'basket', 'sort_order' => 4],
        ];

        foreach ($categories as $category) {
            Category::firstOrCreate(
                ['branch_id' => 1, 'name_ar' => $category['name_ar']],
                $category + ['branch_id' => 1]
            );
        }
    }
}
