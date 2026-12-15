<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\jobs;

use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\services\RetentionService;
use humhub\modules\queue\LongRunningActiveJob;
use Throwable;
use Yii;

/**
 * The daily run of the module, queued by the daily cron job.
 */
class RetentionRunJob extends LongRunningActiveJob
{
    /**
     * @inheritdoc
     */
    public function run()
    {
        try {
            $module = Yii::$app->getModule('content-retention');
            if ($module instanceof Module && !$module->ranRecently()) {
                (new RetentionService($module))->run();
            }
        } catch (Throwable $e) {
            Yii::error($e, 'content-retention');
        }
    }
}
