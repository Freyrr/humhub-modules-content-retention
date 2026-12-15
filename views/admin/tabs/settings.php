<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\contentRetention\models\ConfigureForm;
use humhub\modules\contentRetention\Module;
use humhub\widgets\bootstrap\Button;
use humhub\widgets\bootstrap\Link;
use humhub\widgets\form\ActiveForm;

/* @var $this View */
/* @var $model ConfigureForm */

// A short number field with its unit, instead of a field as wide as the page.
$days = ['inputTemplate' => '<div class="input-group cr-days">{input}<span class="input-group-text">'
    . Yii::t('ContentRetentionModule.base', 'days') . '</span></div>'];
?>
<?php $form = ActiveForm::begin([
    'acknowledge' => true,
    'id' => 'content-retention-settings',
    'options' => [
        'data-templates' => ConfigureForm::summaryTemplates(),
        'data-defaults' => ConfigureForm::defaultValues(),
        'data-saved-mode' => Yii::$app->getModule('content-retention')->getMode(),
        'data-delete-mode' => Module::MODE_DELETE,
        'data-simulate-mode' => Module::MODE_SIMULATE,
        'data-created' => Module::AGE_CREATED,
        'data-confirm' => Yii::t('ContentRetentionModule.base', 'From now on listed content is deleted at the end of its notice period. Content listed until now gets a full notice period from today, and the space administrators are told again. Did you check the preview?'),
    ],
]) ?>
<?= $form->field($model, 'mode')->dropDownList(ConfigureForm::modeOptions()) ?>
<div class="alert alert-light border">
    <strong><?= Yii::t('ContentRetentionModule.base', 'In short:') ?></strong>
    <span id="content-retention-summary" aria-live="polite"><?= Html::encode($model->summary()) ?></span>
    <div class="mt-2">
        <?= Link::light(Yii::t('ContentRetentionModule.base', 'Preview: what the rule would do now'))->link(['preview'])->icon('eye')->sm() ?>
        <small class="text-body-secondary ms-2"><?= Yii::t('ContentRetentionModule.base', 'Changes nothing. On large platforms it can take a few seconds.') ?></small>
    </div>
</div>

<h4><?= Yii::t('ContentRetentionModule.base', 'Defaults of the spaces') ?></h4>
<?= $form->field($model, 'retentionDays', $days)->input('number', ['min' => Module::MIN_RETENTION_DAYS]) ?>
<?= $form->field($model, 'noticeDays', $days)->input('number', ['min' => Module::MIN_NOTICE_DAYS]) ?>
<?= $form->field($model, 'contentTypes')->checkboxList($model->contentTypeOptions(), ['class' => 'cr-types']) ?>

<h4><?= Yii::t('ContentRetentionModule.base', 'Limits for the spaces') ?></h4>
<?= $form->field($model, 'minRetentionDays', $days)->input('number', ['min' => Module::MIN_RETENTION_DAYS]) ?>
<?= $form->field($model, 'maxRetentionDays', $days)->input('number', ['min' => 0]) ?>
<?= $form->field($model, 'minNoticeDays', $days)->input('number', ['min' => Module::MIN_NOTICE_DAYS]) ?>

<h4><?= Yii::t('ContentRetentionModule.base', 'For every space') ?></h4>
<?= $form->field($model, 'ageBasis')->dropDownList(ConfigureForm::ageBasisOptions()) ?>
<?= $form->field($model, 'excludeArchived')->checkbox() ?>
<?= $form->field($model, 'protectedTopics')->textInput() ?>
<p class="text-body-secondary">
    <?= Yii::t('ContentRetentionModule.base', 'Pinned, reported and referenced content (linked elsewhere, or with files used elsewhere) is always kept too, without any setting.') ?>
</p>

<details class="mb-3">
    <summary><?= Yii::t('ContentRetentionModule.base', 'Advanced') ?></summary>
    <?= $form->field($model, 'maxPerRun')->input('number', ['min' => 1, 'max' => 10000, 'class' => 'form-control cr-days']) ?>
    <?= $form->field($model, 'logRetentionDays', $days)->input('number', ['min' => 1, 'max' => 3650]) ?>
</details>
<div class="alert alert-warning" id="content-retention-deletion-warning">
    <?= Yii::t('ContentRetentionModule.base', 'Deleted content can be recovered only with a recycle bin module, before it purges it, or from a backup. Without such a module HumHub purges deleted content at its next daily run.') ?>
</div>
<div class="d-flex flex-wrap align-items-center gap-2">
    <?= Button::save()->submit() ?>
    <?= Button::light(Yii::t('ContentRetentionModule.base', 'Default values'))
        ->id('content-retention-defaults')
        ->tooltip(Yii::t('ContentRetentionModule.base', 'Puts the default value back in every field. Nothing changes until you save.')) ?>
    <small class="text-body-secondary" id="content-retention-defaults-note" hidden>
        <?= Yii::t('ContentRetentionModule.base', 'Default values loaded: check them and press Save to apply them.') ?>
    </small>
</div>
<?php ActiveForm::end() ?>
