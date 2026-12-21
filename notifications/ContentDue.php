<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\notifications;

use humhub\helpers\Html;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\Module;
use humhub\modules\notification\components\BaseNotification;
use humhub\modules\space\models\Space;
use Yii;

/**
 * Tells the administrators of a space that content of the space was listed
 * as due for deletion. Source: the space.
 *
 * The number of content and the first deletion date are read from the list
 * of the space when the notification is shown or mailed: HumHub sends bulk
 * notifications through the queue, which keeps only the source and the
 * originator (no payload). The text is then also current when it is read
 * days later.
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
     * Without an originator the layout of HumHub would draw the small image
     * of the space over the text: the space is named in the text instead.
     */
    public function getViewParams($params = [])
    {
        return array_merge(parent::getViewParams($params), ['space' => null]);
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
        $space = $this->source instanceof Space ? $this->source : null;
        $name = $space !== null ? $space->getDisplayName() : '';
        $due = RetentionItem::find()->where([
            'contentcontainer_id' => $space !== null ? $space->contentcontainer_id : 0,
            'status' => RetentionItem::ACTIVE_STATUSES,
        ]);
        $params = [
            'count' => (int)(clone $due)->count(),
            'space' => $html ? Html::tag('strong', Html::encode($name)) : $name,
        ];
        if ($params['count'] === 0) {
            return Yii::t('ContentRetentionModule.base', 'The content of {space} that was due for deletion has been kept or deleted since.', $params);
        }
        $module = Yii::$app->getModule('content-retention');
        $date = $module instanceof Module && $module->getMode() === Module::MODE_DELETE ? $due->min('delete_after') : null;
        if ($date === null) {
            return Yii::t('ContentRetentionModule.base', '{count, plural, =1{One content} other{# content}} of {space} {count, plural, =1{is} other{are}} listed as due for deletion. Check the list and keep what should stay.', $params);
        }

        return Yii::t('ContentRetentionModule.base', '{count, plural, =1{One content} other{# content}} of {space} will be deleted from {date}. Check the list and keep what should stay.', $params + [
            'date' => Yii::$app->formatter->asDate($date, 'medium'),
        ]);
    }
}
