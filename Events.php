<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention;

use humhub\modules\contentRetention\jobs\RetentionRunJob;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\space\widgets\HeaderControlsMenu;
use humhub\modules\ui\menu\MenuLink;
use Throwable;
use Yii;
use yii\base\Event;

/**
 * Event handlers.
 *
 * No error of this module may ever break the action of a user or of
 * HumHub: whatever escapes a handler is logged and the action goes on as
 * if the module were not installed.
 */
class Events
{
    /**
     * The list of the content due for deletion, in the menu of the space
     * for its administrators.
     */
    public static function onSpaceHeaderControlsMenuInit(Event $event): void
    {
        try {
            $menu = $event->sender;
            $module = self::getModule();
            if ($module === null || !$menu instanceof HeaderControlsMenu || !$menu->space->isAdmin()
                || !$module->isEnabledIn($menu->space)) {
                return;
            }
            $due = (int)RetentionItem::find()
                ->where(['contentcontainer_id' => $menu->space->contentcontainer_id, 'status' => RetentionItem::ACTIVE_STATUSES])
                ->count();
            $menu->addEntry(new MenuLink([
                'label' => Yii::t('ContentRetentionModule.base', 'Due for deletion') . ($due > 0 ? ' (' . $due . ')' : ''),
                'url' => $menu->space->createUrl('/content-retention/space'),
                'icon' => 'clock-o',
                'sortOrder' => 450,
            ]));
        } catch (Throwable $e) {
            self::logError($e);
        }
    }

    public static function onCronDailyRun(Event $event): void
    {
        try {
            if (self::getModule() !== null) {
                Yii::$app->queue->push(new RetentionRunJob());
            }
        } catch (Throwable $e) {
            self::logError($e);
        }
    }

    private static function logError(Throwable $e): void
    {
        try {
            Yii::error($e, 'content-retention');
        } catch (Throwable) {
        }
    }

    private static function getModule(): ?Module
    {
        $module = Yii::$app->getModule('content-retention');

        return $module instanceof Module ? $module : null;
    }
}
