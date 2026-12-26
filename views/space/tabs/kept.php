<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\services\ContentLabel;
use humhub\modules\space\models\Space;
use humhub\widgets\bootstrap\Link;
use humhub\widgets\GridView;
use yii\data\ActiveDataProvider;

/* @var $this View */
/* @var $space Space */
/* @var $keptParams array page and order of the list */
/* @var $kept ActiveDataProvider */

$fit = ['class' => 'cr-fit'];
?>
<p class="text-body-secondary">
    <?= Yii::t('ContentRetentionModule.base', 'Content you kept is never listed again, unless you allow it again.') ?>
</p>
<?= GridView::widget([
    'dataProvider' => $kept,
    'options' => ['class' => 'grid-view table-responsive'],
    'tableOptions' => ['class' => 'table table-hover'],
    'emptyText' => Yii::t('ContentRetentionModule.base', 'No content was kept.'),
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
            'attribute' => 'updated_by',
            'value' => static fn(RetentionItem $item) => $item->updatedBy?->displayName ?? '',
            'headerOptions' => $fit,
            'contentOptions' => $fit,
        ],
        [
            'attribute' => 'finished_at',
            'label' => Yii::t('ContentRetentionModule.base', 'Kept on'),
            'format' => 'date',
            'headerOptions' => $fit,
            'contentOptions' => $fit,
        ],
        [
            'format' => 'raw',
            'value' => static fn(RetentionItem $item) => Link::light(Yii::t('ContentRetentionModule.base', 'Allow again'))
                ->post($space->createUrl('/content-retention/space/allow', ['id' => $item->id] + $keptParams))
                ->confirm(null, Yii::t('ContentRetentionModule.base', 'Allow the rule to list this content again? It gets a new notice period first.'))
                ->sm(),
            'contentOptions' => $fit,
        ],
    ],
]) ?>
