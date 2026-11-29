<?php

namespace App\Models;

use App\Enums\DocumentType;
use Illuminate\Database\Eloquent\Attributes\Fillable;

#[Fillable(['branch_id', 'device_id', 'doc_type', 'period', 'last_number'])]
class DocumentSequence extends BaseModel
{
    protected function casts(): array
    {
        return [
            'doc_type' => DocumentType::class,
            'last_number' => 'integer',
        ];
    }
}
