<?php

declare(strict_types=1);

/**
 * Pure logic of the light simulation (no Symcon dependencies, testable locally).
 *
 * Ramp rule: a ramp duration is the time for the full path at constant speed.
 * Going up the full path is 0 to the target, going down it is 0 to the start level,
 * so both directions use max(from, to) as the path.
 */
class LightLogic
{
    private const DAY = 86400;

    /** Speed in percent points per second. */
    public static function rampSpeed(float $from, float $to, float $minutes): float
    {
        $path = max($from, $to);
        return $path / (max($minutes, 0.1) * 60.0);
    }

    /** Moves $level towards $target by at most $speed * $seconds. */
    public static function follow(float $level, float $target, float $speed, float $seconds): float
    {
        $step = max($speed, 0.0) * max($seconds, 0.0);
        if (abs($target - $level) <= $step + 1e-9) {
            return $target;
        }
        return $target > $level ? $level + $step : $level - $step;
    }

    /** @return int|float */
    public static function percentToDevice(float $percent, float $min, float $max, bool $integer)
    {
        $percent = max(0.0, min(100.0, $percent));
        $value = $min + ($max - $min) * $percent / 100.0;
        return $integer ? (int) round($value) : $value;
    }

    public static function deviceToPercent(float $value, float $min, float $max): float
    {
        if ($max <= $min) {
            return 0.0;
        }
        return max(0.0, min(100.0, ($value - $min) / ($max - $min) * 100.0));
    }

    /** Seconds since midnight for "H:MM" / "HH:MM", or null if invalid. */
    public static function parseTime(string $text): ?int
    {
        if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($text), $m)) {
            return null;
        }
        return (int) $m[1] * 3600 + (int) $m[2] * 60;
    }

    /**
     * Parses the schedule list property (JSON rows {"Time","Level","Ramp"}).
     *
     * @return array{entries: array<int, array{at: int, level: float, minutes: int}>, error: ?string}
     */
    public static function parseSchedule(string $json, int $slowMinutes, int $fastMinutes): array
    {
        $result = ['entries' => [], 'error' => null];
        if (trim($json) === '') {
            return $result;
        }
        $rows = json_decode($json, true);
        if (!is_array($rows)) {
            $result['error'] = 'Schedule is not valid JSON';
            return $result;
        }
        $seen = [];
        $number = 0;
        foreach ($rows as $row) {
            $number++;
            $at = is_array($row) && isset($row['Time']) ? self::parseTime((string) $row['Time']) : null;
            if ($at === null) {
                $result['error'] = 'Schedule row ' . $number . ': time must be HH:MM';
                return $result;
            }
            $level = $row['Level'] ?? null;
            if (!is_numeric($level) || $level < 0 || $level > 100) {
                $result['error'] = 'Schedule row ' . $number . ': level must be 0-100';
                return $result;
            }
            $ramp = $row['Ramp'] ?? null;
            if ($ramp !== 'slow' && $ramp !== 'fast') {
                $result['error'] = 'Schedule row ' . $number . ': ramp must be slow or fast';
                return $result;
            }
            if (isset($seen[$at])) {
                $result['error'] = 'Schedule row ' . $number . ': time is used twice';
                return $result;
            }
            $seen[$at] = true;
            $result['entries'][] = [
                'at' => $at,
                'level' => (float) $level,
                'minutes' => $ramp === 'slow' ? $slowMinutes : $fastMinutes,
            ];
        }
        usort($result['entries'], static function (array $a, array $b): int {
            return $a['at'] <=> $b['at'];
        });
        return $result;
    }

    /**
     * Scheduled level at a time of day. Pure function of the time: from an entry's time the level
     * moves from the previous entry's level to its own by the ramp rule, then holds. The ramp
     * duration is clamped to the gap to the next entry.
     *
     * @param array<int, array{at: int, level: float, minutes: int}> $entries sorted by time
     */
    public static function scheduledLevel(array $entries, int $secondsOfDay): float
    {
        $count = count($entries);
        if ($count === 0) {
            return 0.0;
        }
        $current = $count - 1;
        $elapsed = $secondsOfDay + self::DAY - $entries[$current]['at'];
        foreach ($entries as $index => $entry) {
            if ($entry['at'] <= $secondsOfDay) {
                $current = $index;
                $elapsed = $secondsOfDay - $entry['at'];
            }
        }
        $previous = $entries[($current + $count - 1) % $count];
        $next = $entries[($current + 1) % $count];
        $gap = ($next['at'] - $entries[$current]['at'] + self::DAY) % self::DAY;
        if ($gap === 0) {
            $gap = self::DAY;
        }
        $minutes = min($entries[$current]['minutes'], $gap / 60.0);
        $speed = self::rampSpeed($previous['level'], $entries[$current]['level'], $minutes);
        return self::follow($previous['level'], $entries[$current]['level'], $speed, (float) $elapsed);
    }

    /**
     * Seconds until the next entry starts (an entry that starts exactly now counts as a full cycle away).
     *
     * @param array<int, array{at: int, level: float, minutes: int}> $entries
     */
    public static function secondsUntilNextEntry(array $entries, int $secondsOfDay): ?int
    {
        $best = null;
        foreach ($entries as $entry) {
            $delta = ($entry['at'] - $secondsOfDay + self::DAY) % self::DAY;
            if ($delta === 0) {
                $delta = self::DAY;
            }
            if ($best === null || $delta < $best) {
                $best = $delta;
            }
        }
        return $best;
    }
}
