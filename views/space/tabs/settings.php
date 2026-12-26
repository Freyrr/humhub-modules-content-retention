<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\modules\contentRetention\models\SpaceSettingsForm;
use humhub\modules\space\models\Space;
use humhub\widgets\bootstrap\Button;
use humhub\widgets\bootstrap\Link;
use humhub\widgets\form\ActiveForm;

/* @var $this View */
/* @var $space Space */
/* @var $form SpaceSettingsForm */

$days = ['inputTemplate' => '<div class="input-group cr-days">{input}<span class="input-group-text">'
    . Yii::t('ContentRetentionModule.base', 'days') . '</span></div>'];
?>
<p class="text-body-secondary">
    <?= $form->isCustomized()
        ? Yii::t('ContentRetentionModule.base', 'This space uses its own values. Changes apply from the next daily run; content already listed keeps its date.')
        : Yii::t('ContentRetentionModule.base', 'This space uses the values of the administrators of the platform. Changes apply from the next daily run; content already listed keeps its date.') ?>
    <?= Yii::t('ContentRetentionModule.base', 'A value equal to the one of the platform follows it when it changes.') ?>
</p>
<?php $activeForm = ActiveForm::begin(['id' => 'content-retention-space-settings', 'action' => $space->createUrl('/content-retention/space/settings'), 'acknowledge' => true]) ?>
<?= $activeForm->field($form, 'retentionDays', $days)->input('number') ?>
<?= $activeForm->field($form, 'noticeDays', $days)->input('number') ?>
<?= $activeForm->field($form, 'contentTypes')->checkboxList($form->contentTypeOptions(), ['class' => 'cr-types']) ?>
<div class="d-flex flex-wrap align-items-center gap-2">
    <?= Button::save()->submit() ?>
    <?php if ($form->isCustomized()): ?>
        <?= Link::light(Yii::t('ContentRetentionModule.base', 'Use the values of the platform'))
            ->post($space->createUrl('/content-retention/space/reset'))
            ->confirm(null, Yii::t('ContentRetentionModule.base', 'Use the values of the administrators of the platform from now on?')) ?>
    <?php endif ?>
</div>
<?php ActiveForm::end() ?>
