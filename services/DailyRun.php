<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\services;

use Yii;

/**
 * When the daily cron job of HumHub runs next.
 *
 * HumHub runs its daily jobs once a day, at the time of the parameter
 * dailyCronExecutionTime (18:00 by default): the purge of the HumHub trash
 * (PurgeDeletedContents) and the run of this module, in this order, both
 * through the queue. The next one is today at that time if it did not run
 * yet today, otherwise tomorrow. The queue may add a few minutes.
 */
class DailyRun
{
    /**
     * @param int|null $now for the tests
     * @return int timestamp of the next daily run
     */
    public static function next(?int $now = null): int
    {
        $now ??= time();
        $today = self::todayAt($now);
        $lastRun = (int)Yii::$app->settings->getUncached('cronLastDailyRun');
        if ($lastRun === 0) {
            // Never run: HumHub runs it at the next cron tick.
            return $now;
        }

        return $lastRun >= $today ? strtotime('+1 day', $today) : max($today, $now);
    }

    /**
     * The daily run after the next one.
     */
    public static function afterNext(?int $now = null): int
    {
        $next = self::next($now);

        return strtotime('+1 day', self::todayAt($next));
    }

    private static function todayAt(int $time): int
    {
        $at = (string)(Yii::$app->params['dailyCronExecutionTime'] ?? '18:00');
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', $at, $m)) {
            $m = [null, 18, 0];
        }

        return mktime((int)$m[1], (int)$m[2], 0, (int)date('n', $time), (int)date('j', $time), (int)date('Y', $time));
    }
}
