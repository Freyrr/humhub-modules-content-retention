<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\models;

use yii\db\ActiveRecord;
use humhub\modules\content\models\Content;
use humhub\modules\user\models\User;
use Yii;
use yii\db\ActiveQuery;
use yii\db\Expression;
use yii\db\Query;

/**
 * A content listed as due for deletion in a space, and what happened to it.
 * Only the type, the id, the space and the size of the files are stored,
 * never the text: the finished entries are the log of the module.
 *
 * @property int $id
 * @property int|null $content_id
 * @property string $object_model
 * @property int $object_id
 * @property int|null $contentcontainer_id
 * @property string $status
 * @property string $listed_at
 * @property string $delete_after
 * @property string|null $notified_at
 * @property string|null $handed_at
 * @property string|null $finished_at
 * @property int $files_count
 * @property int $files_size
 * @property int $attempts
 * @property string|null $note
 * @property int|null $updated_by id of the space administrator who kept the content
 *
 * @property-read Content|null $content
 * @property-read User|null $updatedBy
 */
class RetentionItem extends ActiveRecord
{
    /** Listed, waiting for the end of the notice period. */
    public const STATUS_DUE = 'due';
    /** The deletion failed; tried again later. Still listed. */
    public const STATUS_FAILED = 'failed';
    /** Kept by a space administrator: never listed again. */
    public const STATUS_SAVED = 'saved';
    /** Kept by the check at the end of the notice period (activity, reference...). */
    public const STATUS_KEPT = 'kept';
    /** Deleted the normal way of HumHub, not purged yet. */
    public const STATUS_HANDED = 'handed';
    /** Purged by HumHub: gone for good. */
    public const STATUS_PURGED = 'purged';
    /** Taken back after the deletion (Recycle Bin, administrator): never listed again. */
    public const STATUS_RESTORED = 'restored';
    /** No longer due: module disabled, space archived, content deleted or unpublished meanwhile. */
    public const STATUS_RELEASED = 'released';
    /** The content was deleted for good outside the module. */
    public const STATUS_GONE = 'gone';

    public const ACTIVE_STATUSES = [self::STATUS_DUE, self::STATUS_FAILED];
    public const FINAL_STATUSES = [self::STATUS_SAVED, self::STATUS_KEPT, self::STATUS_PURGED, self::STATUS_RESTORED, self::STATUS_RELEASED, self::STATUS_GONE];
    public const LOG_STATUSES = [...self::FINAL_STATUSES, self::STATUS_HANDED];
    /** Content with an item in one of these statuses is never listed again. */
    public const BLOCKING_STATUSES = [self::STATUS_DUE, self::STATUS_FAILED, self::STATUS_SAVED, self::STATUS_HANDED, self::STATUS_RESTORED];

    public static function tableName()
    {
        return 'content_retention_item';
    }

    public function attributeLabels()
    {
        return [
            'content_id' => Yii::t('ContentRetentionModule.base', 'Content'),
            'object_model' => Yii::t('ContentRetentionModule.base', 'Type'),
            'contentcontainer_id' => Yii::t('ContentRetentionModule.base', 'Space'),
            'status' => Yii::t('ContentRetentionModule.base', 'Status'),
            'listed_at' => Yii::t('ContentRetentionModule.base', 'Listed on'),
            'delete_after' => Yii::t('ContentRetentionModule.base', 'Deleted from'),
            'finished_at' => Yii::t('ContentRetentionModule.base', 'Finished'),
            'files_count' => Yii::t('ContentRetentionModule.base', 'Files'),
            'files_size' => Yii::t('ContentRetentionModule.base', 'Size of the files'),
            'note' => Yii::t('ContentRetentionModule.base', 'Note'),
            'updated_by' => Yii::t('ContentRetentionModule.base', 'Kept by'),
        ];
    }

    public function getContent(): ActiveQuery
    {
        return $this->hasOne(Content::class, ['id' => 'content_id']);
    }

    public function getUpdatedBy(): ActiveQuery
    {
        return $this->hasOne(User::class, ['id' => 'updated_by']);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }

    /**
     * The list of a space as it is shown: content deleted, unpublished or
     * moved by a user is left out at once, and taken out of the list by the
     * next run.
     */
    public static function findListed(int $contentContainerId): ActiveQuery
    {
        return static::find()
            ->where([self::tableName() . '.contentcontainer_id' => $contentContainerId, self::tableName() . '.status' => self::ACTIVE_STATUSES])
            ->andWhere(self::stillThere());
    }

    /** Condition: the content is still published in the space of the item. */
    public static function stillThere(): array
    {
        $table = self::tableName();

        return ['EXISTS', (new Query())
            ->from(['still' => Content::tableName()])
            ->where(new Expression("still.id = $table.content_id AND still.contentcontainer_id = $table.contentcontainer_id"))
            ->andWhere(['still.state' => Content::STATE_PUBLISHED])];
    }

    /**
     * The listed content of a space is no longer due (module disabled in
     * the space, space deleted). The content itself is not touched.
     */
    public static function releaseContainer(int $contentContainerId, string $note): int
    {
        return static::updateAll(
            ['status' => self::STATUS_RELEASED, 'note' => $note, 'finished_at' => date('Y-m-d H:i:s')],
            ['contentcontainer_id' => $contentContainerId, 'status' => self::ACTIVE_STATUSES],
        );
    }

    /**
     * @return array<string, string> status => label
     */
    public static function statusLabels(): array
    {
        return [
            self::STATUS_DUE => Yii::t('ContentRetentionModule.base', 'Due for deletion'),
            self::STATUS_FAILED => Yii::t('ContentRetentionModule.base', 'Deletion failed, tried again'),
            self::STATUS_SAVED => Yii::t('ContentRetentionModule.base', 'Kept by a space administrator'),
            self::STATUS_KEPT => Yii::t('ContentRetentionModule.base', 'Kept by a check'),
            self::STATUS_HANDED => Yii::t('ContentRetentionModule.base', 'Deleted, not purged yet'),
            self::STATUS_PURGED => Yii::t('ContentRetentionModule.base', 'Deleted for good'),
            self::STATUS_RESTORED => Yii::t('ContentRetentionModule.base', 'Restored after the deletion'),
            self::STATUS_RELEASED => Yii::t('ContentRetentionModule.base', 'No longer due'),
            self::STATUS_GONE => Yii::t('ContentRetentionModule.base', 'Deleted outside the module'),
        ];
    }
}
