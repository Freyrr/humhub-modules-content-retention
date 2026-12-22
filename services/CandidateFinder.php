<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\services;

use humhub\modules\content\models\Content;
use humhub\modules\contentRetention\models\ContentCheck;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\Module;
use yii\db\Expression;
use yii\db\Query;

/**
 * Finds the content of one space that its rule applies to.
 *
 * The query only does what the database can do quickly and safely: state,
 * space, type, pinned/archived and age. The checks that need more work
 * (reports, topics, references) are done by VetoChecker on each result.
 */
class CandidateFinder
{
    /**
     * @param bool $skipChecked leave out content kept by a check that is not
     *        due for a new check yet (content_retention_check)
     */
    public function __construct(private readonly Rule $rule, private readonly bool $skipChecked = true)
    {
    }

    /**
     * Ids of the next candidates after $afterId, in id order.
     *
     * @return int[]
     */
    public function findIds(int $limit, int $afterId = 0): array
    {
        $query = $this->query();
        if ($query === null) {
            return [];
        }

        return array_map('intval', $query
            ->select('content.id')
            ->andWhere(['>', 'content.id', $afterId])
            ->orderBy(['content.id' => SORT_ASC])
            ->limit(max(1, $limit))
            ->column());
    }

    /**
     * Number of content matching the query, before the per-content checks.
     */
    public function count(): int
    {
        $query = $this->query();

        return $query === null ? 0 : (int)$query->count('content.id');
    }

    /**
     * Whether a listed content still matches the rule: still published, of
     * a chosen type, not pinned, old enough. Used at the end of the notice
     * period, when the rule or the content may have changed.
     */
    public function stillMatches(int $contentId): bool
    {
        $query = $this->query(false);

        return $query !== null && $query->andWhere(['content.id' => $contentId])->exists();
    }

    /**
     * Those of the given content that still match the rule.
     *
     * @param int[] $contentIds
     * @return int[]
     */
    public function matching(array $contentIds): array
    {
        $query = $this->query(false);

        return $query === null ? [] : array_map('intval', $query
            ->select('content.id')
            ->andWhere(['content.id' => $contentIds])
            ->column());
    }

    private function query(bool $forListing = true): ?Query
    {
        if ($this->rule->contentTypes === []) {
            return null;
        }

        $limit = $this->rule->limitDate();
        $query = (new Query())
            ->from('content')
            ->where([
                'content.contentcontainer_id' => $this->rule->space->contentcontainer_id,
                'content.state' => Content::STATE_PUBLISHED,
                'content.object_model' => $this->rule->contentTypes,
                'content.pinned' => 0,
            ])
            ->andWhere(['<', 'content.created_at', $limit]);

        if ($this->rule->excludeArchived) {
            $query->andWhere(['content.archived' => 0]);
        }

        if ($this->rule->ageBasis === Module::AGE_ACTIVITY) {
            $query->andWhere(['OR', ['content.updated_at' => null], ['<', 'content.updated_at', $limit]]);
            $query->andWhere(['OR', ['content.stream_sort_date' => null], ['<', 'content.stream_sort_date', $limit]]);
            $query->andWhere(['NOT EXISTS', (new Query())
                ->from('comment')
                ->where(new Expression('comment.content_id = content.id'))
                ->andWhere(['OR', ['>=', 'comment.created_at', $limit], ['>=', 'comment.updated_at', $limit]])]);
            // Likes of the content and of its comments.
            $query->andWhere(['NOT EXISTS', (new Query())
                ->from(['lk' => 'like'])
                ->where(new Expression('lk.content_id = content.id'))
                ->andWhere(['>=', 'lk.created_at', $limit])]);
        }

        if (!$forListing) {
            return $query;
        }

        // Content already listed, kept by a space administrator, deleted or
        // restored after a deletion is left alone.
        $query->andWhere(['NOT EXISTS', (new Query())
            ->from(RetentionItem::tableName() . ' ri')
            ->where(new Expression('ri.content_id = content.id'))
            ->andWhere(['ri.status' => RetentionItem::BLOCKING_STATUSES])]);

        // Content kept by a check is checked again only when due, so that
        // each run reaches new content.
        if ($this->skipChecked) {
            $query->andWhere(['NOT EXISTS', (new Query())
                ->from(ContentCheck::tableName() . ' ch')
                ->where(new Expression('ch.content_id = content.id'))
                ->andWhere(['>', 'ch.next_check_at', date('Y-m-d H:i:s')])]);
        }

        return $query;
    }
}
