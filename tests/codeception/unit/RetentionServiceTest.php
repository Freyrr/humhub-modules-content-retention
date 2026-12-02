<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace contentRetention\unit;

use humhub\modules\comment\models\Comment;
use humhub\modules\content\jobs\PurgeDeletedContents;
use humhub\modules\content\models\Content;
use humhub\modules\contentRetention\models\ConfigureForm;
use humhub\modules\contentRetention\models\ContentCheck;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\models\RetentionRun;
use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\services\CandidateFinder;
use humhub\modules\contentRetention\services\DailyRun;
use humhub\modules\contentRetention\services\RetentionService;
use humhub\modules\contentRetention\services\Statistics;
use humhub\modules\contentRetention\services\VetoChecker;
use contentRetention\RetentionTestCase;
use humhub\modules\file\models\File;
use humhub\modules\like\models\Like;
use humhub\modules\post\models\Post;
use Yii;

/**
 * The lifecycle of a content: selection, checks, quarantine, restore,
 * hand-over to the HumHub trash, deletion by HumHub, trash.
 */
class RetentionServiceTest extends RetentionTestCase
{
    public function testQuarantineStateIsAllowed(): void
    {
        $post = $this->oldPost();
        $this->assertTrue($post->content->getStateService()->canChange(Module::STATE_QUARANTINE));
    }

    public function testOldPostIsMovedToQuarantine(): void
    {
        $post = $this->oldPost();

        $this->service()->markCandidates(1000);

        $content = Content::findOne(['id' => $post->content->id]);
        $this->assertSame(Module::STATE_QUARANTINE, (int)$content->state);
        $item = RetentionItem::findActive($content->id);
        $this->assertNotNull($item);
        $this->assertSame(RetentionItem::REASON_AGE, $item->reason);
        $this->assertSame(Content::STATE_PUBLISHED, (int)$item->previous_state);
    }

    public function testSimulationChangesNothing(): void
    {
        $this->module()->settings->set('mode', Module::MODE_SIMULATE);
        $post = $this->oldPost();

        $this->service()->run();

        $this->assertSame(Content::STATE_PUBLISHED, (int)Content::findOne(['id' => $post->content->id])->state);
        $this->assertNull(RetentionItem::findActive($post->content->id));
    }

    public function testRecentPostIsNotSelected(): void
    {
        $post = $this->createPost('Recent post');

        $this->service()->markCandidates(1000);

        $this->assertSame(Content::STATE_PUBLISHED, (int)Content::findOne(['id' => $post->content->id])->state);
    }

    public function testRecentCommentKeepsOldPost(): void
    {
        $post = $this->oldPost();
        $this->comment($post, 'A recent comment');

        $this->service()->markCandidates(1000);

        $this->assertNull(RetentionItem::findActive($post->content->id));
    }

    public function testPinnedPostIsKept(): void
    {
        $post = $this->oldPost();
        $post->content->updateAttributes(['pinned' => 1]);

        $this->service()->markCandidates(1000);

        $this->assertNull(RetentionItem::findActive($post->content->id));
    }

    public function testPostLinkedByPageUrlIsKept(): void
    {
        $post = $this->oldPost();
        $this->createPost('See [this post](' . $post->content->getUrl() . ')');

        $this->assertStringStartsWith('Referenced', (string)$this->service()->getVetoChecker()->check($post->content));
        $this->service()->markCandidates(1000);

        $this->assertNull(RetentionItem::findActive($post->content->id));
    }

    public function testPostLinkedByPermalinkIsKept(): void
    {
        $post = $this->oldPost();
        $this->createPost('See https://example.com/content/perma?id=' . $post->content->id);

        $this->assertStringStartsWith('Referenced', (string)$this->service()->getVetoChecker()->check($post->content));
    }

    public function testOwnCommentsDoNotCountAsReferences(): void
    {
        $post = $this->oldPost();
        $comment = $this->comment($post, 'Link to the post itself: ' . $post->content->getUrl());
        Comment::updateAll(['created_at' => self::OLD, 'updated_at' => self::OLD], ['id' => $comment->id]);

        $this->assertNull($this->service()->getVetoChecker()->check($post->content));
    }

    public function testRestorePutsPostBack(): void
    {
        $post = $this->oldPost();
        $this->service()->markCandidates(1000);
        $item = RetentionItem::findActive($post->content->id);

        $this->assertTrue($this->service()->restore($item, 1));

        $content = Content::findOne(['id' => $post->content->id]);
        $this->assertSame(Content::STATE_PUBLISHED, (int)$content->state);
        // Not moved to the top of the stream, not shown as edited.
        $this->assertSame(self::OLD, $content->stream_sort_date);
        $this->assertSame(self::OLD, $content->updated_at);
        $this->assertSame(RetentionItem::STATUS_RESTORED, RetentionItem::findOne($item->id)->status);
        // Restored content is not selected again.
        $this->service()->markCandidates(1000);
        $this->assertNull(RetentionItem::findActive($post->content->id));
    }

    public function testQuarantineOnlyModeNeverDeletes(): void
    {
        $post = $this->oldPost();
        $this->service()->markCandidates(1000);
        RetentionItem::updateAll(['purge_after' => self::OLD]);

        $counts = $this->service()->handOverDue(1000);

        $this->assertSame(0, $counts['trashed']);
        $this->assertSame(Module::STATE_QUARANTINE, (int)Content::findOne(['id' => $post->content->id])->state);
    }

    public function testPurgeDeletesPostWithCommentsAndLikesThroughHumHub(): void
    {
        $post = $this->oldPost();
        $contentId = $post->content->id;
        $comment = $this->comment($post, 'Old comment');
        Comment::updateAll(['created_at' => self::OLD, 'updated_at' => self::OLD], ['id' => $comment->id]);
        $like = new Like(['content_id' => $contentId]);
        $this->assertTrue($like->save());
        // The comment moved the post up in the stream: make it old again.
        Content::updateAll(['updated_at' => self::OLD, 'stream_sort_date' => self::OLD], ['id' => $contentId]);

        $this->service()->markCandidates(1000);
        $this->module()->settings->set('mode', Module::MODE_PURGE);
        RetentionItem::updateAll(['purge_after' => self::OLD]);
        $counts = $this->service()->handOverDue(1000);

        // Old content of the fixtures is handed over too.
        $this->assertGreaterThanOrEqual(1, $counts['trashed']);
        $this->assertSame(0, $counts['failed']);
        // In the HumHub trash, with its comments and likes still there.
        $this->assertSame(Content::STATE_DELETED, (int)Content::findOne(['id' => $contentId])->state);
        $this->assertTrue(Comment::find()->where(['content_id' => $contentId])->exists());
        $this->assertSame(RetentionItem::STATUS_TRASHED, RetentionItem::findOne(['content_id' => $contentId])->status);
        // Not shown as edited, not moved up in the stream.
        $this->assertSame(self::OLD, Content::findOne(['id' => $contentId])->updated_at);

        $this->assertGreaterThanOrEqual(1, $this->deleteByHumHub());

        $this->assertNull(Content::findOne(['id' => $contentId]));
        $this->assertNull(Post::findOne(['id' => $post->id]));
        $this->assertFalse(Comment::find()->where(['content_id' => $contentId])->exists());
        $this->assertFalse(Like::find()->where(['content_id' => $contentId])->exists());
        $item = RetentionItem::find()->where(['object_model' => Post::class, 'object_id' => $post->id])->one();
        $this->assertSame(RetentionItem::STATUS_PURGED, $item->status);
        $this->assertNull($item->content_id);
    }

    public function testPurgeDeletesFilesOfPostAndCommentsFromDatabaseAndStorage(): void
    {
        $post = $this->oldPost();
        $contentId = $post->content->id;
        $postFile = $this->attachFile($post, 'post-attachment.txt');
        $comment = $this->comment($post, 'Comment with a file');
        $commentFile = $this->attachFile($comment, 'comment-attachment.txt');
        Comment::updateAll(['created_at' => self::OLD, 'updated_at' => self::OLD], ['id' => $comment->id]);
        Content::updateAll(['updated_at' => self::OLD, 'stream_sort_date' => self::OLD], ['id' => $contentId]);
        $this->assertTrue($postFile->getStore()->has());
        $this->assertTrue($commentFile->getStore()->has());

        $this->service()->markCandidates(1000);
        $item = RetentionItem::findActive($contentId);
        $this->assertSame(2, (int)$item->files_count);
        $this->module()->settings->set('mode', Module::MODE_PURGE);
        RetentionItem::updateAll(['purge_after' => self::OLD]);
        $this->service()->handOverDue(1000);
        $this->deleteByHumHub();

        $this->assertNull(Content::findOne(['id' => $contentId]));
        $this->assertNull(File::findOne(['id' => $postFile->id]));
        $this->assertNull(File::findOne(['id' => $commentFile->id]));
        $this->assertFalse($postFile->getStore()->has());
        $this->assertFalse($commentFile->getStore()->has());
        $this->assertSame(RetentionItem::STATUS_PURGED, RetentionItem::findOne($item->id)->status);
    }

    public function testNewCommentInQuarantinePutsPostBack(): void
    {
        $post = $this->oldPost();
        $this->service()->markCandidates(1000);
        $this->module()->settings->set('mode', Module::MODE_PURGE);
        RetentionItem::updateAll(['purge_after' => self::OLD, 'marked_at' => '2021-01-01 00:00:00']);
        // HumHub refuses comments on unpublished content; another module or
        // an import could still write one.
        Yii::$app->db->createCommand()->insert('comment', [
            'message' => 'Comment written during the quarantine',
            'content_id' => $post->content->id,
            'created_at' => date('Y-m-d H:i:s'),
            'created_by' => 2,
        ])->execute();

        $counts = $this->service()->handOverDue(1000);

        $this->assertSame(1, $counts['kept']);
        $this->assertSame(Content::STATE_PUBLISHED, (int)Content::findOne(['id' => $post->content->id])->state);
    }

    public function testTrashKeepsDeletedPost(): void
    {
        $this->module()->settings->set('trashDays', 10);
        $post = $this->createPost('Deleted by its author');
        $contentId = $post->content->id;

        $this->assertTrue($post->delete());

        $this->assertSame(Module::STATE_QUARANTINE, (int)Content::findOne(['id' => $contentId])->state);
        $item = RetentionItem::findActive($contentId);
        $this->assertSame(RetentionItem::REASON_TRASH, $item->reason);

        // The nightly purge of HumHub leaves it alone.
        (new PurgeDeletedContents())->run();
        $this->assertNotNull(Content::findOne(['id' => $contentId]));

        // Trash content goes to the HumHub trash when due, also in
        // "quarantine only" mode, and HumHub deletes it.
        $item = RetentionItem::findActive($contentId);
        RetentionItem::updateAll(['purge_after' => self::OLD]);
        $this->service()->handOverDue(1000);
        $this->assertSame(Content::STATE_DELETED, (int)Content::findOne(['id' => $contentId])->state);
        $this->deleteByHumHub();
        $this->assertNull(Content::findOne(['id' => $contentId]));
        $this->assertSame(RetentionItem::STATUS_PURGED, RetentionItem::findOne($item->id)->status);
    }

    /**
     * Old content in the trash that an editor deletes becomes content
     * deleted by a user: it stays at least the trash period, and it is not
     * checked again, so that a reference made meanwhile does not make
     * visible again what the editor deleted.
     */
    public function testOldContentDeletedInTheTrashBecomesDeletedContent(): void
    {
        $this->module()->settings->set('trashDays', 10);
        $this->module()->settings->set('mode', Module::MODE_PURGE);
        $post = $this->oldPost('Old and then deleted');
        $contentId = $post->content->id;
        $this->service()->markCandidates(1000);
        $item = RetentionItem::findActive($contentId);
        $this->assertSame(RetentionItem::REASON_AGE, $item->reason);
        $this->createPost('See https://example.com/content/perma?id=' . $contentId);

        $this->assertTrue(Post::findOne($post->id)->delete());

        $this->assertSame(Module::STATE_QUARANTINE, (int)Content::findOne(['id' => $contentId])->state);
        $item = RetentionItem::findOne($item->id);
        $this->assertSame(RetentionItem::REASON_TRASH, $item->reason);
        $this->assertGreaterThanOrEqual(date('Y-m-d H:i:s', time() + 9 * 86400), $item->purge_after);

        // Due: handed to HumHub although it is referenced.
        RetentionItem::updateAll(['purge_after' => self::OLD], ['id' => $item->id]);
        $this->service()->handOverDue(1000);
        $this->assertSame(RetentionItem::STATUS_TRASHED, RetentionItem::findOne($item->id)->status);
        $this->assertSame(Content::STATE_DELETED, (int)Content::findOne(['id' => $contentId])->state);
    }

    /**
     * The purge job of HumHub would delete only the content row of a record
     * that cannot be loaded, leaving the record and its files orphaned.
     */
    public function testUnloadableRecordStaysInQuarantine(): void
    {
        $this->module()->settings->set('trashDays', 10);
        $post = $this->createPost('Deleted by its author');
        $contentId = $post->content->id;
        $this->assertTrue($post->delete());
        RetentionItem::updateAll(['purge_after' => self::OLD]);
        Content::updateAll(['object_id' => 999999], ['id' => $contentId]);

        $counts = $this->service()->handOverDue(1000);

        $this->assertSame(1, $counts['failed']);
        $this->assertSame(Module::STATE_QUARANTINE, (int)Content::findOne(['id' => $contentId])->state);
        $this->assertSame(RetentionItem::STATUS_FAILED, RetentionItem::findActive($contentId)->status);
        (new PurgeDeletedContents())->run();
        $this->assertNotNull(Content::findOne(['id' => $contentId]));
    }

    /**
     * Content of the age rule whose record cannot be loaded any more cannot
     * be checked again: it stays hidden in the quarantine, it is not
     * published again.
     */
    public function testUnloadableRecordOfAgeRuleStaysInQuarantine(): void
    {
        $post = $this->oldPost();
        $this->service()->markCandidates(1000);
        $this->module()->settings->set('mode', Module::MODE_PURGE);
        RetentionItem::updateAll(['purge_after' => self::OLD]);
        Content::updateAll(['object_id' => 999999], ['id' => $post->content->id]);

        $this->service()->handOverDue(1000);
        RetentionItem::updateAll(['purge_after' => self::OLD], ['content_id' => $post->content->id]);
        $this->service()->handOverDue(1000);

        $this->assertSame(Module::STATE_QUARANTINE, (int)Content::findOne(['id' => $post->content->id])->state);
        $item = RetentionItem::findActive($post->content->id);
        $this->assertSame(RetentionItem::STATUS_FAILED, $item->status);
        $this->assertSame(2, (int)$item->attempts);
    }

    /**
     * Content that keeps failing is tried again after 1, 2, 4... days, up
     * to Module::$maxRetryDays, and does not take the places of the content
     * that is due.
     */
    public function testFailedContentWaitsLongerAndDoesNotBlockTheOthers(): void
    {
        $this->module()->settings->set('mode', Module::MODE_PURGE);
        $blocked = [];
        for ($i = 0; $i < 3; $i++) {
            $blocked[] = $this->oldPost('Blocked ' . $i);
        }
        $this->service()->markCandidates(1000);
        $due = $this->oldPost('Due');
        $this->service()->markCandidates(1000);
        // The blocked ones are older, so they come first; their records
        // cannot be loaded.
        RetentionItem::updateAll(['purge_after' => '2020-01-01 00:00:00']);
        RetentionItem::updateAll(['purge_after' => '2021-01-01 00:00:00'], ['content_id' => $due->content->id]);
        foreach ($blocked as $post) {
            Content::updateAll(['object_id' => 999000 + (int)$post->content->id], ['id' => $post->content->id]);
        }
        $blockedIds = array_map(static fn($post) => (int)$post->content->id, $blocked);
        // Only the blocked ones and the due one take part.
        RetentionItem::updateAll(['purge_after' => date('Y-m-d H:i:s', time() + 86400 * 365)], [
            'AND', ['status' => RetentionItem::STATUS_QUARANTINED], ['NOT IN', 'content_id', array_merge($blockedIds, [(int)$due->content->id])],
        ]);

        // First run, room for 3: the 3 blocked ones fail.
        $counts = $this->service()->handOverDue(3);
        $this->assertSame(3, $counts['failed']);
        $this->assertSame(Module::STATE_QUARANTINE, (int)Content::findOne(['id' => $due->content->id])->state);

        // They wait a day: the next run reaches the due one.
        $counts = $this->service()->handOverDue(3);
        $this->assertSame(1, $counts['trashed']);
        $this->assertSame(Content::STATE_DELETED, (int)Content::findOne(['id' => $due->content->id])->state);

        // The wait doubles at every failure, up to the maximum.
        $item = RetentionItem::findActive($blockedIds[0]);
        $expected = [1 => 1, 2 => 2, 3 => 4, 4 => 8, 5 => 16, 6 => 30, 7 => 30];
        foreach ($expected as $attempt => $days) {
            if ($attempt > 1) {
                RetentionItem::updateAll(['purge_after' => self::OLD], ['id' => $item->id]);
                $this->service()->handOver(RetentionItem::findOne($item->id));
            }
            $item = RetentionItem::findOne($item->id);
            $this->assertSame($attempt, (int)$item->attempts);
            $this->assertSame(date('Y-m-d H:i:s', strtotime('today') + $days * 86400), $item->purge_after, "attempt $attempt");
        }
    }

    /**
     * An error during the checks at hand-over time (database, another
     * module) must not publish the content again.
     */
    public function testCheckErrorAtHandOverKeepsQuarantine(): void
    {
        $post = $this->oldPost();
        $this->service()->markCandidates(1000);
        $this->module()->settings->set('mode', Module::MODE_PURGE);
        RetentionItem::updateAll(['purge_after' => self::OLD]);
        $failing = new class ($this->module()) extends VetoChecker {
            public function veto(Content $content, ?string $since = null): ?string
            {
                throw new \RuntimeException('Database gone away');
            }
        };

        $counts = (new RetentionService($this->module(), $failing))->handOverDue(1000);

        $this->assertGreaterThanOrEqual(1, $counts['failed']);
        $this->assertSame(Module::STATE_QUARANTINE, (int)Content::findOne(['id' => $post->content->id])->state);
        $item = RetentionItem::findActive($post->content->id);
        $this->assertSame(RetentionItem::STATUS_FAILED, $item->status);
        $this->assertStringContainsString('Database gone away', $item->note);
    }

    /**
     * A content kept by a check is remembered and skipped until it is due
     * for a new check; saving settings it does not depend on changes nothing.
     */
    public function testKeptContentIsSkippedUntilCheckedAgain(): void
    {
        $post = $this->oldPost();
        $this->createPost('See https://example.com/content/perma?id=' . $post->content->id);

        $this->service()->markCandidates(1000);

        $check = ContentCheck::findOne(['content_id' => $post->content->id]);
        $this->assertNotNull($check);
        $this->assertStringStartsWith('Referenced', $check->veto);
        $this->assertGreaterThan(date('Y-m-d H:i:s', time() + 29 * 86400), $check->next_check_at);

        // The reference goes away: the content is not checked again yet.
        Post::deleteAll(['like', 'message', 'perma?id=' . $post->content->id]);
        $this->service()->markCandidates(1000);
        $this->assertNull(RetentionItem::findActive($post->content->id));

        // Saving the settings: a reference does not depend on them.
        $form = new ConfigureForm($this->module());
        $this->assertTrue($form->save());
        $this->service()->markCandidates(1000);
        $this->assertNull(RetentionItem::findActive($post->content->id));

        // Due for a new check: it is moved now.
        ContentCheck::updateAll(['next_check_at' => date('Y-m-d H:i:s', time() - 60)], ['content_id' => $post->content->id]);
        $this->service()->markCandidates(1000);
        $this->assertNotNull(RetentionItem::findActive($post->content->id));
        $this->assertNull(ContentCheck::findOne(['content_id' => $post->content->id]));
    }

    /**
     * Without remembering the checks, a selection that always starts from
     * the first candidates would never reach content beyond the first
     * limit × 10 kept ones.
     */
    public function testSelectionReachesContentBehindManyKeptOnes(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->oldPost('Protected ' . $i);
        }
        $target = $this->oldPost('The one to move');
        $targetId = (int)$target->content->id;
        $vetoAllButTarget = new class ($this->module(), $targetId) extends VetoChecker {
            public function __construct(Module $module, private int $targetId)
            {
                parent::__construct($module);
            }

            public function veto(Content $content, ?string $since = null): ?string
            {
                return (int)$content->id === $this->targetId ? null : 'Test veto';
            }
        };
        $service = new RetentionService($this->module(), $vetoAllButTarget);
        $candidates = (new CandidateFinder($this->module(), false))->count();
        $this->assertGreaterThan(10, $candidates);

        // One content per run, so at most 10 checked per run.
        for ($run = 0; $run <= intdiv($candidates, 10) + 1 && RetentionItem::findActive($targetId) === null; $run++) {
            $service->markCandidates(1);
        }

        $this->assertNotNull(RetentionItem::findActive($targetId));
    }

    /**
     * Between the selection and the quarantine someone deletes the content:
     * the module leaves it alone, so a later restore cannot undo the
     * deletion.
     */
    public function testContentChangedBeforeQuarantineIsLeftAlone(): void
    {
        $post = $this->oldPost();
        $contentId = (int)$post->content->id;
        $deleteMeanwhile = new class ($this->module(), $contentId) extends VetoChecker {
            public function __construct(Module $module, private int $contentId)
            {
                parent::__construct($module);
            }

            public function veto(Content $content, ?string $since = null): ?string
            {
                if ((int)$content->id === $this->contentId) {
                    Content::updateAll(['state' => Content::STATE_DELETED], ['id' => $this->contentId]);
                }

                return null;
            }
        };

        (new RetentionService($this->module(), $deleteMeanwhile))->markCandidates(1000);

        $this->assertSame(Content::STATE_DELETED, (int)Content::findOne(['id' => $contentId])->state);
        $this->assertFalse(RetentionItem::find()->where(['content_id' => $contentId])->exists());
    }

    /**
     * An administrator restores the content while the daily run checks it
     * again before handing it to HumHub: the restore wins, the content is
     * not handed to HumHub.
     */
    public function testRestoreDuringTheChecksWins(): void
    {
        $post = $this->oldPost();
        $this->service()->markCandidates(1000);
        $this->module()->settings->set('mode', Module::MODE_PURGE);
        RetentionItem::updateAll(['purge_after' => self::OLD]);
        $item = RetentionItem::findActive($post->content->id);

        $module = $this->module();
        $checker = new class ($module) extends VetoChecker {
            public ?\Closure $during = null;

            public function veto(Content $content, ?string $since = null): ?string
            {
                ($this->during)();

                return parent::veto($content, $since);
            }
        };
        $checker->during = fn() => (new RetentionService($module))->restore(RetentionItem::findOne($item->id), 1);
        (new RetentionService($module, $checker))->handOverDue(10);

        $this->assertSame(RetentionItem::STATUS_RESTORED, RetentionItem::findOne($item->id)->status);
        $this->assertSame(Content::STATE_PUBLISHED, (int)Content::findOne(['id' => $post->content->id])->state);
    }

    public function testContentPutBackOutsideTheModuleIsRestored(): void
    {
        $post = $this->oldPost();
        $this->service()->markCandidates(1000);
        $this->module()->settings->set('mode', Module::MODE_PURGE);
        RetentionItem::updateAll(['purge_after' => self::OLD]);
        Content::updateAll(['state' => Content::STATE_PUBLISHED], ['id' => $post->content->id]);
        $item = RetentionItem::findActive($post->content->id);

        $this->service()->handOver($item);

        $this->assertSame(RetentionItem::STATUS_RESTORED, RetentionItem::findOne($item->id)->status);
        $this->service()->markCandidates(1000);
        $this->assertNull(RetentionItem::findActive($post->content->id));
    }

    /**
     * The confirmation does not depend on the foreign key that sets
     * content_id to NULL.
     */
    public function testDeletionIsConfirmedWithoutTheForeignKey(): void
    {
        $post = $this->oldPost();
        $this->service()->markCandidates(1000);
        $this->module()->settings->set('mode', Module::MODE_PURGE);
        RetentionItem::updateAll(['purge_after' => self::OLD]);
        $this->service()->handOverDue(1000);
        $item = RetentionItem::findOne(['content_id' => $post->content->id]);
        $db = Yii::$app->db;
        $db->createCommand('SET FOREIGN_KEY_CHECKS = 0')->execute();
        try {
            RetentionItem::updateAll(['content_id' => 99999999], ['id' => $item->id]);
        } finally {
            $db->createCommand('SET FOREIGN_KEY_CHECKS = 1')->execute();
        }

        $result = $this->service()->confirmDeleted();

        $this->assertGreaterThanOrEqual(1, $result['deleted']);
        $item = RetentionItem::findOne($item->id);
        $this->assertSame(RetentionItem::STATUS_PURGED, $item->status);
        $this->assertNull($item->content_id);
    }

    /**
     * The summary of the preview: what the rule would move to the trash,
     * what the next run hands to HumHub and what HumHub deletes next.
     */
    public function testPreviewSummary(): void
    {
        $this->module()->settings->set('mode', Module::MODE_PURGE);
        $kept = $this->oldPost('Kept');
        $this->createPost('See https://example.com/content/perma?id=' . $kept->content->id);
        $withFile = $this->oldPost('With a file');
        $file = $this->attachFile($withFile, 'preview.txt');
        Content::updateAll(['updated_at' => self::OLD, 'stream_sort_date' => self::OLD], ['id' => $withFile->content->id]);

        $result = $this->service()->simulate(50);
        $moved = array_filter($result['items'], static fn($row) => $row['veto'] === null);
        $this->assertSame(count($moved), $result['toTrash']['count']);
        $this->assertGreaterThanOrEqual(1, $result['toTrash']['files']);
        $this->assertGreaterThanOrEqual((int)$file->size, $result['toTrash']['size']);
        $this->assertSame(['count' => 0, 'files' => 0, 'size' => 0], $result['due']);
        $this->assertSame(['count' => 0, 'files' => 0, 'size' => 0], $result['handed']);

        // In the trash, not due yet: nothing for the next run.
        $this->service()->run();
        $item = RetentionItem::findOne(['content_id' => $withFile->content->id]);
        $this->assertSame(0, $this->service()->nextHandOver()['due']['count']);

        // Due before the next daily run: handed to HumHub by it, with its
        // files.
        RetentionItem::updateAll(['purge_after' => date('Y-m-d H:i:s', DailyRun::next() - 60)], ['id' => $item->id]);
        $next = $this->service()->nextHandOver();
        $this->assertSame(1, $next['due']['count']);
        $this->assertSame((int)$item->files_size, $next['due']['size']);
        $this->assertGreaterThanOrEqual((int)$file->size, $next['due']['size']);

        // Only content deleted by users is handed to HumHub in the mode
        // that never deletes old content.
        $this->module()->settings->set('mode', Module::MODE_MARK);
        $this->assertSame(0, $this->service()->nextHandOver()['due']['count']);
        $this->module()->settings->set('mode', Module::MODE_PURGE);

        // Handed to HumHub: deleted the coming night.
        RetentionItem::updateAll(['purge_after' => self::OLD], ['id' => $item->id]);
        $this->service()->handOverDue(10);
        $next = $this->service()->nextHandOver();
        $this->assertSame(1, $next['handed']['count']);
        $this->assertGreaterThanOrEqual((int)$file->size, $next['handed']['size']);
    }

    public function testRunIsRecordedWithStatistics(): void
    {
        $this->module()->settings->set('mode', Module::MODE_PURGE);
        $kept = $this->oldPost('Kept');
        $this->createPost('See https://example.com/content/perma?id=' . $kept->content->id);
        $withFile = $this->oldPost('With a file');
        $file = $this->attachFile($withFile, 'run.txt');
        Content::updateAll(['updated_at' => self::OLD, 'stream_sort_date' => self::OLD], ['id' => $withFile->content->id]);

        // First run: to the quarantine. Second: to the trash. Then HumHub
        // deletes it, and the third run confirms it.
        $this->service()->run();
        RetentionItem::updateAll(['purge_after' => self::OLD]);
        $this->service()->run(RetentionRun::TRIGGER_CONSOLE);
        (new PurgeDeletedContents())->run();
        $this->service()->run();

        $runs = RetentionRun::find()->orderBy(['id' => SORT_ASC])->all();
        $this->assertCount(3, $runs);
        $this->assertGreaterThanOrEqual(1, $runs[0]->marked);
        $this->assertNotNull($runs[0]->finished_at);
        $this->assertNull($runs[0]->error);
        $this->assertArrayHasKey('Referenced in post', $runs[0]->getVetoCounts());
        $this->assertSame(RetentionRun::TRIGGER_CONSOLE, $runs[1]->trigger);
        $this->assertGreaterThanOrEqual(1, $runs[1]->trashed);
        $this->assertGreaterThanOrEqual(1, $runs[2]->deleted);
        $this->assertGreaterThanOrEqual((int)$file->size, $runs[2]->files_size);

        $statistics = new Statistics();
        $month = $statistics->monthly()[0];
        $this->assertSame(date('Y-m'), $month['month']);
        $this->assertSame(3, $month['runs']);
        $this->assertGreaterThanOrEqual(1, $month['deleted']);
        $this->assertArrayHasKey('Referenced in post', $statistics->vetoes());
        $this->assertSame([], $statistics->warnings());
    }

    public function testDeletedLogEntriesAreCounted(): void
    {
        $post = $this->oldPost();
        $this->service()->markCandidates(1000);
        RetentionItem::updateAll(
            ['status' => RetentionItem::STATUS_RESTORED, 'finished_at' => self::OLD],
            ['content_id' => $post->content->id],
        );

        $counts = $this->service()->run();

        $this->assertSame(1, $counts['log_purged']);
        $this->assertSame(1, RetentionRun::find()->one()->log_purged);
    }

    /**
     * The totals per month are grouped in PHP, without a date function of
     * the database.
     */
    public function testMonthlyTotals(): void
    {
        $thisMonth = date('Y-m-01 10:00:00');
        $lastMonth = date('Y-m-01 10:00:00', strtotime(date('Y-m-01') . ' -1 month'));
        $longAgo = date('Y-m-01 10:00:00', strtotime(date('Y-m-01') . ' -13 months'));
        foreach ([[$thisMonth, 2, 100], [$thisMonth, 3, 50], [$lastMonth, 7, 0], [$longAgo, 11, 0]] as [$date, $deleted, $size]) {
            (new RetentionRun([
                'started_at' => $date,
                'trigger' => RetentionRun::TRIGGER_CRON,
                'mode' => Module::MODE_PURGE,
                'deleted' => $deleted,
                'files_size' => $size,
            ]))->save(false);
        }

        $months = (new Statistics())->monthly();

        $this->assertSame([substr($thisMonth, 0, 7), substr($lastMonth, 0, 7)], array_column($months, 'month'));
        $this->assertSame(2, $months[0]['runs']);
        $this->assertSame(5, $months[0]['deleted']);
        $this->assertSame(150, $months[0]['files_size']);
        $this->assertSame(7, $months[1]['deleted']);
        $this->assertCount(1, (new Statistics())->monthly(1));
    }

    /**
     * Cron jobs broken from the start: there is no run to look at, so the
     * date the module was installed tells.
     */
    public function testWarningWhenTheModuleNeverRan(): void
    {
        $statistics = new Statistics($this->module());
        $installed = $statistics->installedAt();
        $this->assertNotNull($installed, 'The migration table must know the first migration of the module.');

        $this->setInstalledAt(time() - 3600);
        $this->assertSame([], $statistics->warnings());

        $this->setInstalledAt(time() - 5 * 86400);
        $warnings = $statistics->warnings();
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('has never run', $warnings[0]);

        // One run is enough (a new page load: the last run is read once).
        $this->service()->run();
        $this->assertSame([], (new Statistics($this->module()))->warnings());
    }

    public function testWarningWhenARunIsSlow(): void
    {
        $run = new RetentionRun([
            'started_at' => date('Y-m-d H:i:s', time() - 7200),
            'finished_at' => date('Y-m-d H:i:s', time() - 7200 + 45 * 60),
            'trigger' => RetentionRun::TRIGGER_CRON,
            'mode' => Module::MODE_PURGE,
        ]);
        $run->save(false);
        $this->assertSame(45 * 60, $run->getDuration());

        $warnings = (new Statistics($this->module()))->warnings();
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('45 minutes', $warnings[0]);

        // Below the threshold, or still running: no warning.
        $this->module()->slowRunMinutes = 60;
        try {
            $this->assertSame([], (new Statistics($this->module()))->warnings());
        } finally {
            $this->module()->slowRunMinutes = 30;
        }
        $run->finished_at = null;
        $run->save(false);
        $this->assertNull($run->getDuration());
        $this->assertSame([], (new Statistics($this->module()))->warnings());
    }

    public function testStatisticsWarnAboutStoppedJobs(): void
    {
        (new RetentionRun([
            'started_at' => date('Y-m-d H:i:s', time() - 5 * 86400),
            'finished_at' => date('Y-m-d H:i:s', time() - 5 * 86400),
            'trigger' => RetentionRun::TRIGGER_CRON,
            'mode' => Module::MODE_PURGE,
            'error' => 'Boom',
        ]))->save(false);
        $trashed = $this->oldPost('Trashed');
        $failed = $this->oldPost('Failed');
        $this->service()->markCandidates(1000);
        RetentionItem::updateAll([
            'status' => RetentionItem::STATUS_TRASHED,
            'handed_at' => date('Y-m-d H:i:s', time() - 3 * 86400),
        ], ['content_id' => $trashed->content->id]);
        RetentionItem::updateAll(['status' => RetentionItem::STATUS_FAILED, 'attempts' => 3], ['content_id' => $failed->content->id]);

        $warnings = (new Statistics())->warnings();

        // Last run too old, last run failed, content not deleted by HumHub,
        // content not handed over for 3 runs.
        $this->assertCount(4, $warnings);
    }

    public function testContentTakenOutOfTheTrashIsRestored(): void
    {
        $post = $this->oldPost();
        $this->service()->markCandidates(1000);
        $this->module()->settings->set('mode', Module::MODE_PURGE);
        RetentionItem::updateAll(['purge_after' => self::OLD]);
        $this->service()->handOverDue(1000);
        $item = RetentionItem::findOne(['content_id' => $post->content->id]);
        $this->assertSame(RetentionItem::STATUS_TRASHED, $item->status);

        // An administrator restores it from the trash before the night.
        Content::updateAll(['state' => Content::STATE_PUBLISHED], ['id' => $post->content->id]);
        $this->service()->confirmDeleted();

        $this->assertSame(RetentionItem::STATUS_RESTORED, RetentionItem::findOne($item->id)->status);
        $this->assertNotNull(Content::findOne(['id' => $post->content->id]));
        // A wanted restore: the age rule leaves it alone from now on.
        $this->service()->markCandidates(1000);
        $this->assertNull(RetentionItem::findActive($post->content->id));
    }

    /**
     * Without the module nobody would delete content in the quarantine
     * state: disabling it must hand everything back to HumHub.
     */
    public function testDisablingPutsQuarantineBackToHumHub(): void
    {
        $old = $this->oldPost();
        $this->service()->markCandidates(1000);
        $this->module()->settings->set('trashDays', 10);
        $deleted = $this->createPost('Deleted by its author');
        $deleted->delete();
        $this->assertSame(Module::STATE_QUARANTINE, (int)Content::findOne(['id' => $deleted->content->id])->state);

        $this->service()->releaseAll();

        // Old content: back to its previous state.
        $this->assertSame(Content::STATE_PUBLISHED, (int)Content::findOne(['id' => $old->content->id])->state);
        // Deleted content: back to the HumHub trash, purged by HumHub.
        $this->assertSame(Content::STATE_DELETED, (int)Content::findOne(['id' => $deleted->content->id])->state);
        (new PurgeDeletedContents())->run();
        $this->assertNull(Content::findOne(['id' => $deleted->content->id]));
        $this->assertFalse(Content::find()->where(['state' => Module::STATE_QUARANTINE])->exists());
    }

    public function testDeletedSpaceHandsContentBackToHumHub(): void
    {
        $post = $this->oldPost();
        $this->service()->markCandidates(1000);

        $released = $this->service()->releaseContainer((int)$post->content->contentcontainer_id);

        // The old content of the fixtures in the same space is released too.
        $this->assertGreaterThanOrEqual(1, $released);
        $this->assertSame(Content::STATE_DELETED, (int)Content::findOne(['id' => $post->content->id])->state);
    }

    private function setInstalledAt(int $time): void
    {
        Yii::$app->db->createCommand()
            ->update('{{%migration}}', ['apply_time' => $time], ['version' => Statistics::FIRST_MIGRATION])
            ->execute();
    }

    /**
     * Runs the nightly purge of HumHub and records what it deleted.
     */
    private function deleteByHumHub(): int
    {
        (new PurgeDeletedContents())->run();

        return $this->service()->confirmDeleted()['deleted'];
    }

    /**
     * A content whose checks fail is not tried again at every run, so that
     * a fixed block of failing content cannot hide the content behind it.
     */
    public function testCheckErrorsAreRememberedWithAGrowingWait(): void
    {
        $post = $this->oldPost();
        $id = (int)$post->content->id;
        $failing = new class ($this->module()) extends VetoChecker {
            public function veto(Content $content, ?string $since = null): ?string
            {
                throw new \RuntimeException('Broken module');
            }
        };
        $service = new RetentionService($this->module(), $failing);

        $this->assertGreaterThanOrEqual(1, $service->markCandidates(1000)['check_errors']);
        $check = ContentCheck::findOne(['content_id' => $id]);
        $this->assertSame(VetoChecker::CHECK_FAILED . 'Broken module', $check->veto);
        $this->assertSame(86400, strtotime($check->next_check_at) - strtotime($check->checked_at));

        // Not tried again before its date.
        $this->assertSame(0, $service->markCandidates(1000)['check_errors']);

        // When it fails again the wait doubles.
        ContentCheck::updateAll(['next_check_at' => date('Y-m-d H:i:s', time() - 60)], ['content_id' => $id]);
        $service->markCandidates(1000);
        $check = ContentCheck::findOne(['content_id' => $id]);
        $this->assertSame(2 * 86400, strtotime($check->next_check_at) - strtotime($check->checked_at));
        $this->assertNull(RetentionItem::findActive($id));
    }

    /**
     * A content deleted by an editor while in the trash of the module (with
     * no trash period) is not brought back by a restore.
     */
    public function testRestoreDoesNotBringBackContentDeletedInTheMeantime(): void
    {
        $post = $this->oldPost();
        $this->service()->markCandidates(1000);
        $item = RetentionItem::findActive($post->content->id);
        Content::updateAll(['state' => Content::STATE_DELETED], ['id' => $post->content->id]);

        $this->assertFalse($this->service()->restore($item, 1));

        $this->assertSame(Content::STATE_DELETED, (int)Content::findOne(['id' => $post->content->id])->state);
        $item = RetentionItem::findOne($item->id);
        $this->assertSame(RetentionItem::STATUS_RELEASED, $item->status);
        $this->assertSame('Deleted in the meantime', $item->note);
    }

    public function testGoneContentLeavesNoContentId(): void
    {
        $post = $this->oldPost();
        $this->service()->markCandidates(1000);
        $this->module()->settings->set('mode', Module::MODE_PURGE);
        $item = RetentionItem::findActive($post->content->id);
        RetentionItem::updateAll(['purge_after' => self::OLD]);
        $db = Yii::$app->db;
        $db->createCommand('SET FOREIGN_KEY_CHECKS = 0')->execute();
        try {
            RetentionItem::updateAll(['content_id' => 99999999], ['id' => $item->id]);
        } finally {
            $db->createCommand('SET FOREIGN_KEY_CHECKS = 1')->execute();
        }

        $this->assertSame(RetentionItem::STATUS_GONE, $this->service()->handOver(RetentionItem::findOne($item->id)));

        $item = RetentionItem::findOne($item->id);
        $this->assertSame(RetentionItem::STATUS_GONE, $item->status);
        $this->assertNull($item->content_id);
    }
}
