<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\content\models\ContentContainer;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\services\ContentLabel;
use humhub\modules\contentRetention\services\VetoChecker;
use humhub\widgets\bootstrap\Link;
use humhub\widgets\GridView;
use yii\data\ActiveDataProvider;

/* @var $this View */
/* @var $log ActiveDataProvider */
/* @var $logStatus string */

// Empty cells instead of "(not set)".
$formatter = clone Yii::$app->formatter;
$formatter->nullDisplay = '';
$fit = ['class' => 'cr-fit'];
$statuses = array_intersect_key(RetentionItem::statusLabels(), array_flip(RetentionItem::LOG_STATUSES));
// The names of the spaces of the page, read once.
$containers = [];
foreach (ContentContainer::findAll(['id' => array_filter(array_map(static fn(RetentionItem $item) => $item->contentcontainer_id, $log->getModels()))]) as $container) {
    try {
        $containers[$container->id] = $container->getPolymorphicRelation()?->getDisplayName();
    } catch (Throwable) {
    }
}
?>
<p class="text-body-secondary">
    <?= Yii::t('ContentRetentionModule.base', 'What happened to the listed content. The text of the content is not kept: only its type, its space and the size of its files.') ?>
</p>
<?= Html::beginForm(['index'], 'get', ['class' => 'd-flex flex-wrap align-items-center gap-2 mb-3', 'id' => 'content-retention-log-filter']) ?>
    <?= Html::hiddenInput('tab', 'log') ?>
    <div class="cr-filter"><?= Html::dropDownList('lstatus', $logStatus, $statuses, [
        'prompt' => Yii::t('ContentRetentionModule.base', 'All statuses'),
        'class' => 'form-select form-select-sm',
        'aria-label' => Yii::t('ContentRetentionModule.base', 'Status'),
    ]) ?></div>
    <noscript><?= Html::submitButton(Yii::t('ContentRetentionModule.base', 'Filter'), ['class' => 'btn btn-light btn-sm']) ?></noscript>
    <?php if ($logStatus !== ''): ?>
        <?= Link::none(Yii::t('ContentRetentionModule.base', 'Show all'))->link(['index', 'tab' => 'log'])->sm() ?>
    <?php endif; ?>
<?= Html::endForm() ?>
<?= GridView::widget([
    'formatter' => $formatter,
    'dataProvider' => $log,
    'options' => ['class' => 'grid-view table-responsive'],
    'tableOptions' => ['class' => 'table table-hover'],
    'columns' => [
        [
            'attribute' => 'finished_at',
            'format' => 'datetime',
            'headerOptions' => $fit,
            'contentOptions' => $fit,
        ],
        [
            'attribute' => 'object_model',
            'value' => static fn(RetentionItem $item) => ContentLabel::typeName($item->object_model) . ' #' . $item->object_id,
            'headerOptions' => $fit,
            'contentOptions' => $fit,
        ],
        [
            'attribute' => 'contentcontainer_id',
            'value' => static fn(RetentionItem $item) => $containers[$item->contentcontainer_id] ?? '',
            'contentOptions' => ['class' => 'cr-fill'],
        ],
        [
            'attribute' => 'status',
            'value' => static fn(RetentionItem $item) => $statuses[$item->status] ?? $item->status,
            'headerOptions' => $fit,
            'contentOptions' => $fit,
        ],
        [
            'attribute' => 'note',
            'value' => static fn(RetentionItem $item) => VetoChecker::label($item->note),
            'headerOptions' => $fit,
            'contentOptions' => $fit,
        ],
        [
            'attribute' => 'files_size',
            'format' => ['shortSize', 1],
            'headerOptions' => $fit,
            'contentOptions' => $fit,
        ],
        [
            'attribute' => 'updated_by',
            'value' => static fn(RetentionItem $item) => $item->updatedBy?->displayName ?? '',
            'headerOptions' => $fit,
            'contentOptions' => $fit,
        ],
    ],
]) ?>
