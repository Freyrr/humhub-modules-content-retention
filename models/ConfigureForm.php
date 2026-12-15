<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\models;

use humhub\modules\content\models\ContentType;
use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\services\ContentLabel;
use humhub\modules\contentRetention\services\RetentionService;
use humhub\modules\contentRetention\services\VetoChecker;
use Throwable;
use Yii;
use yii\base\Model;

/**
 * Global settings of the system administrators: the mode, the defaults of
 * the spaces and the limits they cannot go beyond, and the checks.
 */
class ConfigureForm extends Model
{
    public $mode;
    public $retentionDays;
    public $minRetentionDays;
    public $maxRetentionDays;
    public $noticeDays;
    public $minNoticeDays;
    public $ageBasis;
    public $contentTypes;
    public $excludeArchived;
    public $protectedTopics;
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
        $this->minRetentionDays = $this->module->getMinRetentionDays();
        $this->maxRetentionDays = $this->module->getMaxRetentionDays();
        $this->noticeDays = $this->module->getNoticeDays();
        $this->minNoticeDays = $this->module->getMinNoticeDays();
        $this->ageBasis = $this->module->getAgeBasis();
        $this->contentTypes = $this->module->getContentTypes();
        $this->excludeArchived = $this->module->getExcludeArchived();
        $this->protectedTopics = implode(', ', $this->module->getProtectedTopics());
        $this->maxPerRun = $this->module->getMaxPerRun();
        $this->logRetentionDays = $this->module->getLogRetentionDays();
    }

    public function rules()
    {
        $listFilter = static fn($value) => is_array($value) ? array_values(array_filter($value, 'is_string')) : [];

        return [
            [['mode', 'retentionDays', 'minRetentionDays', 'maxRetentionDays', 'noticeDays', 'minNoticeDays', 'ageBasis', 'maxPerRun', 'logRetentionDays'], 'required'],
            ['mode', 'in', 'range' => array_keys(self::modeOptions())],
            ['ageBasis', 'in', 'range' => array_keys(self::ageBasisOptions())],
            ['minRetentionDays', 'integer', 'min' => Module::MIN_RETENTION_DAYS, 'max' => Module::MAX_DAYS],
            ['maxRetentionDays', 'integer', 'min' => 0, 'max' => Module::MAX_DAYS],
            ['maxRetentionDays', 'compare', 'compareAttribute' => 'minRetentionDays', 'operator' => '>=', 'type' => 'number',
                'when' => fn() => (int)$this->maxRetentionDays !== 0,
                'message' => Yii::t('ContentRetentionModule.base', 'Must be 0 or at least the minimum age.')],
            ['retentionDays', 'integer', 'min' => Module::MIN_RETENTION_DAYS, 'max' => Module::MAX_DAYS],
            ['retentionDays', 'compare', 'compareAttribute' => 'minRetentionDays', 'operator' => '>=', 'type' => 'number',
                'message' => Yii::t('ContentRetentionModule.base', 'Must be at least the minimum age.')],
            ['retentionDays', 'compare', 'compareAttribute' => 'maxRetentionDays', 'operator' => '<=', 'type' => 'number',
                'when' => fn() => (int)$this->maxRetentionDays !== 0,
                'message' => Yii::t('ContentRetentionModule.base', 'Must be at most the maximum age.')],
            ['minNoticeDays', 'integer', 'min' => Module::MIN_NOTICE_DAYS, 'max' => 3650],
            ['noticeDays', 'integer', 'min' => Module::MIN_NOTICE_DAYS, 'max' => 3650],
            ['noticeDays', 'compare', 'compareAttribute' => 'minNoticeDays', 'operator' => '>=', 'type' => 'number',
                'message' => Yii::t('ContentRetentionModule.base', 'Must be at least the minimum notice period.')],
            ['maxPerRun', 'integer', 'min' => 1, 'max' => 10000],
            ['logRetentionDays', 'integer', 'min' => 1, 'max' => 3650],
            ['excludeArchived', 'boolean'],
            ['contentTypes', 'filter', 'filter' => $listFilter],
            ['contentTypes', 'each', 'rule' => ['in', 'range' => array_keys($this->contentTypeOptions())]],
            ['protectedTopics', 'string', 'max' => 1000],
        ];
    }

    public function attributeLabels()
    {
        return [
            'mode' => Yii::t('ContentRetentionModule.base', 'Mode'),
            'retentionDays' => Yii::t('ContentRetentionModule.base', 'Age at which content is listed'),
            'minRetentionDays' => Yii::t('ContentRetentionModule.base', 'Lowest age a space may choose'),
            'maxRetentionDays' => Yii::t('ContentRetentionModule.base', 'Highest age a space may choose'),
            'noticeDays' => Yii::t('ContentRetentionModule.base', 'Notice period before the deletion'),
            'minNoticeDays' => Yii::t('ContentRetentionModule.base', 'Shortest notice period a space may choose'),
            'ageBasis' => Yii::t('ContentRetentionModule.base', 'Count the age from'),
            'contentTypes' => Yii::t('ContentRetentionModule.base', 'Content types'),
            'excludeArchived' => Yii::t('ContentRetentionModule.base', 'Keep archived content'),
            'protectedTopics' => Yii::t('ContentRetentionModule.base', 'Topics that protect content'),
            'maxPerRun' => Yii::t('ContentRetentionModule.base', 'Most content handled per space and daily run'),
            'logRetentionDays' => Yii::t('ContentRetentionModule.base', 'Keep log entries for'),
        ];
    }

    public function attributeHints()
    {
        return [
            'mode' => Yii::t('ContentRetentionModule.base', 'Start with the simulation and check the preview.'),
            'maxRetentionDays' => Yii::t('ContentRetentionModule.base', '0: no maximum, a space may keep its content as long as it wants.'),
            'ageBasis' => Yii::t('ContentRetentionModule.base', 'The last activity is the most recent of creation, edit, comments and likes.'),
            'contentTypes' => Yii::t('ContentRetentionModule.base', 'The types the spaces may choose; all of them are chosen unless a space changes it. Folders, galleries, pages and wiki pages hold other content and can never be chosen.'),
            'protectedTopics' => Yii::t('ContentRetentionModule.base', 'Comma-separated topic names. Content with one of these topics is never listed.'),
            'logRetentionDays' => Yii::t('ContentRetentionModule.base', 'Finished entries older than this are deleted automatically.'),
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
            'minRetentionDays' => Module::DEFAULT_MIN_RETENTION_DAYS,
            'maxRetentionDays' => 0,
            'noticeDays' => Module::DEFAULT_NOTICE_DAYS,
            'minNoticeDays' => Module::DEFAULT_MIN_NOTICE_DAYS,
            'ageBasis' => Module::AGE_ACTIVITY,
            'contentTypes' => Module::DEFAULT_CONTENT_TYPES,
            'excludeArchived' => true,
            'protectedTopics' => '',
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
        $rule = $this->mode === Module::MODE_SIMULATE
            ? $templates[Module::MODE_SIMULATE]
            : $templates[$this->mode . '-' . ($this->ageBasis === Module::AGE_CREATED ? 'created' : 'activity')];
        $limits = (int)$this->maxRetentionDays > 0 ? $templates['limits'] : $templates['limits-open'];

        return strtr($rule . ' ' . $limits, [
            '{days}' => (string)(int)$this->retentionDays,
            '{noticeDays}' => (string)(int)$this->noticeDays,
            '{min}' => (string)(int)$this->minRetentionDays,
            '{max}' => (string)(int)$this->maxRetentionDays,
            '{minNotice}' => (string)(int)$this->minNoticeDays,
        ]);
    }

    /**
     * The sentences of the summary, translated, with their placeholders
     * still in them: the settings page fills them in again while the
     * administrator changes the fields.
     *
     * @return array<string, string>
     */
    public static function summaryTemplates(): array
    {
        // No parameters: Yii returns the translation with the placeholders.
        return [
            Module::MODE_SIMULATE => Yii::t('ContentRetentionModule.base', 'Simulation: nothing is listed or deleted. The preview shows what the rule would do.'),
            Module::MODE_LIST . '-created' => Yii::t('ContentRetentionModule.base', 'Content created more than {days} days ago is listed for the administrators of its space; nothing is deleted.'),
            Module::MODE_LIST . '-activity' => Yii::t('ContentRetentionModule.base', 'Content with no activity for {days} days is listed for the administrators of its space; nothing is deleted.'),
            Module::MODE_DELETE . '-created' => Yii::t('ContentRetentionModule.base', 'Content created more than {days} days ago is listed for the administrators of its space and deleted {noticeDays} days later, unless they keep it.'),
            Module::MODE_DELETE . '-activity' => Yii::t('ContentRetentionModule.base', 'Content with no activity for {days} days is listed for the administrators of its space and deleted {noticeDays} days later, unless they keep it.'),
            'limits' => Yii::t('ContentRetentionModule.base', 'Each space may choose an age from {min} to {max} days and a notice period of at least {minNotice} days.'),
            'limits-open' => Yii::t('ContentRetentionModule.base', 'Each space may choose an age of at least {min} days and a notice period of at least {minNotice} days.'),
        ];
    }

    public static function modeOptions(): array
    {
        return [
            Module::MODE_SIMULATE => Yii::t('ContentRetentionModule.base', 'Simulation (change nothing)'),
            Module::MODE_LIST => Yii::t('ContentRetentionModule.base', 'List only (never delete)'),
            Module::MODE_DELETE => Yii::t('ContentRetentionModule.base', 'List and delete after the notice period'),
        ];
    }

    public static function ageBasisOptions(): array
    {
        return [
            Module::AGE_ACTIVITY => Yii::t('ContentRetentionModule.base', 'The last activity'),
            Module::AGE_CREATED => Yii::t('ContentRetentionModule.base', 'The creation'),
        ];
    }

    /**
     * Content types the platform knows, structural types excluded.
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
            if (!in_array($type->typeClass, $this->module->structuralContentTypes, true)) {
                $options[$type->typeClass] = ContentLabel::typeName($type->typeClass);
            }
        }
        // The configured types stay selectable, also with no content yet.
        foreach (array_merge(Module::DEFAULT_CONTENT_TYPES, $this->module->getContentTypes()) as $class) {
            $options[$class] ??= ContentLabel::typeName($class);
        }
        asort($options);

        return $options;
    }

    public function save(): bool
    {
        if (!$this->validate()) {
            return false;
        }
        $modeBefore = $this->module->getMode();
        $before = [
            'Content type not selected' => $this->module->getContentTypes(),
            'Archived' => $this->module->getExcludeArchived(),
            'Protected topic' => $this->module->getProtectedTopics(),
        ];
        $settings = $this->module->settings;
        foreach (['mode', 'ageBasis'] as $name) {
            $settings->set($name, $this->$name);
        }
        foreach (['retentionDays', 'minRetentionDays', 'maxRetentionDays', 'noticeDays', 'minNoticeDays', 'maxPerRun', 'logRetentionDays'] as $name) {
            $settings->set($name, (int)$this->$name);
        }
        $settings->set('contentTypes', implode(',', (array)$this->contentTypes));
        $settings->set('excludeArchived', (bool)$this->excludeArchived ? 1 : 0);
        $settings->set('protectedTopics', implode(',', Module::splitList((string)$this->protectedTopics)));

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

        // Content listed while nothing was deleted gets a full notice period
        // from now on, with a new notification.
        if ($this->mode === Module::MODE_DELETE && $modeBefore !== Module::MODE_DELETE) {
            (new RetentionService($this->module))->restartNotice();
        }

        Yii::info(sprintf(
            'Content retention settings changed by user %s: %s',
            Yii::$app->has('user') ? (string)Yii::$app->user->id : 'console',
            json_encode($this->getAttributes()),
        ), 'content-retention');

        return true;
    }
}
