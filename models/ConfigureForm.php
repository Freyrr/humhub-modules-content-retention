<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\models;

use humhub\modules\content\models\ContentType;
use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\services\VetoChecker;
use Throwable;
use Yii;
use yii\base\Model;

/**
 * Settings form of the admin page.
 */
class ConfigureForm extends Model
{
    public $mode;
    public $retentionDays;
    public $ageBasis;
    public $contentTypes;
    public $spaceScope;
    public $spaceGuids;
    public $excludedSpaceGuids;
    public $includeProfiles;
    public $excludeArchived;
    public $protectedTopics;
    public $quarantineDays;
    public $trashDays;
    public $maxPerRun;
    public $logRetentionDays;

    private Module $module;

    public function __construct(Module $module, $config = [])
    {
        $this->module = $module;
        parent::__construct($config);
    }

    public function init()
    {
        parent::init();
        $this->mode = $this->module->getMode();
        $this->retentionDays = $this->module->getRetentionDays();
        $this->ageBasis = $this->module->getAgeBasis();
        $this->contentTypes = $this->module->getContentTypes();
        $this->spaceScope = $this->module->getSpaceScope();
        $this->spaceGuids = $this->module->getSpaceGuids();
        $this->excludedSpaceGuids = $this->module->getExcludedSpaceGuids();
        $this->includeProfiles = $this->module->getIncludeProfiles();
        $this->excludeArchived = $this->module->getExcludeArchived();
        $this->protectedTopics = implode(', ', $this->module->getProtectedTopics());
        $this->quarantineDays = $this->module->getQuarantineDays();
        $this->trashDays = $this->module->getTrashDays();
        $this->maxPerRun = $this->module->getMaxPerRun();
        $this->logRetentionDays = $this->module->getLogRetentionDays();
    }

    public function rules()
    {
        $listFilter = static fn($value) => is_array($value) ? array_values(array_filter($value, 'is_string')) : [];

        return [
            [['mode', 'retentionDays', 'ageBasis', 'spaceScope', 'quarantineDays', 'trashDays', 'maxPerRun', 'logRetentionDays'], 'required'],
            ['mode', 'in', 'range' => array_keys(self::modeOptions())],
            ['ageBasis', 'in', 'range' => array_keys(self::ageBasisOptions())],
            ['spaceScope', 'in', 'range' => array_keys(self::spaceScopeOptions())],
            ['retentionDays', 'integer', 'min' => Module::MIN_RETENTION_DAYS, 'max' => 36500],
            ['quarantineDays', 'integer', 'min' => Module::MIN_QUARANTINE_DAYS, 'max' => 3650],
            ['trashDays', 'integer', 'min' => 0, 'max' => 3650],
            ['maxPerRun', 'integer', 'min' => 1, 'max' => 10000],
            ['logRetentionDays', 'integer', 'min' => 1, 'max' => 3650],
            [['includeProfiles', 'excludeArchived'], 'boolean'],
            [['contentTypes', 'spaceGuids', 'excludedSpaceGuids'], 'filter', 'filter' => $listFilter],
            ['contentTypes', 'each', 'rule' => ['in', 'range' => array_keys($this->contentTypeOptions())]],
            ['protectedTopics', 'string', 'max' => 1000],
            ['spaceGuids', 'required', 'when' => fn() => $this->spaceScope === Module::SCOPE_SELECTED,
                'message' => Yii::t('ContentRetentionModule.base', 'Select at least one space.')],
        ];
    }

    public function attributeLabels()
    {
        return [
            'mode' => Yii::t('ContentRetentionModule.base', 'Mode'),
            'retentionDays' => Yii::t('ContentRetentionModule.base', 'Move content to the trash after'),
            'ageBasis' => Yii::t('ContentRetentionModule.base', 'Count the days from'),
            'contentTypes' => Yii::t('ContentRetentionModule.base', 'Content types'),
            'spaceScope' => Yii::t('ContentRetentionModule.base', 'Spaces'),
            'spaceGuids' => Yii::t('ContentRetentionModule.base', 'Selected spaces'),
            'excludedSpaceGuids' => Yii::t('ContentRetentionModule.base', 'Spaces never touched'),
            'includeProfiles' => Yii::t('ContentRetentionModule.base', 'Also content of user profiles'),
            'excludeArchived' => Yii::t('ContentRetentionModule.base', 'Keep archived content'),
            'protectedTopics' => Yii::t('ContentRetentionModule.base', 'Topics that protect content'),
            'quarantineDays' => Yii::t('ContentRetentionModule.base', 'Old content stays in the trash for'),
            'trashDays' => Yii::t('ContentRetentionModule.base', 'Content deleted by users stays in the trash for'),
            'maxPerRun' => Yii::t('ContentRetentionModule.base', 'Most content handled per daily run'),
            'logRetentionDays' => Yii::t('ContentRetentionModule.base', 'Keep log entries for'),
        ];
    }

    public function attributeHints()
    {
        return [
            'mode' => Yii::t('ContentRetentionModule.base', 'Start with the simulation and check the preview. With "Move to the trash only" content is hidden but never deleted automatically.'),
            'retentionDays' => Yii::t('ContentRetentionModule.base', 'At least {days} days.', ['days' => Module::MIN_RETENTION_DAYS]),
            'ageBasis' => Yii::t('ContentRetentionModule.base', 'The last activity is the most recent of creation, edit and comments.'),
            'contentTypes' => Yii::t('ContentRetentionModule.base', 'Folders, galleries, pages and wiki pages hold other content and can never be selected.'),
            'excludedSpaceGuids' => Yii::t('ContentRetentionModule.base', 'Applies also when all spaces are selected.'),
            'protectedTopics' => Yii::t('ContentRetentionModule.base', 'Comma-separated topic names. Content with one of these topics is never moved to the trash.'),
            'quarantineDays' => Yii::t('ContentRetentionModule.base', 'At least {days} days. Content in the trash is hidden and can be restored from the Trash tab.', ['days' => Module::MIN_QUARANTINE_DAYS]),
            'trashDays' => Yii::t('ContentRetentionModule.base', '0 keeps the behaviour of HumHub: content deleted by users is deleted for good at the next daily run of HumHub. With more days, it can be restored from the Trash tab until then. Applies to every content type and space.'),
            'logRetentionDays' => Yii::t('ContentRetentionModule.base', 'Entries of restored, kept and deleted content older than this are deleted automatically every day.'),
        ];
    }

    /**
     * The value of every field when nothing is saved: what the "Default
     * values" button puts back in the form (applied only when saved).
     *
     * @return array<string, mixed>
     */
    public static function defaultValues(): array
    {
        return [
            'mode' => Module::MODE_SIMULATE,
            'retentionDays' => Module::DEFAULT_RETENTION_DAYS,
            'ageBasis' => Module::AGE_ACTIVITY,
            'contentTypes' => Module::DEFAULT_CONTENT_TYPES,
            'spaceScope' => Module::SCOPE_NONE,
            'spaceGuids' => [],
            'excludedSpaceGuids' => [],
            'includeProfiles' => false,
            'excludeArchived' => true,
            'protectedTopics' => '',
            'quarantineDays' => Module::DEFAULT_QUARANTINE_DAYS,
            'trashDays' => Module::DEFAULT_TRASH_DAYS,
            'maxPerRun' => Module::DEFAULT_MAX_PER_RUN,
            'logRetentionDays' => Module::DEFAULT_LOG_RETENTION_DAYS,
        ];
    }

    /**
     * What the settings do, in one or two sentences, for the top of the form.
     */
    public function summary(): string
    {
        $templates = self::summaryTemplates();
        $old = match ($this->mode) {
            Module::MODE_MARK, Module::MODE_PURGE => $templates[$this->mode . '-' . ($this->ageBasis === Module::AGE_CREATED ? 'created' : 'activity')],
            default => $templates[Module::MODE_SIMULATE],
        };
        $deleted = (int)$this->trashDays > 0 ? $templates['deleted-kept'] : $templates['deleted-purged'];

        return strtr($old . ' ' . $deleted, [
            '{days}' => (string)(int)$this->retentionDays,
            '{trashDays}' => (string)(int)$this->quarantineDays,
            '{deletedDays}' => (string)(int)$this->trashDays,
        ]);
    }

    /**
     * The sentences of the summary, translated, with their placeholders
     * ({days}, {trashDays}, {deletedDays}) still in them: the settings page
     * fills them in again while the administrator changes the fields.
     *
     * @return array<string, string>
     */
    public static function summaryTemplates(): array
    {
        // No parameters: Yii returns the translation with the placeholders.
        return [
            Module::MODE_SIMULATE => Yii::t('ContentRetentionModule.base', 'Simulation: old content is not touched. The preview shows what the rule would do.'),
            Module::MODE_MARK . '-created' => Yii::t('ContentRetentionModule.base', 'Content created more than {days} days ago goes to the trash and stays there until it is restored: nothing is deleted.'),
            Module::MODE_MARK . '-activity' => Yii::t('ContentRetentionModule.base', 'Content with no activity for {days} days goes to the trash and stays there until it is restored: nothing is deleted.'),
            Module::MODE_PURGE . '-created' => Yii::t('ContentRetentionModule.base', 'Content created more than {days} days ago goes to the trash, stays there {trashDays} days and is then deleted by HumHub.'),
            Module::MODE_PURGE . '-activity' => Yii::t('ContentRetentionModule.base', 'Content with no activity for {days} days goes to the trash, stays there {trashDays} days and is then deleted by HumHub.'),
            'deleted-kept' => Yii::t('ContentRetentionModule.base', 'Content deleted by users stays in the trash {deletedDays} days before HumHub deletes it.'),
            'deleted-purged' => Yii::t('ContentRetentionModule.base', 'Content deleted by users is deleted by HumHub at its next daily run, as usual.'),
        ];
    }

    public static function modeOptions(): array
    {
        return [
            Module::MODE_SIMULATE => Yii::t('ContentRetentionModule.base', 'Simulation (change nothing)'),
            Module::MODE_MARK => Yii::t('ContentRetentionModule.base', 'Move to the trash only (never delete)'),
            Module::MODE_PURGE => Yii::t('ContentRetentionModule.base', 'Move to the trash and delete after the waiting period'),
        ];
    }

    public static function ageBasisOptions(): array
    {
        return [
            Module::AGE_ACTIVITY => Yii::t('ContentRetentionModule.base', 'The last activity'),
            Module::AGE_CREATED => Yii::t('ContentRetentionModule.base', 'The creation'),
        ];
    }

    public static function spaceScopeOptions(): array
    {
        return [
            Module::SCOPE_NONE => Yii::t('ContentRetentionModule.base', 'None'),
            Module::SCOPE_SELECTED => Yii::t('ContentRetentionModule.base', 'Selected spaces'),
            Module::SCOPE_ALL => Yii::t('ContentRetentionModule.base', 'All spaces'),
        ];
    }

    /**
     * Content types present in the database, structural types excluded.
     *
     * @return array<string, string> class => name
     */
    public function contentTypeOptions(): array
    {
        $options = [];
        try {
            $types = ContentType::getContentTypes();
        } catch (Throwable $e) {
            Yii::error($e, 'content-retention');
            $types = [];
        }
        foreach ($types as $type) {
            if (in_array($type->typeClass, $this->module->structuralContentTypes, true)) {
                continue;
            }
            try {
                $options[$type->typeClass] = $type->getContentName();
            } catch (Throwable) {
                $options[$type->typeClass] = $type->typeClass;
            }
        }
        // Keep the configured types selectable, even with no content yet.
        foreach ($this->module->getContentTypes() as $class) {
            $options[$class] ??= $class;
        }

        return $options;
    }

    public function save(): bool
    {
        if (!$this->validate()) {
            return false;
        }
        $before = [
            'Content type not selected' => $this->module->getContentTypes(),
            'Archived' => $this->module->getExcludeArchived(),
            'Protected topic' => $this->module->getProtectedTopics(),
        ];
        $settings = $this->module->settings;
        $settings->set('mode', $this->mode);
        $settings->set('retentionDays', (int)$this->retentionDays);
        $settings->set('ageBasis', $this->ageBasis);
        $settings->set('contentTypes', implode(',', (array)$this->contentTypes));
        $settings->set('spaceScope', $this->spaceScope);
        $settings->set('spaceGuids', implode(',', (array)$this->spaceGuids));
        $settings->set('excludedSpaceGuids', implode(',', (array)$this->excludedSpaceGuids));
        $settings->set('includeProfiles', (bool)$this->includeProfiles ? 1 : 0);
        $settings->set('excludeArchived', (bool)$this->excludeArchived ? 1 : 0);
        $settings->set('protectedTopics', implode(',', Module::splitList((string)$this->protectedTopics)));
        $settings->set('quarantineDays', (int)$this->quarantineDays);
        $settings->set('trashDays', (int)$this->trashDays);
        $settings->set('maxPerRun', (int)$this->maxPerRun);
        $settings->set('logRetentionDays', (int)$this->logRetentionDays);

        // Content kept for a reason that depends on a changed setting is
        // checked again, and so is content whose check failed (the error may
        // be gone). The other reasons do not depend on the settings.
        $after = [
            'Content type not selected' => $this->module->getContentTypes(),
            'Archived' => $this->module->getExcludeArchived(),
            'Protected topic' => $this->module->getProtectedTopics(),
        ];
        $reasons = array_keys(array_filter($before, static fn($value, $reason) => $value != $after[$reason], ARRAY_FILTER_USE_BOTH));
        ContentCheck::deleteAll(['OR', ['veto' => $reasons], ['like', 'veto', VetoChecker::CHECK_FAILED . '%', false]]);

        // Warning level: HumHub keeps warnings and errors in its log, and a
        // change of the retention rules must stay traceable.
        Yii::warning(sprintf(
            'Content retention settings changed by user %s: %s',
            Yii::$app->has('user') ? (string)Yii::$app->user->id : 'console',
            json_encode($this->getAttributes()),
        ), 'content-retention');

        return true;
    }
}
