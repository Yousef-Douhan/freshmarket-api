<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\PartyLedgerEntry */
class LedgerEntryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'entry_date' => $this->entry_date?->toIso8601ZuluString('millisecond'),
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'description' => $this->description,
            'debit' => $this->debit,
            'credit' => $this->credit,
            'balance_after' => $this->balance_after,
        ];
    }
}
