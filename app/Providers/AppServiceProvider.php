<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->configureRateLimiting();

        // خلف وكيل الاستضافة قد يصل الطلب http: نثبّت https حتى تكون روابط الصور والملفات آمنة
        if ($this->app->isProduction() && str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }
    }

    private function configureRateLimiting(): void
    {
        // 5 محاولات دخول في الدقيقة لكل (اسم مستخدم + IP)
        RateLimiter::for('login', function (Request $request): Limit {
            return Limit::perMinute(5)
                ->by(Str::lower((string) $request->input('login')).'|'.$request->ip())
                ->response(fn () => response()->json([
                    'message' => 'محاولات كثيرة. حاول بعد دقيقة.',
                    'code' => 'too_many_attempts',
                ], 429));
        });

        // المزامنة ترسل دفعات، لذلك الحد مرتفع نسبياً
        RateLimiter::for('api', function (Request $request): Limit {
            return Limit::perMinute(240)->by($request->user()?->id ?: $request->ip());
        });
    }
}
