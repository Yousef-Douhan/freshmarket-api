<?php

namespace App\Http\Resources;

use App\Services\Expenses\ExpenseService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/** @mixin \App\Models\Expense */
class ExpenseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'expense_category_id' => $this->expense_category_id,
            'category_name_ar' => $this->whenLoaded('category', fn () => $this->category->name_ar),
            'amount' => $this->amount,
            'expense_date' => $this->expense_date?->toDateString(),
            'description' => $this->description,
            'payment_method_id' => $this->payment_method_id,
            'payment_method_name_ar' => $this->whenLoaded('method', fn () => $this->method->name_ar),
            'cash_account_id' => $this->cash_account_id,
            'cash_shift_id' => $this->cash_shift_id,
            'receipt_image_url' => $this->receipt_image_path
                ? Storage::disk(ExpenseService::RECEIPTS_DISK)->url($this->receipt_image_path)
                : null,
            'status' => $this->status,
            'void_reason' => $this->void_reason,
            'voided_at' => $this->voided_at?->toIso8601ZuluString('millisecond'),
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator->name),
            'created_at' => $this->created_at?->toIso8601ZuluString('millisecond'),
        ];
    }
}
