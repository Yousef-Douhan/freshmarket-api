<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'device.active' => \App\Http\Middleware\EnsureActiveDevice::class,
            'audit' => \App\Http\Middleware\RecordAuditLog::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // أخطاء منطق الأعمال القادمة من الـ Services تُعاد 422 برسالة عربية وكود ثابت يفهمه التطبيق
        $exceptions->render(fn (\App\Exceptions\NoPriceChangesException $e) => response()->json([
            'message' => $e->getMessage(),
            'code' => 'no_price_changes',
        ], 422));

        $exceptions->render(fn (\App\Exceptions\BusinessRuleException $e) => response()->json([
            'message' => $e->getMessage(),
            'code' => 'business_rule',
        ], 422));
    })->create();
