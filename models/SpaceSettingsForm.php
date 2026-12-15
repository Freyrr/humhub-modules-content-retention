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
    }

    public function rules()
    {
        $max = $this->module->getMaxRetentionDays();

        return [
            [['retentionDays', 'noticeDays'], 'required'],
            ['retentionDays', 'integer', 'min' => $this->module->getMinRetentionDays(), 'max' => $max > 0 ? $max : Module::MAX_DAYS],
            ['noticeDays', 'integer', 'min' => $this->module->getMinNoticeDays(), 'max' => 3650],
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
        $settings = $this->module->settings->contentContainer($this->space);
        $settings->set('retentionDays', (int)$this->retentionDays);
        $settings->set('noticeDays', (int)$this->noticeDays);
        $settings->set('contentTypes', implode(',', (array)$this->contentTypes));

        return true;
    }

    /**
     * Back to the values of the system administrators: the space follows
     * them, also when they change.
     */
    public function reset(): void
    {
        $settings = $this->module->settings->contentContainer($this->space);
        foreach (['retentionDays', 'noticeDays', 'contentTypes'] as $name) {
            $settings->delete($name);
        }
    }

    /** Whether the space uses its own values. */
    public function isCustomized(): bool
    {
        $settings = $this->module->settings->contentContainer($this->space);
        foreach (['retentionDays', 'noticeDays', 'contentTypes'] as $name) {
            if ($settings->get($name) !== null) {
                return true;
            }
        }

        return false;
    }
}
