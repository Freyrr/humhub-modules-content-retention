<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\commands;

use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\models\RetentionRun;
use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\services\RetentionService;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\Console;

/**
 * Console commands of the module.
 *
 * Usage:
 *   php yii content-retention/simulate [--limit=50]
 *   php yii content-retention/run
 *   php yii content-retention/restore <item id>
 *   php yii content-retention/status
 */
class RetentionController extends Controller
{
    /** Number of candidates listed by "simulate". */
    public int $limit = 50;

    public $defaultAction = 'status';

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), $actionID === 'simulate' ? ['limit'] : []);
    }

    /**
     * Lists the content the age rule would move to the trash now, and
     * why the others would be kept. Changes nothing.
     */
    public function actionSimulate(): int
    {
        $result = $this->service()->simulate(max(1, $this->limit));
        $this->stdout('Candidates before the checks: ' . $result['total'] . PHP_EOL);
        foreach ($result['items'] as $row) {
            $content = $row['content'];
            $line = sprintf('#%d %s:%d created %s', $content->id, $content->object_model, $content->object_id, $content->created_at);
            if ($row['veto'] === null) {
                $this->stdout($line . ' -> trash' . PHP_EOL, Console::FG_YELLOW);
            } else {
                $this->stdout($line . ' -> kept: ' . $row['veto'] . PHP_EOL);
            }
        }

        return ExitCode::OK;
    }

    /**
     * Runs what the daily cron job runs, in the configured mode. In
     * "Move to the trash and delete" mode content is deleted and this
     * cannot be undone. Asks for confirmation unless --interactive=0 is given.
     */
    public function actionRun(): int
    {
        $module = $this->getModule();
        if ($module->getMode() === Module::MODE_PURGE
            && !$this->confirm('Content whose waiting period is over will be handed to HumHub and deleted by HumHub at its next daily run. Did you make a backup? Continue?')) {
            return ExitCode::OK;
        }
        $counts = $this->service()->run(RetentionRun::TRIGGER_CONSOLE);
        if ($counts === []) {
            $this->stdout('Another run is in progress.' . PHP_EOL);
        }
        foreach ($counts as $name => $value) {
            $this->stdout(str_pad($name, 14) . (is_array($value) ? json_encode($value) : $value) . PHP_EOL);
        }

        return ExitCode::OK;
    }

    /**
     * Puts a content of the trash of the module back to its previous state.
     */
    public function actionRestore(int $id): int
    {
        $item = RetentionItem::findOne(['id' => $id]);
        if ($item === null || !$item->isQuarantined()) {
            $this->stderr('No content in the trash with this id.' . PHP_EOL, Console::FG_RED);

            return ExitCode::DATAERR;
        }
        if (!$this->service()->restore($item)) {
            $this->stderr(($item->status === RetentionItem::STATUS_RELEASED
                    ? 'The content was deleted in the meantime by an editor and cannot be restored.'
                    : 'The content could not be restored (see the log).') . PHP_EOL, Console::FG_RED);

            return ExitCode::SOFTWARE;
        }
        $this->stdout('Restored.' . PHP_EOL, Console::FG_GREEN);

        return ExitCode::OK;
    }

    /**
     * Shows the settings in effect and the number of items per status.
     */
    public function actionStatus(): int
    {
        $module = $this->getModule();
        $this->stdout('Mode:            ' . $module->getMode() . PHP_EOL);
        $this->stdout('Age rule:        ' . ($module->hasAgeScope()
                ? $module->getRetentionDays() . ' days (' . $module->getAgeBasis() . '), ' . implode(', ', $module->getContentTypes())
                : 'no spaces or profiles selected') . PHP_EOL);
        $this->stdout('Old content:     ' . $module->getQuarantineDays() . ' days in the trash' . PHP_EOL);
        $this->stdout('Deleted content: ' . ($module->getTrashDays() > 0 ? $module->getTrashDays() . ' days in the trash' : 'HumHub default') . PHP_EOL);
        $last = RetentionRun::find()->orderBy(['started_at' => SORT_DESC, 'id' => SORT_DESC])->one();
        $this->stdout('Last run:        ' . ($last === null ? 'never'
                : $last->started_at . ' (' . $last->trigger . ')' . ($last->error !== null ? ' ERROR: ' . $last->error : '')) . PHP_EOL);
        $rows = RetentionItem::find()->select(['status', 'n' => 'COUNT(*)'])->groupBy('status')->asArray()->all();
        foreach ($rows as $row) {
            $this->stdout(str_pad($row['status'], 17) . $row['n'] . PHP_EOL);
        }

        return ExitCode::OK;
    }

    private function service(): RetentionService
    {
        return new RetentionService($this->getModule());
    }

    private function getModule(): Module
    {
        $module = Yii::$app->getModule('content-retention');
        if (!$module instanceof Module) {
            throw new \RuntimeException('The content-retention module is not enabled.');
        }

        return $module;
    }
}
