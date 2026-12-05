<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\StoreProductRequest;
use App\Http\Requests\Catalog\UpdateProductRequest;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Services\Catalog\ProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Storage;

class ProductController extends Controller
{
    public const IMAGES_DISK = 'public';

    /**
     * GET /api/v1/products?search=&category_id=&barcode=&active=1&per_page=50
     * متاح لكل المستخدمين (الكاشير يحتاج القائمة في POS).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'integer'],
            'barcode' => ['nullable', 'string', 'max:40'],
            'active' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $products = Product::query()
            ->with(['category', 'baseUnit', 'units.unit'])
            ->where('branch_id', $request->user()->branch_id)
            ->search($request->input('search'))
            ->when($request->filled('category_id'), fn ($q) => $q->where('category_id', $request->integer('category_id')))
            ->when($request->filled('barcode'), fn ($q) => $q->whereHas('units', fn ($u) => $u->where('barcode', $request->input('barcode'))))
            ->when($request->has('active'), fn ($q) => $q->where('is_active', $request->boolean('active')))
            ->orderBy('name_ar')
            ->paginate($request->integer('per_page', 50));

        return ProductResource::collection($products);
    }

    /** GET /api/v1/products/{product} */
    public function show(Request $request, Product $product): ProductResource
    {
        $this->ensureSameBranch($request, $product);

        return ProductResource::make($product->load(['category', 'baseUnit', 'units.unit']));
    }

    /** POST /api/v1/products */
    public function store(StoreProductRequest $request, ProductService $service): JsonResponse
    {
        $product = $service->create($request->user(), $request->validated(), $request->attributes->get('device'));

        return ProductResource::make($product)->response()->setStatusCode(201);
    }

    /** PATCH /api/v1/products/{product} */
    public function update(UpdateProductRequest $request, Product $product, ProductService $service): ProductResource
    {
        $this->ensureSameBranch($request, $product);

        return ProductResource::make(
            $service->update($request->user(), $product, $request->validated(), $request->attributes->get('device'))
        );
    }

    /**
     * POST /api/v1/products/{product}/image  (multipart: image)
     * صورة حقيقية بدل الرسمة. تُحفظ في القرص العام وتحذف القديمة، ويرتفع الإصدار حتى تصل الأجهزة في المزامنة.
     */
    public function uploadImage(Request $request, Product $product): ProductResource
    {
        abort_unless($request->user()->can('products.manage'), 403);
        $this->ensureSameBranch($request, $product);
        $request->validate(
            ['image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096']],
            [],
            ['image' => 'صورة المنتج'],
        );

        $old = $product->image_path;
        $path = $request->file('image')->store('products/'.$product->branch_id, self::IMAGES_DISK);
        abort_if($path === false, 500, 'تعذر حفظ الصورة.');

        $product->forceFill(['image_path' => $path, 'version' => $product->version + 1])->save();
        if ($old !== null && $old !== $path) {
            Storage::disk(self::IMAGES_DISK)->delete($old);
        }

        return ProductResource::make($product->fresh(['category', 'baseUnit', 'units.unit']));
    }

    /** DELETE /api/v1/products/{product}/image  يرجع المنتج للرسمة. */
    public function deleteImage(Request $request, Product $product): ProductResource
    {
        abort_unless($request->user()->can('products.manage'), 403);
        $this->ensureSameBranch($request, $product);

        if ($product->image_path !== null) {
            Storage::disk(self::IMAGES_DISK)->delete($product->image_path);
            $product->forceFill(['image_path' => null, 'version' => $product->version + 1])->save();
        }

        return ProductResource::make($product->fresh(['category', 'baseUnit', 'units.unit']));
    }

    private function ensureSameBranch(Request $request, Product $product): void
    {
        abort_if($product->branch_id !== $request->user()->branch_id, 404);
    }
}
