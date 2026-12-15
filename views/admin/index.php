<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\contentRetention\assets\ContentRetentionAsset;
use humhub\modules\contentRetention\models\ConfigureForm;
use humhub\modules\contentRetention\services\Statistics;
use humhub\widgets\bootstrap\Tabs;
use yii\data\ActiveDataProvider;
use yii\data\ArrayDataProvider;

/* @var $this View */
/* @var $tab string */
/* @var $model ConfigureForm */
/* @var $spaces ArrayDataProvider */
/* @var $log ActiveDataProvider */
/* @var $logStatus string */
/* @var $statistics Statistics */
/* @var $runs ActiveDataProvider */

ContentRetentionAsset::register($this);
Yii::setAlias('@contentRetentionTabs', $this->context->module->getViewPath() . '/admin/tabs');
?>
<div class="panel panel-default content-retention">
    <div class="panel-heading">
        <?= Yii::t('ContentRetentionModule.base', '<strong>Content</strong> Retention') ?>
    </div>
    <div class="panel-body">
        <p class="text-body-secondary">
            <?= Yii::t('ContentRetentionModule.base', 'In each space that enables the module, old content is listed for the space administrators, who can keep what should stay. After the notice period it is checked again and deleted the normal way of HumHub. Here you set the mode, the defaults of the spaces and the limits they cannot go beyond. To apply one policy to every space, set the module to "Always activated" for spaces in Administration → Modules.') ?>
        </p>

        <?php foreach ($statistics->warnings() as $warning): ?>
            <div class="alert alert-warning"><?= Html::encode($warning) ?></div>
        <?php endforeach; ?>

        <?= Tabs::widget([
            'viewPath' => '@contentRetentionTabs',
            'items' => [
                [
                    'label' => Yii::t('ContentRetentionModule.base', 'Settings'),
                    'view' => 'settings',
                    'active' => $tab === 'settings',
                ],
                [
                    'label' => Yii::t('ContentRetentionModule.base', 'Spaces') . ' (' . $spaces->getTotalCount() . ')',
                    'view' => 'spaces',
                    'active' => $tab === 'spaces',
                ],
                [
                    'label' => Yii::t('ContentRetentionModule.base', 'Log'),
                    'view' => 'log',
                    'active' => $tab === 'log',
                ],
                [
                    'label' => Yii::t('ContentRetentionModule.base', 'Statistics'),
                    'view' => 'statistics',
                    'active' => $tab === 'statistics',
                ],
            ],
            'params' => [
                'model' => $model,
                'spaces' => $spaces,
                'log' => $log,
                'logStatus' => $logStatus,
                'statistics' => $statistics,
                'runs' => $runs,
            ],
        ]) ?>
    </div>
</div>
