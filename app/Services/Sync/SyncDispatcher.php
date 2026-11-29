<?php

namespace App\Services\Sync;

use App\Models\Device;
use App\Models\User;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ينفّذ عملية مزامنة عبر Controller الـ API العادي كطلب داخلي:
 * Form Request نفسه (authorize + rules)، ونفس الخدمة، ونفس الـ Resource في الرد.
 * لا يمر بالـ Router ولا بالـ middleware: المصادقة والجهاز مثبتان مسبقاً في طلب /sync/push.
 */
final class SyncDispatcher
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $parameters  نماذج مربوطة باسم معامل الـ Controller
     * @return array{0: int, 1: array<string, mixed>}  [HTTP status، جسم JSON]
     */
    public function dispatch(User $user, Device $device, string $controller, string $method, array $payload, array $parameters = []): array
    {
        $request = Request::create('/api/v1/sync/push', 'POST', $payload);
        $request->headers->set('Accept', 'application/json');
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('device', $device);

        $original = app('request');
        app()->instance('request', $request);

        try {
            $response = app()->call([app($controller), $method], $parameters);
        } finally {
            app()->instance('request', $original);
        }

        if ($response instanceof Responsable) {
            $response = $response->toResponse($request);
        }

        if ($response instanceof JsonResponse) {
            return [$response->getStatusCode(), (array) $response->getData(true)];
        }

        return [$response instanceof Response ? $response->getStatusCode() : 200, []];
    }
}
