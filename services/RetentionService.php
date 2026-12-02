<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\services;

use humhub\modules\content\components\ContentActiveRecord;
use humhub\modules\content\models\Content;
use humhub\modules\contentRetention\models\ContentCheck;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\models\RetentionRun;
use humhub\modules\contentRetention\Module;
use Throwable;
use Yii;
use yii\db\Expression;
use yii\db\Query;

/**
 * Moves content to the quarantine, restores it and hands it to the HumHub
 * trash.
 *
 * The module never deletes content itself. When the waiting period of a
 * content is over, the module puts it in the HumHub trash (state 100), and
 * the daily "purge deleted contents" job of HumHub deletes it with
 * ContentActiveRecord::hardDelete(), exactly as a content deleted by a user:
 * HumHub and every module delete what belongs to it (comments, likes, files
 * on disk, activities, notifications, mentions, tags, search index,
 * reports). The next run of the module confirms that the content is gone.
 */
class RetentionService
{
    private const MUTEX = 'content-retention-run';
    /** Returned by handOver() when the content changed during the checks. */
    public const CHANGED = 'changed';

    private Module $module;
    private VetoChecker $vetoes;

    public function __construct(Module $module, ?VetoChecker $vetoes = null)
    {
        $this->module = $module;
        $this->vetoes = $vetoes ?? new VetoChecker($module);
    }

    public function getVetoChecker(): VetoChecker
    {
        return $this->vetoes;
    }

    /**
     * The daily run: confirms the content HumHub deleted, forgets content
     * deleted elsewhere, hands what is due to the HumHub trash, moves new
     * candidates to the quarantine (unless in simulation mode) and deletes
     * old log entries. Every run is recorded in content_retention_run.
     *
     * @param string $trigger RetentionRun::TRIGGER_CRON or TRIGGER_CONSOLE
     * @return array<string, int|array> counters of the run
     */
    public function run(string $trigger = RetentionRun::TRIGGER_CRON): array
    {
        $mutex = Yii::$app->mutex;
        if (!$mutex->acquire(self::MUTEX)) {
            Yii::info('Content retention: another run is in progress.', 'content-retention');

            return [];
        }
        $run = new RetentionRun([
            'started_at' => date('Y-m-d H:i:s'),
            'trigger' => $trigger,
            'mode' => $this->module->getMode(),
        ]);
        $counts = array_fill_keys(RetentionRun::COUNTERS, 0);
        $vetoes = [];
        try {
            $run->save(false);
            $counts = array_merge($counts, $this->confirmDeleted());
            $counts['gone'] += $this->forgetGone();
            foreach ($this->handOverDue($this->module->getMaxPerRun()) as $name => $value) {
                $counts[$name] += $value;
            }
            if ($this->module->getMode() !== Module::MODE_SIMULATE) {
                $marked = $this->markCandidates($this->module->getMaxPerRun());
                $vetoes = $marked['vetoes'];
                unset($marked['vetoes']);
                $counts = array_merge($counts, $marked);
            }
            $counts['log_purged'] = $this->purgeLog();
            Yii::info('Content retention run: ' . json_encode($counts), 'content-retention');

            return $counts + ['vetoes' => $vetoes];
        } catch (Throwable $e) {
            $run->error = mb_substr(get_class($e) . ': ' . $e->getMessage(), 0, 2000);
            throw $e;
        } finally {
            try {
                foreach (RetentionRun::COUNTERS as $name) {
                    $run->$name = (int)$counts[$name];
                }
                $run->vetoes = $vetoes === [] ? null : json_encode($vetoes);
                $run->finished_at = date('Y-m-d H:i:s');
                $run->save(false);
            } catch (Throwable $e) {
                Yii::error($e, 'content-retention');
            }
            $mutex->release(self::MUTEX);
        }
    }

    /**
     * Moves up to $limit candidates of the age rule to the quarantine.
     *
     * A content kept by a check is remembered (content_retention_check) and
     * skipped by the selection until it is due for a new check, so that
     * every run reaches new content. A check that fails with an error is not
     * remembered: the content is tried again the next run.
     *
     * @return array{checked: int, marked: int, vetoed: int, check_errors: int, vetoes: array<string, int>}
     */
    public function markCandidates(int $limit): array
    {
        $finder = new CandidateFinder($this->module);
        $counts = ['checked' => 0, 'marked' => 0, 'vetoed' => 0, 'check_errors' => 0, 'vetoes' => []];
        $afterId = 0;
        // Content kept by a check, or whose check failed, leaves the
        // selection for a while; content moved by someone else in the
        // meantime does not: look further, but not forever.
        $maxChecked = $limit * 10;

        while ($counts['marked'] < $limit && $counts['checked'] < $maxChecked) {
            $ids = $finder->findIds(min(50, $limit), $afterId);
            if ($ids === []) {
                break;
            }
            foreach ($ids as $id) {
                $afterId = $id;
                $counts['checked']++;
                $content = Content::findOne(['id' => $id]);
                if ($content === null) {
                    continue;
                }
                try {
                    $veto = $this->vetoes->veto($content);
                } catch (Throwable $e) {
                    Yii::error($e, 'content-retention');
                    $counts['check_errors']++;
                    ContentCheck::rememberError($id, $e->getMessage(), $this->module->recheckDays);
                    continue;
                }
                if ($veto !== null) {
                    $counts['vetoed']++;
                    $counts['vetoes'][$veto] = ($counts['vetoes'][$veto] ?? 0) + 1;
                    ContentCheck::remember($id, $veto, $this->module->recheckDays);
                    continue;
                }
                if ($this->quarantine($content, RetentionItem::REASON_AGE, $this->module->getQuarantineDays(), Content::STATE_PUBLISHED, Content::STATE_PUBLISHED)) {
                    $counts['marked']++;
                }
                if ($counts['marked'] >= $limit) {
                    break;
                }
            }
        }

        return $counts;
    }

    /**
     * What the age rule would do now: the candidates, each with the reason
     * it would be kept (null when it would be moved to the quarantine).
     * Changes nothing. Content kept by an earlier check is checked again.
     *
     * Also returns the totals of the preview: the content the rule would
     * move to the trash among the ones checked, with its files, and the
     * content of the trash that the next daily run hands to HumHub.
     *
     * @return array{total: int, items: array<int, array{content: Content, veto: string|null}>, toTrash: array{count: int, files: int, size: int}, due: array{count: int, files: int, size: int}, handed: array{count: int, files: int, size: int}}
     */
    public function simulate(int $limit): array
    {
        $finder = new CandidateFinder($this->module, false);
        $items = [];
        $toTrash = ['count' => 0, 'files' => 0, 'size' => 0];
        foreach ($finder->findIds($limit) as $id) {
            $content = Content::findOne(['id' => $id]);
            if ($content === null) {
                continue;
            }
            $veto = $this->vetoes->check($content);
            $items[] = ['content' => $content, 'veto' => $veto];
            if ($veto === null) {
                $toTrash['count']++;
                try {
                    $record = $content->getPolymorphicRelation();
                    $files = $record instanceof ContentActiveRecord ? $this->vetoes->files($content, $record) : [];
                } catch (Throwable $e) {
                    $files = [];
                }
                $toTrash['files'] += count($files);
                $toTrash['size'] += array_sum(array_map('intval', array_column($files, 'size')));
            }
        }

        return ['total' => $finder->count(), 'items' => $items, 'toTrash' => $toTrash] + $this->nextHandOver();
    }

    /**
     * What the next daily run hands to HumHub, which deletes it at the daily
     * run after: the content of the trash whose days end before the next
     * daily run (at most the limit per run), and the content already handed
     * to HumHub and not deleted yet, deleted at the next daily run. The files
     * are the ones counted when the content entered the trash. Content of the age rule is checked again before, and may be
     * kept.
     *
     * @return array{due: array{count: int, files: int, size: int}, handed: array{count: int, files: int, size: int}}
     */
    public function nextHandOver(): array
    {
        $reasons = [RetentionItem::REASON_TRASH];
        if ($this->module->getMode() === Module::MODE_PURGE) {
            $reasons[] = RetentionItem::REASON_AGE;
        }
        // Counted by the database: the trash can hold many items.
        $sum = static function (Query $rows): array {
            $row = (new Query())
                ->select(['count' => 'COUNT(*)', 'files' => 'COALESCE(SUM([[files_count]]), 0)', 'size' => 'COALESCE(SUM([[files_size]]), 0)'])
                ->from(['r' => $rows])
                ->one();

            return ['count' => (int)$row['count'], 'files' => (int)$row['files'], 'size' => (int)$row['size']];
        };
        $due = RetentionItem::find()
            ->select(['files_count', 'files_size'])
            ->where(['status' => [RetentionItem::STATUS_QUARANTINED, RetentionItem::STATUS_FAILED], 'reason' => $reasons])
            ->andWhere(['<=', 'purge_after', date('Y-m-d H:i:s', DailyRun::next())])
            ->orderBy(['purge_after' => SORT_ASC, 'id' => SORT_ASC])
            ->limit($this->module->getMaxPerRun());
        $handed = RetentionItem::find()
            ->select(['files_count', 'files_size'])
            ->where(['status' => RetentionItem::STATUS_TRASHED]);

        return ['due' => $sum($due), 'handed' => $sum($handed)];
    }

    /**
     * Called after a user deleted a content: keeps it in the quarantine for
     * the trash period instead of leaving it to the daily purge of HumHub.
     */
    public function keepInTrash(ContentActiveRecord $record): bool
    {
        $content = $record->content;
        if ($content === null || !$content->getStateService()->isDeleted() || empty($content->contentcontainer_id)) {
            return false;
        }

        $item = RetentionItem::findActive((int)$content->id);
        if ($item !== null) {
            // Already in the quarantine (seen by an editor and deleted): it
            // goes back there, unless someone put it back in the meantime.
            // From now on it is content deleted by a user: it is not checked
            // again (a check would make visible again what the user deleted)
            // and it stays at least the trash period, to be restored if the
            // deletion was a mistake.
            $transaction = Yii::$app->db->beginTransaction();
            try {
                if ($this->lockState((int)$content->id) !== Content::STATE_DELETED) {
                    $transaction->rollBack();

                    return false;
                }
                $content->refresh();
                if (!$this->setState($content, Module::STATE_QUARANTINE)) {
                    $transaction->rollBack();

                    return false;
                }
                $item->reason = RetentionItem::REASON_TRASH;
                $item->purge_after = max((string)$item->purge_after, date('Y-m-d H:i:s', time() + $this->module->getTrashDays() * 86400));
                $item->created_by = self::currentUserId() ?? $item->created_by;
                $item->save(false);
                $transaction->commit();

                return true;
            } catch (Throwable $e) {
                $transaction->rollBack();
                Yii::error($e, 'content-retention');

                return false;
            }
        }

        $previous = $content->getStateService()->wasPublished() ? Content::STATE_PUBLISHED : Content::STATE_DRAFT;

        return $this->quarantine($content, RetentionItem::REASON_TRASH, $this->module->getTrashDays(), $previous, Content::STATE_DELETED, self::currentUserId());
    }

    /**
     * Moves a content to the quarantine and writes its item, in one
     * transaction. The content row is read again and locked first: if its
     * state is no longer $expectedState (someone deleted or restored it in
     * the meantime) or it already has an item in the quarantine, nothing is
     * done.
     */
    private function quarantine(Content $content, string $reason, int $days, int $previousState, int $expectedState, ?int $userId = null): bool
    {
        $now = time();

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $state = $this->lockState((int)$content->id);
            $busy = RetentionItem::find()
                ->where(['content_id' => $content->id, 'status' => [RetentionItem::STATUS_QUARANTINED, RetentionItem::STATUS_FAILED]])
                ->exists();
            if ($state !== $expectedState || $busy) {
                $transaction->rollBack();
                Yii::info('Content retention: content ' . $content->id . ' changed before the quarantine; left alone.', 'content-retention');

                return false;
            }
            $content->refresh();
            $record = $content->getPolymorphicRelation();
            $files = $record instanceof ContentActiveRecord ? $this->vetoes->files($content, $record) : [];

            $item = new RetentionItem([
                'content_id' => $content->id,
                'object_model' => $content->object_model,
                'object_id' => $content->object_id,
                'contentcontainer_id' => $content->contentcontainer_id,
                'reason' => $reason,
                'status' => RetentionItem::STATUS_QUARANTINED,
                'previous_state' => $previousState,
                'marked_at' => date('Y-m-d H:i:s', $now),
                'purge_after' => date('Y-m-d H:i:s', $now + $days * 86400),
                'files_count' => count($files),
                'files_size' => array_sum(array_map('intval', array_column($files, 'size'))),
                'created_by' => $userId,
            ]);
            if (!$item->save(false) || !$this->setState($content, Module::STATE_QUARANTINE)) {
                $transaction->rollBack();
                Yii::warning('Content retention: could not move content ' . $content->id . ' to the quarantine.', 'content-retention');

                return false;
            }
            ContentCheck::forget((int)$content->id);
            $transaction->commit();

            return true;
        } catch (Throwable $e) {
            $transaction->rollBack();
            Yii::error($e, 'content-retention');

            return false;
        }
    }

    /**
     * Hands the content whose waiting period is over to the HumHub trash:
     * trash content always, age-rule content only in MODE_PURGE.
     *
     * @return array{trashed: int, kept: int, failed: int, released: int, restored: int, gone: int}
     */
    public function handOverDue(int $limit): array
    {
        $reasons = [RetentionItem::REASON_TRASH];
        if ($this->module->getMode() === Module::MODE_PURGE) {
            $reasons[] = RetentionItem::REASON_AGE;
        }
        $items = RetentionItem::find()
            ->where(['status' => [RetentionItem::STATUS_QUARANTINED, RetentionItem::STATUS_FAILED], 'reason' => $reasons])
            ->andWhere(['<=', 'purge_after', date('Y-m-d H:i:s')])
            ->orderBy(['purge_after' => SORT_ASC, 'id' => SORT_ASC])
            ->limit(max(1, $limit))
            ->all();

        $counts = ['trashed' => 0, 'kept' => 0, 'failed' => 0, 'released' => 0, 'restored' => 0, 'gone' => 0];
        foreach ($items as $item) {
            $status = $this->handOver($item);
            if ($status === self::CHANGED) {
                // Restored or deleted meanwhile: handled by whoever did it.
                continue;
            }
            $key = match ($status) {
                RetentionItem::STATUS_TRASHED => 'trashed',
                RetentionItem::STATUS_KEPT => 'kept',
                RetentionItem::STATUS_FAILED => 'failed',
                RetentionItem::STATUS_RESTORED => 'restored',
                RetentionItem::STATUS_GONE => 'gone',
                default => 'released',
            };
            $counts[$key]++;
        }

        return $counts;
    }

    /**
     * Hands one content of the quarantine to the HumHub trash, after
     * checking again that it may be deleted. HumHub deletes it at its next
     * daily run; confirmDeleted() records it once it is gone.
     *
     * Only a real reason (new comment, report, reference, pinned...) puts
     * the content back to its previous state. When the checks cannot be done
     * (an error, the record cannot be loaded) the content stays hidden in the
     * quarantine and is tried again the next run.
     *
     * @return string the new status of the item, or self::CHANGED when the
     *                content was restored, deleted or put back during the checks
     */
    public function handOver(RetentionItem $item): string
    {
        $content = $item->content_id ? Content::findOne(['id' => $item->content_id]) : null;
        if ($content === null) {
            return $this->finish($item, RetentionItem::STATUS_GONE);
        }
        $state = (int)$content->state;
        if ($state === Content::STATE_DELETED) {
            // Deleted by an editor while in the quarantine: HumHub handles it.
            return $this->finish($item, RetentionItem::STATUS_RELEASED, 'Deleted in the meantime');
        }
        if ($state !== Module::STATE_QUARANTINE) {
            // Put back by someone outside the module: a wanted restore.
            return $this->finish($item, RetentionItem::STATUS_RESTORED, 'Put back outside the module (state ' . $state . ')');
        }

        // When the record of the content cannot be loaded (its module is
        // disabled, damaged data), the purge job of HumHub would delete only
        // the content row with its comments and likes, and leave the record
        // and its files orphaned: the content stays in the quarantine.
        try {
            $record = $content->getPolymorphicRelation();
        } catch (Throwable $e) {
            Yii::error($e, 'content-retention');
            $record = null;
        }
        if (!$record instanceof ContentActiveRecord) {
            return $this->fail($item, 'Content record not found; kept in the quarantine');
        }

        // Content of the age rule is checked again; content without a
        // container (deleted space) goes to the trash in any case, as HumHub
        // would do.
        $veto = null;
        if ($item->reason === RetentionItem::REASON_AGE && !empty($content->contentcontainer_id)) {
            try {
                $veto = $this->vetoes->veto($content, $item->marked_at);
            } catch (Throwable $e) {
                Yii::error($e, 'content-retention');

                return $this->fail($item, 'Check failed, kept in the quarantine: ' . $e->getMessage());
            }
        }
        try {
            $files = $veto === null ? $this->vetoes->files($content, $record) : [];
        } catch (Throwable $e) {
            // The files are only counted for the statistics, but an error
            // here must not stop the run: tried again later.
            Yii::error($e, 'content-retention');

            return $this->fail($item, 'Could not hand over to the HumHub trash');
        }

        // The checks take time: the state changes only if nobody restored,
        // deleted or put back the content meanwhile. The row of the content
        // is locked, as restore() does, so that the two never overlap.
        $transaction = Yii::$app->db->beginTransaction();
        try {
            $state = $this->lockState((int)$content->id);
            $current = RetentionItem::findOne(['id' => $item->id]);
            if ($state !== Module::STATE_QUARANTINE || $current === null || !$current->isQuarantined()) {
                $transaction->rollBack();
                Yii::info('Content retention: content ' . $content->id . ' changed during the checks; left alone.', 'content-retention');

                return self::CHANGED;
            }
            $content->refresh();

            if ($veto !== null) {
                if (!$this->setState($content, (int)$item->previous_state)) {
                    $transaction->rollBack();

                    return $this->fail($item, 'Kept (' . $veto . ') but the state could not be restored');
                }
                ContentCheck::remember((int)$content->id, $veto, $this->module->recheckDays);
                $status = $this->finish($item, RetentionItem::STATUS_KEPT, $veto);
                $transaction->commit();

                return $status;
            }

            $item->files_count = count($files);
            $item->files_size = array_sum(array_map('intval', array_column($files, 'size')));
            if (!$this->setState($content, Content::STATE_DELETED)) {
                $transaction->rollBack();

                return $this->fail($item, 'Could not hand over to the HumHub trash');
            }
            $item->handed_at = date('Y-m-d H:i:s');
            $status = $this->finish($item, RetentionItem::STATUS_TRASHED);
            $transaction->commit();

            return $status;
        } catch (Throwable $e) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            Yii::error($e, 'content-retention');

            return $this->fail($item, 'Could not hand over to the HumHub trash');
        }
    }

    /**
     * Records the content handed to the HumHub trash that HumHub has deleted
     * since: its row is gone (normally the foreign key also set content_id
     * to NULL, but the check does not depend on it). Content that someone
     * took out of the trash in the meantime is recorded as restored, so that
     * the age rule leaves it alone.
     *
     * @return array{deleted: int, restored: int, files_count: int, files_size: int}
     */
    public function confirmDeleted(): array
    {
        $result = ['deleted' => 0, 'restored' => 0, 'files_count' => 0, 'files_size' => 0];

        $deleted = RetentionItem::find()
            ->alias('ri')
            ->leftJoin(Content::tableName() . ' c', 'c.id = ri.content_id')
            ->where(['ri.status' => RetentionItem::STATUS_TRASHED, 'c.id' => null])
            ->all();
        foreach ($deleted as $item) {
            $item->content_id = null;
            $this->finish($item, RetentionItem::STATUS_PURGED);
            $result['deleted']++;
            $result['files_count'] += (int)$item->files_count;
            $result['files_size'] += (int)$item->files_size;
        }

        $restored = RetentionItem::find()
            ->alias('ri')
            ->innerJoin(Content::tableName() . ' c', 'c.id = ri.content_id')
            ->where(['ri.status' => RetentionItem::STATUS_TRASHED])
            ->andWhere(['<>', 'c.state', Content::STATE_DELETED])
            ->all();
        foreach ($restored as $item) {
            $this->finish($item, RetentionItem::STATUS_RESTORED, 'Taken out of the HumHub trash');
            $result['restored']++;
        }

        return $result;
    }

    /**
     * Puts a content of the quarantine back, on request of an administrator.
     * The age rule leaves it alone from now on.
     */
    public function restore(RetentionItem $item, ?int $userId = null): bool
    {
        if (!$item->isQuarantined()) {
            return false;
        }
        $content = $item->content_id ? Content::findOne(['id' => $item->content_id]) : null;
        if ($content === null) {
            $this->finish($item, RetentionItem::STATUS_GONE);

            return false;
        }
        if (empty($content->contentcontainer_id)) {
            // Without its space the content would be visible to every user.
            return false;
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $state = $this->lockState((int)$content->id);
            if ($state === Content::STATE_DELETED) {
                // Deleted by an editor while in the trash of the module (with
                // no trash period for deleted content): a restore would bring
                // back content somebody deleted on purpose. HumHub handles it.
                $this->finish($item, RetentionItem::STATUS_RELEASED, 'Deleted in the meantime');
                $transaction->commit();

                return false;
            }
            if ($state !== Module::STATE_QUARANTINE) {
                $transaction->rollBack();

                return false;
            }
            $content->refresh();
            if (!$this->setState($content, (int)$item->previous_state)) {
                $transaction->rollBack();

                return false;
            }
            $item->updated_by = $userId ?? self::currentUserId();
            $this->finish($item, RetentionItem::STATUS_RESTORED);
            $transaction->commit();

            return true;
        } catch (Throwable $e) {
            $transaction->rollBack();
            Yii::error($e, 'content-retention');

            return false;
        }
    }

    /**
     * Reads the state of a content row and locks it until the end of the
     * transaction. Null when the row is gone.
     */
    private function lockState(int $contentId): ?int
    {
        $state = Yii::$app->db
            ->createCommand('SELECT [[state]] FROM {{%content}} WHERE [[id]] = :id FOR UPDATE', [':id' => $contentId])
            ->queryScalar();

        return $state === false ? null : (int)$state;
    }

    /**
     * Hands the quarantined content of a deleted space or user back to the
     * HumHub trash.
     */
    public function releaseContainer(int $contentContainerId): int
    {
        $count = 0;
        $items = RetentionItem::find()
            ->where(['contentcontainer_id' => $contentContainerId, 'status' => [RetentionItem::STATUS_QUARANTINED, RetentionItem::STATUS_FAILED]])
            ->all();
        foreach ($items as $item) {
            $this->release($item, 'Space or profile deleted');
            $count++;
        }

        return $count;
    }

    /**
     * Before the module is disabled: content of the age rule goes back to
     * its previous state, content of the trash to the HumHub trash.
     *
     * @throws \RuntimeException when some content could not be put back
     */
    public function releaseAll(): void
    {
        $failed = 0;
        $items = RetentionItem::find()
            ->where(['status' => [RetentionItem::STATUS_QUARANTINED, RetentionItem::STATUS_FAILED]])
            ->all();
        foreach ($items as $item) {
            $content = $item->content_id ? Content::findOne(['id' => $item->content_id]) : null;
            if ($content === null) {
                $this->finish($item, RetentionItem::STATUS_GONE);
                continue;
            }
            if ($item->reason === RetentionItem::REASON_AGE && !empty($content->contentcontainer_id)) {
                if ($this->setState($content, (int)$item->previous_state)) {
                    $this->finish($item, RetentionItem::STATUS_RESTORED, 'Module disabled');
                    continue;
                }
                $failed++;
                continue;
            }
            if (!$this->release($item, 'Module disabled')) {
                $failed++;
            }
        }
        if ($failed > 0) {
            throw new \RuntimeException($failed . ' content in the quarantine could not be put back; the module stays enabled. See the log.');
        }
    }

    private function release(RetentionItem $item, string $note): bool
    {
        $content = $item->content_id ? Content::findOne(['id' => $item->content_id]) : null;
        if ($content === null) {
            $this->finish($item, RetentionItem::STATUS_GONE);

            return true;
        }
        if ((int)$content->state === Module::STATE_QUARANTINE && !$this->setState($content, Content::STATE_DELETED)) {
            return false;
        }
        $this->finish($item, RetentionItem::STATUS_RELEASED, $note);

        return true;
    }

    /**
     * Items whose content was deleted without the module: the foreign key
     * set content_id to NULL, or the content row is missing.
     */
    public function forgetGone(): int
    {
        $missing = (new Query())
            ->from(Content::tableName() . ' c')
            ->where(new Expression('c.id = ' . RetentionItem::tableName() . '.content_id'));

        return RetentionItem::updateAll(
            ['status' => RetentionItem::STATUS_GONE, 'content_id' => null, 'finished_at' => date('Y-m-d H:i:s')],
            [
                'AND',
                ['status' => [RetentionItem::STATUS_QUARANTINED, RetentionItem::STATUS_FAILED]],
                ['OR', ['content_id' => null], ['NOT EXISTS', $missing]],
            ],
        );
    }

    /**
     * Deletes finished entries older than the log retention, and runs older
     * than Module::$runHistoryDays.
     */
    public function purgeLog(): int
    {
        $limit = date('Y-m-d H:i:s', time() - $this->module->getLogRetentionDays() * 86400);
        $runLimit = date('Y-m-d H:i:s', time() - max($this->module->getLogRetentionDays(), $this->module->runHistoryDays) * 86400);
        RetentionRun::deleteAll(['<', 'started_at', $runLimit]);

        return RetentionItem::deleteAll(['AND', ['status' => RetentionItem::FINAL_STATUSES], ['<', 'finished_at', $limit]]);
    }

    /**
     * Attributes that Content::save() refreshes on every save, and that a
     * change of state made by the module must not touch: otherwise a
     * restored post would jump to the top of the stream ("updated" order)
     * and be shown as edited by the administrator or the cron job.
     */
    private const KEPT_ATTRIBUTES = ['stream_sort_date', 'updated_at', 'updated_by'];

    /**
     * Changes the state through HumHub, so that the search index, the
     * stream and the modules are told about it, then puts back the dates
     * and the editor that the save refreshed.
     */
    private function setState(Content $content, int $state): bool
    {
        try {
            $kept = $content->getAttributes(self::KEPT_ATTRIBUTES);
            if (!$content->getStateService()->update($state)) {
                return false;
            }
            $content->updateAttributes($kept);

            return true;
        } catch (Throwable $e) {
            Yii::error($e, 'content-retention');

            return false;
        }
    }

    private function finish(RetentionItem $item, string $status, ?string $note = null): string
    {
        $item->status = $status;
        $item->note = $note !== null ? mb_substr($note, 0, 255) : $item->note;
        if ($status === RetentionItem::STATUS_GONE) {
            // As forgetGone() does: the row of the content no longer exists.
            $item->content_id = null;
        }
        if (in_array($status, RetentionItem::FINAL_STATUSES, true)) {
            $item->finished_at = date('Y-m-d H:i:s');
        }
        $item->save(false);

        return $status;
    }

    /**
     * The content stays hidden in the quarantine and is tried again the next
     * run.
     */
    private function fail(RetentionItem $item, string $note): string
    {
        $item->attempts = (int)$item->attempts + 1;
        // The next attempt waits 1, 2, 4, 8... days, up to
        // Module::$maxRetryDays: content that keeps failing is retried less
        // and less often and does not take, run after run, the places of the
        // content that is due (the oldest due items are handled first).
        $days = min($this->module->maxRetryDays, 2 ** min($item->attempts - 1, 10));
        $item->purge_after = date('Y-m-d H:i:s', strtotime('today') + $days * 86400);
        Yii::warning('Content retention: content ' . $item->content_id . ' not handed over (attempt ' . $item->attempts . '): ' . $note, 'content-retention');

        return $this->finish($item, RetentionItem::STATUS_FAILED, $note);
    }

    private static function currentUserId(): ?int
    {
        try {
            if (Yii::$app->has('user') && !Yii::$app->user->isGuest) {
                return (int)Yii::$app->user->id;
            }
        } catch (Throwable) {
        }

        return null;
    }
}
