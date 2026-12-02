<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\contentRetention\models\ConfigureForm;
use humhub\modules\contentRetention\models\RetentionRun;
use humhub\modules\contentRetention\services\Statistics;
use humhub\modules\contentRetention\services\VetoChecker;
use humhub\widgets\GridView;
use yii\data\ActiveDataProvider;

/* @var $this View */
/* @var $statistics Statistics */
/* @var $runs ActiveDataProvider */

$nowrap = ['style' => 'width: 1%; white-space: nowrap;'];
// Counter columns: the header may wrap, so that the table fits the page.
$counter = ['style' => 'width: 1%; min-width: 4.5em;'];
$triggers = RetentionRun::triggerLabels();
// Columns of the runs table: the rarer counters only when a run of the page
// has one, so that the table fits the page.
$rare = ['vetoed', 'check_errors', 'kept', 'failed', 'released', 'restored', 'gone', 'log_purged'];
$columns = array_values(array_filter(
    ['checked', 'marked', 'vetoed', 'check_errors', 'trashed', 'kept', 'failed', 'released', 'deleted', 'restored', 'gone', 'log_purged'],
    static fn(string $name) => !in_array($name, $rare, true)
        || array_filter($runs->getModels(), static fn(RetentionRun $run) => (int)$run->$name > 0) !== [],
));
$duration = static function (?int $seconds): string {
    if ($seconds === null) {
        return '';
    }

    return $seconds >= 3600
        ? sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60)
        : sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
};
$last = $statistics->lastRun();
$monthly = $statistics->monthly();
$vetoes = $statistics->vetoes();
$labels = (new RetentionRun())->attributeLabels();
?>
<p class="text-body-secondary">
    <?php if ($last === null): ?>
        <?= Yii::t('ContentRetentionModule.base', 'The module has not run yet. It runs with the daily cron job of HumHub.') ?>
    <?php else: ?>
        <?= Yii::t('ContentRetentionModule.base', 'Last run: {date} ({trigger}), mode "{mode}".', [
            'date' => Yii::$app->formatter->asDatetime($last->started_at),
            'trigger' => $triggers[$last->trigger] ?? $last->trigger,
            'mode' => ConfigureForm::modeOptions()[$last->mode] ?? $last->mode,
        ]) ?>
        <?php if ($last->getDuration() !== null): ?>
            <?= Yii::t('ContentRetentionModule.base', 'Duration: {duration}.', [
                'duration' => Yii::$app->formatter->asDuration($last->getDuration()),
            ]) ?>
        <?php endif; ?>
    <?php endif; ?>
</p>

<h5><?= Yii::t('ContentRetentionModule.base', 'Per month') ?></h5>
<?php if ($monthly === []): ?>
    <p class="text-body-secondary"><?= Yii::t('ContentRetentionModule.base', 'No data yet.') ?></p>
<?php else: ?>
    <div class="table-responsive">
        <table class="table table-sm">
            <thead>
            <tr>
                <th><?= Yii::t('ContentRetentionModule.base', 'Month') ?></th>
                <th><?= Yii::t('ContentRetentionModule.base', 'Runs') ?></th>
                <th><?= Html::encode($labels['marked']) ?></th>
                <th><?= Html::encode($labels['trashed']) ?></th>
                <th><?= Html::encode($labels['deleted']) ?></th>
                <th><?= Html::encode($labels['restored']) ?></th>
                <th><?= Html::encode($labels['files_count']) ?></th>
                <th><?= Html::encode($labels['files_size']) ?></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($monthly as $row): ?>
                <tr>
                    <td><?= Html::encode($row['month']) ?></td>
                    <td><?= $row['runs'] ?></td>
                    <td><?= $row['marked'] ?></td>
                    <td><?= $row['trashed'] ?></td>
                    <td><?= $row['deleted'] ?></td>
                    <td><?= $row['restored'] ?></td>
                    <td><?= $row['files_count'] ?></td>
                    <td><?= Yii::$app->formatter->asShortSize($row['files_size']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<h5 class="mt-4"><?= Yii::t('ContentRetentionModule.base', 'Why content was kept (last {count} runs)', ['count' => Statistics::VETO_RUNS]) ?></h5>
<?php if ($vetoes === []): ?>
    <p class="text-body-secondary"><?= Yii::t('ContentRetentionModule.base', 'No data yet.') ?></p>
<?php else: ?>
    <p class="text-body-secondary">
        <?= Yii::t('ContentRetentionModule.base', 'Content kept by a check is checked again after about a month, or right after a setting it depends on is changed.') ?>
    </p>
    <table class="table table-sm">
        <tbody>
        <?php foreach ($vetoes as $reason => $count): ?>
            <tr>
                <td><?= Html::encode(VetoChecker::label((string)$reason)) ?></td>
                <td style="width: 1%; white-space: nowrap;"><?= (int)$count ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>

<h5 class="mt-4"><?= Yii::t('ContentRetentionModule.base', 'Runs') ?></h5>
<?= GridView::widget([
    'dataProvider' => $runs,
    'options' => ['class' => 'grid-view table-responsive'],
    'tableOptions' => ['class' => 'table table-hover'],
    'columns' => array_merge(
        [[
            'attribute' => 'started_at',
            'format' => ['datetime', 'short'],
            'headerOptions' => $nowrap,
            'contentOptions' => $nowrap,
        ], [
            'label' => Yii::t('ContentRetentionModule.base', 'Duration'),
            'value' => static fn(RetentionRun $run) => $duration($run->getDuration()),
            'headerOptions' => $nowrap,
            'contentOptions' => $nowrap,
        ], [
            'attribute' => 'trigger',
            'value' => static fn(RetentionRun $run) => $triggers[$run->trigger] ?? $run->trigger,
            'headerOptions' => $nowrap,
            'contentOptions' => $nowrap,
        ]],
        array_map(static fn(string $name) => [
            'attribute' => $name,
            'headerOptions' => $counter,
            'contentOptions' => $nowrap,
        ], $columns),
        [[
            'attribute' => 'files_size',
            'format' => 'shortSize',
            'headerOptions' => $counter,
            'contentOptions' => $nowrap,
        ]],
        array_filter($runs->getModels(), static fn(RetentionRun $run) => $run->error !== null) === [] ? [] : [[
            'attribute' => 'error',
            'value' => static fn(RetentionRun $run) => (string)$run->error,
            'contentOptions' => ['style' => 'max-width: 0; width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;'],
        ]],
    ),
]) ?>
