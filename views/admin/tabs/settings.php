<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\contentRetention\models\ConfigureForm;
use humhub\modules\contentRetention\Module;
use humhub\modules\space\widgets\SpacePickerField;
use humhub\widgets\form\ActiveForm;

/* @var $this View */
/* @var $model ConfigureForm */

// A short number field with its unit, instead of a field as wide as the page.
$days = ['inputTemplate' => '<div class="input-group" style="max-width: 14em;">{input}<span class="input-group-text">'
    . Yii::t('ContentRetentionModule.base', 'days') . '</span></div>'];
?>
<?php $form = ActiveForm::begin(['acknowledge' => true, 'id' => 'content-retention-settings']) ?>
<?= $form->field($model, 'mode')->dropDownList(ConfigureForm::modeOptions()) ?>
<div class="alert alert-light border">
    <strong><?= Yii::t('ContentRetentionModule.base', 'In short:') ?></strong>
    <span id="content-retention-summary" aria-live="polite"><?= Html::encode($model->summary()) ?></span>
    <div class="mt-2">
        <?= Html::a(Yii::t('ContentRetentionModule.base', 'Preview: what the rule would do now'), ['preview'], ['class' => 'btn btn-light btn-sm']) ?>
        <small class="text-body-secondary ms-2"><?= Yii::t('ContentRetentionModule.base', 'Changes nothing. On large platforms it can take a few seconds.') ?></small>
    </div>
</div>

<h4><?= Yii::t('ContentRetentionModule.base', 'When') ?></h4>
<?= $form->field($model, 'retentionDays', $days)->input('number', ['min' => Module::MIN_RETENTION_DAYS]) ?>
<?= $form->field($model, 'ageBasis')->dropDownList(ConfigureForm::ageBasisOptions()) ?>
<?= $form->field($model, 'quarantineDays', $days)->input('number', ['min' => Module::MIN_QUARANTINE_DAYS]) ?>

<h4><?= Yii::t('ContentRetentionModule.base', 'Which content') ?></h4>
<?= $form->field($model, 'contentTypes')->checkboxList($model->contentTypeOptions(), ['style' => 'max-height: 16em; overflow-y: auto;']) ?>
<?= $form->field($model, 'spaceScope')->dropDownList(ConfigureForm::spaceScopeOptions()) ?>
<div id="content-retention-selected-spaces">
    <?= $form->field($model, 'spaceGuids')->widget(SpacePickerField::class, []) ?>
</div>
<?= $form->field($model, 'includeProfiles')->checkbox() ?>

<h4><?= Yii::t('ContentRetentionModule.base', 'Always kept') ?></h4>
<?= $form->field($model, 'excludedSpaceGuids')->widget(SpacePickerField::class, []) ?>
<?= $form->field($model, 'excludeArchived')->checkbox() ?>
<?= $form->field($model, 'protectedTopics')->textInput() ?>
<p class="text-body-secondary">
    <?= Yii::t('ContentRetentionModule.base', 'Pinned, reported and referenced content (linked or mentioned elsewhere, or with files used elsewhere) is always kept too, without any setting.') ?>
</p>

<h4><?= Yii::t('ContentRetentionModule.base', 'Content deleted by users') ?></h4>
<?= $form->field($model, 'trashDays', $days)->input('number', ['min' => 0]) ?>

<div class="mb-3">
    <a class="text-decoration-none" data-bs-toggle="collapse" href="#content-retention-advanced" role="button" aria-expanded="false" aria-controls="content-retention-advanced">
        <i class="fa fa-chevron-down"></i> <?= Yii::t('ContentRetentionModule.base', 'Advanced') ?>
    </a>
    <div class="collapse" id="content-retention-advanced">
        <?= $form->field($model, 'maxPerRun')->input('number', ['min' => 1, 'max' => 10000, 'style' => 'max-width: 14em;']) ?>
        <?= $form->field($model, 'logRetentionDays', $days)->input('number', ['min' => 1, 'max' => 3650]) ?>
    </div>
</div>
<div class="alert alert-warning" id="content-retention-deletion-warning">
    <?= Yii::t('ContentRetentionModule.base', 'Content deleted by HumHub cannot be recovered except from a backup. Disabling the module empties its trash: old content is put back as it was, content deleted by users is handed to HumHub, which deletes it at its next daily run.') ?>
</div>
<div class="d-flex flex-wrap align-items-center gap-2">
    <?= Html::saveButton() ?>
    <?= Html::button(Yii::t('ContentRetentionModule.base', 'Default values'), [
        'class' => 'btn btn-light',
        'id' => 'content-retention-defaults',
        'title' => Yii::t('ContentRetentionModule.base', 'Puts the default value back in every field. Nothing changes until you save.'),
    ]) ?>
    <small class="text-body-secondary" id="content-retention-defaults-note" style="display: none;">
        <?= Yii::t('ContentRetentionModule.base', 'Default values loaded: check them and press Save to apply them.') ?>
    </small>
</div>
<?php ActiveForm::end() ?>
<?php
// Show only what applies to the current choices: the selected spaces only for
// "Selected spaces", the deletion warning only when something can be deleted.
// Switching to the mode that deletes asks for a confirmation.
$selected = json_encode(Module::SCOPE_SELECTED);
$simulate = json_encode(Module::MODE_SIMULATE);
$purge = json_encode(Module::MODE_PURGE);
$savedMode = json_encode((string)Yii::$app->getModule('content-retention')->getMode());
$confirm = json_encode(Yii::t('ContentRetentionModule.base', 'From now on old content will be deleted by HumHub after its days in the trash, and can then only be recovered from a backup. Did you check the preview?'));
$templates = json_encode(ConfigureForm::summaryTemplates());
$defaults = json_encode(ConfigureForm::defaultValues());
$created = json_encode(Module::AGE_CREATED);
$this->registerJs(<<<JS
(function () {
    var form = $('#content-retention-settings');
    var templates = $templates;
    var defaults = $defaults;
    function value(name) {
        return form.find('[name="ConfigureForm[' + name + ']"]').val();
    }
    function days(name) {
        return String(Math.max(0, parseInt(value(name), 10) || 0));
    }
    // The summary follows the fields, before they are saved.
    function summary() {
        var mode = value('mode');
        var old = mode === $simulate ? templates[mode]
            : templates[mode + '-' + (value('ageBasis') === $created ? 'created' : 'activity')];
        var text = (old || '') + ' ' + templates[days('trashDays') !== '0' ? 'deleted-kept' : 'deleted-purged'];
        $('#content-retention-summary').text(text
            .split('{days}').join(days('retentionDays'))
            .split('{trashDays}').join(days('quarantineDays'))
            .split('{deletedDays}').join(days('trashDays')));
    }
    // HumHub's own confirmation dialog; the form is sent again once confirmed.
    var confirmed = false;
    form.on('beforeSubmit', function () {
        if (confirmed || value('mode') !== $purge || $savedMode === $purge) {
            return true;
        }
        var ask = window.humhub && humhub.require ? humhub.require('ui.modal').confirm({body: $confirm})
            : Promise.resolve(window.confirm($confirm));
        ask.then(function (yes) {
            if (yes) {
                confirmed = true;
                form.submit();
            }
        });
        return false;
    });
    function update() {
        $('#content-retention-selected-spaces').toggle(form.find('[name="ConfigureForm[spaceScope]"]').val() === $selected);
        var simulate = form.find('[name="ConfigureForm[mode]"]').val() === $simulate;
        var trash = parseInt(form.find('[name="ConfigureForm[trashDays]"]').val(), 10) > 0;
        $('#content-retention-deletion-warning').toggle(!simulate || trash);
        summary();
    }
    form.on('change input', 'select, input', function () {
        update();
        // The values are no longer the default ones.
        $('#content-retention-defaults-note').hide();
    });
    // Default values: put in the form only, applied when saved.
    $('#content-retention-defaults').on('click', function () {
        $.each(defaults, function (name, value) {
            var many = form.find('[name="ConfigureForm[' + name + '][]"]');
            if (many.is(':checkbox')) {
                many.each(function () { this.checked = value.indexOf(this.value) !== -1; });
                return;
            }
            if (many.is('select')) {
                many.val(value).trigger('change');
                return;
            }
            var field = form.find('[name="ConfigureForm[' + name + ']"]').not('[type=hidden]');
            if (field.is(':checkbox')) {
                field.prop('checked', !!value);
            } else {
                field.val(value === false ? '' : value);
            }
        });
        update();
        $('#content-retention-defaults-note').show();
    });
    update();
})();
JS);
?>
