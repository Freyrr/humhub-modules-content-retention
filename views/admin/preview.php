<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\content\models\Content;
use humhub\modules\contentRetention\models\ConfigureForm;
use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\services\ContentLabel;
use humhub\modules\contentRetention\services\DailyRun;
use humhub\modules\contentRetention\services\VetoChecker;

/* @var $this View */
/* @var $module Module */
/* @var $result array{total: int, items: array<int, array{content: Content, veto: string|null}>, toTrash: array{count: int, files: int, size: int}, due: array{count: int, files: int, size: int}, handed: array{count: int, files: int, size: int}} */
?>
<div class="panel panel-default">
    <div class="panel-heading">
        <?= Yii::t('ContentRetentionModule.base', '<strong>Preview</strong> of the retention rule') ?>
    </div>
    <div class="panel-body">
        <p>
            <?= Html::a('<i class="fa fa-arrow-left"></i> ' . Yii::t('ContentRetentionModule.base', 'Back to the settings'), ['index']) ?>
        </p>
        <?php if (!$module->hasAgeScope()): ?>
            <div class="alert alert-info">
                <?= Yii::t('ContentRetentionModule.base', 'The retention rule is off: select at least one content type and the spaces or profiles it applies to.') ?>
            </div>
        <?php else: ?>
            <p>
                <?= Yii::t('ContentRetentionModule.base', 'Mode: {mode}. Content older than {days} days: {total} before the checks. The first {count} are listed with the outcome of the checks. Nothing is changed by this page.', [
                    'mode' => ConfigureForm::modeOptions()[$module->getMode()],
                    'days' => $module->getRetentionDays(),
                    'total' => $result['total'],
                    'count' => count($result['items']),
                ]) ?>
            </p>
            <?php
            $size = static fn(int $bytes) => Yii::$app->formatter->asShortSize($bytes, 1);
            // The daily runs of HumHub: the purge of its trash, then the run
            // of this module.
            $when = static fn(int $time) => Yii::$app->formatter->asDate($time, 'EEE d MMM y') . ', ' . Yii::$app->formatter->asTime($time, 'short');
            $next = DailyRun::next();
            $after = DailyRun::afterNext();
            $rows = [
                [
                    $result['total'] > count($result['items'])
                        ? Yii::t('ContentRetentionModule.base', 'Old content the rule would move to the trash now (among the first {count} checked)', ['count' => count($result['items'])])
                        : Yii::t('ContentRetentionModule.base', 'Old content the rule would move to the trash now'),
                    $result['toTrash'],
                ],
                [Yii::t('ContentRetentionModule.base', 'Content of the trash handed to HumHub by the next daily run ({next}), deleted by HumHub at the one after ({after})', ['next' => $when($next), 'after' => $when($after)]), $result['due']],
                [Yii::t('ContentRetentionModule.base', 'Content already handed to HumHub, deleted at the next daily run ({next})', ['next' => $when($next)]), $result['handed']],
            ];
            $mode = $module->getMode();
            ?>
            <div class="alert alert-light border" id="content-retention-preview-summary">
                <strong><?= Yii::t('ContentRetentionModule.base', 'Summary') ?></strong>
                <div class="text-body-secondary">
                    <?= Yii::t('ContentRetentionModule.base', 'Next daily run of HumHub, which empties the HumHub trash and then runs this module: {next}. It runs every day at {time}; the queue can add a few minutes.', [
                        'next' => '<strong>' . Html::encode($when($next)) . '</strong>',
                        'time' => Html::encode(Yii::$app->formatter->asTime($next, 'short')),
                    ]) ?>
                </div>
                <table class="table table-sm mb-2 mt-1">
                    <thead>
                    <tr>
                        <th></th>
                        <th class="text-end ps-4" style="width: 1%; white-space: nowrap;"><?= Yii::t('ContentRetentionModule.base', 'Content') ?></th>
                        <th class="text-end ps-4" style="width: 1%; white-space: nowrap;"><?= Yii::t('ContentRetentionModule.base', 'Files') ?></th>
                        <th class="text-end ps-4" style="width: 1%; white-space: nowrap;"><?= Yii::t('ContentRetentionModule.base', 'Size of the files') ?></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as [$label, $totals]): ?>
                        <tr>
                            <td><?= Html::encode($label) ?></td>
                            <td class="text-end"><?= (int)$totals['count'] ?></td>
                            <td class="text-end"><?= (int)$totals['files'] ?></td>
                            <td class="text-end" style="white-space: nowrap;"><?= $size((int)$totals['size']) ?></td>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
                <p class="mb-1">
                    <?= Yii::t('ContentRetentionModule.base', 'Space freed by {after}, once HumHub has deleted the content of the last two rows: about {size}.', [
                        'after' => Html::encode($when($after)),
                        'size' => '<strong>' . $size((int)$result['due']['size'] + (int)$result['handed']['size']) . '</strong>',
                    ]) ?>
                </p>
                <small class="text-body-secondary">
                    <?php if ($mode === Module::MODE_SIMULATE): ?>
                        <?= Yii::t('ContentRetentionModule.base', 'In simulation the daily run moves no old content: the first row only shows what would happen.') ?>
                    <?php elseif ($mode === Module::MODE_MARK): ?>
                        <?= Yii::t('ContentRetentionModule.base', 'In this mode old content is never handed to HumHub: it stays in the trash.') ?>
                    <?php else: ?>
                        <?= Yii::t('ContentRetentionModule.base', 'Old content moved to the trash now is handed to HumHub after {days} days in the trash.', ['days' => $module->getQuarantineDays()]) ?>
                    <?php endif ?>
                    <?= Yii::t('ContentRetentionModule.base', 'Estimates: old content is checked again before it is handed to HumHub and may be kept; the space counts only the files, the database does not shrink by itself.') ?>
                </small>
            </div>
            <table class="table table-hover">
                <thead>
                <tr>
                    <th><?= Yii::t('ContentRetentionModule.base', 'Content') ?></th>
                    <th><?= Yii::t('ContentRetentionModule.base', 'Created') ?></th>
                    <th><?= Yii::t('ContentRetentionModule.base', 'Outcome') ?></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($result['items'] as $row): ?>
                    <?php
                    /** @var Content $content */
                    $content = $row['content'];
                    $text = Html::encode(ContentLabel::text($content));
                    $url = ContentLabel::url($content);
                    ?>
                    <tr>
                        <td>
                            <?= $url !== null ? Html::a($text, $url) : $text ?>
                            <br><small class="text-body-secondary"><?= Html::encode(ContentLabel::where($content) ?? '') ?></small>
                        </td>
                        <td style="white-space: nowrap;"><?= Yii::$app->formatter->asDatetime($content->created_at) ?></td>
                        <td style="white-space: nowrap;">
                            <?php if ($row['veto'] === null): ?>
                                <span class="badge text-bg-warning"><?= Yii::t('ContentRetentionModule.base', 'To the trash') ?></span>
                            <?php else: ?>
                                <span class="badge text-bg-light"><?= Yii::t('ContentRetentionModule.base', 'Kept') ?></span>
                                <small><?= Html::encode(VetoChecker::label($row['veto'])) ?></small>
                            <?php endif ?>
                        </td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
        <?php endif ?>
    </div>
</div>
