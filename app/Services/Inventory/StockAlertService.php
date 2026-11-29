<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Models\User;
use App\Notifications\LowStockNotification;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Notification;

class StockAlertService
{
    /**
     * ينبّه فقط عند عبور الحد الأدنى نزولاً: الكمية كانت فوقه وأصبحت عنده أو تحته.
     * يُستدعى داخل Transaction الحركة: إن أُلغيت الحركة أُلغي الإشعار معها.
     */
    public function afterMovement(Product $product, BigDecimal $before, BigDecimal $after): void
    {
        $minimum = Money::of($product->min_stock_qty);

        if (! $minimum->isPositive() || ! $before->isGreaterThan($minimum) || $after->isGreaterThan($minimum)) {
            return;
        }

        $recipients = User::permission('reports.stock')
            ->where('branch_id', $product->branch_id)
            ->where('is_active', true)
            ->get();

        Notification::send($recipients, new LowStockNotification($product, (string) $after, (string) $minimum->toScale(3)));
    }
}
