<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\contentRetention\models\ConfigureForm;
use humhub\modules\contentRetention\services\Statistics;
use humhub\widgets\bootstrap\Tabs;
use yii\data\ActiveDataProvider;

/* @var $this View */
/* @var $tab string */
/* @var $model ConfigureForm */
/* @var $quarantine ActiveDataProvider */
/* @var $log ActiveDataProvider */
/* @var $logFilter array{status: string, reason: string} */
/* @var $statistics Statistics */
/* @var $runs ActiveDataProvider */

Yii::setAlias('@contentRetentionTabs', $this->context->module->getViewPath() . '/admin/tabs');
?>
<div class="panel panel-default">
    <div class="panel-heading">
        <strong>Content Retention</strong>
    </div>
    <div class="panel-body">
        <?php
        // Each step names, in bold italics, the setting below that controls it.
        $setting = static fn(string $attribute) => '<strong><em>' . Html::encode($model->getAttributeLabel($attribute)) . '</em></strong>';
        $section = static fn(string $title) => '<strong><em>' . Html::encode($title) . '</em></strong>';
        ?>
        <div class="text-body-secondary">
            <p class="mb-1"><?= Yii::t('ContentRetentionModule.base', 'The module works in steps. Each step is controlled by the settings below, named in bold italics:') ?></p>
            <ol class="mb-2">
                <li><?= Yii::t('ContentRetentionModule.base', 'Every day it looks for old content: content older than the days set in {retentionDays}, counted from the date chosen in {ageBasis}, among the content chosen in {which}. Content covered by {kept} is left alone.', [
                    'retentionDays' => $setting('retentionDays'),
                    'ageBasis' => $setting('ageBasis'),
                    'which' => $section(Yii::t('ContentRetentionModule.base', 'Which content')),
                    'kept' => $section(Yii::t('ContentRetentionModule.base', 'Always kept')),
                ]) ?></li>
                <li><?= Yii::t('ContentRetentionModule.base', 'The content found is moved to the trash of the module: it disappears from HumHub at once and can be restored from the Trash tab. It stays there for the days set in {quarantineDays}.', [
                    'quarantineDays' => $setting('quarantineDays'),
                ]) ?></li>
                <li><?= Yii::t('ContentRetentionModule.base', 'Then it is checked again: content referenced, pinned or commented in the meantime is put back, the rest is handed to HumHub for deletion.') ?></li>
                <li><?= Yii::t('ContentRetentionModule.base', 'HumHub deletes it for good at its next daily run, with its comments, likes and files.') ?></li>
            </ol>
            <p class="mb-1"><?= Yii::t('ContentRetentionModule.base', 'How far the module goes depends on {mode}: the simulation only shows what would happen, "Move to the trash only" stops at step 2, only the third mode deletes.', [
                'mode' => $setting('mode'),
            ]) ?></p>
            <p><?= Yii::t('ContentRetentionModule.base', 'Content deleted by users can go to the same trash, for the days set in {trashDays}; with 0 HumHub deletes it at its next daily run, as usual.', [
                'trashDays' => $setting('trashDays'),
            ]) ?></p>
        </div>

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
                    'label' => Yii::t('ContentRetentionModule.base', 'Trash') . ' (' . $quarantine->getTotalCount() . ')',
                    'view' => 'quarantine',
                    'active' => $tab === 'quarantine',
                    'linkOptions' => ['id' => 'content-retention-tab-quarantine'],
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
                'quarantine' => $quarantine,
                'log' => $log,
                'logFilter' => $logFilter,
                'statistics' => $statistics,
                'runs' => $runs,
            ],
        ]) ?>
    </div>
</div>
