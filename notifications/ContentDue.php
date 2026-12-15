<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\notifications;

use humhub\helpers\Html;
use humhub\modules\notification\components\BaseNotification;
use humhub\modules\space\models\Space;
use Yii;

/**
 * Tells the administrators of a space that content of the space was listed
 * as due for deletion. Source: the space. Payload: the number of content
 * listed, and the first deletion date (null when the module only lists).
 */
class ContentDue extends BaseNotification
{
    public $moduleId = 'content-retention';

    public $requireOriginator = false;

    /**
     * @inheritdoc
     */
    public function category()
    {
        return new ContentDueCategory();
    }

    /**
     * @inheritdoc
     */
    public function getUrl()
    {
        return $this->source instanceof Space ? $this->source->createUrl('/content-retention/space', [], true) : parent::getUrl();
    }

    /**
     * @inheritdoc
     */
    public function getMailSubject()
    {
        return strip_tags($this->message(false));
    }

    /**
     * @inheritdoc
     */
    public function html()
    {
        return $this->message(true);
    }

    private function message(bool $html): string
    {
        $space = $this->source instanceof Space ? $this->source->getDisplayName() : '';
        $params = [
            'count' => (int)($this->payload['count'] ?? 0),
            'space' => $html ? Html::tag('strong', Html::encode($space)) : $space,
        ];
        $date = $this->payload['date'] ?? null;
        if ($date === null) {
            return Yii::t('ContentRetentionModule.base', '{count, plural, =1{One content} other{# content}} of {space} {count, plural, =1{is} other{are}} listed as due for deletion. Check the list and keep what should stay.', $params);
        }

        return Yii::t('ContentRetentionModule.base', '{count, plural, =1{One content} other{# content}} of {space} will be deleted from {date}. Check the list and keep what should stay.', $params + [
            'date' => Yii::$app->formatter->asDate($date, 'medium'),
        ]);
    }
}
