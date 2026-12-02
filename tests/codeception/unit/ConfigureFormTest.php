<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace contentRetention\unit;

use contentRetention\RetentionTestCase;
use humhub\modules\contentRetention\models\ConfigureForm;
use humhub\modules\contentRetention\models\ContentCheck;
use humhub\modules\contentRetention\Module;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;

/**
 * The settings form: defaults, validation, saving.
 */
class ConfigureFormTest extends RetentionTestCase
{
    public function testDefaultsAreSafe(): void
    {
        foreach (['mode', 'spaceScope', 'retentionDays', 'trashDays'] as $name) {
            $this->module()->settings->delete($name);
        }

        $form = new ConfigureForm($this->module());

        $this->assertSame(Module::MODE_SIMULATE, $form->mode);
        $this->assertSame(Module::SCOPE_NONE, $form->spaceScope);
        $this->assertSame(Module::AGE_ACTIVITY, $form->ageBasis);
        $this->assertSame([Post::class], $form->contentTypes);
        $this->assertFalse($form->includeProfiles);
        $this->assertTrue($form->excludeArchived);
        $this->assertSame(0, $form->trashDays);
        $this->assertFalse($this->module()->hasAgeScope());
    }

    /**
     * The "Default values" button puts back what the module uses when
     * nothing is saved: the two lists must not drift apart.
     */
    public function testDefaultValuesAreTheOnesOfAFreshInstall(): void
    {
        foreach (array_keys(ConfigureForm::defaultValues()) as $name) {
            $this->module()->settings->delete($name);
        }
        $form = new ConfigureForm($this->module());

        $this->assertEquals(ConfigureForm::defaultValues(), $form->getAttributes(array_keys(ConfigureForm::defaultValues())));
        $this->assertSame(array_keys(ConfigureForm::defaultValues()), array_keys(array_intersect_key($form->getAttributes(), ConfigureForm::defaultValues())), 'Every field has a default value.');
        $this->assertCount(count($form->attributes()), ConfigureForm::defaultValues());

        // Saved as they are, the default values are valid.
        $saved = new ConfigureForm($this->module());
        $saved->setAttributes(ConfigureForm::defaultValues());
        $this->assertTrue($saved->validate(), json_encode($saved->getErrors()));
    }

    public function testSelectedSpacesNeedAtLeastOneSpace(): void
    {
        $form = $this->form(['spaceScope' => Module::SCOPE_SELECTED, 'spaceGuids' => []]);

        $this->assertFalse($form->validate());
        $this->assertTrue($form->hasErrors('spaceGuids'));
    }

    public function testLimits(): void
    {
        $this->assertFalse($this->form(['retentionDays' => Module::MIN_RETENTION_DAYS - 1])->validate());
        $this->assertFalse($this->form(['quarantineDays' => Module::MIN_QUARANTINE_DAYS - 1])->validate());
        $this->assertFalse($this->form(['trashDays' => -1])->validate());
        $this->assertFalse($this->form(['maxPerRun' => 0])->validate());
        $this->assertFalse($this->form(['maxPerRun' => 10001])->validate());
        $this->assertFalse($this->form(['mode' => 'delete-everything'])->validate());
        $this->assertTrue($this->form([])->validate());
    }

    public function testStructuralTypesCannotBeChosen(): void
    {
        $form = $this->form(['contentTypes' => ['humhub\modules\wiki\models\WikiPage']]);

        $this->assertFalse($form->validate());
        $this->assertTrue($form->hasErrors('contentTypes'));
    }

    public function testSaveStoresTheSettingsAndChecksAgainWhatDependsOnThem(): void
    {
        $topic = (int)$this->oldPost('Protected')->content->id;
        $archived = (int)$this->oldPost('Archived')->content->id;
        $failed = (int)$this->oldPost('Failed')->content->id;
        $referenced = (int)$this->oldPost('Referenced')->content->id;
        ContentCheck::remember($topic, 'Protected topic', 30);
        ContentCheck::remember($archived, 'Archived', 30);
        ContentCheck::rememberError($failed, 'Broken', 30);
        ContentCheck::remember($referenced, 'Referenced in post', 30);
        $guid = Space::findOne(['id' => 2])->guid;

        $form = $this->form([
            'mode' => Module::MODE_PURGE,
            'retentionDays' => 400,
            'ageBasis' => Module::AGE_CREATED,
            'spaceScope' => Module::SCOPE_SELECTED,
            'spaceGuids' => [$guid],
            'includeProfiles' => '1',
            'excludeArchived' => '0',
            'protectedTopics' => ' Keep , Archive,, Keep ',
            'quarantineDays' => 60,
            'trashDays' => 14,
            'maxPerRun' => 500,
            'logRetentionDays' => 90,
        ]);
        $this->assertTrue($form->save());

        $module = $this->module();
        $this->assertSame(Module::MODE_PURGE, $module->getMode());
        $this->assertSame(400, $module->getRetentionDays());
        $this->assertSame(Module::AGE_CREATED, $module->getAgeBasis());
        $this->assertSame([$guid], $module->getSpaceGuids());
        $this->assertTrue($module->getIncludeProfiles());
        $this->assertFalse($module->getExcludeArchived());
        $this->assertSame(['Keep', 'Archive'], $module->getProtectedTopics());
        $this->assertSame(60, $module->getQuarantineDays());
        $this->assertSame(14, $module->getTrashDays());
        $this->assertSame(500, $module->getMaxPerRun());
        $this->assertSame(90, $module->getLogRetentionDays());
        // Topics and archived changed, errors are always tried again; a
        // reference does not depend on the settings.
        $this->assertSame([$referenced], array_map('intval', ContentCheck::find()->select('content_id')->column()));
    }

    public function testSavingUnrelatedSettingsKeepsTheChecks(): void
    {
        $id = (int)$this->oldPost()->content->id;
        ContentCheck::remember($id, 'Protected topic', 30);

        $form = new ConfigureForm($this->module());
        $form->logRetentionDays = 30;
        $this->assertTrue($form->save());

        $this->assertNotNull(ContentCheck::findOne(['content_id' => $id]));
    }

    public function testInvalidFormSavesNothing(): void
    {
        ContentCheck::remember((int)$this->oldPost()->content->id, 'Test', 30);

        $this->assertFalse($this->form(['retentionDays' => 1, 'mode' => Module::MODE_PURGE])->save());

        $this->assertSame(Module::MODE_MARK, $this->module()->getMode());
        $this->assertTrue(ContentCheck::find()->exists());
    }

    /**
     * The summary at the top of the form says what the settings do.
     */
    public function testSummarySaysWhatTheSettingsDo(): void
    {
        $summary = $this->form(['mode' => Module::MODE_SIMULATE, 'trashDays' => 0])->summary();
        $this->assertStringContainsString('Simulation', $summary);
        $this->assertStringContainsString('at its next daily run', $summary);

        $summary = $this->form(['mode' => Module::MODE_PURGE, 'retentionDays' => 400, 'quarantineDays' => 20, 'ageBasis' => Module::AGE_CREATED, 'trashDays' => 14])->summary();
        $this->assertStringContainsString('created more than 400 days ago', $summary);
        $this->assertStringContainsString('stays there 20 days and is then deleted', $summary);
        $this->assertStringContainsString('stays in the trash 14 days', $summary);

        $summary = $this->form(['mode' => Module::MODE_MARK, 'retentionDays' => 365, 'ageBasis' => Module::AGE_ACTIVITY])->summary();
        $this->assertStringContainsString('no activity for 365 days', $summary);
        $this->assertStringContainsString('nothing is deleted', $summary);
    }

    private function form(array $values): ConfigureForm
    {
        $form = new ConfigureForm($this->module());
        foreach ($values as $name => $value) {
            $form->$name = $value;
        }

        return $form;
    }
}
