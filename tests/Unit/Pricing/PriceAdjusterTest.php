<?php

namespace Tests\Unit\Pricing;

use App\Services\Pricing\PriceAdjuster;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class PriceAdjusterTest extends TestCase
{
    #[Test]
    #[DataProvider('percentCases')]
    public function it_applies_a_percentage_with_rounding(string $price, string $percent, string $step, string $expected): void
    {
        $this->assertSame($expected, PriceAdjuster::byPercent($price, $percent, $step));
    }

    public static function percentCases(): array
    {
        return [
            'زيادة 10% بدون تقريب' => ['5.00', '10', '0.01', '5.50'],
            'زيادة 10% لأقرب 0.10' => ['3.33', '10', '0.10', '3.70'],
            'تخفيض 20%' => ['7.50', '-20', '0.01', '6.00'],
            'لأقرب نصف شيكل' => ['4.00', '12', '0.50', '4.50'],
        ];
    }

    #[Test]
    public function it_never_returns_a_negative_price(): void
    {
        $this->assertSame('0.00', PriceAdjuster::byAmount('1.00', '-2'));
        $this->assertSame('0.00', PriceAdjuster::byPercent('5.00', '-150'));
    }

    #[Test]
    public function it_rounds_half_up_to_the_step(): void
    {
        $this->assertSame('7.00', PriceAdjuster::roundToStep('7.24', '0.50'));
        $this->assertSame('7.50', PriceAdjuster::roundToStep('7.25', '0.50'));
        $this->assertSame('8.00', PriceAdjuster::roundToStep('7.50', '1'));
    }

    #[Test]
    public function it_calculates_margin_on_cost(): void
    {
        $this->assertSame('50.00', PriceAdjuster::marginPercent('7.50', '5.00'));
        $this->assertSame('-10.00', PriceAdjuster::marginPercent('4.50', '5.00'));
        $this->assertNull(PriceAdjuster::marginPercent('4.50', '0'));
    }

    #[Test]
    public function it_builds_a_sale_price_from_cost_and_margin(): void
    {
        $this->assertSame('3.80', PriceAdjuster::fromCostMargin('3.00', '25', '0.10'));
    }
}
