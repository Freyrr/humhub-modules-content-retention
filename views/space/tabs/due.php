<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\services\ContentLabel;
use humhub\modules\space\models\Space;
use humhub\widgets\bootstrap\Button;
use humhub\widgets\bootstrap\Link;
use humhub\widgets\GridView;
use yii\data\ActiveDataProvider;

/* @var $this View */
/* @var $space Space */
/* @var $mode string */
/* @var $nextRun int */
/* @var $dueParams array page and order of the list */
/* @var $due ActiveDataProvider */

$fit = ['class' => 'cr-fit'];
$label = static fn(RetentionItem $item) => ContentLabel::text($item->content, (string)$item->object_model, (int)$item->object_id);
?>
<?php if ($mode === Module::MODE_DELETE): ?>
    <p class="text-body-secondary">
        <?= Yii::t('ContentRetentionModule.base', 'Deletions run once a day; the next run is on {date}. Deleted content can be recovered only from a recycle bin, if the platform has one, or from a backup.', [
            'date' => Yii::$app->formatter->asDatetime($nextRun, 'medium'),
        ]) ?>
    </p>
<?php endif ?>
<?php if ($due->getCount() > 0): ?>
    <?php // The checkboxes of the list belong to this form by its id: the buttons of the rows send their own request. ?>
    <?= Html::beginForm($space->createUrl('/content-retention/space/keep-selected', $dueParams), 'post', [
        'id' => 'content-retention-keep',
        'class' => 'mb-2',
        'data-confirm-text' => Yii::t('ContentRetentionModule.base', 'Keep the selected content? It will not be listed again.'),
    ]) ?>
        <?= Button::primary(Html::encode(Yii::t('ContentRetentionModule.base', 'Keep selected')) . ' <span class="cr-count"></span>')->encodeLabel(false)->icon('check')->sm()->submit()->loader(false) ?>
    <?= Html::endForm() ?>
<?php endif ?>
<?= GridView::widget([
    'dataProvider' => $due,
    'options' => ['class' => 'grid-view table-responsive'],
    'tableOptions' => ['class' => 'table table-hover'],
    'emptyText' => Yii::t('ContentRetentionModule.base', 'No content is due for deletion.'),
    'columns' => [
        [
            'header' => Html::checkbox('', false, ['class' => 'form-check-input cr-all', 'aria-label' => Yii::t('ContentRetentionModule.base', 'Select all')]),
            'format' => 'raw',
            'value' => static fn(RetentionItem $item) => Html::checkbox('ids[]', false, [
                'value' => $item->id,
                'form' => 'content-retention-keep',
                'class' => 'form-check-input cr-one',
                'aria-label' => $label($item),
            ]),
            'headerOptions' => $fit,
            'contentOptions' => $fit,
        ],
        [
            'label' => Yii::t('ContentRetentionModule.base', 'Content'),
            'format' => 'raw',
            'value' => static function (RetentionItem $item) use ($label) {
                $text = Html::encode($label($item));
                $url = ContentLabel::url($item->content);

                return $url !== null ? Html::a($text, $url) : $text;
            },
            'contentOptions' => ['class' => 'cr-wide'],
        ],
        [
            'label' => Yii::t('ContentRetentionModule.base', 'Created'),
            'format' => 'date',
            'value' => static fn(RetentionItem $item) => $item->content?->created_at,
            'headerOptions' => $fit,
            'contentOptions' => $fit,
        ],
        [
            'attribute' => 'delete_after',
            'format' => 'date',
            'visible' => $mode === Module::MODE_DELETE,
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
            'format' => 'raw',
            'value' => static fn(RetentionItem $item) => Link::primary(Yii::t('ContentRetentionModule.base', 'Keep'))
                ->post($space->createUrl('/content-retention/space/keep', ['id' => $item->id] + $dueParams))
                ->confirm(null, Yii::t('ContentRetentionModule.base', 'Keep this content? It will not be listed again.'))
                ->icon('check')
                ->sm(),
            'contentOptions' => $fit,
        ],
    ],
]) ?>
