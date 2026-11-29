<?php

namespace App\Exceptions\Auth;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** الجهاز ملغى من المدير، أو مسجل في فرع آخر. */
class DeviceRevokedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('تم إلغاء هذا الجهاز. تواصل مع المدير.');
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => 'device_revoked',
        ], 403);
    }
}
