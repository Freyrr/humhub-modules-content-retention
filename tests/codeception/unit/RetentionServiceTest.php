<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace contentRetention\unit;

use contentRetention\RetentionTestCase;
use humhub\modules\comment\models\Comment;
use humhub\modules\content\jobs\PurgeDeletedContents;
use humhub\modules\content\models\Content;
use humhub\modules\contentRetention\models\ConfigureForm;
use humhub\modules\contentRetention\models\ContentCheck;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\models\RetentionRun;
use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\notifications\ContentDue;
use humhub\modules\contentRetention\notifications\DeletionSoon;
use humhub\modules\contentRetention\services\DailyRun;
use humhub\modules\contentRetention\services\RetentionService;
use humhub\modules\contentRetention\services\Statistics;
use humhub\modules\contentRetention\services\VetoChecker;
use humhub\modules\file\models\File;
use humhub\modules\like\models\Like;
use humhub\modules\notification\models\Notification;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use Yii;
use yii\base\Event;

/**
 * The lifecycle of a content: listed, notified, kept by a space
 * administrator or checked again and deleted the normal way of HumHub,
 * then purged by HumHub.
 */
class RetentionServiceTest extends RetentionTestCase
{
    public function testOldPostIsListedAndStaysVisible(): void
    {
        $post = $this->oldPost();

        $counts = $this->listAll();

        $this->assertGreaterThanOrEqual(1, $counts['listed']);
        $item = $this->item($post);
        $this->assertSame(RetentionItem::STATUS_DUE, $item->status);
        $this->assertSame((int)$post->content->contentcontainer_id, (int)$item->contentcontainer_id);
        $this->assertEqualsWithDelta(time() + 30 * 86400, strtotime($item->delete_after), 5);
        // Listing changes nothing in the content.
        $content = Content::findOne(['id' => $post->content->id]);
        $this->assertSame(Content::STATE_PUBLISHED, (int)$content->state);
        $this->assertSame(self::OLD, $content->updated_at);
    }

    public function testTheNoticePeriodOfTheSpace(): void
    {
        $this->module()->settings->contentContainer($this->space())->set('noticeDays', 60);
        $post = $this->oldPost();

        $this->listAll();

        $this->assertEqualsWithDelta(time() + 60 * 86400, strtotime($this->item($post)->delete_after), 5);
    }

    public function testSimulationChangesNothing(): void
    {
        $this->module()->settings->set('mode', Module::MODE_SIMULATE);
        $post = $this->oldPost();

        $counts = $this->service()->run();

        $this->assertSame(1, $counts['spaces']);
        $this->assertSame(0, $counts['listed']);
        $this->assertFalse(RetentionItem::find()->exists());
        $this->assertSame(Content::STATE_PUBLISHED, (int)Content::findOne(['id' => $post->content->id])->state);
    }

    public function testListModeNeverDeletes(): void
    {
        $post = $this->oldPost();
        $this->service()->run();
        RetentionItem::updateAll(['delete_after' => self::OLD, 'notified_at' => self::OLD]);

        $counts = $this->service()->run();

        $this->assertSame(0, $counts['handed']);
        $this->assertSame(RetentionItem::STATUS_DUE, $this->item($post)->status);
        $this->assertSame(Content::STATE_PUBLISHED, (int)Content::findOne(['id' => $post->content->id])->state);
    }

    public function testSpacesThatDidNotEnableTheModuleAreLeftAlone(): void
    {
        $other = $this->oldPost('Space 1', Space::findOne(['id' => 1]));

        $this->service()->run();

        $this->assertFalse(RetentionItem::find()->where(['content_id' => $other->content->id])->exists());
    }

    public function testRecentPostIsNotListed(): void
    {
        $post = $this->createPost('Recent');

        $this->listAll();

        $this->assertFalse(RetentionItem::find()->where(['content_id' => $post->content->id])->exists());
    }

    public function testPostLinkedElsewhereIsNotListed(): void
    {
        $post = $this->oldPost();
        $this->createPost('See https://example.com/content/perma?id=' . $post->content->id);

        $counts = $this->listAll();

        $this->assertFalse(RetentionItem::find()->where(['content_id' => $post->content->id])->exists());
        $this->assertArrayHasKey('Referenced in post', $counts['vetoes']);
        $this->assertNotNull(ContentCheck::findOne(['content_id' => $post->content->id]));
    }

    public function testSpaceAdministratorsAreNotifiedOnce(): void
    {
        // Space 3: Admin (id 1) is its administrator, User1 (id 2) a member,
        // User2 (id 3) a moderator. Only the administrator is notified.
        $space = $this->space(3);
        $this->enableIn($space);
        $this->oldPost('Old post', $space);
        $admins = [1];
        $this->assertSame($admins, array_map('intval', RetentionService::adminQuery($space)->select('user.id')->column()));

        $this->service()->listCandidates($this->module()->getRule($space), 1000);
        $this->assertSame(1, $this->service()->notify($space));

        $notified = array_map('intval', Notification::find()
            ->select('user_id')
            ->where(['class' => ContentDue::class, 'source_class' => Space::class, 'source_pk' => $space->id])
            ->column());
        sort($admins);
        sort($notified);
        $this->assertSame($admins, $notified);
        $this->assertFalse(RetentionItem::find()->where(['notified_at' => null])->exists());

        // Nothing new: no new notification.
        $this->assertSame(0, $this->service()->notify($space));
    }

    public function testOneNotificationPerSpace(): void
    {
        $space = $this->space();
        $this->oldPost('First');
        $this->listAll();
        Notification::deleteAll(['class' => ContentDue::class]);
        $this->assertSame(1, $this->service()->notify($space));

        // A week later there is more: the new notification replaces the old.
        $this->oldPost('Second');
        $this->listAll();
        $this->toldDaysAgo(7);
        $this->assertSame(1, $this->service()->notify($space));
        $this->assertSame(1, (int)Notification::find()->where(['class' => ContentDue::class, 'user_id' => 2])->count());
    }

    /**
     * Content gets old every day: the administrators are told once a week,
     * and what was listed in between gets its whole notice period from then.
     */
    public function testAdministratorsAreToldOnceAWeek(): void
    {
        $this->module()->settings->set('mode', Module::MODE_DELETE);
        $this->oldPost('First');
        $this->assertSame(1, $this->service()->run()['notified']);

        $second = $this->oldPost('Second');
        $this->assertSame(0, $this->service()->run()['notified']);
        $item = $this->item($second);
        $this->assertNull($item->notified_at);
        // The date shown already counts from the next notification.
        $this->assertEqualsWithDelta(time() + (7 + 30) * 86400 - 43200, strtotime($item->delete_after), 60);

        // Not told yet: not deleted, even if its date were over.
        RetentionItem::updateAll(['delete_after' => self::OLD], ['id' => $item->id]);
        $this->assertSame(0, $this->service()->run()['handed']);

        $this->toldDaysAgo(6);
        $this->assertSame(0, $this->service()->run()['notified']);
        $this->toldDaysAgo(7);
        $this->assertSame(1, $this->service()->run()['notified']);
        $item = $this->item($second);
        $this->assertNotNull($item->notified_at);
        $this->assertEqualsWithDelta(time() + 30 * 86400, strtotime($item->delete_after), 60);
        $this->assertSame(1, (int)Notification::find()->where(['class' => ContentDue::class, 'user_id' => 2])->count());
    }

    public function testReminderBeforeTheDeletion(): void
    {
        $this->module()->settings->set('mode', Module::MODE_DELETE);
        $first = $this->oldPost('First');
        $second = $this->oldPost('Second');
        $later = $this->oldPost('Later');
        $this->service()->run();
        $reminders = static fn() => (int)Notification::find()->where(['class' => DeletionSoon::class, 'user_id' => 2])->count();
        $in = fn(Post $post, int $days) => RetentionItem::updateAll(['delete_after' => date('Y-m-d H:i:s', time() + $days * 86400 - 600)], ['id' => $this->item($post)->id]);
        // The old posts of the fixtures keep their dates, a month from now.
        $in($first, 5);
        $this->service()->run();
        $this->assertSame(0, $reminders());

        $in($first, 3);
        $in($second, 6);
        $this->assertSame(1, $this->service()->run()['notified']);
        $this->assertSame(1, $reminders());
        $notification = Notification::findOne(['class' => DeletionSoon::class, 'user_id' => 2])->getBaseModel();
        $text = strip_tags($notification->html());
        $this->assertStringContainsString('Reminder: 2 content', $text);
        $this->assertStringContainsString(Yii::$app->formatter->asDate($this->item($first)->delete_after, 'medium'), $text);
        $this->assertStringContainsString('Reminder', $notification->getMailSubject());
        $this->assertNotSame('', $notification->render());

        // Told once, also for what follows in the next days.
        $in($second, 2);
        $this->assertSame(0, $this->service()->run()['notified']);
        // What comes after that is announced on its own.
        $this->module()->settings->contentContainer($this->space())->set('remindedUntil', date('Y-m-d H:i:s', time() + 2 * 86400));
        $in($later, 3);
        $this->assertSame(1, $this->service()->run()['notified']);
        $this->assertSame(1, $reminders());

        // Everything kept: the text does not promise a deletion.
        RetentionItem::updateAll(['status' => RetentionItem::STATUS_SAVED]);
        $this->assertStringContainsString('kept or deleted since',
            strip_tags(Notification::findOne(['class' => DeletionSoon::class, 'user_id' => 2])->getBaseModel()->html()));
    }

    public function testNoReminderWhenNothingIsDeleted(): void
    {
        $this->oldPost();
        $this->service()->run();
        RetentionItem::updateAll(['delete_after' => date('Y-m-d H:i:s', time() + 86400)]);
        $this->assertSame(0, $this->service()->run()['notified']);

        $this->module()->settings->set('mode', Module::MODE_DELETE);
        $this->module()->reminderDays = 0;
        try {
            $this->assertSame(0, $this->service()->remind($this->space()));
        } finally {
            $this->module()->reminderDays = 3;
        }
        $this->assertSame(1, $this->service()->remind($this->space()));
    }

    /** The run stops in time, before the queue kills it, and the next one goes on. */
    public function testARunStopsWhenItsTimeIsOver(): void
    {
        $space3 = $this->space(3);
        $this->enableIn($space3);
        $this->oldPost('Old post of space 2');
        $other = $this->oldPost('Old post of space 3', $space3);
        $service = new class ($this->module()) extends RetentionService {
            public function listCandidates(\humhub\modules\contentRetention\services\Rule $rule, int $limit, ?int $maxChecked = null): array
            {
                $result = parent::listCandidates($rule, $limit, $maxChecked);
                // The time is over after the first space.
                (new \ReflectionProperty(RetentionService::class, 'deadline'))->setValue($this, time());

                return $result;
            }
        };

        $counts = $service->run();
        $this->assertSame(1, $counts['spaces']);
        // What was listed is announced all the same.
        $this->assertSame(1, $counts['notified']);
        $this->assertSame(2, (int)$this->module()->settings->get('resumeAfterSpace'));
        $this->assertNotNull(RetentionRun::find()->one()->finished_at);

        $this->assertSame(2, $this->service()->run()['spaces']);
        $this->assertSame(RetentionItem::STATUS_DUE, $this->item($other)->status);
        $this->assertNull($this->module()->settings->get('resumeAfterSpace'));
    }

    /** The last space, cut short every day, would never be finished: it comes first next time. */
    public function testTheLastSpaceIsFirstWhenItWasCutShort(): void
    {
        $space3 = $this->space(3);
        $this->enableIn($space3);
        $this->oldPost('Old post of space 2');
        $this->oldPost('Old post of space 3', $space3);
        $service = new class ($this->module()) extends RetentionService {
            public function listCandidates(\humhub\modules\contentRetention\services\Rule $rule, int $limit, ?int $maxChecked = null): array
            {
                if ($rule->space->id === 3) {
                    (new \ReflectionProperty(RetentionService::class, 'deadline'))->setValue($this, time());
                }

                return parent::listCandidates($rule, $limit, $maxChecked);
            }
        };

        $this->assertSame(2, $service->run()['spaces']);
        // The next run starts after space 2.
        $this->assertSame(2, (int)$this->module()->settings->get('resumeAfterSpace'));
    }

    /** A run that is killed leaves the space it was working on, and a warning. */
    public function testAnInterruptedRunIsContinuedAndShown(): void
    {
        $service = $this->service();
        foreach (['deadline' => time() + 60, 'progressAt' => time() - 61, 'currentSpace' => 2] as $name => $value) {
            (new \ReflectionProperty(RetentionService::class, $name))->setValue($service, $value);
        }
        $this->oldPost();
        $service->listCandidates($this->rule(), 10);
        $this->assertSame(2, (int)$this->module()->settings->get('resumeAfterSpace'));

        $warnings = function (int $minutesAgo): array {
            RetentionRun::deleteAll();
            (new RetentionRun(['started_at' => date('Y-m-d H:i:s', time() - $minutesAgo * 60), 'trigger' => 'cron', 'mode' => 'list']))->save(false);

            return (new Statistics($this->module()))->warnings();
        };
        // Still running, perhaps.
        $this->assertSame([], $warnings(50));
        $this->assertStringContainsString('interrupted', implode($warnings(100)));
    }

    public function testNotificationTextAndLink(): void
    {
        // As HumHub sends it: in bulk, through the queue, and shown from the
        // stored record, which has no payload.
        $space = $this->space();
        foreach (['First', 'Second', 'Third'] as $message) {
            $this->oldPost($message);
        }
        $this->listAll();
        Notification::deleteAll(['class' => ContentDue::class]);
        $this->assertSame(1, $this->service()->notify($space));
        $record = Notification::findOne(['class' => ContentDue::class, 'user_id' => 2]);
        $this->assertNotNull($record);
        $notification = $record->getBaseModel();
        // The three posts, and the old posts of the fixtures of the space.
        $due = (int)RetentionItem::find()->where(['status' => RetentionItem::STATUS_DUE])->count();
        $this->assertGreaterThanOrEqual(3, $due);

        $text = strip_tags($notification->html());
        $this->assertStringContainsString($due . ' content', $text);
        $this->assertStringContainsString($space->getDisplayName(), $text);
        $this->assertStringContainsString('listed as due for deletion', $text);
        $this->assertStringContainsString($due . ' content', $notification->getMailSubject());
        $this->assertStringContainsString('content-retention', $notification->getUrl());
        $this->assertStringStartsWith('http', $notification->getUrl());
        // No image of the space drawn over the text (there is no originator).
        $this->assertNull($notification->getViewParams()['space']);
        $this->assertStringNotContainsString('img-space', $notification->render());

        // In the mode that deletes: the first deletion date.
        $this->module()->settings->set('mode', Module::MODE_DELETE);
        RetentionItem::updateAll(['delete_after' => '2030-01-02 00:00:00']);
        $text = strip_tags($record->getBaseModel()->html());
        $this->assertStringContainsString('will be deleted from', $text);
        $this->assertStringContainsString('2030', $text);

        // Read later: the text follows the list.
        $this->service()->keep($this->item(Post::findOne(['message' => 'First'])), 2);
        $this->assertStringContainsString(($due - 1) . ' content', strip_tags($record->getBaseModel()->html()));
        RetentionItem::updateAll(['status' => RetentionItem::STATUS_SAVED]);
        $this->assertStringContainsString('kept or deleted since', strip_tags($record->getBaseModel()->html()));
    }

    public function testKeptContentIsNeverListedAgain(): void
    {
        $post = $this->oldPost();
        $this->listAll();
        $item = $this->item($post);

        $this->assertTrue($this->service()->keep($item, 1));

        $item = RetentionItem::findOne($item->id);
        $this->assertSame(RetentionItem::STATUS_SAVED, $item->status);
        $this->assertSame(1, (int)$item->updated_by);
        $this->assertNotNull($item->finished_at);
        // Kept twice: nothing to do.
        $this->assertFalse($this->service()->keep($item, 1));

        $this->listAll();
        $this->assertSame(1, (int)RetentionItem::find()->where(['content_id' => $post->content->id])->count());

        // The deletion does not touch it.
        $this->module()->settings->set('mode', Module::MODE_DELETE);
        $this->service()->run();
        $this->assertSame(Content::STATE_PUBLISHED, (int)Content::findOne(['id' => $post->content->id])->state);
    }

    public function testKeepingCanBeWithdrawn(): void
    {
        $post = $this->oldPost();
        $this->listAll();
        $item = $this->item($post);
        $this->service()->keep($item, 1);

        $this->assertTrue($this->service()->allowAgain(RetentionItem::findOne($item->id), 1));

        $item = RetentionItem::findOne($item->id);
        $this->assertSame(RetentionItem::STATUS_RELEASED, $item->status);
        $this->assertSame('Keeping withdrawn', $item->note);
        // Listed again, with a new notice period.
        $this->listAll();
        $this->assertSame(RetentionItem::STATUS_DUE, $this->item($post)->status);
        $this->assertNotSame($item->id, $this->item($post)->id);
    }

    public function testDueContentIsDeletedTheNormalWayOfHumHub(): void
    {
        $post = $this->oldPost();
        $contentId = $post->content->id;
        $comment = $this->comment($post, 'Old comment');
        Comment::updateAll(['created_at' => self::OLD, 'updated_at' => self::OLD], ['id' => $comment->id]);
        $this->becomeUser('User1');
        $like = new Like(['content_id' => $contentId]);
        $this->assertTrue($like->save());
        Yii::$app->db->createCommand()->update('like', ['created_at' => self::OLD], ['id' => $like->id])->execute();
        $this->makeOld($post->content);
        $this->listAll();
        $this->makeDue();

        $counts = $this->deleteDue();

        $this->assertGreaterThanOrEqual(1, $counts['handed']);
        $this->assertSame(0, $counts['failed']);
        $item = $this->item($post);
        $this->assertSame(RetentionItem::STATUS_HANDED, $item->status);
        $this->assertNotNull($item->handed_at);
        // In the deleted state of HumHub, as when a user deletes it.
        $this->assertSame(Content::STATE_DELETED, (int)Content::findOne(['id' => $contentId])->state);

        // HumHub purges it at its daily run, with comments and likes.
        $this->assertGreaterThanOrEqual(1, $this->purgeByHumHub());
        $this->assertNull(Content::findOne(['id' => $contentId]));
        $this->assertNull(Post::findOne(['id' => $post->id]));
        $this->assertFalse(Comment::find()->where(['content_id' => $contentId])->exists());
        $this->assertFalse(Like::find()->where(['content_id' => $contentId])->exists());
        $item = RetentionItem::findOne($item->id);
        $this->assertSame(RetentionItem::STATUS_PURGED, $item->status);
        $this->assertNull($item->content_id);
    }

    public function testFilesOfPostAndCommentsAreDeletedWithIt(): void
    {
        $post = $this->oldPost();
        $contentId = $post->content->id;
        $postFile = $this->attachFile($post, 'post-attachment.txt');
        $comment = $this->comment($post, 'Comment with a file');
        $commentFile = $this->attachFile($comment, 'comment-attachment.txt');
        Comment::updateAll(['created_at' => self::OLD, 'updated_at' => self::OLD], ['id' => $comment->id]);
        $this->makeOld($post->content);
        $this->listAll();
        $this->assertSame(2, (int)$this->item($post)->files_count);
        $this->makeDue();

        $this->deleteDue();
        $this->purgeByHumHub();

        $this->assertNull(Content::findOne(['id' => $contentId]));
        $this->assertNull(File::findOne(['id' => $postFile->id]));
        $this->assertNull(File::findOne(['id' => $commentFile->id]));
        $this->assertFalse($postFile->getStore()->has());
        $this->assertFalse($commentFile->getStore()->has());
    }

    public function testActivityDuringTheNoticePeriodKeepsTheContent(): void
    {
        $commented = $this->oldPost('Commented');
        $liked = $this->oldPost('Liked');
        $this->listAll();
        RetentionItem::updateAll(['listed_at' => '2021-01-01 00:00:00']);
        $this->makeDue();
        $this->comment($commented, 'Still useful');
        $this->makeOld($commented->content);
        $this->becomeUser('User1');
        $this->assertTrue((new Like(['content_id' => $liked->content->id]))->save());
        $this->makeOld($liked->content);

        $this->deleteDue();

        foreach ([$commented, $liked] as $post) {
            $this->assertSame(RetentionItem::STATUS_KEPT, $this->item($post)->status);
            $this->assertSame(Content::STATE_PUBLISHED, (int)Content::findOne(['id' => $post->content->id])->state);
        }
    }

    public function testContentThatNoLongerMatchesIsKept(): void
    {
        $post = $this->oldPost();
        $this->listAll();
        $this->makeDue();
        // The space now keeps its content longer.
        $this->module()->settings->contentContainer($this->space())->set('retentionDays', 365 * 20);

        $this->deleteDue();

        $item = $this->item($post);
        $this->assertSame(RetentionItem::STATUS_KEPT, $item->status);
        $this->assertSame('No longer matches the rule', $item->note);
    }

    public function testReferenceMadeDuringTheNoticePeriodKeepsTheContent(): void
    {
        $post = $this->oldPost();
        $this->listAll();
        $this->makeDue();
        $reference = $this->createPost('See https://example.com/content/perma?id=' . $post->content->id);
        // The new post is recent: it is not due itself.
        $this->assertNotNull($reference);

        $counts = $this->deleteDue();

        $this->assertSame(RetentionItem::STATUS_KEPT, $this->item($post)->status);
        $this->assertArrayHasKey('Referenced in post', $counts['vetoes']);
    }

    public function testContentDeletedOrChangedMeanwhileIsReleased(): void
    {
        $deleted = $this->oldPost('Deleted by its author');
        $draft = $this->oldPost('Made a draft');
        $this->listAll();
        $this->makeDue();
        Content::updateAll(['state' => Content::STATE_DELETED], ['id' => $deleted->content->id]);
        Content::updateAll(['state' => Content::STATE_DRAFT], ['id' => $draft->content->id]);

        $this->deleteDue();

        $this->assertSame(RetentionItem::STATUS_RELEASED, $this->item($deleted)->status);
        $this->assertSame('Deleted in the meantime', $this->item($deleted)->note);
        $this->assertSame('Not published any more', $this->item($draft)->note);
        $this->assertSame(Content::STATE_DRAFT, (int)Content::findOne(['id' => $draft->content->id])->state);
    }

    /**
     * The purge job of HumHub would delete only the content row of a record
     * that cannot be loaded, leaving the record and its files orphaned.
     */
    public function testUnloadableRecordIsNotDeleted(): void
    {
        $post = $this->oldPost();
        $this->listAll();
        $this->makeDue();
        Content::updateAll(['object_id' => 999999], ['id' => $post->content->id]);

        $this->deleteDue();

        $item = RetentionItem::findOne(['content_id' => $post->content->id]);
        $this->assertSame(RetentionItem::STATUS_FAILED, $item->status);
        $this->assertSame('Content record not found', $item->note);
        $this->assertSame(Content::STATE_PUBLISHED, (int)Content::findOne(['id' => $post->content->id])->state);
    }

    /**
     * Content that keeps failing is tried again after 1, 2, 4... days, up
     * to Module::$maxRetryDays.
     */
    public function testFailedContentWaitsLonger(): void
    {
        $post = $this->oldPost();
        $this->listAll();
        $this->makeDue();
        Content::updateAll(['object_id' => 999999], ['id' => $post->content->id]);
        $item = RetentionItem::findOne(['content_id' => $post->content->id]);

        foreach ([1 => 1, 2 => 2, 3 => 4, 4 => 8, 5 => 16, 6 => 30, 7 => 30] as $attempt => $days) {
            RetentionItem::updateAll(['delete_after' => self::OLD, 'notified_at' => self::OLD], ['id' => $item->id]);
            $this->service()->deleteItem(RetentionItem::findOne($item->id), $this->rule());
            $item = RetentionItem::findOne($item->id);
            $this->assertSame($attempt, (int)$item->attempts);
            $this->assertSame(date('Y-m-d H:i:s', strtotime('today') + $days * 86400), $item->delete_after, "attempt $attempt");
        }
        $warnings = (new Statistics($this->module()))->warnings();
        $this->assertCount(1, array_filter($warnings, static fn(string $text) => str_contains($text, 'could not be deleted')));
    }

    /**
     * An error during the checks (database, another module) must not
     * delete the content.
     */
    public function testCheckErrorAtDeletionKeepsTheContent(): void
    {
        $post = $this->oldPost();
        $this->listAll();
        $this->makeDue();

        $this->failingService()->deleteDue($this->rule(), 1000);

        $item = RetentionItem::findOne(['content_id' => $post->content->id]);
        $this->assertSame(RetentionItem::STATUS_FAILED, $item->status);
        $this->assertStringStartsWith('Check failed', $item->note);
        $this->assertSame(Content::STATE_PUBLISHED, (int)Content::findOne(['id' => $post->content->id])->state);
    }

    /**
     * A content whose checks fail is not tried again at every run, so that
     * a fixed block of failing content cannot hide the content behind it.
     */
    public function testCheckErrorsAreRememberedWithAGrowingWait(): void
    {
        $post = $this->oldPost();
        $id = (int)$post->content->id;
        $service = $this->failingService();

        $this->assertGreaterThanOrEqual(1, $service->listCandidates($this->rule(), 1000)['check_errors']);
        $check = ContentCheck::findOne(['content_id' => $id]);
        $this->assertSame(VetoChecker::CHECK_FAILED . 'Broken module', $check->veto);
        $this->assertSame(86400, strtotime($check->next_check_at) - strtotime($check->checked_at));

        $this->assertSame(0, $service->listCandidates($this->rule(), 1000)['check_errors']);

        ContentCheck::updateAll(['next_check_at' => date('Y-m-d H:i:s', time() - 60)], ['content_id' => $id]);
        $service->listCandidates($this->rule(), 1000);
        $check = ContentCheck::findOne(['content_id' => $id]);
        $this->assertSame(2 * 86400, strtotime($check->next_check_at) - strtotime($check->checked_at));
        $this->assertFalse(RetentionItem::find()->where(['content_id' => $id])->exists());
    }

    public function testKeepingWinsOverADeletionThatIsRunning(): void
    {
        $post = $this->oldPost();
        $this->listAll();
        $this->makeDue();
        $item = $this->item($post);
        // Kept while the checks of the deletion run.
        $racing = new class ($this->module()) extends VetoChecker {
            public ?\Closure $during = null;

            public function veto(Content $content, ?string $since = null): ?string
            {
                ($this->during)();

                return parent::veto($content, $since);
            }
        };
        $service = new RetentionService($this->module(), $racing);
        $racing->during = static fn() => $service->keep(RetentionItem::findOne($item->id), 1);

        $this->assertSame(RetentionService::CHANGED, $service->deleteItem($item, $this->rule()));

        $this->assertSame(RetentionItem::STATUS_SAVED, RetentionItem::findOne($item->id)->status);
        $this->assertSame(Content::STATE_PUBLISHED, (int)Content::findOne(['id' => $post->content->id])->state);
    }

    public function testContentTakenBackAfterTheDeletionIsLeftAlone(): void
    {
        $post = $this->oldPost();
        $this->listAll();
        $this->makeDue();
        $this->deleteDue();
        $item = $this->item($post);
        $this->assertSame(RetentionItem::STATUS_HANDED, $item->status);

        // A recycle bin or an administrator puts it back.
        Content::updateAll(['state' => Content::STATE_PUBLISHED], ['id' => $post->content->id]);
        $this->assertGreaterThanOrEqual(1, $this->service()->confirmDeleted()['restored']);

        $this->assertSame(RetentionItem::STATUS_RESTORED, RetentionItem::findOne($item->id)->status);
        $this->listAll();
        $this->assertSame(1, (int)RetentionItem::find()->where(['content_id' => $post->content->id])->count());
    }

    /**
     * Content listed while nothing was deleted gets a full notice period,
     * with a new notification, when the system administrators switch to
     * deletion.
     */
    public function testSwitchingToDeletionRestartsTheNoticePeriod(): void
    {
        $post = $this->oldPost();
        $this->service()->run();
        RetentionItem::updateAll(['delete_after' => self::OLD, 'notified_at' => self::OLD]);
        $this->assertNotNull($this->item($post)->notified_at);

        $form = new ConfigureForm($this->module());
        $form->mode = Module::MODE_DELETE;
        $this->assertTrue($form->save(), json_encode($form->getErrors()));

        $item = $this->item($post);
        $this->assertEqualsWithDelta(time() + 30 * 86400, strtotime($item->delete_after), 5);
        $this->assertNull($item->notified_at);
        // The next run tells the administrators, and deletes nothing yet.
        $counts = $this->service()->run();
        $this->assertSame(1, $counts['notified']);
        $this->assertSame(0, $counts['handed']);
    }

    public function testDisablingTheModuleInTheSpaceReleasesItsList(): void
    {
        $post = $this->oldPost();
        $this->listAll();

        $this->space()->moduleManager->disable('content-retention');

        $item = $this->item($post);
        $this->assertSame(RetentionItem::STATUS_RELEASED, $item->status);
        $this->assertSame('Module disabled in the space', $item->note);
    }

    public function testListOfASpaceThatNoLongerTakesPartIsReleasedByTheRun(): void
    {
        $post = $this->oldPost();
        $this->listAll();
        Space::updateAll(['status' => Space::STATUS_ARCHIVED], ['id' => 2]);

        $counts = $this->service()->run();

        $this->assertGreaterThanOrEqual(1, $counts['released']);
        $this->assertSame(RetentionItem::STATUS_RELEASED, $this->item($post)->status);
    }

    public function testGoneContentLeavesNoContentId(): void
    {
        $post = $this->oldPost();
        $this->listAll();
        $item = $this->item($post);
        $db = Yii::$app->db;
        $db->createCommand('SET FOREIGN_KEY_CHECKS = 0')->execute();
        try {
            RetentionItem::updateAll(['content_id' => 99999999], ['id' => $item->id]);
        } finally {
            $db->createCommand('SET FOREIGN_KEY_CHECKS = 1')->execute();
        }

        $this->assertSame(RetentionItem::STATUS_GONE, $this->service()->deleteItem(RetentionItem::findOne($item->id), $this->rule()));

        $this->assertNull(RetentionItem::findOne($item->id)->content_id);
    }

    /**
     * The summary of the preview: what the rule would list, what the next
     * run deletes, what is deleted and not purged yet.
     */
    public function testPreviewSummary(): void
    {
        $this->module()->settings->set('mode', Module::MODE_DELETE);
        $kept = $this->oldPost('Kept');
        $this->createPost('See https://example.com/content/perma?id=' . $kept->content->id);
        $withFile = $this->oldPost('With a file');
        $file = $this->attachFile($withFile, 'preview.txt');
        $this->makeOld($withFile->content);

        $result = $this->service()->simulate(50);
        $listed = array_filter($result['items'], static fn($row) => $row['veto'] === null);
        $this->assertSame(count($listed), $result['toList']['count']);
        $this->assertGreaterThanOrEqual((int)$file->size, $result['toList']['size']);
        $this->assertSame(['count' => 0, 'files' => 0, 'size' => 0], $result['due']);
        $this->assertFalse(RetentionItem::find()->exists());

        // Listed, not due yet: nothing for the next run.
        $this->listAll();
        $item = $this->item($withFile);
        $this->assertSame(0, $this->service()->simulate(1)['due']['count']);

        // Due before the next daily run.
        RetentionItem::updateAll(['delete_after' => date('Y-m-d H:i:s', DailyRun::next() - 60), 'notified_at' => self::OLD], ['id' => $item->id]);
        $due = $this->service()->simulate(1)['due'];
        $this->assertSame(1, $due['count']);
        $this->assertGreaterThanOrEqual((int)$file->size, $due['size']);

        // Never in the mode that only lists.
        $this->module()->settings->set('mode', Module::MODE_LIST);
        $this->assertSame(0, $this->service()->simulate(1)['due']['count']);
    }

    public function testRunIsRecordedWithStatistics(): void
    {
        $this->module()->settings->set('mode', Module::MODE_DELETE);
        $kept = $this->oldPost('Kept');
        $this->createPost('See https://example.com/content/perma?id=' . $kept->content->id);
        $withFile = $this->oldPost('With a file');
        $file = $this->attachFile($withFile, 'run.txt');
        $this->makeOld($withFile->content);

        // First run: listed. Second: deleted. Then HumHub purges it, and the
        // third run confirms it.
        $this->service()->run();
        RetentionItem::updateAll(['delete_after' => self::OLD, 'notified_at' => self::OLD]);
        $this->service()->run(RetentionRun::TRIGGER_CONSOLE);
        (new PurgeDeletedContents())->run();
        $this->service()->run();

        $runs = RetentionRun::find()->orderBy(['id' => SORT_ASC])->all();
        $this->assertCount(3, $runs);
        $this->assertSame(1, (int)$runs[0]->spaces);
        $this->assertGreaterThanOrEqual(1, $runs[0]->listed);
        $this->assertSame(1, (int)$runs[0]->notified);
        $this->assertNull($runs[0]->error);
        $this->assertArrayHasKey('Referenced in post', $runs[0]->getVetoCounts());
        $this->assertSame(RetentionRun::TRIGGER_CONSOLE, $runs[1]->trigger);
        $this->assertGreaterThanOrEqual(1, $runs[1]->handed);
        $this->assertGreaterThanOrEqual(1, $runs[2]->deleted);
        $this->assertGreaterThanOrEqual((int)$file->size, $runs[2]->files_size);

        $statistics = new Statistics();
        $month = $statistics->monthly()[0];
        $this->assertSame(date('Y-m'), $month['month']);
        $this->assertSame(3, $month['runs']);
        $this->assertGreaterThanOrEqual(1, $month['handed']);
        $this->assertGreaterThanOrEqual(1, $month['deleted']);
        $this->assertSame([], $statistics->warnings());
    }

    public function testOldLogEntriesAreDeletedButNotTheDecisionsOfTheSpaces(): void
    {
        $released = $this->oldPost('Released');
        $saved = $this->oldPost('Kept by the space');
        $this->listAll();
        RetentionItem::updateAll(['status' => RetentionItem::STATUS_RELEASED, 'finished_at' => self::OLD], ['content_id' => $released->content->id]);
        RetentionItem::updateAll(['status' => RetentionItem::STATUS_SAVED, 'finished_at' => self::OLD], ['content_id' => $saved->content->id]);

        $this->assertSame(1, $this->service()->purgeLog());

        $this->assertFalse(RetentionItem::find()->where(['content_id' => $released->content->id])->exists());
        $this->assertTrue(RetentionItem::find()->where(['content_id' => $saved->content->id])->exists());

        // Once the content is gone the decision keeps nothing out: it goes
        // like the rest of the log.
        $id = $this->item($saved)->id;
        RetentionItem::updateAll(['content_id' => null], ['id' => $id]);
        $this->assertSame(1, $this->service()->purgeLog());
        $this->assertNull(RetentionItem::findOne($id));
    }

    public function testFailedNotificationIsSentAgainAndDelaysTheDeletion(): void
    {
        $post = $this->oldPost();
        $space = $this->space();
        $this->listAll();
        $this->module()->settings->set('mode', Module::MODE_DELETE);
        RetentionItem::updateAll(['delete_after' => self::OLD]);
        Notification::deleteAll(['class' => ContentDue::class]);

        // The notification system fails: nothing is marked, nothing deleted.
        $broken = new class ($this->module()) extends RetentionService {
            public static function adminQuery(Space $space): \yii\db\ActiveQuery
            {
                throw new \RuntimeException('Notifications broken');
            }
        };
        $this->assertSame(0, $broken->notify($space));
        $this->assertNull($this->item($post)->notified_at);
        $this->assertSame(0, $this->service()->deleteDue($this->rule(), 10)['handed']);
        $this->assertSame(Content::STATE_PUBLISHED, (int)Content::findOne($post->content->id)->state);

        // The next run sends it, with the whole notice period from then.
        $this->assertSame(1, $this->service()->notify($space));
        $item = $this->item($post);
        $this->assertNotNull($item->notified_at);
        $this->assertGreaterThan(time() + 29 * 86400, strtotime($item->delete_after));
        $this->assertTrue(Notification::find()->where(['class' => ContentDue::class])->exists());
    }

    public function testQueuedJobsDoNotRepeatTheDailyRun(): void
    {
        $this->oldPost();
        (new \humhub\modules\contentRetention\jobs\RetentionRunJob())->run();
        (new \humhub\modules\contentRetention\jobs\RetentionRunJob())->run();
        $this->assertSame(1, (int)RetentionRun::find()->count());

        // A run from the console does not count, an old run neither.
        RetentionRun::updateAll(['started_at' => date('Y-m-d H:i:s', time() - 21 * 3600)]);
        (new \humhub\modules\contentRetention\jobs\RetentionRunJob())->run();
        $this->assertSame(2, (int)RetentionRun::find()->count());
    }

    /**
     * The spaces of a run are found in one query; the answer must be the one
     * of HumHub for each space, with every default state of the module.
     */
    public function testEnabledSpacesAreTheOnesOfHumHub(): void
    {
        $key = 'moduleManager.defaultState.Space';
        $space3 = $this->space(3);
        Yii::$app->db->createCommand()->insert('contentcontainer_module', [
            'contentcontainer_id' => $space3->contentcontainer_id,
            'module_id' => 'content-retention',
            'module_state' => \humhub\modules\content\models\ContentContainerModuleState::STATE_DISABLED,
        ])->execute();
        try {
            foreach ([null, 0, 1, 2, 3] as $state) {
                if ($state === null) {
                    $this->module()->settings->delete($key);
                } else {
                    $this->module()->settings->set($key, $state);
                }
                Yii::$app->runtimeCache->flush();
                $expected = [];
                foreach (Space::find()->orderBy(['id' => SORT_ASC])->all() as $space) {
                    if ($this->module()->isEnabledIn($space)) {
                        $expected[] = (int)$space->id;
                    }
                }
                $found = array_map(static fn(Space $space) => (int)$space->id, iterator_to_array($this->module()->getEnabledSpaces(), false));
                $this->assertSame($expected, $found, 'Default state ' . var_export($state, true));
                $this->assertNotContains(3, $found);
                if (in_array($state, [1, 2], true)) {
                    $this->assertGreaterThan(2, count($found));
                }
            }
        } finally {
            $this->module()->settings->delete($key);
            Yii::$app->runtimeCache->flush();
        }
    }

    public function testErrorInOneSpaceDoesNotStopTheOthers(): void
    {
        $space3 = $this->space(3);
        $this->enableIn($space3);
        $this->oldPost('Old post of space 2');
        $other = $this->oldPost('Old post of space 3', $space3);
        $service = new class ($this->module()) extends RetentionService {
            public function listCandidates(\humhub\modules\contentRetention\services\Rule $rule, int $limit, ?int $maxChecked = null): array
            {
                if ($rule->space->id === 2) {
                    throw new \RuntimeException('Broken space');
                }

                return parent::listCandidates($rule, $limit, $maxChecked);
            }
        };

        $counts = $service->run();

        $this->assertSame(1, $counts['listed']);
        $this->assertSame(RetentionItem::STATUS_DUE, $this->item($other)->status);
        $run = RetentionRun::find()->orderBy(['id' => SORT_DESC])->one();
        $this->assertStringContainsString('1 space(s) failed', $run->error);
        $this->assertStringContainsString('Broken space', $run->error);
    }

    public function testChecksOfARunAreLimitedForAllTheSpacesTogether(): void
    {
        $space3 = $this->space(3);
        $this->enableIn($space3);
        $this->oldPost('Old post of space 2');
        $this->oldPost('Old post of space 3', $space3);
        $listed = fn(int $spaceId) => (int)RetentionItem::find()->where(['contentcontainer_id' => $this->space($spaceId)->contentcontainer_id])->count();
        $this->module()->maxChecksPerRun = 1;
        try {
            // The first run uses its only check in space 2 and stops there.
            $counts = $this->service()->run();
            $this->assertSame(1, $counts['spaces']);
            $this->assertSame(1, $counts['checked']);
            $this->assertSame(1, $listed(2));
            $this->assertSame(0, $listed(3));
            $this->assertSame(2, (int)$this->module()->settings->get('resumeAfterSpace'));

            // The next one goes on from space 3.
            $counts = $this->service()->run();
            $this->assertSame(1, $counts['checked']);
            $this->assertSame(1, $listed(2));
            $this->assertSame(1, $listed(3));
        } finally {
            $this->module()->maxChecksPerRun = 5000;
        }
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
                'mode' => Module::MODE_DELETE,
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

    public function testWarningWhenTheModuleNeverRan(): void
    {
        $statistics = new Statistics($this->module());
        $this->assertNotNull($statistics->installedAt(), 'The migration table must know the first migration of the module.');

        $this->setInstalledAt(time() - 3600);
        $this->assertSame([], $statistics->warnings());

        $this->setInstalledAt(time() - 5 * 86400);
        $warnings = $statistics->warnings();
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('has never run', $warnings[0]);

        $this->service()->run();
        $this->assertSame([], (new Statistics($this->module()))->warnings());
    }

    public function testWarningWhenARunIsSlowOrFailed(): void
    {
        $run = new RetentionRun([
            'started_at' => date('Y-m-d H:i:s', time() - 7200),
            'finished_at' => date('Y-m-d H:i:s', time() - 7200 + 45 * 60),
            'trigger' => RetentionRun::TRIGGER_CRON,
            'mode' => Module::MODE_DELETE,
        ]);
        $run->save(false);

        $warnings = (new Statistics($this->module()))->warnings();
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('45 minutes', $warnings[0]);

        $run->started_at = date('Y-m-d H:i:s', time() - 5 * 86400);
        $run->finished_at = $run->started_at;
        $run->error = 'Boom';
        $run->save(false);
        // Last run too old, last run failed.
        $this->assertCount(2, (new Statistics($this->module()))->warnings());
    }

    /** Used, deleted, unpublished or moved content leaves the list, also when nothing is deleted. */
    public function testTheListIsRefreshedByEveryRun(): void
    {
        foreach ([Module::MODE_LIST, Module::MODE_DELETE] as $mode) {
            $this->module()->settings->set('mode', $mode);
            $posts = [];
            foreach (['commented', 'liked', 'pinned', 'deleted', 'draft', 'moved', 'untouched'] as $name) {
                $posts[$name] = $this->oldPost($name);
            }
            $this->service()->run();
            foreach ($posts as $post) {
                $this->assertSame(RetentionItem::STATUS_DUE, $this->item($post)->status);
            }

            $this->comment($posts['commented'], 'Still in use');
            $like = new Like(['content_id' => $posts['liked']->content->id]);
            $this->assertTrue($like->save());
            Content::updateAll(['pinned' => 1], ['id' => $posts['pinned']->content->id]);
            $this->assertTrue($posts['deleted']->softDelete());
            Content::updateAll(['state' => Content::STATE_DRAFT], ['id' => $posts['draft']->content->id]);
            Content::updateAll(['contentcontainer_id' => $this->space(3)->contentcontainer_id], ['id' => $posts['moved']->content->id]);

            // Left out of the list at once, before the next run.
            $listed = RetentionItem::findListed((int)$this->space()->contentcontainer_id)->select('content_id')->column();
            foreach (['deleted', 'draft', 'moved'] as $name) {
                $this->assertNotContains((int)$posts[$name]->content->id, array_map('intval', $listed), $name);
            }

            $this->assertSame(6, $this->service()->run()['released'], $mode);

            $expected = [
                'commented' => [RetentionItem::STATUS_KEPT, 'New activity'],
                'liked' => [RetentionItem::STATUS_KEPT, 'New activity'],
                'pinned' => [RetentionItem::STATUS_KEPT, 'No longer matches the rule'],
                'deleted' => [RetentionItem::STATUS_RELEASED, 'Deleted in the meantime'],
                'draft' => [RetentionItem::STATUS_RELEASED, 'Not published any more'],
                'moved' => [RetentionItem::STATUS_RELEASED, 'Moved to another space'],
                'untouched' => [RetentionItem::STATUS_DUE, null],
            ];
            foreach ($expected as $name => [$status, $note]) {
                $item = $this->item($posts[$name]);
                $this->assertSame([$status, $note], [$item->status, $item->note], $mode . ': ' . $name);
            }
        }
    }

    /** With the age from the creation, used content is not listed again at once. */
    public function testUsedContentIsNotListedAgainAtOnce(): void
    {
        $this->module()->settings->set('ageBasis', Module::AGE_CREATED);
        $post = $this->oldPost();
        $this->service()->run();
        $this->comment($post, 'Still in use');

        $this->service()->run();
        $this->service()->run();

        $this->assertSame(RetentionItem::STATUS_KEPT, $this->item($post)->status);
    }

    public function testNothingIsDeletedInASpaceWithoutActiveAdministrators(): void
    {
        $post = $this->oldPost();
        $this->listAll();
        // Told while there was an administrator, or marked by version 1.1.
        $this->makeDue();
        $admins = RetentionService::adminQuery($this->space())->select('user.id')->column();
        $this->assertNotEmpty($admins);
        User::updateAll(['status' => User::STATUS_DISABLED], ['id' => $admins]);

        $counts = $this->service()->run();

        $this->assertSame([0, 0], [$counts['handed'], $counts['notified']]);
        $item = $this->item($post);
        $this->assertSame([RetentionItem::STATUS_DUE, null], [$item->status, $item->notified_at]);
        $this->assertStringContainsString('no active administrator', implode(' ', (new Statistics($this->module()))->warnings()));

        // An administrator again: told, with the whole notice period.
        User::updateAll(['status' => User::STATUS_ENABLED], ['id' => $admins]);
        $counts = $this->service()->run();
        $this->assertSame([0, 1], [$counts['handed'], $counts['notified']]);
        $item->refresh();
        $this->assertNotNull($item->notified_at);
        $this->assertEqualsWithDelta(time() + 30 * 86400, strtotime($item->delete_after), 10);
        $this->assertSame([], (new Statistics($this->module()))->warnings());
    }

    /** The mode set from the console, the configuration file or the database. */
    public function testModeChangedOutsideTheSettingsPageRestartsTheNoticePeriod(): void
    {
        $post = $this->oldPost();
        $this->service()->run();
        $this->makeDue();

        $counts = $this->service()->run();

        $this->assertSame(0, $counts['handed']);
        $item = $this->item($post);
        $this->assertSame(RetentionItem::STATUS_DUE, $item->status);
        $this->assertEqualsWithDelta(time() + 30 * 86400, strtotime($item->delete_after), 10);

        // Only once: the last run was already in the mode that deletes.
        $this->makeDue();
        $this->assertGreaterThanOrEqual(1, $this->service()->run()['handed']);
    }

    public function testARunStopsWhenTheModeIsChanged(): void
    {
        $this->oldPost('First');
        $this->oldPost('Second');
        $this->listAll();
        $this->makeDue();
        $stop = function (): void {
            // As another process does: the settings loaded by the run stay.
            Yii::$app->db->createCommand()->update('setting', ['value' => Module::MODE_SIMULATE],
                ['module_id' => 'content-retention', 'name' => 'mode'])->execute();
        };
        Event::on(Post::class, Post::EVENT_AFTER_SOFT_DELETE, $stop);
        try {
            $counts = $this->service()->run();
        } finally {
            Event::off(Post::class, Post::EVENT_AFTER_SOFT_DELETE, $stop);
        }

        $this->assertSame(Module::MODE_DELETE, $this->module()->getMode());
        $this->assertSame([1, 0], [$counts['handed'], $counts['listed']]);
    }

    public function testKeptContentFollowsItsContentToAnotherSpace(): void
    {
        $post = $this->oldPost();
        $this->listAll();
        $this->assertTrue($this->service()->keep($this->item($post), 2));
        $other = (int)$this->space(3)->contentcontainer_id;
        Content::updateAll(['contentcontainer_id' => $other], ['id' => $post->content->id]);

        $this->service()->run();

        $item = $this->item($post);
        $this->assertSame([RetentionItem::STATUS_SAVED, $other], [$item->status, (int)$item->contentcontainer_id]);
    }

    private function listAll(): array
    {
        return $this->service()->listCandidates($this->rule(), 1000);
    }

    private function deleteDue(): array
    {
        return $this->service()->deleteDue($this->rule(), 1000);
    }

    /** The mode that deletes, and every listed content due. */
    private function makeDue(): void
    {
        $this->module()->settings->set('mode', Module::MODE_DELETE);
        RetentionItem::updateAll(['delete_after' => self::OLD, 'notified_at' => self::OLD]);
    }

    private function toldDaysAgo(int $days): void
    {
        $this->module()->settings->contentContainer($this->space())->set('toldAt', time() - $days * 86400);
    }

    /** The newest item of a post. */
    private function item(Post $post): RetentionItem
    {
        $item = RetentionItem::find()
            ->where(['object_model' => Post::class, 'object_id' => $post->id])
            ->orderBy(['id' => SORT_DESC])
            ->one();
        $this->assertNotNull($item);

        return $item;
    }

    private function failingService(): RetentionService
    {
        return new RetentionService($this->module(), new class ($this->module()) extends VetoChecker {
            public function veto(Content $content, ?string $since = null): ?string
            {
                throw new \RuntimeException('Broken module');
            }
        });
    }

    /**
     * Runs the daily purge of HumHub and records what it deleted.
     */
    private function purgeByHumHub(): int
    {
        (new PurgeDeletedContents())->run();

        return $this->service()->confirmDeleted()['deleted'];
    }

    private function setInstalledAt(int $time): void
    {
        Yii::$app->db->createCommand()
            ->update('{{%migration}}', ['apply_time' => $time], ['version' => Statistics::FIRST_MIGRATION])
            ->execute();
    }
}
