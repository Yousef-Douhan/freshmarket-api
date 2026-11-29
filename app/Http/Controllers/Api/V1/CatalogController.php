<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\UnitResource;
use App\Models\Category;
use App\Models\Unit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CatalogController extends Controller
{
    /** GET /api/v1/categories */
    public function categories(Request $request): AnonymousResourceCollection
    {
        $categories = Category::query()
            ->where('branch_id', $request->user()->branch_id)
            ->orderBy('sort_order')
            ->orderBy('name_ar')
            ->get();

        return CategoryResource::collection($categories);
    }

    /** GET /api/v1/units */
    public function units(): AnonymousResourceCollection
    {
        return UnitResource::collection(Unit::query()->orderBy('id')->get());
    }
}
