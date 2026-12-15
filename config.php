<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\commands\CronController;
use humhub\modules\contentRetention\Events;
use humhub\modules\contentRetention\Module;
use humhub\modules\space\widgets\HeaderControlsMenu;

return [
    'id' => 'content-retention',
    'class' => Module::class,
    'namespace' => 'humhub\modules\contentRetention',
    'events' => [
        [
            'class' => HeaderControlsMenu::class,
            'event' => HeaderControlsMenu::EVENT_INIT,
            'callback' => [Events::class, 'onSpaceHeaderControlsMenuInit'],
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
