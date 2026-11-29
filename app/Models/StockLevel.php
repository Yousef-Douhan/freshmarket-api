<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** الرصيد الحالي: يُكتب فقط من StockService، لذلك بلا Fillable. */
class StockLevel extends BaseModel
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'avg_cost' => 'decimal:4',
            'stock_value' => 'decimal:2',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
