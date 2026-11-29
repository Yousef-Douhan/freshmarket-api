<?php

namespace App\Support;

use App\Exceptions\BusinessRuleException;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;

/**
 * أدوات صغيرة للحساب العشري الدقيق. كل المبالغ والكميات في النظام تمر من هنا،
 * ولا يُستخدم float في أي حساب مالي.
 */
final class Money
{
    public static function of(BigDecimal|string|int|null $value): BigDecimal
    {
        if ($value === null || $value === '') {
            return BigDecimal::zero();
        }

        return BigDecimal::of($value);
    }

    /** مبلغ بمنزلتين، مقرّب HALF_UP. */
    public static function round2(BigDecimal|string|int $value): BigDecimal
    {
        return self::of($value)->toScale(2, RoundingMode::HalfUp);
    }

    /** يقبل القيمة فقط إن كانت لا تحتاج تقريباً (للمدخلات من المستخدم). */
    public static function strict(BigDecimal|string|int|null $value, int $scale, string $label): BigDecimal
    {
        try {
            return self::of($value)->toScale($scale);
        } catch (MathException) {
            throw new BusinessRuleException("{$label} غير صالح: \"{$value}\".");
        }
    }

    public static function str(BigDecimal $value, int $scale = 2): string
    {
        return (string) $value->toScale($scale, RoundingMode::HalfUp);
    }

    public static function min(BigDecimal $a, BigDecimal $b): BigDecimal
    {
        return $a->isLessThan($b) ? $a : $b;
    }
}
