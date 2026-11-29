<?php

namespace App\Notifications;

use App\Models\Product;
use Illuminate\Notifications\Notification;

/**
 * يُرسل مرة واحدة عند نزول الكمية إلى الحد الأدنى أو تحته (لا مع كل بيعة بعدها).
 * قناة database الآن؛ إشعارات FCM للجوال تُضاف مع مرحلة التطبيق.
 */
class LowStockNotification extends Notification
{
    public function __construct(
        public readonly Product $product,
        public readonly string $quantity,
        public readonly string $minimum,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'low_stock',
            'title' => 'مخزون منخفض',
            'body' => "{$this->product->name_ar}: المتبقي {$this->quantity} (الحد الأدنى {$this->minimum})",
            'product_id' => $this->product->id,
            'quantity' => $this->quantity,
            'minimum' => $this->minimum,
        ];
    }
}
