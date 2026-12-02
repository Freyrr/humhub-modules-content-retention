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
 * @property int $checked
 * @property int $marked
 * @property int $vetoed
 * @property int $check_errors
 * @property int $trashed
 * @property int $kept
 * @property int $failed
 * @property int $released
 * @property int $deleted
 * @property int $restored
 * @property int $gone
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
    public const COUNTERS = ['checked', 'marked', 'vetoed', 'check_errors', 'trashed', 'kept', 'failed', 'released', 'deleted', 'restored', 'gone', 'files_count', 'files_size', 'log_purged'];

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
            'checked' => Yii::t('ContentRetentionModule.base', 'Checked'),
            'marked' => Yii::t('ContentRetentionModule.base', 'To the trash'),
            'vetoed' => Yii::t('ContentRetentionModule.base', 'Kept by a check'),
            'check_errors' => Yii::t('ContentRetentionModule.base', 'Check errors'),
            'trashed' => Yii::t('ContentRetentionModule.base', 'Handed to HumHub'),
            'kept' => Yii::t('ContentRetentionModule.base', 'Put back'),
            'failed' => Yii::t('ContentRetentionModule.base', 'Not handed to HumHub'),
            'released' => Yii::t('ContentRetentionModule.base', 'Handed back to HumHub'),
            'deleted' => Yii::t('ContentRetentionModule.base', 'Deleted by HumHub'),
            'restored' => Yii::t('ContentRetentionModule.base', 'Restored'),
            'gone' => Yii::t('ContentRetentionModule.base', 'Deleted outside the module'),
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
