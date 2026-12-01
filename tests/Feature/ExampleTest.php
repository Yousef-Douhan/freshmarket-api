<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /** الصفحة الرئيسية وأي عنوان للواجهة يعرضان صفحة React نفسها، والـ API لا يتأثر. */
    public function test_web_routes_serve_the_spa(): void
    {
        $this->withoutVite();

        $this->get('/')->assertOk()->assertSee('<div id="root"></div>', false);
        $this->get('/pos')->assertOk()->assertSee('<div id="root"></div>', false);
        $this->getJson('/api/v1/dashboard')->assertUnauthorized();
    }
}
