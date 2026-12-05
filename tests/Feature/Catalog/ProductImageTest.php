<?php

namespace Tests\Feature\Catalog;

use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AuthenticatesApi;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

class ProductImageTest extends TestCase
{
    use AuthenticatesApi, BuildsCatalog, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBasics();
        Storage::fake('public');
    }

    #[Test]
    public function an_inventory_manager_uploads_replaces_and_removes_a_product_photo(): void
    {
        $this->actingAsRole(Roles::INVENTORY_MANAGER);
        $product = $this->product('طماطم للصورة', '5.00');
        $version = $product->version;

        $first = $this->post("/api/v1/products/{$product->id}/image", ['image' => UploadedFile::fake()->image('tomato.jpg', 400, 400)], ['Accept' => 'application/json'])
            ->assertOk();
        $firstPath = $product->fresh()->image_path;
        Storage::disk('public')->assertExists($firstPath);
        $this->assertStringContainsString('/storage/products/', $first->json('data.image_url'));
        $this->assertSame($version + 1, $product->fresh()->version);

        $this->post("/api/v1/products/{$product->id}/image", ['image' => UploadedFile::fake()->image('tomato2.png', 300, 300)], ['Accept' => 'application/json'])
            ->assertOk();
        Storage::disk('public')->assertMissing($firstPath);

        $secondPath = $product->fresh()->image_path;
        $this->deleteJson("/api/v1/products/{$product->id}/image")->assertOk()->assertJsonPath('data.image_url', null);
        Storage::disk('public')->assertMissing($secondPath);
    }

    #[Test]
    public function only_images_are_accepted_and_a_cashier_cannot_upload(): void
    {
        $this->actingAsRole(Roles::INVENTORY_MANAGER);
        $product = $this->product('طماطم للصورة', '5.00');

        $this->post("/api/v1/products/{$product->id}/image", ['image' => UploadedFile::fake()->create('menu.pdf', 50, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('image');

        $this->actingAsRole(Roles::CASHIER);
        $this->post("/api/v1/products/{$product->id}/image", ['image' => UploadedFile::fake()->image('x.jpg')], ['Accept' => 'application/json'])
            ->assertForbidden();
    }
}
