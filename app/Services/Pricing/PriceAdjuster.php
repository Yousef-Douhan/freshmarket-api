<?php

namespace App\Services\Pricing;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * حسابات تعديل الأسعار الجماعي (نسبة، مبلغ، هامش على التكلفة) مع التقريب لأقرب خطوة.
 * دوال نقية بلا قاعدة بيانات: تُستخدم في المعاينة قبل الحفظ وفي الحفظ نفسه.
 * كل المدخلات والمخرجات نصوص عشرية.
 */
final class PriceAdjuster
{
    /** +10 تعني زيادة 10%، و −5 تعني تخفيض 5%. */
    public static function byPercent(string $price, string $percent, string $roundStep = '0.01'): string
    {
        $factor = BigDecimal::one()->plus(BigDecimal::of($percent)->dividedBy(100, 6, RoundingMode::HalfUp));

        return self::finalize(BigDecimal::of($price)->multipliedBy($factor), $roundStep);
    }

    /** +0.50 أو −1. */
    public static function byAmount(string $price, string $amount, string $roundStep = '0.01'): string
    {
        return self::finalize(BigDecimal::of($price)->plus($amount), $roundStep);
    }

    /** سعر البيع = التكلفة × (1 + الهامش%). */
    public static function fromCostMargin(string $cost, string $marginPercent, string $roundStep = '0.01'): string
    {
        return self::byPercent($cost, $marginPercent, $roundStep);
    }

    /** نسبة الهامش على التكلفة، أو null إذا كانت التكلفة صفراً. */
    public static function marginPercent(string $salePrice, string $cost): ?string
    {
        $cost = BigDecimal::of($cost);

        if ($cost->isZero()) {
            return null;
        }

        return (string) BigDecimal::of($salePrice)->minus($cost)
            ->multipliedBy(100)
            ->dividedBy($cost, 2, RoundingMode::HalfUp);
    }

    /** التقريب لأقرب خطوة (0.01 أو 0.10 أو 0.50 أو 1) بـ HALF_UP، ولا يقل عن صفر. */
    public static function roundToStep(BigDecimal|string $value, string $step): string
    {
        $value = BigDecimal::of($value);
        $step = BigDecimal::of($step);

        if ($step->isLessThanOrEqualTo(0)) {
            throw new InvalidArgumentException('خطوة التقريب يجب أن تكون أكبر من صفر.');
        }

        $rounded = $value->dividedBy($step, 0, RoundingMode::HalfUp)->multipliedBy($step);

        return (string) $rounded->toScale(2, RoundingMode::HalfUp);
    }

    private static function finalize(BigDecimal $value, string $step): string
    {
        if ($value->isNegative()) {
            return '0.00';
        }

        return self::roundToStep($value, $step);
    }
}
