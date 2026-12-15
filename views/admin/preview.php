<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\content\models\Content;
use humhub\modules\contentRetention\assets\ContentRetentionAsset;
use humhub\modules\contentRetention\models\ConfigureForm;
use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\services\DailyRun;
use humhub\widgets\bootstrap\Button;

/* @var $this View */
/* @var $module Module */
/* @var $result array{total: int, items: array<int, array{content: Content, veto: string|null}>, toList: array{count: int, files: int, size: int}, due: array{count: int, files: int, size: int}, handed: array{count: int, files: int, size: int}} */

ContentRetentionAsset::register($this);
$mode = $module->getMode();
$size = static fn(int $bytes) => Yii::$app->formatter->asShortSize($bytes, 1);
$when = static fn(int $time) => Yii::$app->formatter->asDate($time, 'EEE d MMM y') . ', ' . Yii::$app->formatter->asTime($time, 'short');
$next = DailyRun::next();
$rows = [
    [
        $result['total'] > count($result['items'])
            ? Yii::t('ContentRetentionModule.base', 'Old content the rule would list now (among the first {count} checked)', ['count' => count($result['items'])])
            : Yii::t('ContentRetentionModule.base', 'Old content the rule would list now'),
        $result['toList'],
    ],
    [Yii::t('ContentRetentionModule.base', 'Listed content the next daily run deletes ({next})', ['next' => $when($next)]), $result['due']],
    [Yii::t('ContentRetentionModule.base', 'Content deleted by the module and not purged yet'), $result['handed']],
];
?>
<div class="panel panel-default content-retention">
    <div class="panel-heading">
        <?= Yii::t('ContentRetentionModule.base', '<strong>Preview</strong> of the retention rule') ?>
    </div>
    <div class="panel-body">
        <p><?= Button::back(['index'], Yii::t('ContentRetentionModule.base', 'Back to the settings'))->right(false) ?></p>
        <p>
            <?= Yii::t('ContentRetentionModule.base', 'Mode: {mode}. Old content in the spaces that use the module: {total} before the checks. The first {count} are listed with the outcome of the checks. Nothing is changed by this page.', [
                'mode' => ConfigureForm::modeOptions()[$mode],
                'total' => $result['total'],
                'count' => count($result['items']),
            ]) ?>
        </p>
        <div class="alert alert-light border">
            <strong><?= Yii::t('ContentRetentionModule.base', 'Summary') ?></strong>
            <table class="table table-sm mb-2 mt-1">
                <thead>
                <tr>
                    <th></th>
                    <th class="text-end ps-4 cr-fit"><?= Yii::t('ContentRetentionModule.base', 'Content') ?></th>
                    <th class="text-end ps-4 cr-fit"><?= Yii::t('ContentRetentionModule.base', 'Files') ?></th>
                    <th class="text-end ps-4 cr-fit"><?= Yii::t('ContentRetentionModule.base', 'Size of the files') ?></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as [$label, $totals]): ?>
                    <tr>
                        <td><?= Html::encode($label) ?></td>
                        <td class="text-end"><?= (int)$totals['count'] ?></td>
                        <td class="text-end"><?= (int)$totals['files'] ?></td>
                        <td class="text-end cr-fit"><?= $size((int)$totals['size']) ?></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
            <small class="text-body-secondary">
                <?php if ($mode === Module::MODE_SIMULATE): ?>
                    <?= Yii::t('ContentRetentionModule.base', 'In simulation the daily run lists nothing: the first row only shows what would happen.') ?>
                <?php elseif ($mode === Module::MODE_LIST): ?>
                    <?= Yii::t('ContentRetentionModule.base', 'In this mode nothing is deleted: content stays listed.') ?>
                <?php endif ?>
                <?= Yii::t('ContentRetentionModule.base', 'Estimates: listed content is checked again before it is deleted and may be kept; the size counts only the files, and the space is freed when HumHub purges the deleted content.') ?>
            </small>
        </div>
        <?= $this->render('@content-retention/views/common/candidates', ['items' => $result['items']]) ?>
    </div>
</div>
