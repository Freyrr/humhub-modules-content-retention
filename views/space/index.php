<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\contentRetention\assets\ContentRetentionAsset;
use humhub\modules\contentRetention\models\SpaceSettingsForm;
use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\services\ContentLabel;
use humhub\modules\contentRetention\services\Rule;
use humhub\modules\space\models\Space;
use humhub\widgets\bootstrap\Tabs;
use yii\data\ActiveDataProvider;

/* @var $this View */
/* @var $space Space */
/* @var $tab string */
/* @var $mode string */
/* @var $rule Rule */
/* @var $form SpaceSettingsForm */
/* @var $nextRun int */
/* @var $dueParams array */
/* @var $keptParams array */
/* @var $due ActiveDataProvider */
/* @var $kept ActiveDataProvider */

ContentRetentionAsset::register($this);
Yii::setAlias('@contentRetentionSpaceTabs', $this->context->module->getViewPath() . '/space/tabs');
$types = implode(', ', array_map([ContentLabel::class, 'typeName'], $rule->contentTypes));
$params = ['days' => $rule->retentionDays, 'notice' => $rule->noticeDays, 'types' => $types];
?>
<div class="panel panel-default content-retention">
    <div class="panel-heading">
        <?= Yii::t('ContentRetentionModule.base', '<strong>Content</strong> due for deletion') ?>
    </div>
    <div class="panel-body">
        <p class="text-body-secondary">
            <?php if ($rule->contentTypes === []): ?>
                <?= Yii::t('ContentRetentionModule.base', 'No content type is chosen: nothing is listed.') ?>
            <?php elseif ($rule->ageBasis === Module::AGE_CREATED): ?>
                <?= Yii::t('ContentRetentionModule.base', 'Content of this space ({types}) created more than {days} days ago is listed here. It stays visible, and is deleted {notice} days later unless you keep it.', $params) ?>
            <?php else: ?>
                <?= Yii::t('ContentRetentionModule.base', 'Content of this space ({types}) with no activity for {days} days is listed here. It stays visible, and is deleted {notice} days later unless you keep it.', $params) ?>
            <?php endif ?>
            <?= Yii::t('ContentRetentionModule.base', 'Before the deletion it is checked again: content that was edited, commented, liked, pinned or linked in the meantime is kept.') ?>
        </p>
        <?php if ($mode === Module::MODE_SIMULATE): ?>
            <div class="alert alert-info"><?= Yii::t('ContentRetentionModule.base', 'The administrators of the platform have not started the module yet: nothing is listed or deleted.') ?></div>
        <?php elseif ($mode === Module::MODE_LIST): ?>
            <div class="alert alert-info"><?= Yii::t('ContentRetentionModule.base', 'For now nothing is deleted: content is only listed.') ?></div>
        <?php endif ?>

        <?= Tabs::widget([
            'viewPath' => '@contentRetentionSpaceTabs',
            'items' => [
                [
                    'label' => Yii::t('ContentRetentionModule.base', 'Due for deletion') . ' (' . $due->getTotalCount() . ')',
                    'view' => 'due',
                    'active' => $tab === 'due',
                ],
                [
                    'label' => Yii::t('ContentRetentionModule.base', 'Kept by the space') . ' (' . $kept->getTotalCount() . ')',
                    'view' => 'kept',
                    'active' => $tab === 'kept',
                ],
                [
                    'label' => Yii::t('ContentRetentionModule.base', 'Settings'),
                    'view' => 'settings',
                    'active' => $tab === 'settings',
                ],
            ],
            'params' => [
                'space' => $space,
                'mode' => $mode,
                'form' => $form,
                'nextRun' => $nextRun,
                'dueParams' => $dueParams,
                'keptParams' => $keptParams,
                'due' => $due,
                'kept' => $kept,
            ],
        ]) ?>
    </div>
</div>
