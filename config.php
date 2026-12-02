<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\commands\CronController;
use humhub\modules\content\components\ContentActiveRecord;
use humhub\modules\content\interfaces\SoftDeletable;
use humhub\modules\content\services\ContentStateService;
use humhub\modules\contentRetention\Events;
use humhub\modules\contentRetention\Module;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;

return [
    'id' => 'content-retention',
    'class' => Module::class,
    'namespace' => 'humhub\modules\contentRetention',
    'events' => [
        [
            // Registers the quarantine state, so that HumHub accepts it.
            'class' => ContentStateService::class,
            'event' => ContentStateService::EVENT_INIT,
            'callback' => [Events::class, 'onContentStateServiceInit'],
        ],
        [
            // Trash with a waiting period: content deleted by a user is
            // moved to the quarantine instead of being purged at the next daily run of HumHub.
            'class' => ContentActiveRecord::class,
            'event' => SoftDeletable::EVENT_AFTER_SOFT_DELETE,
            'callback' => [Events::class, 'onContentAfterSoftDelete'],
        ],
        [
            // Content of a deleted space or user leaves the quarantine and
            // goes back to the HumHub trash: it must never be restored.
            'class' => Space::class,
            'event' => Space::EVENT_AFTER_DELETE,
            'callback' => [Events::class, 'onContainerAfterDelete'],
        ],
        [
            'class' => User::class,
            'event' => User::EVENT_AFTER_DELETE,
            'callback' => [Events::class, 'onContainerAfterDelete'],
        ],
        [
            'class' => CronController::class,
            'event' => CronController::EVENT_ON_DAILY_RUN,
            'callback' => [Events::class, 'onCronDailyRun'],
        ],
    ],
    'consoleControllerMap' => [
        'content-retention' => 'humhub\modules\contentRetention\commands\RetentionController',
    ],
];
