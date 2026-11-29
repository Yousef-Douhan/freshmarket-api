<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\SetPinRequest;
use App\Http\Resources\DeviceResource;
use App\Http\Resources\UserResource;
use App\Services\Auth\LoginService;
use App\Services\Auth\PinService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    /**
     * POST /api/v1/auth/login
     * Body: { login, password, device: { uuid, name, platform?, app_version? } }
     */
    public function login(LoginRequest $request, LoginService $service): JsonResponse
    {
        $result = $service->login(
            $request->string('login')->trim()->toString(),
            $request->string('password')->toString(),
            $request->validated('device'),
        );

        return response()->json([
            'data' => [
                'token' => $result['token'],
                'token_type' => 'Bearer',
                'user' => UserResource::make($result['user']->load('branch')),
                'device' => DeviceResource::make($result['device']),
            ],
        ]);
    }

    /** GET /api/v1/me */
    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'data' => [
                'user' => UserResource::make($request->user()->load('branch')),
                'device' => DeviceResource::make($request->attributes->get('device')),
            ],
        ]);
    }

    /** POST /api/v1/auth/logout - يحذف Token هذا الجهاز فقط. */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'تم تسجيل الخروج.']);
    }

    /** PUT /api/v1/me/pin - تعيين أو تغيير رمز PIN (يتطلب كلمة المرور الحالية). */
    public function setPin(SetPinRequest $request, PinService $pins): JsonResponse
    {
        $pins->set($request->user(), (string) $request->validated('pin'));

        return response()->json(['message' => 'تم حفظ رمز PIN.']);
    }
}
