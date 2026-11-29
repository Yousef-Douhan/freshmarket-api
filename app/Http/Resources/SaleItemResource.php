<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * التكلفة (unit_cost, line_cost) لا تظهر إلا لمن يملك reports.financial،
 * حتى لا يرى الكاشير هامش الربح.
 *
 * @mixin \App\Models\SaleItem
 */
class SaleItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $canSeeCost = $request->user()?->can('reports.financial') ?? false;

        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'product_id' => $this->product_id,
            'product_unit_id' => $this->product_unit_id,
            'product_name_ar' => $this->product_name_ar,
            'product_name_en' => $this->product_name_en,
            'unit_code' => $this->unit_code,
            'quantity' => $this->quantity,
            'base_quantity' => $this->base_quantity,
            'list_price' => $this->list_price,
            'unit_price' => $this->unit_price,
            'price_overridden' => $this->price_overridden,
            'override_reason' => $this->override_reason,
            'discount_amount' => $this->discount_amount,
            'line_total' => $this->line_total,
            'returned_quantity' => $this->returned_quantity,
            'unit_cost' => $this->when($canSeeCost, $this->unit_cost),
            'line_cost' => $this->when($canSeeCost, $this->line_cost),
        ];
    }
}
