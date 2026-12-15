<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\commands;

use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\models\RetentionRun;
use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\services\RetentionService;
use humhub\modules\space\models\Space;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\Console;

/**
 * Console commands of the module.
 *
 * Usage:
 *   php yii content-retention/simulate [--limit=50] [--space=<guid>]
 *   php yii content-retention/run
 *   php yii content-retention/keep <item id>
 *   php yii content-retention/status
 */
class RetentionController extends Controller
{
    /** Number of candidates listed by "simulate". */
    public int $limit = 50;

    /** The guid of one space for "simulate"; all the spaces that use the module when empty. */
    public string $space = '';

    public $defaultAction = 'status';

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), $actionID === 'simulate' ? ['limit', 'space'] : []);
    }

    /**
     * Lists the content the rule would list now, and why the others would
     * be kept. Changes nothing.
     */
    public function actionSimulate(): int
    {
        $space = null;
        if ($this->space !== '') {
            $space = Space::findOne(['guid' => $this->space]);
            if ($space === null || !$this->getModule()->isEnabledIn($space)) {
                $this->stderr('No space with this guid uses the module.' . PHP_EOL, Console::FG_RED);

                return ExitCode::DATAERR;
            }
        }
        $result = $this->service()->simulate(max(1, $this->limit), $space);
        $this->stdout('Candidates before the checks: ' . $result['total'] . PHP_EOL);
        foreach ($result['items'] as $row) {
            $content = $row['content'];
            $line = sprintf('#%d %s:%d created %s', $content->id, $content->object_model, $content->object_id, $content->created_at);
            if ($row['veto'] === null) {
                $this->stdout($line . ' -> list' . PHP_EOL, Console::FG_YELLOW);
            } else {
                $this->stdout($line . ' -> kept: ' . $row['veto'] . PHP_EOL);
            }
        }

        return ExitCode::OK;
    }

    /**
     * Runs what the daily cron job runs, in the configured mode. In the mode
     * that deletes, content whose notice period is over is deleted. Asks for
     * confirmation unless --interactive=0 is given.
     */
    public function actionRun(): int
    {
        $module = $this->getModule();
        if ($module->getMode() === Module::MODE_DELETE
            && !$this->confirm('Listed content whose notice period is over will be deleted. Did you make a backup? Continue?')) {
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
     * Keeps a listed content, as a space administrator would: it is not
     * deleted and not listed again.
     */
    public function actionKeep(int $id): int
    {
        $item = RetentionItem::findOne(['id' => $id]);
        if ($item === null || !$item->isActive() || !$this->service()->keep($item, null)) {
            $this->stderr('No listed content with this id.' . PHP_EOL, Console::FG_RED);

            return ExitCode::DATAERR;
        }
        $this->stdout('Kept.' . PHP_EOL, Console::FG_GREEN);

        return ExitCode::OK;
    }

    /**
     * Shows the settings in effect, the spaces that use the module and the
     * number of items per status.
     */
    public function actionStatus(): int
    {
        $module = $this->getModule();
        $max = $module->getMaxRetentionDays();
        $this->stdout('Mode:            ' . $module->getMode() . PHP_EOL);
        $this->stdout('Default rule:    ' . $module->getRetentionDays() . ' days (' . $module->getAgeBasis() . '), notice '
            . $module->getNoticeDays() . ' days, ' . implode(', ', $module->getContentTypes()) . PHP_EOL);
        $this->stdout('Limits:          age ' . $module->getMinRetentionDays() . '-' . ($max > 0 ? $max : 'any')
            . ' days, notice at least ' . $module->getMinNoticeDays() . ' days' . PHP_EOL);
        $spaces = 0;
        foreach ($module->getEnabledSpaces() as $space) {
            $spaces++;
        }
        $this->stdout('Spaces:          ' . $spaces . PHP_EOL);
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
