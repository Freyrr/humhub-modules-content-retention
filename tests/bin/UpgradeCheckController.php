<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace contentRetention\dev;

use humhub\modules\content\models\Content;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\models\RetentionRun;
use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\notifications\ContentDue;
use humhub\modules\contentRetention\services\RetentionService;
use humhub\modules\contentRetention\services\Statistics;
use humhub\modules\notification\models\Notification;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\db\Expression;
use yii\db\Query;

/**
 * The two halves of tests/bin/test-upgrade.sh, registered only in its
 * containers: "prepare" runs with the old version of the module on its demo
 * data, "check" with the new version on the same database.
 *
 * "prepare" uses the database only, so that it works with every version.
 */
class UpgradeCheckController extends Controller
{
    private const STATE_FILE = '/data/content-retention-upgrade.json';
    private const TABLES = ['content_retention_item', 'content_retention_check', 'content_retention_run'];

    private int $failures = 0;

    /**
     * Brings the list into the states an update can meet, and writes down
     * what must not change.
     */
    public function actionPrepare(): int
    {
        $due = (new Query())->from('content_retention_item')
            ->where(['status' => 'due'])->andWhere(['NOT', ['notified_at' => null]])
            ->orderBy(['id' => SORT_ASC])->all();
        $kept = (new Query())->from('content_retention_item')->where(['status' => 'saved'])->all();
        $this->expect(count($due) >= 4 && $kept !== [], 'the old version listed content, told the administrators, and a content is kept');
        if ($this->failures > 0) {
            return ExitCode::UNSPECIFIED_ERROR;
        }
        $db = Yii::$app->db->createCommand();
        [$expired, $edited] = $due;
        $db->update('content_retention_item', ['delete_after' => '2021-01-01 00:00:00'], ['id' => $expired['id']])->execute();
        $db->update('content', ['updated_at' => new Expression('NOW()')], ['id' => $edited['content_id']])->execute();

        file_put_contents(self::STATE_FILE, json_encode([
            'expired' => (int)$expired['id'],
            'edited' => (int)$edited['id'],
            'items' => (new Query())->from('content_retention_item')->indexBy('id')->all(),
            'runs' => (int)(new Query())->from('content_retention_run')->count(),
            'settings' => $this->settings(),
        ]));

        return ExitCode::OK;
    }

    public function actionCheck(): int
    {
        $before = json_decode(file_get_contents(self::STATE_FILE), true);
        /** @var Module $module */
        $module = Yii::$app->getModule('content-retention');
        $service = new RetentionService($module);

        // The update itself changes nothing.
        $this->same($before['settings'], $this->settings(), 'the settings are kept');
        $items = (new Query())->from('content_retention_item')->indexBy('id')->all();
        $this->same(array_keys($before['items']), array_keys($items), 'no entry of the list or of the log is lost');
        $changed = [];
        foreach ($before['items'] as $id => $row) {
            // Columns added by a new version are left out.
            if (array_intersect_key($items[$id] ?? [], $row) != $row) {
                $changed[] = $id;
            }
        }
        $this->same([], $changed, 'no entry is changed');
        $this->same($before['runs'], (int)RetentionRun::find()->count(), 'the history of the runs is kept');

        // What the pages show, with the old data.
        $service->simulate(50);
        $this->same([], (new Statistics($module))->warnings(), 'no warning after the update');
        $texts = [];
        foreach (Notification::find()->where(['class' => ContentDue::class])->all() as $record) {
            $texts[] = trim(strip_tags($record->getBaseModel()->html()));
        }
        $this->expect($texts !== [] && !in_array('', $texts, true), 'the notifications of the old version are shown');

        // The first run: deletes only what is over, no new notice period.
        $counts = $service->run(RetentionRun::TRIGGER_CONSOLE);
        $this->same(1, $counts['handed'] ?? null, 'the first run deletes the content whose notice period is over');
        $this->same([0, 0], [$counts['failed'] ?? null, $counts['check_errors'] ?? null], 'the first run has no error');
        $expired = RetentionItem::findOne($before['expired']);
        $this->same(RetentionItem::STATUS_HANDED, $expired?->status, 'the deleted content is in the log');
        $this->same(Content::STATE_DELETED, (int)Content::findOne($expired?->content_id)?->state, 'the content is deleted the normal way');
        $this->expect(RetentionItem::findOne($before['edited'])?->isActive() === false, 'the edited content is no longer due');
        $moved = [];
        foreach ($before['items'] as $id => $row) {
            $item = RetentionItem::findOne($id);
            if ($row['status'] === 'due' && $item?->isActive() && $item->delete_after !== $row['delete_after']) {
                $moved[] = $id;
            }
            if (in_array($row['status'], ['saved', 'restored'], true)) {
                $this->same($row['status'], $item?->status, "the decision on content {$row['content_id']} ({$row['status']}) is kept");
            }
        }
        $this->same([], $moved, 'the dates of the listed content are kept');
        $run = RetentionRun::find()->orderBy(['id' => SORT_DESC])->one();
        $this->same(null, $run->error, 'the run is recorded without an error');

        return $this->failures === 0 ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }

    /**
     * Prints the structure of the tables of the module, to compare an
     * updated installation with a new one.
     */
    public function actionSchema(): int
    {
        foreach (self::TABLES as $table) {
            if (Yii::$app->db->getTableSchema($table, true) === null) {
                $this->stdout("$table: none\n");
                continue;
            }
            $sql = Yii::$app->db->createCommand('SHOW CREATE TABLE {{' . $table . '}}')->queryOne()['Create Table'];
            // The order of columns and keys may differ after an update.
            $lines = array_map(static fn($line) => rtrim(trim($line), ','), explode("\n", preg_replace('/ AUTO_INCREMENT=\d+/', '', $sql)));
            sort($lines);
            $this->stdout($table . "\n  " . implode("\n  ", $lines) . "\n");
        }

        return ExitCode::OK;
    }

    private function settings(): array
    {
        $rows = static fn(string $table, array $columns) => (new Query())->select($columns)->from($table)
            ->where(['module_id' => 'content-retention'])->andWhere(['<>', 'name', 'resumeAfterSpace'])->orderBy(array_fill_keys($columns, SORT_ASC))->all();

        return [$rows('setting', ['name', 'value']), $rows('contentcontainer_setting', ['contentcontainer_id', 'name', 'value'])];
    }

    private function same($expected, $actual, string $what): void
    {
        $this->expect($expected == $actual && gettype($expected) === gettype($actual), $what,
            'expected ' . json_encode($expected) . ', got ' . json_encode($actual));
    }

    private function expect(bool $ok, string $what, string $details = ''): void
    {
        $this->stdout(($ok ? 'ok      ' : 'FAILED  ') . $what . (!$ok && $details !== '' ? ': ' . mb_substr($details, 0, 600) : '') . "\n");
        $this->failures += $ok ? 0 : 1;
    }
}
