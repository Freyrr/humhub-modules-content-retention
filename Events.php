<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention;

use humhub\modules\content\components\ContentActiveRecord;
use humhub\modules\content\components\ContentContainerActiveRecord;
use humhub\modules\content\services\ContentStateService;
use humhub\modules\contentRetention\jobs\RetentionRunJob;
use humhub\modules\contentRetention\services\RetentionService;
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
    public static function onContentStateServiceInit(Event $event): void
    {
        try {
            if ($event->sender instanceof ContentStateService && self::getModule() !== null) {
                $event->sender->allowState(Module::STATE_QUARANTINE);
            }
        } catch (Throwable $e) {
            self::logError($e);
        }
    }

    /**
     * Content deleted by a user: with a trash period, it is moved from the
     * HumHub trash (purged at the next daily run of HumHub) to the quarantine.
     */
    public static function onContentAfterSoftDelete(Event $event): void
    {
        try {
            $module = self::getModule();
            if ($module === null || $module->getTrashDays() < 1) {
                return;
            }
            $record = $event->sender;
            if ($record instanceof ContentActiveRecord) {
                (new RetentionService($module))->keepInTrash($record);
            }
        } catch (Throwable $e) {
            self::logError($e);
        }
    }

    /**
     * A space or a user was deleted: its content in the quarantine goes
     * back to the HumHub trash, so that it is purged and never restored
     * without its container (content without a container is visible to
     * every user).
     */
    public static function onContainerAfterDelete(Event $event): void
    {
        try {
            $module = self::getModule();
            $container = $event->sender;
            if ($module !== null && $container instanceof ContentContainerActiveRecord && $container->contentcontainer_id) {
                (new RetentionService($module))->releaseContainer((int)$container->contentcontainer_id);
            }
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
