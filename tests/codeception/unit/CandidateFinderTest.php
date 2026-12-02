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
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use Yii;

/**
 * The SQL selection of the age rule: scope, age, flags, states, and the
 * content the module already handles.
 */
class CandidateFinderTest extends RetentionTestCase
{
    public function testSelectedSpacesOnly(): void
    {
        $inScope = $this->oldPost('Space 2');
        $outOfScope = $this->oldPost('Space 1', Space::findOne(['id' => 1]));
        $this->set('spaceScope', Module::SCOPE_SELECTED);
        $this->set('spaceGuids', Space::findOne(['id' => 2])->guid);

        $ids = $this->ids();

        $this->assertContains((int)$inScope->content->id, $ids);
        $this->assertNotContains((int)$outOfScope->content->id, $ids);
    }

    public function testExcludedSpaceIsNeverSelected(): void
    {
        $excluded = $this->oldPost('Space 2');
        $other = $this->oldPost('Space 1', Space::findOne(['id' => 1]));
        $this->set('excludedSpaceGuids', Space::findOne(['id' => 2])->guid);

        $ids = $this->ids();

        $this->assertNotContains((int)$excluded->content->id, $ids);
        $this->assertContains((int)$other->content->id, $ids);
    }

    public function testProfileContentOnlyWhenIncluded(): void
    {
        $profile = $this->oldPost('On my profile', User::findOne(['id' => 3]));
        $space = $this->oldPost('In a space');

        $this->assertNotContains((int)$profile->content->id, $this->ids());

        $this->set('includeProfiles', 1);
        $this->assertContains((int)$profile->content->id, $this->ids());

        // Profiles only.
        $this->set('spaceScope', Module::SCOPE_NONE);
        $ids = $this->ids();
        $this->assertContains((int)$profile->content->id, $ids);
        $this->assertNotContains((int)$space->content->id, $ids);
    }

    public function testNoScopeSelectsNothing(): void
    {
        $this->oldPost();
        $this->set('spaceScope', Module::SCOPE_NONE);

        $this->assertFalse($this->module()->hasAgeScope());
        $this->assertSame([], $this->ids());
        $this->assertSame(0, (new CandidateFinder($this->module()))->count());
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

    public function testRetentionDaysLimit(): void
    {
        $post = $this->createPost('100 days old');
        $date = date('Y-m-d H:i:s', time() - 100 * 86400);
        Content::updateAll(['created_at' => $date, 'updated_at' => $date, 'stream_sort_date' => $date], ['id' => $post->content->id]);

        $this->assertNotContains((int)$post->content->id, $this->ids());

        $this->set('retentionDays', 90);
        $this->assertContains((int)$post->content->id, $this->ids());
    }

    public function testRetentionDaysHaveAMinimum(): void
    {
        $post = $this->createPost('10 days old');
        $date = date('Y-m-d H:i:s', time() - 10 * 86400);
        Content::updateAll(['created_at' => $date, 'updated_at' => $date, 'stream_sort_date' => $date], ['id' => $post->content->id]);
        $this->set('retentionDays', 1);

        $this->assertSame(Module::MIN_RETENTION_DAYS, $this->module()->getRetentionDays());
        $this->assertNotContains((int)$post->content->id, $this->ids());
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

    public function testOnlySelectedContentTypes(): void
    {
        $post = $this->oldPost();
        $this->set('contentTypes', 'humhub\modules\some\models\Other');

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
        $quarantined = $this->oldPost('In the quarantine');
        $failed = $this->oldPost('Not handed over');
        $restored = $this->oldPost('Restored');
        $kept = $this->oldPost('Kept once');
        foreach ([[$quarantined, RetentionItem::STATUS_QUARANTINED], [$failed, RetentionItem::STATUS_FAILED],
                     [$restored, RetentionItem::STATUS_RESTORED], [$kept, RetentionItem::STATUS_KEPT]] as [$post, $status]) {
            $this->item($post->content, $status);
        }

        $ids = $this->ids();

        $this->assertNotContains((int)$quarantined->content->id, $ids);
        $this->assertNotContains((int)$failed->content->id, $ids);
        $this->assertNotContains((int)$restored->content->id, $ids);
        // Kept by a check: the check table decides when it comes back.
        $this->assertContains((int)$kept->content->id, $ids);
    }

    public function testContentKeptByACheckComesBackWhenDue(): void
    {
        $post = $this->oldPost();
        $id = (int)$post->content->id;
        ContentCheck::remember($id, 'Test', 30);

        $this->assertNotContains($id, (new CandidateFinder($this->module()))->findIds(100000));
        // The preview checks everything again.
        $this->assertContains($id, $this->ids());

        ContentCheck::updateAll(['next_check_at' => date('Y-m-d H:i:s', time() - 60)], ['content_id' => $id]);
        $this->assertContains($id, (new CandidateFinder($this->module()))->findIds(100000));
    }

    public function testCheckDatesAreSpread(): void
    {
        $dates = [];
        foreach ([$this->oldPost('A'), $this->oldPost('B'), $this->oldPost('C'), $this->oldPost('D')] as $post) {
            ContentCheck::remember((int)$post->content->id, 'Test', 30);
            $dates[] = strtotime(ContentCheck::findOne(['content_id' => $post->content->id])->next_check_at);
        }

        foreach ($dates as $date) {
            $this->assertGreaterThanOrEqual(time() + 30 * 86400 - 5, $date);
            $this->assertLessThanOrEqual(time() + (int)(37.5 * 86400) + 5, $date);
        }
    }

    public function testCandidatesComeInIdOrderAfterTheGivenId(): void
    {
        $first = $this->oldPost('First');
        $second = $this->oldPost('Second');
        $finder = new CandidateFinder($this->module(), false);

        $ids = $finder->findIds(100000);
        $this->assertSame($ids, array_values(array_unique($ids)));
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids);
        $this->assertSame([$second->content->id], array_values(array_filter(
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
            'reason' => RetentionItem::REASON_AGE,
            'status' => $status,
            'previous_state' => Content::STATE_PUBLISHED,
            'marked_at' => date('Y-m-d H:i:s'),
            'purge_after' => date('Y-m-d H:i:s'),
        ]))->save(false);
    }

    /**
     * Candidates of the current settings, including content kept by an
     * earlier check.
     *
     * @return int[]
     */
    private function ids(): array
    {
        return (new CandidateFinder($this->module(), false))->findIds(100000);
    }

    private function set(string $name, $value): void
    {
        $this->module()->settings->set($name, $value);
    }
}
