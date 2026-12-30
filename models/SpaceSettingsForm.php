<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\models;

use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\services\ContentLabel;
use humhub\modules\space\models\Space;
use Yii;
use yii\base\Model;

/**
 * Settings of the administrators of a space, within the limits set by the
 * system administrators.
 */
class SpaceSettingsForm extends Model
{
    public $retentionDays;
    public $noticeDays;
    public $contentTypes;
    /** Keep these values also when those of the platform change. */
    public $alwaysOwn;

    private const VALUES = ['retentionDays', 'noticeDays', 'contentTypes'];

    public function __construct(private readonly Module $module, private readonly Space $space, $config = [])
    {
        parent::__construct($config);
    }

    public function init()
    {
        parent::init();
        $rule = $this->module->getRule($this->space);
        $this->retentionDays = $rule->retentionDays;
        $this->noticeDays = $rule->noticeDays;
        $this->contentTypes = $rule->contentTypes;
        // Up to version 1.1.3 every value was stored: those spaces already
        // keep their values, and still do when the form is saved again.
        $settings = $this->module->settings->contentContainer($this->space);
        $this->alwaysOwn = (bool)($settings->get('alwaysOwn') ?? (count($this->ownValues()) === count(self::VALUES)));
    }

    public function rules()
    {
        $max = $this->module->getMaxRetentionDays();

        return [
            [['retentionDays', 'noticeDays'], 'required'],
            ['retentionDays', 'integer', 'min' => $this->module->getMinRetentionDays(), 'max' => $max > 0 ? $max : Module::MAX_DAYS],
            ['noticeDays', 'integer', 'min' => $this->module->getMinNoticeDays(), 'max' => 3650],
            ['alwaysOwn', 'boolean'],
            ['contentTypes', 'filter', 'filter' => static fn($value) => is_array($value) ? array_values(array_filter($value, 'is_string')) : []],
            ['contentTypes', 'each', 'rule' => ['in', 'range' => array_keys($this->contentTypeOptions())]],
        ];
    }

    public function attributeLabels()
    {
        return [
            'retentionDays' => Yii::t('ContentRetentionModule.base', 'Age at which content is listed'),
            'noticeDays' => Yii::t('ContentRetentionModule.base', 'Notice period before the deletion'),
            'contentTypes' => Yii::t('ContentRetentionModule.base', 'Content types'),
            'alwaysOwn' => Yii::t('ContentRetentionModule.base', 'Always use these values, also when those of the platform change'),
        ];
    }

    public function attributeHints()
    {
        $max = $this->module->getMaxRetentionDays();

        return [
            'retentionDays' => $max > 0
                ? Yii::t('ContentRetentionModule.base', 'From {min} to {max} days, set by the administrators of the platform.', ['min' => $this->module->getMinRetentionDays(), 'max' => $max])
                : Yii::t('ContentRetentionModule.base', 'At least {min} days, set by the administrators of the platform.', ['min' => $this->module->getMinRetentionDays()]),
            'noticeDays' => Yii::t('ContentRetentionModule.base', 'At least {min} days. Listed content stays visible during this time.', ['min' => $this->module->getMinNoticeDays()]),
            'alwaysOwn' => Yii::t('ContentRetentionModule.base', 'Otherwise a value equal to the one of the platform follows it when it changes. The limits of the platform always apply.'),
        ];
    }

    /**
     * @return array<string, string> class => name
     */
    public function contentTypeOptions(): array
    {
        $options = [];
        foreach ($this->module->getContentTypes() as $class) {
            $options[$class] = ContentLabel::typeName($class);
        }
        asort($options);

        return $options;
    }

    public function save(): bool
    {
        if (!$this->validate()) {
            return false;
        }
        // Only what differs from the platform is stored: a space that
        // changes the age still follows the notice period of the platform.
        // Unless it chose to keep its values: then all of them are.
        $always = (bool)$this->alwaysOwn;
        $types = array_values((array)$this->contentTypes);
        $allowed = $this->module->getContentTypes();
        $this->store('retentionDays', (int)$this->retentionDays, !$always && (int)$this->retentionDays === $this->module->getRetentionDays());
        $this->store('noticeDays', (int)$this->noticeDays, !$always && (int)$this->noticeDays === $this->module->getNoticeDays());
        $this->store('contentTypes', implode(',', $types), !$always && array_diff($allowed, $types) === [] && array_diff($types, $allowed) === []);
        $this->store('alwaysOwn', (int)$always, $this->ownValues() === []);
        Yii::info(sprintf(
            'Content retention settings of space %d changed by user %s: %s',
            $this->space->id,
            Yii::$app->has('user') ? (string)Yii::$app->user->id : 'console',
            json_encode($this->getAttributes()),
        ), 'content-retention');

        return true;
    }

    private function store(string $name, int|string $value, bool $asPlatform): void
    {
        $settings = $this->module->settings->contentContainer($this->space);
        if ($asPlatform) {
            $settings->delete($name);
        } else {
            $settings->set($name, $value);
        }
    }

    /**
     * Back to the values of the system administrators: the space follows
     * them, also when they change.
     */
    public function reset(): void
    {
        $settings = $this->module->settings->contentContainer($this->space);
        foreach ([...self::VALUES, 'alwaysOwn'] as $name) {
            $settings->delete($name);
        }
    }

    /** Whether the space uses its own values. */
    public function isCustomized(): bool
    {
        return $this->ownValues() !== [];
    }

    /** @return string[] names of the values stored for the space */
    private function ownValues(): array
    {
        $settings = $this->module->settings->contentContainer($this->space);

        return array_filter(self::VALUES, static fn(string $name) => $settings->get($name) !== null);
    }
}
