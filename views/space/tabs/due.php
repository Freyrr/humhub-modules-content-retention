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
use humhub\widgets\bootstrap\Link;
use humhub\widgets\GridView;
use yii\data\ActiveDataProvider;

/* @var $this View */
/* @var $space Space */
/* @var $mode string */
/* @var $nextRun int */
/* @var $due ActiveDataProvider */

$fit = ['class' => 'cr-fit'];
?>
<?php if ($mode === Module::MODE_DELETE): ?>
    <p class="text-body-secondary">
        <?= Yii::t('ContentRetentionModule.base', 'Deletions run once a day; the next run is on {date}. Deleted content can be recovered only from a recycle bin, if the platform has one, or from a backup.', [
            'date' => Yii::$app->formatter->asDatetime($nextRun, 'medium'),
        ]) ?>
    </p>
<?php endif ?>
<?= GridView::widget([
    'dataProvider' => $due,
    'options' => ['class' => 'grid-view table-responsive'],
    'tableOptions' => ['class' => 'table table-hover'],
    'emptyText' => Yii::t('ContentRetentionModule.base', 'No content is due for deletion.'),
    'columns' => [
        [
            'label' => Yii::t('ContentRetentionModule.base', 'Content'),
            'format' => 'raw',
            'value' => static function (RetentionItem $item) {
                $text = Html::encode(ContentLabel::text($item->content, (string)$item->object_model, (int)$item->object_id));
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
                ->post($space->createUrl('/content-retention/space/keep', ['id' => $item->id]))
                ->confirm(null, Yii::t('ContentRetentionModule.base', 'Keep this content? It will not be listed again.'))
                ->icon('check')
                ->sm(),
            'contentOptions' => $fit,
        ],
    ],
]) ?>
