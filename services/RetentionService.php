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
use humhub\modules\contentRetention\notifications\ContentDue;
use humhub\modules\contentRetention\notifications\DeletionSoon;
use humhub\modules\notification\models\Notification;
use humhub\modules\space\models\Membership;
use humhub\modules\space\models\Space;
use Throwable;
use Yii;
use yii\db\ActiveQuery;
use yii\db\Expression;
use yii\db\Query;

/**
 * Lists old content as due for deletion and deletes it after the notice
 * period.
 *
 * Listed content stays published and visible: only the space
 * administrators see the list, and they can keep what should stay. At the
 * end of the notice period the content is checked again, then deleted the
 * normal way of HumHub (ContentActiveRecord::softDelete(), as when a user
 * deletes it). HumHub, or a recycle bin module, purges it later with its
 * comments, likes, files, activities and notifications; the module never
 * deletes anything from the database itself. A later run records that the
 * content is gone.
 */
class RetentionService
{
    private const MUTEX = 'content-retention-run';
    /** Returned by deleteItem() when the item or the content changed during the checks. */
    public const CHANGED = 'changed';

    /** Settings of a space: when its administrators were last told about new content. */
    private const TOLD_AT = 'toldAt';
    /** Settings of a space: deletions up to this date were announced by a reminder. */
    private const REMINDED_UNTIL = 'remindedUntil';
    /** Seconds between two records of the space a run is working on. */
    private const PROGRESS_INTERVAL = 60;

    private Module $module;
    private VetoChecker $vetoes;

    /** When the run must stop, null outside a run. */
    private ?int $deadline = null;
    /** The space the run is working on, and when that was last recorded. */
    private int $currentSpace = 0;
    private int $progressAt = 0;

    public function __construct(Module $module, ?VetoChecker $vetoes = null)
    {
        $this->module = $module;
        $this->vetoes = $vetoes ?? new VetoChecker($module);
    }

    /**
     * The daily run. Records what HumHub purged since the last run, stops
     * the notice of the spaces that left the module, then in each space
     * deletes the content whose notice period is over (only in the mode that
     * deletes), lists new content (not in simulation) and tells the space
     * administrators about it. Every run is recorded in content_retention_run.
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
        $mode = $this->module->getMode();
        try {
            // Before the run is recorded: when it fails, the next run does it.
            $this->restartNoticeAfterModeChange($mode);
        } catch (Throwable $e) {
            $mutex->release(self::MUTEX);
            throw $e;
        }
        $run = new RetentionRun([
            'started_at' => date('Y-m-d H:i:s'),
            'trigger' => $trigger,
            'mode' => $mode,
        ]);
        $counts = array_fill_keys(RetentionRun::COUNTERS, 0);
        $vetoes = [];
        $add = static function (array $values) use (&$counts, &$vetoes): void {
            foreach ($values as $name => $value) {
                if ($name === 'vetoes') {
                    foreach ($value as $veto => $count) {
                        $vetoes[$veto] = ($vetoes[$veto] ?? 0) + $count;
                    }
                } else {
                    $counts[$name] += $value;
                }
            }
        };
        $this->deadline = time() + max(1, $this->module->maxRunMinutes) * 60;
        $this->progressAt = time();
        $this->vetoes->reset();
        try {
            $run->save(false);
            $add($this->confirmDeleted());
            $counts['gone'] += $this->forgetGone();
            $this->followMoved();

            $spaces = iterator_to_array($this->module->getEnabledSpaces(), false);
            $counts['released'] += $this->releaseOthers(array_map(static fn(Space $space) => (int)$space->contentcontainer_id, $spaces));

            // The checks of a run are limited for all the spaces together:
            // start from the space where the last run stopped.
            $budget = max(1, $this->module->maxChecksPerRun);
            $resume = (int)$this->module->settings->get('resumeAfterSpace', 0);
            usort($spaces, static fn(Space $a, Space $b) => [$a->id <= $resume, $a->id] <=> [$b->id <= $resume, $b->id]);
            $this->module->settings->delete('resumeAfterSpace');
            $resume = null;
            $errors = [];
            foreach ($spaces as $i => $space) {
                if ($this->module->getCurrentMode() !== $mode) {
                    Yii::warning('Content retention: the mode was changed during the run, which stops here.', 'content-retention');
                    break;
                }
                if ($i > 0 && ($budget <= 0 || $this->mustStop())) {
                    $resume = $spaces[$i - 1]->id;
                    Yii::info('Content retention: ' . (count($spaces) - $i) . ' spaces wait for the next run.', 'content-retention');
                    break;
                }
                $counts['spaces']++;
                $this->currentSpace = (int)$space->id;
                // An error in one space must not stop the others.
                try {
                    $rule = $this->module->getRule($space);
                    $limit = min($this->module->getMaxPerRun(), $budget);
                    if ($mode === Module::MODE_DELETE) {
                        $result = $this->deleteDue($rule, $limit);
                        $budget -= $result['handed'] + $result['kept'] + $result['failed'] + $result['released'] + $result['gone'];
                        $add($result);
                    }
                    if ($this->module->getCurrentMode() !== $mode) {
                        // Stopped by the check at the top of the loop.
                        continue;
                    }
                    if ($mode !== Module::MODE_SIMULATE) {
                        $counts['released'] += $this->refreshList($rule);
                    }
                    if ($mode !== Module::MODE_SIMULATE && $budget > 0) {
                        $result = $this->listCandidates($rule, min($this->module->getMaxPerRun(), $budget), $budget);
                        $budget -= $result['checked'];
                        $add($result);
                        $counts['notified'] += $this->notify($space);
                    }
                    if ($mode === Module::MODE_DELETE) {
                        $counts['notified'] += $this->remind($space);
                    }
                } catch (Throwable $e) {
                    Yii::error($e, 'content-retention');
                    $errors[] = $space->name . ': ' . get_class($e) . ': ' . $e->getMessage();
                }
            }
            // The last space may have been cut short: it comes first next
            // time, or it never would be finished.
            $last = count($spaces) - 1;
            if ($resume === null && $last > 0 && $this->currentSpace === (int)$spaces[$last]->id && ($budget <= 0 || $this->mustStop())) {
                $resume = $spaces[$last - 1]->id;
            }
            // Also what mustStop() recorded: this run came to its end.
            if ($resume !== null) {
                $this->module->settings->set('resumeAfterSpace', $resume);
            } else {
                $this->module->settings->delete('resumeAfterSpace');
            }
            if ($errors !== []) {
                $run->error = mb_substr(count($errors) . ' space(s) failed. ' . implode(' | ', $errors), 0, 2000);
            }
            $counts['log_purged'] = $this->purgeLog();
            Yii::info('Content retention run: ' . json_encode($counts), 'content-retention');

            return $counts + ['vetoes' => $vetoes];
        } catch (Throwable $e) {
            $run->error = mb_substr(get_class($e) . ': ' . $e->getMessage(), 0, 2000);
            throw $e;
        } finally {
            $this->deadline = null;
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
     * Whether the time of the run is over. Called for every content: once a
     * minute it also records the space the run is working on, so that a run
     * that is killed (memory, server restarted) does not make the next one
     * start again from the same spaces.
     */
    private function mustStop(): bool
    {
        if ($this->deadline === null) {
            return false;
        }
        if (time() - $this->progressAt >= self::PROGRESS_INTERVAL && $this->currentSpace > 0) {
            $this->progressAt = time();
            $this->module->settings->set('resumeAfterSpace', $this->currentSpace);
        }

        return time() >= $this->deadline;
    }

    /**
     * Lists up to $limit candidates of a space as due for deletion.
     *
     * A content kept by a check is remembered (content_retention_check) and
     * skipped by the selection until it is due for a new check, so that
     * every run reaches new content.
     *
     * @return array{checked: int, listed: int, vetoed: int, check_errors: int, vetoes: array<string, int>}
     */
    public function listCandidates(Rule $rule, int $limit, ?int $maxChecked = null): array
    {
        $finder = new CandidateFinder($rule);
        $counts = ['checked' => 0, 'listed' => 0, 'vetoed' => 0, 'check_errors' => 0, 'vetoes' => []];
        $afterId = 0;
        // Content kept by a check leaves the selection for a while: look
        // further, but not forever.
        $maxChecked = min($limit * 10, $maxChecked ?? PHP_INT_MAX);
        // The notice period starts when the administrators are told.
        $from = max(time(), $this->nextNotice($rule->space));

        while ($counts['listed'] < $limit && $counts['checked'] < $maxChecked) {
            $ids = $finder->findIds(min(50, $limit), $afterId);
            if ($ids === []) {
                break;
            }
            foreach ($ids as $id) {
                if ($this->mustStop()) {
                    break 2;
                }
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
                if ($this->listContent($content, $from + $rule->noticeDays * 86400)) {
                    $counts['listed']++;
                }
                if ($counts['listed'] >= $limit) {
                    break;
                }
            }
        }

        return $counts;
    }

    private function listContent(Content $content, int $deleteAfter): bool
    {
        if (RetentionItem::find()->where(['content_id' => $content->id, 'status' => RetentionItem::BLOCKING_STATUSES])->exists()) {
            return false;
        }
        $files = $this->files($content);
        $item = new RetentionItem([
            'content_id' => $content->id,
            'object_model' => $content->object_model,
            'object_id' => $content->object_id,
            'contentcontainer_id' => $content->contentcontainer_id,
            'status' => RetentionItem::STATUS_DUE,
            'listed_at' => date('Y-m-d H:i:s'),
            'delete_after' => date('Y-m-d H:i:s', $deleteAfter),
            'files_count' => count($files),
            'files_size' => array_sum(array_map('intval', array_column($files, 'size'))),
        ]);

        return $item->save(false);
    }

    /**
     * Tells the administrators of a space about the content listed since the
     * last notification, at most once in Module::$noticeIntervalDays: on a
     * busy space content gets old every day. What is listed in between waits
     * for the next notification, and its notice period starts then. Returns
     * 1 when a notification was sent.
     */
    public function notify(Space $space): int
    {
        // The ids first: content listed meanwhile waits for the next
        // notification instead of being marked without being counted.
        $ids = RetentionItem::find()
            ->select('id')
            ->where(['contentcontainer_id' => $space->contentcontainer_id, 'status' => RetentionItem::ACTIVE_STATUSES, 'notified_at' => null])
            ->column();
        if ($ids === []) {
            return 0;
        }
        try {
            if (!$this->hasAdminToTell($space) || $this->nextNotice($space) > time()) {
                return 0;
            }
            // One notification per space: each one shows the current list,
            // so the earlier ones would only repeat it.
            Notification::deleteAll(['class' => ContentDue::class, 'source_class' => Space::class, 'source_pk' => $space->id]);
            ContentDue::instance()
                ->about($space)
                ->sendBulk(static::adminQuery($space));
        } catch (Throwable $e) {
            // Not marked: the next run tries again.
            Yii::error($e, 'content-retention');

            return 0;
        }
        RetentionItem::updateAll(['notified_at' => date('Y-m-d H:i:s')], ['id' => $ids, 'notified_at' => null]);
        // A notification that came late (it failed before) still gives the
        // whole notice period.
        $date = date('Y-m-d H:i:s', time() + $this->module->getRule($space)->noticeDays * 86400);
        RetentionItem::updateAll(['delete_after' => $date], ['AND', ['id' => $ids], ['<', 'delete_after', $date]]);
        $this->module->settings->contentContainer($space)->set(self::TOLD_AT, time());

        return 1;
    }

    /**
     * When the administrators of a space may be told about new content
     * again: now or earlier when they never were. Half a day less than the
     * interval, because the daily run never starts at the same second.
     */
    private function nextNotice(Space $space): int
    {
        $told = (int)$this->module->settings->contentContainer($space)->get(self::TOLD_AT);

        return $told === 0 ? 0 : $told + max(1, $this->module->noticeIntervalDays) * 86400 - 43200;
    }

    /**
     * Reminds the administrators of a space of the content deleted in the
     * next days. A reminder also stands for the deletions of the following
     * days, so that there is at most one per Module::$noticeIntervalDays.
     * The deletion does not depend on it: they were told when the content
     * was listed. Returns 1 when a reminder was sent.
     */
    public function remind(Space $space): int
    {
        if ($this->module->reminderDays <= 0) {
            return 0;
        }
        $settings = $this->module->settings->contentContainer($space);
        $now = time();
        $soon = RetentionItem::findListed((int)$space->contentcontainer_id)
            ->andWhere(['status' => RetentionItem::STATUS_DUE])
            ->andWhere(['NOT', ['notified_at' => null]])
            ->andWhere(['>', 'delete_after', max(date('Y-m-d H:i:s', $now), (string)$settings->get(self::REMINDED_UNTIL, ''))])
            ->andWhere(['<=', 'delete_after', date('Y-m-d H:i:s', $now + $this->module->reminderDays * 86400)]);
        try {
            if (!$soon->exists() || !static::adminQuery($space)->exists()) {
                return 0;
            }
            Notification::deleteAll(['class' => DeletionSoon::class, 'source_class' => Space::class, 'source_pk' => $space->id]);
            DeletionSoon::instance()
                ->about($space)
                ->sendBulk(static::adminQuery($space));
        } catch (Throwable $e) {
            // The next run tries again.
            Yii::error($e, 'content-retention');

            return 0;
        }
        $days = $this->module->reminderDays + max(1, $this->module->noticeIntervalDays) - 1;
        $settings->set(self::REMINDED_UNTIL, date('Y-m-d H:i:s', $now + $days * 86400));

        return 1;
    }

    /** The administrators are told again at the next run, whenever they were last told. */
    private function tellAgain(Space $space): void
    {
        $settings = $this->module->settings->contentContainer($space);
        $settings->delete(self::TOLD_AT);
        $settings->delete(self::REMINDED_UNTIL);
    }

    /**
     * Whether the space has an active administrator who can be told. When
     * it has none (all of them disabled), its list counts as not notified:
     * nothing is deleted, and an administrator who comes later is told and
     * gets the whole notice period.
     */
    private function hasAdminToTell(Space $space): bool
    {
        if (static::adminQuery($space)->exists()) {
            return true;
        }
        RetentionItem::updateAll(
            ['notified_at' => null],
            ['contentcontainer_id' => $space->contentcontainer_id, 'status' => RetentionItem::ACTIVE_STATUSES],
        );
        $this->tellAgain($space);
        Yii::warning('Content retention: space ' . $space->id . ' has no active administrator; nothing is deleted there.', 'content-retention');

        return false;
    }

    /**
     * The administrators of a space. Not MemberListService::getAdminQuery(),
     * which returns every member in HumHub 1.19.
     */
    public static function adminQuery(Space $space): ActiveQuery
    {
        return Membership::getSpaceMembersQuery($space)
            ->andWhere(['space_membership.group_id' => [Space::USERGROUP_OWNER, Space::USERGROUP_ADMIN]]);
    }

    /**
     * What the rule would do now, in one space or in every space that takes
     * part: the candidates, each with the reason it would be kept (null when
     * it would be listed). Changes nothing; content kept by an earlier
     * check is checked again.
     *
     * Also returns totals: the content and files that would be listed among
     * the ones checked, the listed content the next daily run deletes, and
     * the content deleted but not purged yet.
     *
     * @return array{total: int, items: array<int, array{content: Content, veto: string|null}>, toList: array{count: int, files: int, size: int}, due: array{count: int, files: int, size: int}, handed: array{count: int, files: int, size: int}}
     */
    public function simulate(int $limit, ?Space $space = null): array
    {
        $spaces = $space !== null ? [$space] : $this->module->getEnabledSpaces();
        $items = [];
        $total = 0;
        $toList = ['count' => 0, 'files' => 0, 'size' => 0];
        $containers = [];
        foreach ($spaces as $current) {
            $containers[] = (int)$current->contentcontainer_id;
            $finder = new CandidateFinder($this->module->getRule($current), false);
            $total += $finder->count();
            if (count($items) >= $limit) {
                continue;
            }
            foreach ($finder->findIds($limit - count($items)) as $id) {
                $content = Content::findOne(['id' => $id]);
                if ($content === null) {
                    continue;
                }
                $veto = $this->vetoes->check($content);
                $items[] = ['content' => $content, 'veto' => $veto];
                if ($veto === null) {
                    $files = $this->files($content);
                    $toList['count']++;
                    $toList['files'] += count($files);
                    $toList['size'] += array_sum(array_map('intval', array_column($files, 'size')));
                }
            }
        }

        $due = RetentionItem::find()
            ->select(['files_count', 'files_size'])
            ->where(['status' => RetentionItem::ACTIVE_STATUSES, 'contentcontainer_id' => $containers ?: [0]])
            ->andWhere(RetentionItem::stillThere())
            ->andWhere(['<=', 'delete_after', date('Y-m-d H:i:s', DailyRun::next())])
            ->andWhere(['NOT', ['notified_at' => null]]);
        if ($this->module->getMode() !== Module::MODE_DELETE) {
            $due->andWhere('0 = 1');
        }
        $handed = RetentionItem::find()
            ->select(['files_count', 'files_size'])
            ->where(['status' => RetentionItem::STATUS_HANDED]);
        if ($space !== null) {
            $handed->andWhere(['contentcontainer_id' => $space->contentcontainer_id]);
        }

        return [
            'total' => $total,
            'items' => $items,
            'toList' => $toList,
            'due' => self::sum($due),
            'handed' => self::sum($handed),
        ];
    }

    /** Counted by the database: the lists can be long. */
    private static function sum(Query $rows): array
    {
        $row = (new Query())
            ->select(['count' => 'COUNT(*)', 'files' => 'COALESCE(SUM([[files_count]]), 0)', 'size' => 'COALESCE(SUM([[files_size]]), 0)'])
            ->from(['r' => $rows])
            ->one();

        return ['count' => (int)$row['count'], 'files' => (int)$row['files'], 'size' => (int)$row['size']];
    }

    /**
     * Deletes the listed content of a space whose notice period is over.
     * Stops as soon as the mode is no longer the one that deletes.
     *
     * @return array{handed: int, kept: int, failed: int, released: int, gone: int, vetoes: array<string, int>}
     */
    public function deleteDue(Rule $rule, int $limit): array
    {
        $counts = ['handed' => 0, 'kept' => 0, 'failed' => 0, 'released' => 0, 'gone' => 0, 'vetoes' => []];
        $items = RetentionItem::find()
            ->where(['contentcontainer_id' => $rule->space->contentcontainer_id, 'status' => RetentionItem::ACTIVE_STATUSES])
            ->andWhere(['<=', 'delete_after', date('Y-m-d H:i:s')])
            // Never content the administrators were not told about.
            ->andWhere(['NOT', ['notified_at' => null]])
            ->orderBy(['delete_after' => SORT_ASC, 'id' => SORT_ASC])
            ->limit(max(1, $limit))
            ->all();
        if ($items === [] || !$this->hasAdminToTell($rule->space)) {
            return $counts;
        }

        foreach ($items as $item) {
            if ($this->mustStop() || $this->module->getCurrentMode() !== Module::MODE_DELETE) {
                break;
            }
            $status = $this->deleteItem($item, $rule);
            if ($status === self::CHANGED) {
                continue;
            }
            $key = match ($status) {
                RetentionItem::STATUS_HANDED => 'handed',
                RetentionItem::STATUS_KEPT => 'kept',
                RetentionItem::STATUS_FAILED => 'failed',
                RetentionItem::STATUS_GONE => 'gone',
                default => 'released',
            };
            $counts[$key]++;
            if ($status === RetentionItem::STATUS_KEPT && $item->note !== null) {
                $counts['vetoes'][$item->note] = ($counts['vetoes'][$item->note] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * Takes out of the list of a space, during the notice period too, the
     * content that is no longer due: deleted by a user, unpublished, moved,
     * used again, or out of the rule. Only what the database can tell in
     * one query for many content; the other checks (references, reports,
     * topics) are done before the deletion.
     *
     * @return int number of content no longer due
     */
    public function refreshList(Rule $rule): int
    {
        $containerId = (int)$rule->space->contentcontainer_id;
        $finder = new CandidateFinder($rule);
        $count = 0;
        $afterId = 0;
        do {
            $rows = (new Query())
                ->select(['ri.id', 'ri.content_id', 'c.state', 'c.contentcontainer_id'])
                ->from(['ri' => RetentionItem::tableName()])
                ->innerJoin(['c' => Content::tableName()], 'c.id = ri.content_id')
                ->where(['ri.contentcontainer_id' => $containerId, 'ri.status' => RetentionItem::ACTIVE_STATUSES])
                ->andWhere(['>', 'ri.id', $afterId])
                ->orderBy(['ri.id' => SORT_ASC])
                ->limit(500)
                ->all();
            if ($rows === []) {
                break;
            }
            $afterId = (int)end($rows)['id'];
            $used = array_flip($this->usedSinceListed(array_column($rows, 'id')));
            $matching = array_flip($finder->matching(array_column($rows, 'content_id')));
            $changes = [];
            foreach ($rows as $row) {
                $id = (int)$row['id'];
                if ((int)$row['state'] === Content::STATE_DELETED) {
                    $changes[RetentionItem::STATUS_RELEASED]['Deleted in the meantime'][] = $id;
                } elseif ((int)$row['state'] !== Content::STATE_PUBLISHED) {
                    $changes[RetentionItem::STATUS_RELEASED]['Not published any more'][] = $id;
                } elseif ((int)$row['contentcontainer_id'] !== $containerId) {
                    $changes[RetentionItem::STATUS_RELEASED]['Moved to another space'][] = $id;
                } elseif (isset($used[$id])) {
                    // Not listed again at once when the age counts from the creation.
                    ContentCheck::remember((int)$row['content_id'], 'New activity', $this->module->recheckDays);
                    $changes[RetentionItem::STATUS_KEPT]['New activity'][] = $id;
                } elseif (!isset($matching[(int)$row['content_id']])) {
                    $changes[RetentionItem::STATUS_KEPT]['No longer matches the rule'][] = $id;
                }
            }
            foreach ($changes as $status => $notes) {
                foreach ($notes as $note => $ids) {
                    // The status again: an administrator may keep one meanwhile.
                    $count += RetentionItem::updateAll(
                        ['status' => $status, 'note' => $note, 'finished_at' => date('Y-m-d H:i:s')],
                        ['id' => $ids, 'status' => RetentionItem::ACTIVE_STATUSES],
                    );
                }
            }
        } while (true);

        return $count;
    }

    /**
     * The items whose content was edited, commented or liked after it was
     * listed: the same rule as VetoChecker::hasActivitySince().
     *
     * @return int[]
     */
    private function usedSinceListed(array $itemIds): array
    {
        $listed = new Expression('ri.listed_at');

        return array_map('intval', (new Query())
            ->select('ri.id')
            ->from(['ri' => RetentionItem::tableName()])
            ->innerJoin(['c' => Content::tableName()], 'c.id = ri.content_id')
            ->where(['ri.id' => $itemIds])
            ->andWhere(['OR',
                ['>', 'c.updated_at', $listed],
                ['>', 'c.stream_sort_date', $listed],
                ['EXISTS', (new Query())->from(['cm' => 'comment'])
                    ->where(new Expression('cm.content_id = c.id'))
                    ->andWhere(['OR', ['>=', 'cm.created_at', $listed], ['>=', 'cm.updated_at', $listed]])],
                ['EXISTS', (new Query())->from(['lk' => 'like'])
                    ->where(new Expression('lk.content_id = c.id'))
                    ->andWhere(['>=', 'lk.created_at', $listed])],
            ])
            ->column());
    }

    /**
     * Deletes one listed content, after checking again that it may be
     * deleted: it must still match the rule of its space and pass every
     * check, and it must have had no activity since it was listed.
     *
     * When the checks cannot be done (an error, the record cannot be loaded)
     * the content is not deleted and is tried again later.
     *
     * @return string the new status of the item, or self::CHANGED when the
     *                item or the content changed during the checks
     */
    public function deleteItem(RetentionItem $item, Rule $rule): string
    {
        $content = $item->content_id ? Content::findOne(['id' => $item->content_id]) : null;
        if ($content === null) {
            return $this->finish($item, RetentionItem::STATUS_GONE);
        }
        $state = (int)$content->state;
        if ($state === Content::STATE_DELETED) {
            return $this->finish($item, RetentionItem::STATUS_RELEASED, 'Deleted in the meantime');
        }
        if ($state !== Content::STATE_PUBLISHED) {
            return $this->finish($item, RetentionItem::STATUS_RELEASED, 'Not published any more');
        }
        if ((int)$content->contentcontainer_id !== (int)$rule->space->contentcontainer_id) {
            return $this->finish($item, RetentionItem::STATUS_RELEASED, 'Moved to another space');
        }
        if (!(new CandidateFinder($rule))->stillMatches((int)$content->id)) {
            // A newer activity, a changed rule, pinned meanwhile...
            return $this->finish($item, RetentionItem::STATUS_KEPT, 'No longer matches the rule');
        }

        // When the record cannot be loaded (its module is disabled, damaged
        // data), the purge of HumHub would delete only the content row and
        // leave the record and its files orphaned: the content is kept.
        try {
            $record = $content->getPolymorphicRelation();
        } catch (Throwable $e) {
            Yii::error($e, 'content-retention');
            $record = null;
        }
        if (!$record instanceof ContentActiveRecord) {
            return $this->fail($item, 'Content record not found');
        }

        try {
            $veto = $this->vetoes->veto($content, $item->listed_at);
            $files = $veto === null ? $this->vetoes->files($content, $record) : [];
        } catch (Throwable $e) {
            Yii::error($e, 'content-retention');

            return $this->fail($item, 'Check failed: ' . $e->getMessage());
        }
        if ($veto !== null) {
            ContentCheck::remember((int)$content->id, $veto, $this->module->recheckDays);

            return $this->finish($item, RetentionItem::STATUS_KEPT, $veto);
        }

        // The checks take time: the content is deleted only if nobody kept,
        // deleted or changed it meanwhile. The row of the content is locked,
        // as keep() does, so that the two never overlap.
        $transaction = Yii::$app->db->beginTransaction();
        try {
            $state = $this->lockState((int)$content->id);
            $current = RetentionItem::findOne(['id' => $item->id]);
            if ($state !== Content::STATE_PUBLISHED || $current === null || !$current->isActive()) {
                $transaction->rollBack();
                Yii::info('Content retention: content ' . $content->id . ' changed during the checks; left alone.', 'content-retention');

                return self::CHANGED;
            }
            $record->refresh();
            if (!$record->softDelete()) {
                $transaction->rollBack();

                return $this->fail($item, 'Could not be deleted');
            }
            $item->files_count = count($files);
            $item->files_size = array_sum(array_map('intval', array_column($files, 'size')));
            $item->handed_at = date('Y-m-d H:i:s');
            $status = $this->finish($item, RetentionItem::STATUS_HANDED);
            $transaction->commit();

            return $status;
        } catch (Throwable $e) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            Yii::error($e, 'content-retention');

            return $this->fail($item, 'Could not be deleted');
        }
    }

    /**
     * A space administrator keeps a listed content: it is never listed
     * again, unless the decision is withdrawn with allowAgain().
     */
    public function keep(RetentionItem $item, ?int $userId): bool
    {
        $transaction = Yii::$app->db->beginTransaction();
        try {
            if ($item->content_id !== null) {
                // Waits for a deletion that is running on the same content.
                $this->lockState((int)$item->content_id);
            }
            $current = RetentionItem::findOne(['id' => $item->id]);
            if ($current === null || !$current->isActive()) {
                $transaction->rollBack();

                return false;
            }
            $current->updated_by = $userId;
            $this->finish($current, RetentionItem::STATUS_SAVED);
            $transaction->commit();
            $item->refresh();

            return true;
        } catch (Throwable $e) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            Yii::error($e, 'content-retention');

            return false;
        }
    }

    /**
     * Withdraws the decision of a space administrator to keep a content: the
     * rule may list it again at a next run, with a new notice period.
     */
    public function allowAgain(RetentionItem $item, ?int $userId): bool
    {
        if ($item->status !== RetentionItem::STATUS_SAVED) {
            return false;
        }
        $item->updated_by = $userId;
        $this->finish($item, RetentionItem::STATUS_RELEASED, 'Keeping withdrawn');

        return true;
    }

    /**
     * The settings page restarts the notice period when the mode changes to
     * the one that deletes. The mode can also be changed elsewhere (console,
     * configuration file, database): the last run tells.
     */
    private function restartNoticeAfterModeChange(string $mode): void
    {
        if ($mode !== Module::MODE_DELETE) {
            return;
        }
        $last = RetentionRun::find()->orderBy(['started_at' => SORT_DESC, 'id' => SORT_DESC])->one();
        if ($last !== null && $last->mode !== Module::MODE_DELETE) {
            $this->restartNotice();
        }
    }

    /**
     * After the switch to the mode that deletes: the content listed before
     * gets a full notice period from now, and the space administrators are
     * told again, with the date.
     */
    public function restartNotice(): int
    {
        $count = 0;
        $containers = RetentionItem::find()
            ->select('contentcontainer_id')
            ->distinct()
            ->where(['status' => RetentionItem::ACTIVE_STATUSES])
            ->column();
        foreach ($containers as $containerId) {
            $space = Space::findOne(['contentcontainer_id' => $containerId]);
            $days = $space !== null ? $this->module->getRule($space)->noticeDays : $this->module->getNoticeDays();
            if ($space !== null) {
                $this->tellAgain($space);
            }
            $date = date('Y-m-d H:i:s', time() + $days * 86400);
            $count += RetentionItem::updateAll(
                ['delete_after' => $date, 'notified_at' => null],
                ['AND', ['contentcontainer_id' => $containerId, 'status' => RetentionItem::ACTIVE_STATUSES], ['<', 'delete_after', $date]],
            );
            RetentionItem::updateAll(['notified_at' => null], ['contentcontainer_id' => $containerId, 'status' => RetentionItem::ACTIVE_STATUSES]);
        }

        return $count;
    }

    /**
     * Records the deleted content that is gone since (purged by HumHub), and
     * the deleted content that was taken back (recycle bin, administrator):
     * the rule leaves that alone from then on.
     *
     * @return array{deleted: int, restored: int, files_count: int, files_size: int}
     */
    public function confirmDeleted(): array
    {
        $result = ['deleted' => 0, 'restored' => 0, 'files_count' => 0, 'files_size' => 0];

        $purged = RetentionItem::find()
            ->alias('ri')
            ->leftJoin(Content::tableName() . ' c', 'c.id = ri.content_id')
            ->where(['ri.status' => RetentionItem::STATUS_HANDED, 'c.id' => null])
            ->all();
        foreach ($purged as $item) {
            $this->finish($item, RetentionItem::STATUS_PURGED);
            $result['deleted']++;
            $result['files_count'] += (int)$item->files_count;
            $result['files_size'] += (int)$item->files_size;
        }

        $restored = RetentionItem::find()
            ->alias('ri')
            ->innerJoin(Content::tableName() . ' c', 'c.id = ri.content_id')
            ->where(['ri.status' => RetentionItem::STATUS_HANDED])
            ->andWhere(['<>', 'c.state', Content::STATE_DELETED])
            ->all();
        foreach ($restored as $item) {
            $this->finish($item, RetentionItem::STATUS_RESTORED);
            $result['restored']++;
        }

        return $result;
    }

    /**
     * The decision to leave a content alone (kept by the space, restored)
     * follows the content to its new space, where the administrators can see
     * and withdraw it.
     */
    public function followMoved(): int
    {
        $moved = (new Query())
            ->from(Content::tableName() . ' c')
            ->where(new Expression('c.id = ' . RetentionItem::tableName() . '.content_id'))
            ->andWhere(new Expression('c.contentcontainer_id <> ' . RetentionItem::tableName() . '.contentcontainer_id'));

        return RetentionItem::updateAll(
            ['contentcontainer_id' => new Expression('(SELECT c.contentcontainer_id FROM ' . Content::tableName()
                . ' c WHERE c.id = ' . RetentionItem::tableName() . '.content_id)')],
            ['AND', ['status' => [RetentionItem::STATUS_SAVED, RetentionItem::STATUS_RESTORED]], ['EXISTS', $moved]],
        );
    }

    /**
     * Listed content whose content row is gone (deleted for good outside
     * the module; the foreign key set content_id to NULL).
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
                ['status' => RetentionItem::ACTIVE_STATUSES],
                ['OR', ['content_id' => null], ['NOT EXISTS', $missing]],
            ],
        );
    }

    /**
     * Listed content of the spaces that no longer take part (module
     * disabled, space archived or deleted) is no longer due.
     *
     * @param int[] $enabled contentcontainer ids of the spaces that take part
     */
    public function releaseOthers(array $enabled): int
    {
        $condition = ['AND', ['status' => RetentionItem::ACTIVE_STATUSES]];
        if ($enabled !== []) {
            $condition[] = ['OR', ['contentcontainer_id' => null], ['NOT IN', 'contentcontainer_id', $enabled]];
        }

        return RetentionItem::updateAll(
            ['status' => RetentionItem::STATUS_RELEASED, 'note' => 'Module disabled in the space', 'finished_at' => date('Y-m-d H:i:s')],
            $condition,
        );
    }

    /**
     * Deletes finished entries older than the log retention, and runs older
     * than Module::$runHistoryDays. Entries that keep content out of the rule
     * (kept by the space, restored) stay while their content exists.
     */
    public function purgeLog(): int
    {
        $limit = date('Y-m-d H:i:s', time() - $this->module->getLogRetentionDays() * 86400);
        $runLimit = date('Y-m-d H:i:s', time() - max($this->module->getLogRetentionDays(), $this->module->runHistoryDays) * 86400);
        RetentionRun::deleteAll(['<', 'started_at', $runLimit]);

        // The decisions that keep content out of the rule stay while the
        // content exists: content kept by a space administrator, or taken
        // back after its deletion.
        $decisions = [RetentionItem::STATUS_SAVED, RetentionItem::STATUS_RESTORED];
        $statuses = array_values(array_diff(RetentionItem::FINAL_STATUSES, $decisions));

        return RetentionItem::deleteAll(['AND', ['<', 'finished_at', $limit], ['OR',
            ['status' => $statuses],
            ['status' => $decisions, 'content_id' => null],
        ]]);
    }

    /**
     * Files of a content and of its comments; none when they cannot be read
     * (they are only counted for the statistics).
     *
     * @return array<int, array{id: int, guid: string, size: int}>
     */
    private function files(Content $content): array
    {
        try {
            $record = $content->getPolymorphicRelation();

            return $record instanceof ContentActiveRecord ? $this->vetoes->files($content, $record) : [];
        } catch (Throwable $e) {
            Yii::error($e, 'content-retention');

            return [];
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

    private function finish(RetentionItem $item, string $status, ?string $note = null): string
    {
        $item->status = $status;
        $item->note = $note !== null ? mb_substr($note, 0, 255) : $item->note;
        if ($status === RetentionItem::STATUS_GONE || $status === RetentionItem::STATUS_PURGED) {
            // The row of the content no longer exists.
            $item->content_id = null;
        }
        if (in_array($status, RetentionItem::FINAL_STATUSES, true)) {
            $item->finished_at = date('Y-m-d H:i:s');
        }
        $item->save(false);

        return $status;
    }

    /**
     * The content stays listed and is tried again at a later run.
     */
    private function fail(RetentionItem $item, string $note): string
    {
        $item->attempts = (int)$item->attempts + 1;
        // The next attempt waits 1, 2, 4, 8... days, up to
        // Module::$maxRetryDays: content that keeps failing does not take,
        // run after run, the places of the content that is due.
        $days = min($this->module->maxRetryDays, 2 ** min($item->attempts - 1, 10));
        $item->delete_after = date('Y-m-d H:i:s', strtotime('today') + $days * 86400);
        Yii::warning('Content retention: content ' . $item->content_id . ' not deleted (attempt ' . $item->attempts . '): ' . $note, 'content-retention');

        return $this->finish($item, RetentionItem::STATUS_FAILED, $note);
    }
}
