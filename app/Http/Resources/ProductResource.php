<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Product */
class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'sku' => $this->sku,
            'image_url' => $this->image_path ? asset('storage/'.$this->image_path) : null,
            'category_id' => $this->category_id,
            'category' => CategoryResource::make($this->whenLoaded('category')),
            'base_unit_id' => $this->base_unit_id,
            'base_unit_code' => $this->whenLoaded('baseUnit', fn () => $this->baseUnit->code),
            'min_stock_qty' => $this->min_stock_qty,
            'default_supplier_id' => $this->default_supplier_id,
            'track_batches' => $this->track_batches,
            'shelf_life_days' => $this->shelf_life_days,
            'is_active' => $this->is_active,
            'version' => $this->version,
            'units' => ProductUnitResource::collection($this->whenLoaded('units')),
            'updated_at' => $this->updated_at?->toIso8601ZuluString('millisecond'),
        ];
    }
}
