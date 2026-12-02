<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace contentRetention\functional;

use contentRetention\FunctionalTester;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\models\RetentionRun;

/**
 * The module page is for system administrators only.
 */
class AdminAccessCest
{
    public function testAdminCanOpenSettingsAndPreview(FunctionalTester $I): void
    {
        $I->amAdmin();
        $I->amOnRoute('/content-retention/admin');
        $I->see('Retention');
        $I->amOnRoute('/content-retention/admin/preview');
        $I->see('Preview');
    }

    public function testStatisticsAndWarningsAreShown(FunctionalTester $I): void
    {
        $I->haveRecord(RetentionRun::class, [
            'started_at' => date('Y-m-d H:i:s', time() - 5 * 86400),
            'finished_at' => date('Y-m-d H:i:s', time() - 5 * 86400),
            'trigger' => 'cron',
            'mode' => 'purge',
            'marked' => 7,
            'files_size' => 2048,
            'vetoes' => json_encode(['Referenced in post' => 3]),
        ]);
        $I->amAdmin();
        $I->amOnRoute('/content-retention/admin');
        $I->see('Statistics');
        $I->see('Check that the cron jobs and the queue worker of HumHub run');
        $I->see('Referenced in a post');
        $I->see('Duration');
        $I->see(date('Y-m', time() - 5 * 86400));
    }

    public function testLogCanBeFiltered(FunctionalTester $I): void
    {
        $item = static fn(string $model, string $reason, string $status) => [
            'object_model' => $model,
            'object_id' => 7,
            'reason' => $reason,
            'status' => $status,
            'previous_state' => 1,
            'marked_at' => date('Y-m-d H:i:s', time() - 40 * 86400),
            'purge_after' => date('Y-m-d H:i:s', time() - 10 * 86400),
            'finished_at' => date('Y-m-d H:i:s', time() - 9 * 86400),
        ];
        $I->haveRecord(RetentionItem::class, $item('app\Restored', RetentionItem::REASON_AGE, RetentionItem::STATUS_RESTORED));
        $I->haveRecord(RetentionItem::class, $item('app\Purged', RetentionItem::REASON_TRASH, RetentionItem::STATUS_PURGED));
        $I->amAdmin();

        $I->amOnRoute('/content-retention/admin', ['tab' => 'log']);
        $I->see('Restored #7');
        $I->see('Purged #7');

        $I->amOnRoute('/content-retention/admin', ['tab' => 'log', 'lstatus' => RetentionItem::STATUS_PURGED]);
        $I->see('Purged #7');
        $I->dontSee('Restored #7');
        $I->see('Show all');

        $I->amOnRoute('/content-retention/admin', ['tab' => 'log', 'lreason' => RetentionItem::REASON_AGE]);
        $I->see('Restored #7');
        $I->dontSee('Purged #7');

        // A status that is not one of the log is ignored.
        $I->amOnRoute('/content-retention/admin', ['tab' => 'log', 'lstatus' => RetentionItem::STATUS_QUARANTINED]);
        $I->see('Restored #7');
        $I->see('Purged #7');
    }

    public function testUserCannotOpenSettings(FunctionalTester $I): void
    {
        $I->amUser2();
        $I->amOnRoute('/content-retention/admin');
        $I->seeResponseCodeIs(403);
    }
}
