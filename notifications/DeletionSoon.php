<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\notifications;

use humhub\helpers\Html;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\Module;
use humhub\modules\space\models\Space;
use Yii;

/**
 * Reminds the administrators of a space, a few days before, that listed
 * content is about to be deleted. Same category and same rules as
 * ContentDue; the figures are read from the list when it is shown.
 */
class DeletionSoon extends ContentDue
{
    protected function message(bool $html): string
    {
        $module = Yii::$app->getModule('content-retention');
        $space = $this->source instanceof Space ? $this->source : null;
        if ($space === null || !$module instanceof Module || $module->getMode() !== Module::MODE_DELETE) {
            return parent::message($html);
        }
        $due = RetentionItem::findListed((int)$space->contentcontainer_id)->andWhere(['status' => RetentionItem::STATUS_DUE]);
        $date = (clone $due)->min('delete_after');
        if ($date === null) {
            return parent::message($html);
        }
        // What is deleted before the next reminder.
        $until = date('Y-m-d H:i:s', strtotime($date) + max(1, $module->noticeIntervalDays) * 86400);
        $name = $space->getDisplayName();

        return Yii::t('ContentRetentionModule.base', 'Reminder: {count, plural, =1{one content} other{# content}} of {space} will be deleted from {date}. Keep what should stay before then.', [
            'count' => (int)$due->andWhere(['<', 'delete_after', $until])->count(),
            'space' => $html ? Html::tag('strong', Html::encode($name)) : $name,
            'date' => Yii::$app->formatter->asDate($date, 'medium'),
        ]);
    }
}
