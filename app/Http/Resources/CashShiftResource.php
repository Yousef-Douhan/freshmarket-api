<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\CashShift
 * الملخص يُحسب في CashShiftService ويُمرَّر بـ withSummary().
 */
class CashShiftResource extends JsonResource
{
    /** @var array<string, mixed>|null */
    public ?array $summary = null;

    public function withSummary(array $summary): static
    {
        $this->summary = $summary;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'status' => $this->status,
            'cash_account_id' => $this->cash_account_id,
            'cash_account_name_ar' => $this->whenLoaded('cashAccount', fn () => $this->cashAccount->name_ar),
            'device_id' => $this->device_id,
            'opened_by' => $this->whenLoaded('openedBy', fn () => $this->openedBy->name),
            'opened_at' => $this->opened_at?->toIso8601ZuluString('millisecond'),
            'opening_amount' => $this->opening_amount,
            'closed_at' => $this->closed_at?->toIso8601ZuluString('millisecond'),
            'expected_amount' => $this->expected_amount,
            'counted_amount' => $this->counted_amount,
            'difference' => $this->difference,
            'notes' => $this->notes,
            'summary' => $this->when($this->summary !== null, fn () => $this->summary),
        ];
    }
}
