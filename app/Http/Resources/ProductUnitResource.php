<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * المبالغ والكميات تُرسل نصوصاً ("7.50") وليس أرقاماً عشرية،
 * والتطبيق يحوّلها إلى Decimal مباشرة دون المرور بـ double.
 *
 * @mixin \App\Models\ProductUnit
 */
class ProductUnitResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'unit_id' => $this->unit_id,
            'unit_code' => $this->whenLoaded('unit', fn () => $this->unit->code),
            'unit_name_ar' => $this->whenLoaded('unit', fn () => $this->unit->name_ar),
            'conversion_factor' => $this->conversion_factor,
            'barcode' => $this->barcode,
            'sale_price' => $this->sale_price,
            'purchase_price' => $this->purchase_price,
            'price_updated_at' => $this->price_updated_at?->toIso8601ZuluString('millisecond'),
            'is_default_sale' => $this->is_default_sale,
            'is_default_purchase' => $this->is_default_purchase,
            'is_active' => $this->is_active,
            'version' => $this->version,
        ];
    }
}
