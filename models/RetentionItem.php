<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\models;

use humhub\components\ActiveRecord;
use humhub\modules\content\models\Content;
use humhub\modules\user\models\User;
use Yii;
use yii\db\ActiveQuery;

/**
 * A content handled by the module: in the quarantine while its status is
 * STATUS_QUARANTINED, afterwards a log entry with the outcome.
 *
 * @property int $id
 * @property int|null $content_id
 * @property string $object_model
 * @property int $object_id
 * @property int|null $contentcontainer_id
 * @property string $reason
 * @property string $status
 * @property int $previous_state
 * @property string $marked_at
 * @property string $purge_after
 * @property string|null $finished_at
 * @property int $files_count
 * @property int $files_size
 * @property string|null $note
 * @property int $attempts number of failed attempts to hand it to the HumHub trash
 * @property string|null $handed_at when it was handed to the HumHub trash
 * @property int|null $created_by
 * @property int|null $updated_by
 *
 * @property-read Content|null $content
 * @property-read User|null $createdBy
 * @property-read User|null $updatedBy
 */
class RetentionItem extends ActiveRecord
{
    /** Moved to the quarantine by the age rule. */
    public const REASON_AGE = 'age';
    /** Deleted by a user and kept in the trash. */
    public const REASON_TRASH = 'trash';

    /** Hidden, waiting for the deletion. */
    public const STATUS_QUARANTINED = 'quarantined';
    /** Put back by an administrator, or taken out of the HumHub trash by someone; the age rule leaves it alone from now on. */
    public const STATUS_RESTORED = 'restored';
    /** Put back automatically because a check failed at deletion time (new activity, report, reference...). */
    public const STATUS_KEPT = 'kept';
    /** Handed to the HumHub trash when its waiting period was over; HumHub deletes it at its next daily run. */
    public const STATUS_TRASHED = 'trashed';
    /** Deleted for good by HumHub (confirmed by the next run after STATUS_TRASHED). */
    public const STATUS_PURGED = 'purged';
    /** Handed back to HumHub (its trash or its own state), for example when the space was deleted. */
    public const STATUS_RELEASED = 'released';
    /** The content disappeared without the module (deleted by HumHub or another module). */
    public const STATUS_GONE = 'gone';
    /** It could not be handed to the HumHub trash (record not found, check or change of state failed); it stays in the quarantine and is retried next run. */
    public const STATUS_FAILED = 'failed';

    /** Statuses after which the content is no longer handled by the module. */
    public const FINAL_STATUSES = [self::STATUS_RESTORED, self::STATUS_KEPT, self::STATUS_PURGED, self::STATUS_RELEASED, self::STATUS_GONE];
    /** Statuses listed in the log: content that left the trash. */
    public const LOG_STATUSES = [...self::FINAL_STATUSES, self::STATUS_TRASHED];

    /**
     * @inheritdoc
     */
    public static function tableName()
    {
        return 'content_retention_item';
    }

    /**
     * @inheritdoc
     */
    public function attributeLabels()
    {
        return [
            'content_id' => Yii::t('ContentRetentionModule.base', 'Content'),
            'object_model' => Yii::t('ContentRetentionModule.base', 'Type'),
            'reason' => Yii::t('ContentRetentionModule.base', 'Reason'),
            'status' => Yii::t('ContentRetentionModule.base', 'Status'),
            'marked_at' => Yii::t('ContentRetentionModule.base', 'In the trash since'),
            'purge_after' => Yii::t('ContentRetentionModule.base', 'Leaves the trash on'),
            'finished_at' => Yii::t('ContentRetentionModule.base', 'Finished'),
            'files_count' => Yii::t('ContentRetentionModule.base', 'Files'),
            'files_size' => Yii::t('ContentRetentionModule.base', 'Size of the files'),
            'note' => Yii::t('ContentRetentionModule.base', 'Note'),
            'created_by' => Yii::t('ContentRetentionModule.base', 'Deleted by'),
            'updated_by' => Yii::t('ContentRetentionModule.base', 'Handled by'),
        ];
    }

    public function getContent(): ActiveQuery
    {
        return $this->hasOne(Content::class, ['id' => 'content_id']);
    }

    public function getCreatedBy(): ActiveQuery
    {
        return $this->hasOne(User::class, ['id' => 'created_by']);
    }

    public function getUpdatedBy(): ActiveQuery
    {
        return $this->hasOne(User::class, ['id' => 'updated_by']);
    }

    public function isQuarantined(): bool
    {
        return $this->status === self::STATUS_QUARANTINED || $this->status === self::STATUS_FAILED;
    }

    /**
     * The item of a content that is currently in the quarantine, if any.
     */
    public static function findActive(int $contentId): ?self
    {
        return static::find()
            ->where(['content_id' => $contentId, 'status' => [self::STATUS_QUARANTINED, self::STATUS_FAILED]])
            ->orderBy(['id' => SORT_DESC])
            ->one();
    }

    public static function reasonLabels(): array
    {
        return [
            self::REASON_AGE => Yii::t('ContentRetentionModule.base', 'Old content'),
            self::REASON_TRASH => Yii::t('ContentRetentionModule.base', 'Deleted by a user'),
        ];
    }

    public static function statusLabels(): array
    {
        return [
            self::STATUS_QUARANTINED => Yii::t('ContentRetentionModule.base', 'In the trash'),
            self::STATUS_RESTORED => Yii::t('ContentRetentionModule.base', 'Restored'),
            self::STATUS_KEPT => Yii::t('ContentRetentionModule.base', 'Kept by a check'),
            self::STATUS_TRASHED => Yii::t('ContentRetentionModule.base', 'Handed to HumHub for deletion'),
            self::STATUS_PURGED => Yii::t('ContentRetentionModule.base', 'Deleted by HumHub'),
            self::STATUS_RELEASED => Yii::t('ContentRetentionModule.base', 'Handed back to HumHub'),
            self::STATUS_GONE => Yii::t('ContentRetentionModule.base', 'Deleted outside the module'),
            self::STATUS_FAILED => Yii::t('ContentRetentionModule.base', 'Not handed to HumHub'),
        ];
    }
}
