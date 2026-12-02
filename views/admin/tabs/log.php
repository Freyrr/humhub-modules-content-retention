<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\services\VetoChecker;
use humhub\widgets\GridView;
use yii\data\ActiveDataProvider;

/* @var $this View */
/* @var $log ActiveDataProvider */
/* @var $logFilter array{status: string, reason: string} */

// Empty cells instead of "(not set)".
$formatter = clone Yii::$app->formatter;
$formatter->nullDisplay = '';
$nowrap = ['style' => 'width: 1%; white-space: nowrap;'];
?>
<p class="text-body-secondary">
    <?= Yii::t('ContentRetentionModule.base', 'Content that left the trash. The text of deleted content is not kept: only its type, the space and the size of its files.') ?>
</p>
<?php
// Filters: a plain GET form, applied as soon as a choice changes.
$statuses = array_intersect_key(RetentionItem::statusLabels(), array_flip(RetentionItem::LOG_STATUSES));
?>
<?= Html::beginForm(['index'], 'get', ['class' => 'd-flex flex-wrap align-items-center gap-2 mb-3', 'id' => 'content-retention-log-filter']) ?>
    <?= Html::hiddenInput('tab', 'log') ?>
    <div style="width: 18em;"><?= Html::dropDownList('lstatus', $logFilter['status'], $statuses, [
        'prompt' => Yii::t('ContentRetentionModule.base', 'All statuses'),
        'class' => 'form-select form-select-sm',
        'aria-label' => Yii::t('ContentRetentionModule.base', 'Status'),
    ]) ?></div>
    <div style="width: 14em;"><?= Html::dropDownList('lreason', $logFilter['reason'], RetentionItem::reasonLabels(), [
        'prompt' => Yii::t('ContentRetentionModule.base', 'All reasons'),
        'class' => 'form-select form-select-sm',
        'aria-label' => Yii::t('ContentRetentionModule.base', 'Reason'),
    ]) ?></div>
    <noscript><?= Html::submitButton(Yii::t('ContentRetentionModule.base', 'Filter'), ['class' => 'btn btn-light btn-sm']) ?></noscript>
    <?php if ($logFilter['status'] !== '' || $logFilter['reason'] !== ''): ?>
        <?= Html::a(Yii::t('ContentRetentionModule.base', 'Show all'), ['index', 'tab' => 'log'], ['class' => 'btn btn-link btn-sm']) ?>
    <?php endif; ?>
<?= Html::endForm() ?>
<?php $this->registerJs("$('#content-retention-log-filter').on('change', 'select', function () { this.form.submit(); });") ?>
<?= GridView::widget([
    'formatter' => $formatter,
    'dataProvider' => $log,
    'options' => ['class' => 'grid-view table-responsive'],
    'tableOptions' => ['class' => 'table table-hover'],
    'columns' => [
        [
            'attribute' => 'finished_at',
            'format' => 'datetime',
            'headerOptions' => $nowrap,
            'contentOptions' => $nowrap,
        ],
        [
            'attribute' => 'object_model',
            'value' => static fn(RetentionItem $item) => substr(strrchr('\\' . $item->object_model, '\\'), 1) . ' #' . $item->object_id,
            'contentOptions' => ['style' => 'max-width: 0; width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;'],
        ],
        [
            'attribute' => 'reason',
            'value' => static fn(RetentionItem $item) => RetentionItem::reasonLabels()[$item->reason] ?? $item->reason,
            'headerOptions' => $nowrap,
            'contentOptions' => $nowrap,
        ],
        [
            'attribute' => 'status',
            'value' => static fn(RetentionItem $item) => RetentionItem::statusLabels()[$item->status] ?? $item->status,
            'headerOptions' => $nowrap,
            'contentOptions' => $nowrap,
        ],
        [
            'attribute' => 'note',
            'value' => static fn(RetentionItem $item) => VetoChecker::label($item->note),
            'headerOptions' => $nowrap,
            'contentOptions' => $nowrap,
        ],
        [
            'attribute' => 'files_size',
            'format' => 'shortSize',
            'headerOptions' => $nowrap,
            'contentOptions' => $nowrap,
        ],
        [
            'attribute' => 'updated_by',
            'value' => static fn(RetentionItem $item) => $item->updatedBy?->displayName ?? '',
            'headerOptions' => $nowrap,
            'contentOptions' => $nowrap,
        ],
    ],
]) ?>
