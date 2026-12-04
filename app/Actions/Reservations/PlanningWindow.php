<?php

namespace App\Actions\Reservations;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The days shown by the station planning (BuildPlanningTimeline), in station time and in UTC.
 *
 * Bars are positioned with day offsets measured on the station's wall clock: noon is always the middle of
 * its column, including on the 23- and 25-hour days of a DST change.
 */
final readonly class PlanningWindow
{
    public function __construct(
        public string $timezone,
        public CarbonImmutable $startLocal,
        public int $days,
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public CarbonImmutable $now,
    ) {}

    public function endLocal(): CarbonImmutable
    {
        return $this->startLocal->addDays($this->days);
    }

    /**
     * Midnight of a station day (`Y-m-d`), in UTC.
     */
    public function localDay(string $date): CarbonImmutable
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, $this->timezone);

        return ($day ?: CarbonImmutable::parse($date, $this->timezone)->startOfDay())->utc();
    }

    /**
     * Position of an instant in the window, in days from its start (0 to the window length).
     */
    public function offset(CarbonInterface $instant): float
    {
        $local = CarbonImmutable::instance($instant)->setTimezone($this->timezone);

        if ($local <= $this->startLocal) {
            return 0.0;
        }

        if ($local >= $this->endLocal()) {
            return (float) $this->days;
        }

        $dayIndex = intdiv(
            CarbonImmutable::parse($local->toDateString(), 'UTC')->getTimestamp()
                - CarbonImmutable::parse($this->startLocal->toDateString(), 'UTC')->getTimestamp(),
            86400,
        );
        $secondsIntoDay = $local->hour * 3600 + $local->minute * 60 + $local->second;

        return round($dayIndex + $secondsIntoDay / 86400, 4);
    }

    /**
     * @return array{offset_start: float, offset_end: float, clipped_start: bool, clipped_end: bool}
     */
    public function position(CarbonInterface $startsAt, CarbonInterface $endsAt): array
    {
        return [
            'offset_start' => $this->offset($startsAt),
            'offset_end' => $this->offset($endsAt),
            'clipped_start' => $startsAt < $this->startsAt,
            'clipped_end' => $endsAt > $this->endsAt,
        ];
    }
}
