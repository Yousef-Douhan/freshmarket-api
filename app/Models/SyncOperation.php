<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;

/** عملية مزامنة استلمها الخادم. لا تُعدَّل بعد حفظها. */
#[Fillable([
    'operation_uuid', 'branch_id', 'device_id', 'user_id', 'entity', 'action', 'entity_uuid', 'payload_hash',
    'client_seq', 'client_created_at', 'received_at', 'clock_skew', 'status', 'http_status', 'result_id',
    'result', 'error_code', 'error_message',
])]
class SyncOperation extends BaseModel
{
    protected function casts(): array
    {
        return [
            'client_seq' => 'integer',
            'client_created_at' => 'datetime',
            'received_at' => 'datetime',
            'clock_skew' => 'boolean',
            'http_status' => 'integer',
            'result_id' => 'integer',
            'result' => 'array',
        ];
    }
}
