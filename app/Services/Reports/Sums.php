<?php

namespace App\Services\Reports;

use App\Support\Money;
use Brick\Math\BigDecimal;

/** مجاميع عشرية بأسماء أعمدة، لتجميع صفوف SQL دون float. */
final class Sums
{
    /** @var array<string, BigDecimal> */
    private array $values = [];

    /** @param list<string> $keys */
    public function __construct(array $keys = [])
    {
        foreach ($keys as $key) {
            $this->values[$key] = BigDecimal::zero();
        }
    }

    public function add(string $key, BigDecimal|string|int|null $value): self
    {
        $this->values[$key] = ($this->values[$key] ?? BigDecimal::zero())->plus(Money::of($value === null ? null : (string) $value));

        return $this;
    }

    public function get(string $key): BigDecimal
    {
        return $this->values[$key] ?? BigDecimal::zero();
    }

    /** @return array<string, string> */
    public function toStrings(int $scale = 2): array
    {
        return array_map(fn (BigDecimal $v) => Money::str($v, $scale), $this->values);
    }
}
