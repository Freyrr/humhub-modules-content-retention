<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\notifications;

use humhub\modules\notification\components\NotificationCategory;
use humhub\modules\notification\targets\BaseTarget;
use humhub\modules\notification\targets\MailTarget;
use humhub\modules\notification\targets\WebTarget;
use Yii;

/**
 * Lets users choose how they are told about content due for deletion in the
 * spaces they administer. On by default, on the web and by e-mail: the
 * content is deleted if nobody looks.
 */
class ContentDueCategory extends NotificationCategory
{
    public $id = 'content_retention_due';

    public function getTitle(): string
    {
        return Yii::t('ContentRetentionModule.base', 'Content due for deletion');
    }

    public function getDescription(): string
    {
        return Yii::t('ContentRetentionModule.base', 'Receive notifications when content of a space you administer is listed as due for deletion.');
    }

    public function getDefaultSetting(BaseTarget $target)
    {
        return match ($target->id) {
            MailTarget::getId(), WebTarget::getId() => true,
            default => $target->defaultSetting,
        };
    }
}
