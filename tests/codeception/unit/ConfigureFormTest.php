<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace contentRetention\unit;

use contentRetention\RetentionTestCase;
use humhub\modules\contentRetention\models\ConfigureForm;
use humhub\modules\contentRetention\models\SpaceSettingsForm;
use humhub\modules\contentRetention\models\ContentCheck;
use humhub\modules\contentRetention\Module;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;

/**
 * The settings forms: the global one of the system administrators and the
 * one of each space, within the global limits.
 */
class ConfigureFormTest extends RetentionTestCase
{
    public function testDefaultsAreSafe(): void
    {
        foreach (self::SETTINGS as $name) {
            $this->module()->settings->delete($name);
        }

        $form = new ConfigureForm($this->module());

        $this->assertSame(Module::MODE_SIMULATE, $form->mode);
        $this->assertSame(Module::AGE_ACTIVITY, $form->ageBasis);
        $this->assertSame([Post::class], $form->contentTypes);
        $this->assertTrue($form->excludeArchived);
        $this->assertSame(Module::DEFAULT_RETENTION_DAYS, $form->retentionDays);
        $this->assertSame(Module::DEFAULT_NOTICE_DAYS, $form->noticeDays);
        $this->assertGreaterThanOrEqual(Module::MIN_NOTICE_DAYS, $form->minNoticeDays);
    }

    /**
     * The "Default values" button puts back what the module uses when
     * nothing is saved: the two lists must not drift apart.
     */
    public function testDefaultValuesAreTheOnesOfAFreshInstall(): void
    {
        foreach (self::SETTINGS as $name) {
            $this->module()->settings->delete($name);
        }
        $form = new ConfigureForm($this->module());

        $this->assertEquals(ConfigureForm::defaultValues(), $form->getAttributes(array_keys(ConfigureForm::defaultValues())));
        $this->assertCount(count($form->attributes()), ConfigureForm::defaultValues(), 'Every field has a default value.');
        $this->assertEqualsCanonicalizing(self::SETTINGS, array_keys(ConfigureForm::defaultValues()), 'The tests reset every setting.');

        $saved = new ConfigureForm($this->module());
        $saved->setAttributes(ConfigureForm::defaultValues());
        $this->assertTrue($saved->validate(), json_encode($saved->getErrors()));
    }

    public function testLimits(): void
    {
        $this->assertFalse($this->form(['retentionDays' => Module::MIN_RETENTION_DAYS - 1])->validate());
        $this->assertFalse($this->form(['minNoticeDays' => Module::MIN_NOTICE_DAYS - 1])->validate());
        $this->assertFalse($this->form(['maxPerRun' => 0])->validate());
        $this->assertFalse($this->form(['maxPerRun' => 10001])->validate());
        $this->assertFalse($this->form(['mode' => 'delete-everything'])->validate());
        $this->assertTrue($this->form([])->validate());
    }

    public function testTheDefaultsMustBeWithinTheLimits(): void
    {
        $this->assertTrue($this->form(['minRetentionDays' => 100, 'retentionDays' => 100, 'maxRetentionDays' => 0])->validate());
        $this->assertTrue($this->form(['minRetentionDays' => 100, 'retentionDays' => 200, 'maxRetentionDays' => 200])->validate());

        $form = $this->form(['minRetentionDays' => 100, 'retentionDays' => 90]);
        $this->assertFalse($form->validate());
        $this->assertTrue($form->hasErrors('retentionDays'));

        $form = $this->form(['minRetentionDays' => 100, 'retentionDays' => 300, 'maxRetentionDays' => 200]);
        $this->assertFalse($form->validate());
        $this->assertTrue($form->hasErrors('retentionDays'));

        $form = $this->form(['minRetentionDays' => 100, 'retentionDays' => 100, 'maxRetentionDays' => 50]);
        $this->assertFalse($form->validate());
        $this->assertTrue($form->hasErrors('maxRetentionDays'));

        $form = $this->form(['minNoticeDays' => 20, 'noticeDays' => 10]);
        $this->assertFalse($form->validate());
        $this->assertTrue($form->hasErrors('noticeDays'));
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

        $form = $this->form([
            'mode' => Module::MODE_DELETE,
            'retentionDays' => 400,
            'minRetentionDays' => 200,
            'maxRetentionDays' => 1000,
            'noticeDays' => 45,
            'minNoticeDays' => 15,
            'ageBasis' => Module::AGE_CREATED,
            'excludeArchived' => '0',
            'protectedTopics' => ' Keep , Archive,, Keep ',
            'maxPerRun' => 500,
            'logRetentionDays' => 90,
        ]);
        $this->assertTrue($form->save(), json_encode($form->getErrors()));

        $module = $this->module();
        $this->assertSame(Module::MODE_DELETE, $module->getMode());
        $this->assertSame(400, $module->getRetentionDays());
        $this->assertSame(200, $module->getMinRetentionDays());
        $this->assertSame(1000, $module->getMaxRetentionDays());
        $this->assertSame(45, $module->getNoticeDays());
        $this->assertSame(15, $module->getMinNoticeDays());
        $this->assertSame(Module::AGE_CREATED, $module->getAgeBasis());
        $this->assertFalse($module->getExcludeArchived());
        $this->assertSame(['Keep', 'Archive'], $module->getProtectedTopics());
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

        $this->assertFalse($this->form(['retentionDays' => 1, 'mode' => Module::MODE_DELETE])->save());

        $this->assertSame(Module::MODE_LIST, $this->module()->getMode());
        $this->assertTrue(ContentCheck::find()->exists());
    }

    /**
     * The summary at the top of the form says what the settings do.
     */
    public function testSummarySaysWhatTheSettingsDo(): void
    {
        $summary = $this->form(['mode' => Module::MODE_SIMULATE])->summary();
        $this->assertStringContainsString('Simulation', $summary);

        $summary = $this->form(['mode' => Module::MODE_DELETE, 'retentionDays' => 400, 'noticeDays' => 20, 'ageBasis' => Module::AGE_CREATED,
            'minRetentionDays' => 100, 'maxRetentionDays' => 800, 'minNoticeDays' => 14])->summary();
        $this->assertStringContainsString('created more than 400 days ago', $summary);
        $this->assertStringContainsString('deleted 20 days later', $summary);
        $this->assertStringContainsString('from 100 to 800 days', $summary);
        $this->assertStringContainsString('at least 14 days', $summary);

        $summary = $this->form(['mode' => Module::MODE_LIST, 'retentionDays' => 365, 'ageBasis' => Module::AGE_ACTIVITY, 'maxRetentionDays' => 0])->summary();
        $this->assertStringContainsString('no activity for 365 days', $summary);
        $this->assertStringContainsString('nothing is deleted', $summary);
        $this->assertStringContainsString('an age of at least', $summary);
    }

    public function testSpaceFormUsesTheGlobalValuesUntilChanged(): void
    {
        $space = $this->space();
        $form = new SpaceSettingsForm($this->module(), $space);

        $this->assertFalse($form->isCustomized());
        $this->assertSame(365, $form->retentionDays);
        $this->assertSame(30, $form->noticeDays);
        $this->assertSame([Post::class], $form->contentTypes);

        $form->retentionDays = 500;
        $form->noticeDays = 40;
        $form->contentTypes = [];
        $this->assertTrue($form->save(), json_encode($form->getErrors()));

        $rule = $this->module()->getRule($space);
        $this->assertSame(500, $rule->retentionDays);
        $this->assertSame(40, $rule->noticeDays);
        $this->assertSame([], $rule->contentTypes);
        $this->assertTrue((new SpaceSettingsForm($this->module(), $space))->isCustomized());

        // Back to the global values, which it follows from now on.
        $form->reset();
        $this->module()->settings->set('retentionDays', 700);
        $this->assertFalse((new SpaceSettingsForm($this->module(), $space))->isCustomized());
        $this->assertSame(700, $this->module()->getRule($space)->retentionDays);
    }

    /** A space that changes one value still follows the platform for the others. */
    public function testSpaceStoresOnlyWhatDiffersFromThePlatform(): void
    {
        $space = $this->space();
        $form = new SpaceSettingsForm($this->module(), $space);
        $form->retentionDays = 500;
        $this->assertTrue($form->save(), json_encode($form->getErrors()));

        $this->module()->settings->set('noticeDays', 60);
        $this->module()->settings->set('contentTypes', Post::class . ',humhub\modules\some\models\Other');
        $rule = $this->module()->getRule($space);
        $this->assertSame([500, 60], [$rule->retentionDays, $rule->noticeDays]);
        $this->assertCount(2, $rule->contentTypes);

        // Back to the age of the platform: nothing of its own is left.
        $this->module()->settings->set('contentTypes', Post::class);
        $form = new SpaceSettingsForm($this->module(), $space);
        $form->retentionDays = 365;
        $this->assertTrue($form->save());
        $this->assertFalse((new SpaceSettingsForm($this->module(), $space))->isCustomized());
    }

    /** A space that chose so keeps its values, also those equal to the platform. */
    public function testSpaceCanAlwaysUseItsValues(): void
    {
        $space = $this->space();
        $platform = $this->module()->settings;
        $form = new SpaceSettingsForm($this->module(), $space);
        $this->assertFalse($form->alwaysOwn);
        $form->alwaysOwn = '1';
        $this->assertTrue($form->save(), json_encode($form->getErrors()));
        $this->assertTrue((new SpaceSettingsForm($this->module(), $space))->isCustomized());

        $platform->set('retentionDays', 200);
        $platform->set('noticeDays', 60);
        $platform->set('contentTypes', Post::class . ',humhub\\modules\\some\\models\\Other');
        $rule = $this->module()->getRule($space);
        $this->assertSame([365, 30, [Post::class]], [$rule->retentionDays, $rule->noticeDays, $rule->contentTypes]);
        // The limits still apply.
        $platform->set('maxRetentionDays', 300);
        $this->assertSame(300, $this->module()->getRule($space)->retentionDays);
        $platform->set('maxRetentionDays', 0);

        // Turned off: what equals the platform follows it again.
        $form = new SpaceSettingsForm($this->module(), $space);
        $this->assertTrue($form->alwaysOwn);
        $form->alwaysOwn = '0';
        $form->noticeDays = 60;
        $this->assertTrue($form->save());
        $platform->set('noticeDays', 70);
        $this->assertSame([365, 70], [$this->module()->getRule($space)->retentionDays, $this->module()->getRule($space)->noticeDays]);
        $this->assertFalse((new SpaceSettingsForm($this->module(), $space))->alwaysOwn);

        // Back to the platform: nothing is left.
        $form->alwaysOwn = '1';
        $form->save();
        $form->reset();
        $form = new SpaceSettingsForm($this->module(), $space);
        $this->assertFalse($form->alwaysOwn);
        $this->assertFalse($form->isCustomized());
    }

    /** Version 1.1.3 stored every value: the space goes on keeping them when it saves again. */
    public function testValuesStoredByAnEarlierVersionStay(): void
    {
        $space = $this->space();
        $settings = $this->module()->settings->contentContainer($space);
        foreach (['retentionDays' => 365, 'noticeDays' => 30, 'contentTypes' => Post::class] as $name => $value) {
            $settings->set($name, $value);
        }
        $form = new SpaceSettingsForm($this->module(), $space);
        $this->assertTrue($form->alwaysOwn);
        $this->assertTrue($form->save());
        $this->module()->settings->set('retentionDays', 200);
        $this->assertSame(365, $this->module()->getRule($space)->retentionDays);
    }

    public function testSpaceFormStaysWithinTheLimits(): void
    {
        $this->module()->settings->set('minRetentionDays', 180);
        $this->module()->settings->set('maxRetentionDays', 400);
        $this->module()->settings->set('minNoticeDays', 20);
        $form = new SpaceSettingsForm($this->module(), $this->space());

        foreach ([['retentionDays', 179], ['retentionDays', 401], ['noticeDays', 19]] as [$name, $value]) {
            $form->retentionDays = 365;
            $form->noticeDays = 30;
            $form->$name = $value;
            $this->assertFalse($form->validate(), "$name $value");
            $this->assertTrue($form->hasErrors($name));
        }

        // Only the types the system administrators allow.
        $form->retentionDays = 365;
        $form->noticeDays = 30;
        $form->contentTypes = ['humhub\modules\some\models\Other'];
        $this->assertFalse($form->validate());
        $this->assertTrue($form->hasErrors('contentTypes'));
        $this->assertSame([Post::class], array_keys($form->contentTypeOptions()));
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
