<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace contentRetention\functional;

use contentRetention\FunctionalTester;
use humhub\modules\content\models\Content;
use humhub\modules\contentRetention\models\ContentCheck;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\models\RetentionRun;
use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\services\RetentionService;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use Yii;

/**
 * The page of the module in the administration, and its page in a space.
 *
 * In the fixtures User1 is the administrator of space 2; in space 3 User1
 * is a member and the system administrator is its administrator.
 */
class AdminAccessCest
{
    /**
     * Neither the tables nor the settings of the module are reset by the
     * HumHub fixtures: what a test leaves would change the next ones.
     */
    public function _before(): void
    {
        $this->reset();
    }

    public function _after(): void
    {
        $this->reset();
    }

    private function reset(): void
    {
        ContentCheck::deleteAll();
        RetentionRun::deleteAll();
        RetentionItem::deleteAll();
        $module = $this->module();
        foreach (['mode', 'retentionDays', 'minRetentionDays', 'maxRetentionDays', 'noticeDays', 'minNoticeDays'] as $name) {
            $module->settings->delete($name);
        }
        foreach (Space::find()->all() as $space) {
            foreach (['retentionDays', 'noticeDays', 'contentTypes', 'alwaysOwn', 'toldAt', 'remindedUntil'] as $name) {
                $module->settings->contentContainer($space)->delete($name);
            }
        }
        Yii::$app->db->createCommand()->delete('contentcontainer_module', ['module_id' => 'content-retention'])->execute();
        Yii::$app->runtimeCache->flush();
    }

    public function testAdminCanOpenSettingsAndPreview(FunctionalTester $I): void
    {
        $I->amAdmin();
        $I->amOnRoute('/content-retention/admin');
        $I->see('Retention');
        $I->see('Limits for the spaces');
        $I->amOnRoute('/content-retention/admin/preview');
        $I->see('Preview');
    }

    public function testUserCannotOpenSettings(FunctionalTester $I): void
    {
        $I->amUser2();
        $I->amOnRoute('/content-retention/admin');
        $I->seeResponseCodeIs(403);
    }

    public function testStatisticsAndWarningsAreShown(FunctionalTester $I): void
    {
        $I->haveRecord(RetentionRun::class, [
            'started_at' => date('Y-m-d H:i:s', time() - 5 * 86400),
            'finished_at' => date('Y-m-d H:i:s', time() - 5 * 86400),
            'trigger' => 'cron',
            'mode' => Module::MODE_DELETE,
            'listed' => 7,
            'files_size' => 2048,
            'vetoes' => json_encode(['Referenced in post' => 3]),
        ]);
        $I->amAdmin();
        $I->amOnRoute('/content-retention/admin', ['tab' => 'statistics']);
        $I->see('Statistics');
        $I->see('Check that the cron jobs and the queue worker of HumHub run');
        $I->see('Referenced in a post');
        $I->see('Duration');
        $I->see(date('Y-m', time() - 5 * 86400));
    }

    public function testLogCanBeFiltered(FunctionalTester $I): void
    {
        $item = static fn(string $model, string $status) => [
            'object_model' => $model,
            'object_id' => 7,
            'status' => $status,
            'listed_at' => date('Y-m-d H:i:s', time() - 40 * 86400),
            'delete_after' => date('Y-m-d H:i:s', time() - 10 * 86400),
            'finished_at' => date('Y-m-d H:i:s', time() - 9 * 86400),
        ];
        $I->haveRecord(RetentionItem::class, $item('app\Restored', RetentionItem::STATUS_RESTORED));
        $I->haveRecord(RetentionItem::class, $item('app\Purged', RetentionItem::STATUS_PURGED));
        $I->amAdmin();

        $I->amOnRoute('/content-retention/admin', ['tab' => 'log']);
        $I->see('Restored #7');
        $I->see('Purged #7');

        $I->amOnRoute('/content-retention/admin', ['tab' => 'log', 'lstatus' => RetentionItem::STATUS_PURGED]);
        $I->see('Purged #7');
        $I->dontSee('Restored #7');
        $I->see('Show all');

        // Neither is an array.
        $I->amOnRoute('/content-retention/admin', ['tab' => 'log', 'lstatus' => ['x']]);
        $I->see('Restored #7');

        // A status that is not one of the log is ignored.
        $I->amOnRoute('/content-retention/admin', ['tab' => 'log', 'lstatus' => RetentionItem::STATUS_DUE]);
        $I->see('Restored #7');
        $I->see('Purged #7');
    }

    /**
     * The tab of the spaces shows counts, never the text of the content.
     */
    public function testSpacesTabShowsNoContent(FunctionalTester $I): void
    {
        $this->enable(2);
        $I->amUser1();
        $this->oldPost(2, 'Secret plan', Content::VISIBILITY_PRIVATE);
        $this->module()->settings->set('mode', Module::MODE_LIST);
        (new RetentionService($this->module()))->run();
        $I->amAdmin(true);

        $I->amOnRoute('/content-retention/admin', ['tab' => 'spaces']);
        $I->see('Space 2');
        $I->see('365 days');
        $I->dontSee('Secret plan');
        // No date of a deletion in the mode that only lists.
        $I->dontSee('Next deletion');

        $this->module()->settings->set('mode', Module::MODE_DELETE);
        $I->amOnRoute('/content-retention/admin', ['tab' => 'spaces']);
        $I->see('Next deletion');
    }

    /**
     * The preview lists content of every space that uses the module, but it
     * is not a way to read private spaces.
     */
    public function testPrivateContentIsNotReadableInThePreview(FunctionalTester $I): void
    {
        $this->enable(2);
        $I->amUser1();
        $this->oldPost(2, 'Secret plan', Content::VISIBILITY_PRIVATE);
        $this->oldPost(2, 'Open news', Content::VISIBILITY_PUBLIC);
        $I->amAdmin(true);

        $I->amOnRoute('/content-retention/admin/preview');
        $I->see('Open news');
        $I->see('text hidden');
        $I->dontSee('Secret plan');
    }

    public function testSpaceAdministratorSeesTheListAndKeepsContent(FunctionalTester $I): void
    {
        $this->enable(2);
        $I->amUser1();
        $post = $this->oldPost(2, 'Old minutes', Content::VISIBILITY_PRIVATE);
        $this->module()->settings->set('mode', Module::MODE_DELETE);
        (new RetentionService($this->module()))->run();
        $item = RetentionItem::findOne(['content_id' => $post->content->id]);
        $space = Space::findOne(['id' => 2]);

        // Not amOnSpace(2): it loads the fixtures of the spaces again, which
        // would disable the module.
        $I->amOnRoute('/space/space', ['cguid' => $space->guid]);
        $I->see('Due for deletion (');
        $I->amOnRoute('/content-retention/space', ['cguid' => $space->guid]);
        $I->see('Old minutes');
        $I->see('Keep');

        $I->sendAjaxPostRequest($space->createUrl('/content-retention/space/keep', ['id' => $item->id]));
        $kept = RetentionItem::findOne($item->id);
        $this->check($kept->status === RetentionItem::STATUS_SAVED && (int)$kept->updated_by === 2, 'Kept by User1');

        $I->amOnRoute('/content-retention/space', ['cguid' => $space->guid, 'tab' => 'kept']);
        $I->see('Old minutes');
        $I->see('Allow again');
    }

    /**
     * Every listed content can be reached: the links of paging and sorting
     * of both lists stay in the space.
     */
    public function testSpaceListsCanBePagedAndSorted(FunctionalTester $I): void
    {
        $this->enable(2);
        $I->amUser1();
        for ($i = 1; $i <= 55; $i++) {
            $this->oldPost(2, sprintf('Old note %02d', $i), Content::VISIBILITY_PUBLIC);
        }
        $this->module()->settings->set('mode', Module::MODE_DELETE);
        (new RetentionService($this->module()))->run();
        $space = Space::findOne(['id' => 2]);
        // With the old posts of the fixtures of the space: more than a page.
        $this->check((int)RetentionItem::find()->where(['status' => RetentionItem::STATUS_DUE])->count() >= 55, '55 listed');
        // The last listed is due last: it is on page 2 when sorted by date.
        $last = RetentionItem::find()->where(['status' => RetentionItem::STATUS_DUE])->orderBy(['id' => SORT_DESC])->one();
        RetentionItem::updateAll(['delete_after' => date('Y-m-d H:i:s', time() + 90 * 86400)], ['id' => $last->id]);
        $lastText = $last->content->getPolymorphicRelation()->message;

        $I->amOnRoute('/content-retention/space', ['cguid' => $space->guid]);
        $I->dontSee($lastText);
        $I->click('2', '.pagination');
        $I->seeResponseCodeIs(200);
        $I->seeInCurrentUrl('dpage=2');
        $I->see($lastText);
        $I->see('Keep');
        // The buttons of page 2 come back to page 2.
        $I->seeElement('a[href*="space%2Fkeep"][href*="dpage=2"]');
        $I->seeElement('form#content-retention-keep[action*="dpage=2"]');

        // Sorted by the deletion date, latest first: it comes first.
        $I->amOnRoute('/content-retention/space', ['cguid' => $space->guid]);
        $I->click('Deleted from');
        $I->seeResponseCodeIs(200);
        $I->seeInCurrentUrl('dsort=-delete_after');
        $I->see($lastText);

        // Opened from Space > Settings > Modules > Configure: the links stay
        // on their tab.
        // (The tabs are on the same page: the list is there, hidden.)
        $I->amOnRoute('/content-retention/space/settings', ['cguid' => $space->guid]);
        $I->click('2', '.pagination');
        $I->seeResponseCodeIs(200);
        // The test application has no pretty URLs: r=content-retention%2Fspace%2Findex.
        $I->seeInCurrentUrl('space%2Findex');
        $I->see($lastText);
        $I->amOnRoute('/content-retention/space/settings', ['cguid' => $space->guid]);
        $I->seeElement('a[href*="space%2Findex"][href*="dsort="]');
        $I->dontSeeElement('a[href*="space%2Fsettings"][href*="dsort="]');
        $I->dontSeeElement('a[href*="space%2Fsettings"][href*="dpage="]');

        // The list of the kept content too.
        RetentionItem::updateAll(['status' => RetentionItem::STATUS_SAVED, 'finished_at' => date('Y-m-d H:i:s'), 'updated_by' => 2]);
        $I->amOnRoute('/content-retention/space', ['cguid' => $space->guid, 'tab' => 'kept']);
        $I->click('2', '.pagination');
        $I->seeResponseCodeIs(200);
        $I->seeInCurrentUrl('kpage=2');
        $I->see('Allow again');
    }

    public function testSelectedContentIsKeptTogether(FunctionalTester $I): void
    {
        $this->enable(2);
        $this->enable(3);
        $I->amUser1();
        $ids = [];
        foreach (['First note', 'Second note', 'Third note'] as $text) {
            $ids[] = $this->oldPost(2, $text, Content::VISIBILITY_PUBLIC)->content->id;
        }
        $elsewhere = $this->oldPost(3, 'Of another space', Content::VISIBILITY_PUBLIC)->content->id;
        $this->module()->settings->set('mode', Module::MODE_DELETE);
        (new RetentionService($this->module()))->run();
        $item = static fn(int $contentId) => RetentionItem::findOne(['content_id' => $contentId]);
        $space = Space::findOne(['id' => 2]);

        $I->amOnRoute('/content-retention/space', ['cguid' => $space->guid]);
        $I->see('Keep selected');
        $I->dontSee('<span');
        $I->seeElement('input[name="ids[]"][form="content-retention-keep"][value="' . $item($ids[0])->id . '"]');
        // An id of another space is not touched, whatever is sent.
        $I->sendAjaxPostRequest($space->createUrl('/content-retention/space/keep-selected'), [
            'ids' => [$item($ids[0])->id, $item($ids[1])->id, $item($elsewhere)->id, 'x', ['y']],
        ]);

        $status = array_map(static fn(int $id) => $item($id)->status, [...$ids, $elsewhere]);
        $this->check($status === ['saved', 'saved', 'due', 'due'], 'Only the selected content of the space is kept: ' . json_encode($status));
        // Only by POST, only for administrators of the space.
        $I->amOnRoute('/content-retention/space/keep-selected', ['cguid' => $space->guid]);
        $I->seeResponseCodeIsClientError();
        $I->amUser2(true);
        $I->sendAjaxPostRequest($space->createUrl('/content-retention/space/keep-selected'), ['ids' => [$item($ids[2])->id]]);
        $this->check($item($ids[2])->status === 'due', 'Not by a user who is not an administrator');
    }

    public function testSpaceMembersAndOtherUsersCannotOpenThePage(FunctionalTester $I): void
    {
        $this->enable(2);
        $this->enable(3);

        // User1 is only a member of space 3.
        $I->amUser1();
        $I->amOnRoute('/content-retention/space', ['cguid' => Space::findOne(['id' => 3])->guid]);
        $I->seeResponseCodeIs(403);

        // User2 is not a member of space 2.
        $I->amUser2(true);
        $I->amOnRoute('/content-retention/space', ['cguid' => Space::findOne(['id' => 2])->guid]);
        $I->seeResponseCodeIsClientError();
    }

    public function testThePageNeedsTheModuleInTheSpace(FunctionalTester $I): void
    {
        $I->amUser1();
        $I->amOnRoute('/content-retention/space', ['cguid' => Space::findOne(['id' => 2])->guid]);
        $I->seeResponseCodeIsClientError();
    }

    public function testSpaceSettingsStayWithinTheLimits(FunctionalTester $I): void
    {
        $this->enable(2);
        $this->module()->settings->set('minRetentionDays', 200);
        $space = Space::findOne(['id' => 2]);
        $I->amUser1();

        $I->amOnRoute('/content-retention/space/settings', ['cguid' => $space->guid]);
        $I->see('At least 200 days');
        $I->submitForm('#content-retention-space-settings', [
            'SpaceSettingsForm[retentionDays]' => 100,
            'SpaceSettingsForm[noticeDays]' => 30,
        ]);
        $this->check($this->module()->settings->contentContainer($space)->get('retentionDays') === null, 'Below the minimum: not saved');

        $I->submitForm('#content-retention-space-settings', [
            'SpaceSettingsForm[retentionDays]' => 250,
            'SpaceSettingsForm[noticeDays]' => 30,
        ]);
        $this->check($this->module()->getRule(Space::findOne(['id' => 2]))->retentionDays === 250, 'Saved');

        // The choice to keep the values, on the page and saved.
        $I->amOnRoute('/content-retention/space/settings', ['cguid' => $space->guid]);
        $I->dontSeeCheckboxIsChecked('#spacesettingsform-alwaysown');
        $I->checkOption('#spacesettingsform-alwaysown');
        $I->submitForm('#content-retention-space-settings', []);
        $I->amOnRoute('/content-retention/space/settings', ['cguid' => $space->guid]);
        $I->seeCheckboxIsChecked('#spacesettingsform-alwaysown');
        $this->check((int)$this->module()->settings->contentContainer($space)->get('noticeDays') === 30, 'Every value is stored');
    }

    private function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException('Failed: ' . $message);
        }
    }

    private function enable(int $spaceId): void
    {
        Space::findOne(['id' => $spaceId])->moduleManager->enable('content-retention');
        Yii::$app->runtimeCache->flush();
    }

    private function oldPost(int $spaceId, string $text, int $visibility): Post
    {
        $post = new Post(Space::findOne(['id' => $spaceId]), ['message' => $text]);
        if (!$post->save()) {
            throw new \RuntimeException(json_encode($post->getErrors()));
        }
        Content::updateAll(
            ['visibility' => $visibility, 'created_at' => '2001-01-01', 'updated_at' => '2001-01-01', 'stream_sort_date' => '2001-01-01'],
            ['id' => $post->content->id],
        );

        return $post;
    }

    private function module(): Module
    {
        return Yii::$app->getModule('content-retention');
    }
}
