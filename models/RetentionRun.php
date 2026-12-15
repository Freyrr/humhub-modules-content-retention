<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\models;

use humhub\components\ActiveRecord;
use Yii;

/**
 * One run of the module (daily cron job or console), with its counters.
 *
 * The rows are small (one per day) and are kept longer than the log
 * entries, so that the statistics survive the log retention.
 *
 * @property int $id
 * @property string $started_at
 * @property string|null $finished_at
 * @property string $trigger
 * @property string $mode
 * @property int $spaces spaces handled by the run (fewer than the enabled ones when Module::$maxChecksPerRun was reached)
 * @property int $checked
 * @property int $listed listed as due for deletion
 * @property int $vetoed
 * @property int $check_errors
 * @property int $handed deleted the normal way of HumHub
 * @property int $kept
 * @property int $failed
 * @property int $released
 * @property int $deleted
 * @property int $restored
 * @property int $gone
 * @property int $notified notifications sent to space administrators
 * @property int $files_count
 * @property int $files_size
 * @property int $log_purged log entries deleted because they were older than the log retention
 * @property string|null $vetoes JSON: reason => count
 * @property string|null $error
 */
class RetentionRun extends ActiveRecord
{
    public const TRIGGER_CRON = 'cron';
    public const TRIGGER_CONSOLE = 'console';

    /** Counters of the run, as returned by RetentionService::run(). */
    public const COUNTERS = ['spaces', 'checked', 'listed', 'vetoed', 'check_errors', 'handed', 'kept', 'failed', 'released', 'deleted', 'restored', 'gone', 'notified', 'files_count', 'files_size', 'log_purged'];

    /**
     * @inheritdoc
     */
    public static function tableName()
    {
        return 'content_retention_run';
    }

    /**
     * @inheritdoc
     */
    public function attributeLabels()
    {
        return [
            'started_at' => Yii::t('ContentRetentionModule.base', 'Started'),
            'finished_at' => Yii::t('ContentRetentionModule.base', 'Finished'),
            'trigger' => Yii::t('ContentRetentionModule.base', 'Started by'),
            'mode' => Yii::t('ContentRetentionModule.base', 'Mode'),
            'spaces' => Yii::t('ContentRetentionModule.base', 'Spaces'),
            'checked' => Yii::t('ContentRetentionModule.base', 'Checked'),
            'listed' => Yii::t('ContentRetentionModule.base', 'Listed as due'),
            'vetoed' => Yii::t('ContentRetentionModule.base', 'Kept by a check'),
            'check_errors' => Yii::t('ContentRetentionModule.base', 'Check errors'),
            'handed' => Yii::t('ContentRetentionModule.base', 'Deleted'),
            'kept' => Yii::t('ContentRetentionModule.base', 'Kept at the end of the notice'),
            'failed' => Yii::t('ContentRetentionModule.base', 'Deletion failed'),
            'released' => Yii::t('ContentRetentionModule.base', 'No longer due'),
            'deleted' => Yii::t('ContentRetentionModule.base', 'Deleted for good'),
            'restored' => Yii::t('ContentRetentionModule.base', 'Restored'),
            'gone' => Yii::t('ContentRetentionModule.base', 'Deleted outside the module'),
            'notified' => Yii::t('ContentRetentionModule.base', 'Notifications'),
            'files_count' => Yii::t('ContentRetentionModule.base', 'Files deleted'),
            'files_size' => Yii::t('ContentRetentionModule.base', 'Space freed'),
            'log_purged' => Yii::t('ContentRetentionModule.base', 'Log entries deleted'),
            'error' => Yii::t('ContentRetentionModule.base', 'Error'),
        ];
    }

    /**
     * @return array<string, string> trigger => label
     */
    public static function triggerLabels(): array
    {
        return [
            self::TRIGGER_CRON => Yii::t('ContentRetentionModule.base', 'Cron job'),
            self::TRIGGER_CONSOLE => Yii::t('ContentRetentionModule.base', 'Console'),
        ];
    }

    /**
     * Seconds the run took, or null while it is running (or if it stopped
     * without recording its end).
     */
    public function getDuration(): ?int
    {
        if ($this->finished_at === null) {
            return null;
        }

        return max(0, strtotime($this->finished_at) - strtotime($this->started_at));
    }

    /**
     * @return array<string, int> reason => count
     */
    public function getVetoCounts(): array
    {
        $counts = json_decode((string)$this->vetoes, true);

        return is_array($counts) ? $counts : [];
    }
}
