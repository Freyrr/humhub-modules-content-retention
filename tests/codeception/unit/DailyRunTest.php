<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace contentRetention\unit;

use contentRetention\RetentionTestCase;
use humhub\modules\contentRetention\services\DailyRun;
use Yii;

/**
 * The date of the next daily run of HumHub, shown in the preview and in the
 * Trash tab.
 */
class DailyRunTest extends RetentionTestCase
{
    private string $cronTime;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cronTime = Yii::$app->params['dailyCronExecutionTime'] ?? '18:00';
        Yii::$app->params['dailyCronExecutionTime'] = '18:00';
    }

    protected function tearDown(): void
    {
        Yii::$app->params['dailyCronExecutionTime'] = $this->cronTime;
        Yii::$app->settings->delete('cronLastDailyRun');
        parent::tearDown();
    }

    public function testNextDailyRun(): void
    {
        $morning = mktime(9, 0, 0, 6, 10, 2026);
        $today = mktime(18, 0, 0, 6, 10, 2026);
        $tomorrow = mktime(18, 0, 0, 6, 11, 2026);

        // Not run yet today: today at 18:00, then tomorrow.
        Yii::$app->settings->set('cronLastDailyRun', mktime(18, 1, 0, 6, 9, 2026));
        $this->assertSame($today, DailyRun::next($morning));
        $this->assertSame($tomorrow, DailyRun::afterNext($morning));

        // Already run today: tomorrow.
        Yii::$app->settings->set('cronLastDailyRun', mktime(18, 1, 0, 6, 10, 2026));
        $this->assertSame($tomorrow, DailyRun::next(mktime(20, 0, 0, 6, 10, 2026)));
        $this->assertSame(mktime(18, 0, 0, 6, 12, 2026), DailyRun::afterNext(mktime(20, 0, 0, 6, 10, 2026)));

        // Due and not run yet (the cron is late): at the next cron tick.
        Yii::$app->settings->set('cronLastDailyRun', mktime(18, 1, 0, 6, 9, 2026));
        $late = mktime(19, 30, 0, 6, 10, 2026);
        $this->assertSame($late, DailyRun::next($late));
        $this->assertSame($tomorrow, DailyRun::afterNext($late));

        // Never run: at the next cron tick.
        Yii::$app->settings->delete('cronLastDailyRun');
        $this->assertSame($morning, DailyRun::next($morning));

        // Another time of the day.
        Yii::$app->params['dailyCronExecutionTime'] = '03:15';
        Yii::$app->settings->set('cronLastDailyRun', mktime(3, 16, 0, 6, 10, 2026));
        $this->assertSame(mktime(3, 15, 0, 6, 11, 2026), DailyRun::next($late));
    }
}
