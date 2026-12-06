<?php

namespace App\Validation;

/**
 * Checks the ranges of a cron schedule that agrees with the rule cronSchedule or appCronSchedule.
 * The pattern of the rule does not check the values of a field. The agent refuses a range that
 * goes down or that is not in the limits of its field, and then refuses each later change of the
 * cron jobs of the website (adversarial review, finding A2-07). The panel refuses such a
 * schedule first: in a cron job of a website and in a cron job of an app pack.
 */
final class CronSchedule
{
    /** The smallest and the largest value of the minute, the hour, the day, the month and the day of the week. */
    private const LIMITS = [[0, 59], [0, 23], [1, 31], [1, 12], [0, 7]];

    /** The error of a schedule with one space between the fields, or null for a valid schedule. */
    public static function error(string $schedule): ?string
    {
        foreach (explode(' ', $schedule) as $i => $field) {
            [$min, $max] = self::LIMITS[$i] ?? [0, 0];
            foreach (explode(',', $field) as $part) {
                [$spec, $step] = array_pad(explode('/', $part, 2), 2, null);
                $from = $min;
                $to = $max;
                if ($spec !== '*') {
                    [$a, $b] = array_pad(explode('-', $spec, 2), 2, null);
                    $from = (int) $a;
                    $to = $b !== null ? (int) $b : ($step !== null ? $max : $from);
                }
                if (! isset(self::LIMITS[$i]) || ($step !== null && (int) $step < 1) || $from < $min || $to > $max || $from > $to) {
                    return "The part \"{$part}\" of the schedule is not valid. Use values from {$min} to {$max}, and write a range from the small value to the large value.";
                }
            }
        }

        return null;
    }
}
