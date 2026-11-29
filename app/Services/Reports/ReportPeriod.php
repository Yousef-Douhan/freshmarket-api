<?php

namespace App\Services\Reports;

use App\Exceptions\BusinessRuleException;
use Carbon\CarbonImmutable;

/**
 * فترة تقرير بأيام المحل المحلية (منطقة الفرع الزمنية) وحدودها بتوقيت UTC كما في قاعدة البيانات.
 *
 * التجميع اليومي: نجمع في SQL بساعات UTC ثم نطوي الساعات إلى أيام محلية هنا،
 * لأن فرق التوقيت يتغير مع التوقيت الصيفي ولا نعتمد على جداول المناطق الزمنية في MariaDB.
 */
final class ReportPeriod
{
    public const MAX_DAYS = 366;

    private function __construct(
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
        public readonly string $timezone,
    ) {}

    public static function of(string $from, string $to, string $timezone): self
    {
        $start = CarbonImmutable::parse($from, $timezone)->startOfDay();
        $end = CarbonImmutable::parse($to, $timezone)->startOfDay();

        if ($end->lessThan($start)) {
            throw new BusinessRuleException('تاريخ النهاية قبل تاريخ البداية.');
        }
        if ($start->diffInDays($end) + 1 > self::MAX_DAYS) {
            throw new BusinessRuleException('أقصى مدة للتقرير '.self::MAX_DAYS.' يوماً.');
        }

        return new self($start, $end, $timezone);
    }

    public static function today(string $timezone): self
    {
        $today = CarbonImmutable::now($timezone)->toDateString();

        return self::of($today, $today, $timezone);
    }

    /** آخر $days يوماً حتى اليوم ضمناً. */
    public static function lastDays(int $days, string $timezone): self
    {
        $today = CarbonImmutable::now($timezone);

        return self::of($today->subDays($days - 1)->toDateString(), $today->toDateString(), $timezone);
    }

    /** بداية الفترة بتوقيت UTC (ضمناً). */
    public function startUtc(): string
    {
        return $this->from->utc()->format('Y-m-d H:i:s.v');
    }

    /** نهاية الفترة بتوقيت UTC (حصراً): بداية اليوم التالي لآخر يوم. */
    public function endUtc(): string
    {
        return $this->to->addDay()->utc()->format('Y-m-d H:i:s.v');
    }

    /** @return list<string> */
    public function days(): array
    {
        $days = [];
        for ($d = $this->from; $d->lessThanOrEqualTo($this->to); $d = $d->addDay()) {
            $days[] = $d->toDateString();
        }

        return $days;
    }

    /** تعبير SQL يجمع العمود بساعة UTC. */
    public static function hourBucket(string $column): string
    {
        return "DATE_FORMAT({$column}, '%Y-%m-%d %H:00:00')";
    }

    /** اليوم المحلي لساعة UTC أعادها hourBucket. */
    public function localDay(string $utcHour): string
    {
        return CarbonImmutable::parse($utcHour, 'UTC')->setTimezone($this->timezone)->toDateString();
    }

    /** @return array{from: string, to: string, timezone: string} */
    public function toArray(): array
    {
        return ['from' => $this->from->toDateString(), 'to' => $this->to->toDateString(), 'timezone' => $this->timezone];
    }
}
