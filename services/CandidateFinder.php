<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\services;

use humhub\modules\content\models\Content;
use humhub\modules\contentRetention\models\ContentCheck;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\Module;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use yii\db\Expression;
use yii\db\Query;

/**
 * Finds the content the age rule applies to.
 *
 * The query only does what the database can do quickly and safely: state,
 * type, scope, pinned/archived and age. The checks that need more work
 * (reports, topics, references) are done by VetoChecker on each result.
 */
class CandidateFinder
{
    private Module $module;
    private bool $skipChecked;

    /**
     * @param bool $skipChecked leave out content kept by a check that is not
     *        due for a new check yet (content_retention_check)
     */
    public function __construct(Module $module, bool $skipChecked = true)
    {
        $this->module = $module;
        $this->skipChecked = $skipChecked;
    }

    /**
     * Date before which content is old enough.
     */
    public function limitDate(): string
    {
        return date('Y-m-d H:i:s', time() - $this->module->getRetentionDays() * 86400);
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

    private function query(): ?Query
    {
        if (!$this->module->hasAgeScope()) {
            return null;
        }

        $limit = $this->limitDate();
        $query = (new Query())
            ->from('content')
            ->innerJoin('contentcontainer cc', 'cc.id = content.contentcontainer_id')
            ->where([
                'content.state' => Content::STATE_PUBLISHED,
                'content.object_model' => $this->module->getContentTypes(),
                'content.pinned' => 0,
            ])
            ->andWhere(['<', 'content.created_at', $limit]);

        if ($this->module->getExcludeArchived()) {
            $query->andWhere(['content.archived' => 0]);
        }

        $scope = ['OR'];
        $spaceScope = $this->module->getSpaceScope();
        if ($spaceScope !== Module::SCOPE_NONE) {
            $spaces = ['AND', ['cc.class' => Space::class]];
            if ($spaceScope === Module::SCOPE_SELECTED) {
                $spaces[] = ['cc.guid' => $this->module->getSpaceGuids() ?: ['']];
            }
            $excluded = $this->module->getExcludedSpaceGuids();
            if ($excluded !== []) {
                $spaces[] = ['NOT IN', 'cc.guid', $excluded];
            }
            $scope[] = $spaces;
        }
        if ($this->module->getIncludeProfiles()) {
            $scope[] = ['cc.class' => User::class];
        }
        $query->andWhere($scope);

        if ($this->module->getAgeBasis() === Module::AGE_ACTIVITY) {
            $query->andWhere(['OR', ['content.updated_at' => null], ['<', 'content.updated_at', $limit]]);
            $query->andWhere(['OR', ['content.stream_sort_date' => null], ['<', 'content.stream_sort_date', $limit]]);
            $query->andWhere(['NOT EXISTS', (new Query())
                ->from('comment')
                ->where(new Expression('comment.content_id = content.id'))
                ->andWhere(['OR', ['>=', 'comment.created_at', $limit], ['>=', 'comment.updated_at', $limit]])]);
        }

        // Content in the quarantine, or restored by an administrator, is
        // left alone.
        $query->andWhere(['NOT EXISTS', (new Query())
            ->from(RetentionItem::tableName() . ' ri')
            ->where(new Expression('ri.content_id = content.id'))
            ->andWhere(['ri.status' => [RetentionItem::STATUS_QUARANTINED, RetentionItem::STATUS_FAILED, RetentionItem::STATUS_RESTORED]])]);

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
