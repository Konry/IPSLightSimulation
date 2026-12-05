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
        if ($target > $level) {
            return min($target, $level + $step);
        }
        return max($target, $level - $step);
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
}
