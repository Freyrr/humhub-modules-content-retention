<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\services;

use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\models\RetentionRun;
use humhub\modules\contentRetention\Module;
use Yii;
use yii\db\Query;

/**
 * Figures and warnings for the administration page, from the history of the
 * runs and the items.
 */
class Statistics
{
    /** A run older than this means the cron jobs or the queue do not run. */
    public const STALE_RUN_HOURS = 48;

    /** Content still in the HumHub trash this long after the hand-over means the purge of HumHub does not run (the warning says "two days"). */
    public const STALE_TRASH_HOURS = 48;

    /** Failed attempts after which the administrator is warned. */
    public const FAILED_ATTEMPTS_WARNING = 3;

    /** Runs whose reasons to keep content are summed up. */
    public const VETO_RUNS = 30;

    /** First migration of the module: when it was applied, the module was installed. */
    public const FIRST_MIGRATION = 'm261202_000000_initial';

    private Module $module;

    /** @var RetentionRun|null|false false until read */
    private RetentionRun|null|false $lastRun = false;

    public function __construct(?Module $module = null)
    {
        $this->module = $module ?? Yii::$app->getModule('content-retention');
    }

    /**
     * The last run, read once per page (the warnings and the Statistics tab
     * both need it).
     */
    public function lastRun(): ?RetentionRun
    {
        if ($this->lastRun === false) {
            $this->lastRun = RetentionRun::find()->orderBy(['started_at' => SORT_DESC, 'id' => SORT_DESC])->one();
        }

        return $this->lastRun;
    }

    /**
     * When the module was installed: the date HumHub applied its first
     * migration (standard "migration" table of Yii), or null when unknown.
     */
    public function installedAt(): ?int
    {
        try {
            $time = (new Query())
                ->select('apply_time')
                ->from('{{%migration}}')
                ->where(['version' => self::FIRST_MIGRATION])
                ->scalar();
        } catch (\Throwable $e) {
            Yii::error($e, 'content-retention');

            return null;
        }

        return $time === false || $time === null ? null : (int)$time;
    }

    /**
     * Problems the administrator should know about.
     *
     * @return string[]
     */
    public function warnings(): array
    {
        $warnings = [];
        $last = $this->lastRun();
        $stale = time() - self::STALE_RUN_HOURS * 3600;
        if ($last === null) {
            // Never run: the cron jobs may have been broken from the start.
            $installed = $this->installedAt();
            if ($installed !== null && $installed < $stale) {
                $warnings[] = Yii::t('ContentRetentionModule.base', 'The module was installed on {date} and has never run. Check that the cron jobs and the queue worker of HumHub run.', [
                    'date' => Yii::$app->formatter->asDatetime($installed),
                ]);
            }
        } elseif (strtotime($last->started_at) < $stale) {
            $warnings[] = Yii::t('ContentRetentionModule.base', 'The last run was on {date}. Check that the cron jobs and the queue worker of HumHub run.', [
                'date' => Yii::$app->formatter->asDatetime($last->started_at),
            ]);
        }
        if ($last !== null && $last->error !== null) {
            $warnings[] = Yii::t('ContentRetentionModule.base', 'The last run failed: {error}', ['error' => $last->error]);
        }
        $duration = $last?->getDuration();
        if ($duration !== null && $duration > $this->module->slowRunMinutes * 60) {
            $warnings[] = Yii::t('ContentRetentionModule.base', 'The last run took {minutes} minutes. Lower "Most content handled per daily run" or the number of reference columns, or run it at a quieter time.', [
                'minutes' => (int)round($duration / 60),
            ]);
        }

        $waiting = (int)RetentionItem::find()
            ->where(['status' => RetentionItem::STATUS_TRASHED])
            ->andWhere(['<', 'handed_at', date('Y-m-d H:i:s', time() - self::STALE_TRASH_HOURS * 3600)])
            ->count();
        if ($waiting > 0) {
            $warnings[] = Yii::t('ContentRetentionModule.base', '{count} content were handed to HumHub for deletion more than two days ago and HumHub has not deleted them yet. Check that the cron jobs of HumHub run.', ['count' => $waiting]);
        }

        $failed = (int)RetentionItem::find()
            ->where(['status' => RetentionItem::STATUS_FAILED])
            ->andWhere(['>=', 'attempts', self::FAILED_ATTEMPTS_WARNING])
            ->count();
        if ($failed > 0) {
            $warnings[] = Yii::t('ContentRetentionModule.base', '{count} content could not be handed to HumHub for {attempts} runs or more and stay in the trash: see the reason in the Trash tab.', [
                'count' => $failed,
                'attempts' => self::FAILED_ATTEMPTS_WARNING,
            ]);
        }

        return $warnings;
    }

    /**
     * Totals per month, most recent first.
     *
     * @return array<int, array{month: string, runs: int, marked: int, trashed: int, deleted: int, restored: int, files_count: int, files_size: int}>
     */
    public function monthly(int $months = 12): array
    {
        // Grouped in PHP rather than with a date function of the database,
        // which differs between databases. There is one run per day, so at
        // most a few hundred rows are read.
        $since = date('Y-m-01 00:00:00', strtotime(date('Y-m-01') . ' -' . max(0, $months - 1) . ' months'));
        $columns = ['marked', 'trashed', 'deleted', 'restored', 'files_count', 'files_size'];
        $runs = (new Query())
            ->select(array_merge(['started_at'], $columns))
            ->from(RetentionRun::tableName())
            ->where(['>=', 'started_at', $since])
            ->all();

        $totals = [];
        foreach ($runs as $run) {
            $month = substr((string)$run['started_at'], 0, 7);
            $totals[$month] ??= ['month' => $month, 'runs' => 0] + array_fill_keys($columns, 0);
            $totals[$month]['runs']++;
            foreach ($columns as $column) {
                $totals[$month][$column] += (int)$run[$column];
            }
        }
        krsort($totals);

        return array_values(array_slice($totals, 0, $months, true));
    }

    /**
     * Reasons to keep content in the last runs, most frequent first.
     *
     * @return array<string, int>
     */
    public function vetoes(int $runs = self::VETO_RUNS): array
    {
        $totals = [];
        $rows = RetentionRun::find()->orderBy(['started_at' => SORT_DESC, 'id' => SORT_DESC])->limit($runs)->all();
        foreach ($rows as $run) {
            foreach ($run->getVetoCounts() as $reason => $count) {
                $totals[$reason] = ($totals[$reason] ?? 0) + (int)$count;
            }
        }
        arsort($totals);

        return $totals;
    }
}
