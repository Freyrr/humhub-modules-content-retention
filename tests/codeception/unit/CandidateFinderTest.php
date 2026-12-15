<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace contentRetention\unit;

use contentRetention\RetentionTestCase;
use humhub\modules\content\models\Content;
use humhub\modules\contentRetention\models\ContentCheck;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\services\CandidateFinder;
use humhub\modules\like\models\Like;
use humhub\modules\space\models\Space;
use Yii;

/**
 * The SQL selection of the rule of a space: the space, age, flags, states,
 * and the content the module already handles.
 */
class CandidateFinderTest extends RetentionTestCase
{
    public function testOnlyTheContentOfTheSpace(): void
    {
        $own = $this->oldPost('Space 2');
        $other = $this->oldPost('Space 1', Space::findOne(['id' => 1]));

        $ids = $this->ids();

        $this->assertContains((int)$own->content->id, $ids);
        $this->assertNotContains((int)$other->content->id, $ids);
    }

    public function testOnlyTheSpacesThatEnabledTheModule(): void
    {
        $ids = array_map(static fn(Space $space) => (int)$space->id, iterator_to_array($this->module()->getEnabledSpaces(), false));

        $this->assertSame([2], $ids);
    }

    public function testArchivedSpaceTakesNoPart(): void
    {
        Space::updateAll(['status' => Space::STATUS_ARCHIVED], ['id' => 2]);

        $this->assertFalse($this->module()->isEnabledIn($this->space()));
        $this->assertSame([], iterator_to_array($this->module()->getEnabledSpaces(), false));
    }

    public function testRecentEditCountsOnlyForTheLastActivity(): void
    {
        $post = $this->oldPost();
        Content::updateAll(['updated_at' => date('Y-m-d H:i:s')], ['id' => $post->content->id]);

        $this->assertNotContains((int)$post->content->id, $this->ids());

        $this->set('ageBasis', Module::AGE_CREATED);
        $this->assertContains((int)$post->content->id, $this->ids());
    }

    public function testRecentCommentCountsOnlyForTheLastActivity(): void
    {
        $post = $this->oldPost();
        $this->comment($post, 'Recent');
        // Only the comment is recent, not the content itself.
        $this->makeOld($post->content);

        $this->assertNotContains((int)$post->content->id, $this->ids());

        $this->set('ageBasis', Module::AGE_CREATED);
        $this->assertContains((int)$post->content->id, $this->ids());
    }

    public function testRecentLikeCountsForTheLastActivity(): void
    {
        $post = $this->oldPost();
        $this->becomeUser('User1');
        $like = new Like(['content_id' => $post->content->id]);
        $this->assertTrue($like->save());
        $this->makeOld($post->content);

        $this->assertNotContains((int)$post->content->id, $this->ids());
    }

    public function testNewFileVersionCountsAsActivity(): void
    {
        $post = $this->oldPost();
        // Saving the record again, as a new file version does with the
        // record that holds the file, refreshes the dates of the content.
        $this->becomeUser('User2');
        $post = $post::findOne(['id' => $post->id]);
        $post->message = 'Old post, new version';
        $this->assertTrue($post->save());

        $this->assertNotContains((int)$post->content->id, $this->ids());
    }

    public function testRetentionDaysOfTheSpace(): void
    {
        $post = $this->createPost('100 days old');
        $date = date('Y-m-d H:i:s', time() - 100 * 86400);
        Content::updateAll(['created_at' => $date, 'updated_at' => $date, 'stream_sort_date' => $date], ['id' => $post->content->id]);

        $this->assertNotContains((int)$post->content->id, $this->ids());

        $this->module()->settings->contentContainer($this->space())->set('retentionDays', 95);
        $this->assertSame(95, $this->rule()->retentionDays);
        $this->assertContains((int)$post->content->id, $this->ids());
    }

    public function testTheSpaceCannotGoBeyondTheLimits(): void
    {
        $this->set('minRetentionDays', 180);
        $this->set('maxRetentionDays', 400);
        $this->set('minNoticeDays', 20);
        $space = $this->module()->settings->contentContainer($this->space());

        $space->set('retentionDays', 30);
        $space->set('noticeDays', 7);
        $this->assertSame(180, $this->rule()->retentionDays);
        $this->assertSame(20, $this->rule()->noticeDays);

        $space->set('retentionDays', 5000);
        $this->assertSame(400, $this->rule()->retentionDays);

        // The global default follows the limits too.
        $space->delete('retentionDays');
        $this->set('retentionDays', 100);
        $this->assertSame(180, $this->rule()->retentionDays);
    }

    public function testRetentionDaysHaveAMinimum(): void
    {
        $this->set('retentionDays', 1);
        $this->set('minRetentionDays', 1);

        $this->assertSame(Module::MIN_RETENTION_DAYS, $this->rule()->retentionDays);
    }

    public function testContentTypesOfTheSpaceWithinTheAllowedOnes(): void
    {
        $post = $this->oldPost();
        $space = $this->module()->settings->contentContainer($this->space());

        $space->set('contentTypes', '');
        $this->assertSame([], $this->rule()->contentTypes);
        $this->assertSame([], $this->ids());

        // A type the system administrators did not allow is ignored.
        $space->set('contentTypes', 'humhub\modules\some\models\Other,humhub\modules\post\models\Post');
        $this->assertSame(['humhub\modules\post\models\Post'], $this->rule()->contentTypes);
        $this->assertContains((int)$post->content->id, $this->ids());
    }

    public function testArchivedContentIsKeptUnlessAllowed(): void
    {
        $post = $this->oldPost();
        Content::updateAll(['archived' => 1], ['id' => $post->content->id]);

        $this->assertNotContains((int)$post->content->id, $this->ids());

        $this->set('excludeArchived', 0);
        $this->assertContains((int)$post->content->id, $this->ids());
    }

    public function testPinnedContentIsNeverSelected(): void
    {
        $post = $this->oldPost();
        Content::updateAll(['pinned' => 1], ['id' => $post->content->id]);

        $this->assertNotContains((int)$post->content->id, $this->ids());
    }

    public function testStructuralTypesCannotBeSelected(): void
    {
        $this->set('contentTypes', 'humhub\modules\wiki\models\WikiPage,humhub\modules\post\models\Post');

        $this->assertSame(['humhub\modules\post\models\Post'], $this->module()->getContentTypes());
    }

    public function testOnlyPublishedContentIsSelected(): void
    {
        $draft = $this->oldPost('Draft');
        Content::updateAll(['state' => Content::STATE_DRAFT], ['id' => $draft->content->id]);
        $deleted = $this->oldPost('Deleted');
        Content::updateAll(['state' => Content::STATE_DELETED], ['id' => $deleted->content->id]);

        $ids = $this->ids();

        $this->assertNotContains((int)$draft->content->id, $ids);
        $this->assertNotContains((int)$deleted->content->id, $ids);
    }

    public function testContentHandledByTheModuleIsNotSelected(): void
    {
        $posts = [];
        foreach (RetentionItem::BLOCKING_STATUSES as $status) {
            $posts[$status] = $this->oldPost($status);
            $this->item($posts[$status]->content, $status);
        }
        $released = $this->oldPost('Released');
        $this->item($released->content, RetentionItem::STATUS_RELEASED);
        $kept = $this->oldPost('Kept by a check');
        $this->item($kept->content, RetentionItem::STATUS_KEPT);

        $ids = (new CandidateFinder($this->rule()))->findIds(100000);

        foreach ($posts as $post) {
            $this->assertNotContains((int)$post->content->id, $ids);
        }
        $this->assertContains((int)$released->content->id, $ids);
        // Kept by a check: the check table decides when it comes back.
        $this->assertContains((int)$kept->content->id, $ids);
    }

    public function testStillMatchesIgnoresTheItemsAndChecks(): void
    {
        $post = $this->oldPost();
        $id = (int)$post->content->id;
        $this->item($post->content, RetentionItem::STATUS_DUE);
        ContentCheck::remember($id, 'Test', 30);
        $finder = new CandidateFinder($this->rule());

        $this->assertTrue($finder->stillMatches($id));

        Content::updateAll(['pinned' => 1], ['id' => $id]);
        $this->assertFalse($finder->stillMatches($id));
    }

    public function testContentKeptByACheckComesBackWhenDue(): void
    {
        $post = $this->oldPost();
        $id = (int)$post->content->id;
        ContentCheck::remember($id, 'Test', 30);

        $this->assertNotContains($id, (new CandidateFinder($this->rule()))->findIds(100000));
        // The preview checks everything again.
        $this->assertContains($id, $this->ids());

        ContentCheck::updateAll(['next_check_at' => date('Y-m-d H:i:s', time() - 60)], ['content_id' => $id]);
        $this->assertContains($id, (new CandidateFinder($this->rule()))->findIds(100000));
    }

    public function testCheckDatesAreSpread(): void
    {
        foreach ([$this->oldPost('A'), $this->oldPost('B'), $this->oldPost('C'), $this->oldPost('D')] as $post) {
            ContentCheck::remember((int)$post->content->id, 'Test', 30);
            $date = strtotime(ContentCheck::findOne(['content_id' => $post->content->id])->next_check_at);
            $this->assertGreaterThanOrEqual(time() + 30 * 86400 - 5, $date);
            $this->assertLessThanOrEqual(time() + (int)(37.5 * 86400) + 5, $date);
        }
    }

    public function testCandidatesComeInIdOrderAfterTheGivenId(): void
    {
        $first = $this->oldPost('First');
        $second = $this->oldPost('Second');
        $finder = new CandidateFinder($this->rule(), false);

        $ids = $finder->findIds(100000);
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids);
        $this->assertSame([(int)$second->content->id], array_values(array_filter(
            $finder->findIds(100000, (int)$first->content->id),
            static fn(int $id) => $id === (int)$second->content->id || $id === (int)$first->content->id,
        )));
    }

    private function item(Content $content, string $status): void
    {
        (new RetentionItem([
            'content_id' => $content->id,
            'object_model' => $content->object_model,
            'object_id' => $content->object_id,
            'contentcontainer_id' => $content->contentcontainer_id,
            'status' => $status,
            'listed_at' => date('Y-m-d H:i:s'),
            'delete_after' => date('Y-m-d H:i:s'),
        ]))->save(false);
    }

    /**
     * Candidates of space 2, including content kept by an earlier check.
     *
     * @return int[]
     */
    private function ids(): array
    {
        return (new CandidateFinder($this->rule(), false))->findIds(100000);
    }

    private function set(string $name, $value): void
    {
        $this->module()->settings->set($name, $value);
    }
}
