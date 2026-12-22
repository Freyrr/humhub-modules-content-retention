<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\contentRetention\Module;
use humhub\modules\space\models\Space;
use humhub\widgets\GridView;
use yii\data\ArrayDataProvider;

/* @var $this View */
/* @var $spaces ArrayDataProvider */

$deletes = Yii::$app->getModule('content-retention')->getMode() === Module::MODE_DELETE;
$fit = ['class' => 'cr-fit'];
?>
<p class="text-body-secondary">
    <?= Yii::t('ContentRetentionModule.base', 'The spaces where the module is enabled, with their rule and their list. The content itself is shown to the administrators of each space, on the page of the module in the space.') ?>
</p>
<?= GridView::widget([
    'dataProvider' => $spaces,
    'options' => ['class' => 'grid-view table-responsive'],
    'tableOptions' => ['class' => 'table table-hover'],
    'emptyText' => Yii::t('ContentRetentionModule.base', 'No space uses the module yet. Space administrators enable it in the modules of their space; you can also set it to "Always activated" for spaces in Administration → Modules.'),
    'columns' => [
        [
            'label' => Yii::t('ContentRetentionModule.base', 'Space'),
            'format' => 'raw',
            'value' => static function (array $row) {
                /** @var Space $space */
                $space = $row['space'];

                return Html::a(Html::encode($space->getDisplayName()), $space->createUrl('/content-retention/space'));
            },
            'contentOptions' => ['class' => 'cr-wide'],
        ],
        [
            'label' => Yii::t('ContentRetentionModule.base', 'Age'),
            'value' => static fn(array $row) => Yii::t('ContentRetentionModule.base', '{days} days', ['days' => $row['retentionDays']]),
            'headerOptions' => $fit,
            'contentOptions' => $fit,
        ],
        [
            'label' => Yii::t('ContentRetentionModule.base', 'Notice'),
            'value' => static fn(array $row) => Yii::t('ContentRetentionModule.base', '{days} days', ['days' => $row['noticeDays']]),
            'headerOptions' => $fit,
            'contentOptions' => $fit,
        ],
        [
            'label' => Yii::t('ContentRetentionModule.base', 'Due for deletion'),
            'value' => static fn(array $row) => $row['due'] + $row['failed'],
            'headerOptions' => $fit,
            'contentOptions' => $fit,
        ],
        [
            'label' => Yii::t('ContentRetentionModule.base', 'Deletion failed'),
            'value' => static fn(array $row) => $row['failed'] ?: '',
            'headerOptions' => $fit,
            'contentOptions' => $fit,
        ],
        [
            'label' => Yii::t('ContentRetentionModule.base', 'Kept by the space'),
            'value' => static fn(array $row) => $row['kept'],
            'headerOptions' => $fit,
            'contentOptions' => $fit,
        ],
        [
            'label' => Yii::t('ContentRetentionModule.base', 'Next deletion'),
            // Nothing is deleted in the other modes.
            'visible' => $deletes,
            'format' => 'date',
            'value' => static fn(array $row) => $row['next'],
            'headerOptions' => $fit,
            'contentOptions' => $fit,
        ],
    ],
]) ?>
