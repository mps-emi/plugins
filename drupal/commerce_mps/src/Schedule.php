<?php

declare(strict_types=1);

namespace Drupal\commerce_mps;

/**
 * When the scheduled checks read an open payment again: at 10 min, 30 min, 1 h and 6 h after it was opened.
 *
 * They are what settles an order on a shop that cannot receive webhooks — localhost, or a private network —
 * when the shopper closes the tab. Drupal's cron runs them (hook_cron); each run reads the payments whose next
 * check is due, and a check that finds the payment still open counts, so the next one waits for its own delay.
 */
class Schedule
{
    /** Seconds after opening at which a check runs. */
    public const DELAYS = [600, 1800, 3600, 21600];

    /**
     * @param int $openedAt Unix time the payment was opened.
     * @param int $checks   How many checks found it still open.
     * @param int $now      The current Unix time.
     */
    public static function isDue(int $openedAt, int $checks, int $now): bool
    {
        return $openedAt > 0 && $checks < count(self::DELAYS) && $now >= $openedAt + self::DELAYS[$checks];
    }
}
