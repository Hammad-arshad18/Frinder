<?php

namespace App\Support;

/** Turns a Retry-After number of seconds into words for a rate-limit message. */
class Wait
{
    public static function human(int $seconds): string
    {
        $seconds = max(1, $seconds);

        if ($seconds < 60) {
            return $seconds === 1 ? '1 second' : "{$seconds} seconds";
        }

        if ($seconds < 3600) {
            $minutes = (int) ceil($seconds / 60);

            return $minutes === 1 ? '1 minute' : "{$minutes} minutes";
        }

        $hours = (int) ceil($seconds / 3600);

        return $hours === 1 ? '1 hour' : "{$hours} hours";
    }
}
