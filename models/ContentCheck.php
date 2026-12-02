<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\models;

use humhub\components\ActiveRecord;
use humhub\modules\contentRetention\services\VetoChecker;
use Yii;

/**
 * A content kept by a check of the age rule, and when to check it again.
 *
 * The selection skips it until next_check_at, so that every run reaches new
 * content instead of checking the same protected content again, and the
 * costly searches for references run about once a month per content.
 *
 * Reasons to keep a content are stored, and checks that failed with an
 * error too (with a shorter, growing wait): at worst a content stays a little
 * longer, and content whose checks keep failing does not take, run after run,
 * the places of the other candidates. The checks always run again, without
 * this table, before a content is handed to HumHub.
 *
 * @property int $content_id
 * @property string $veto
 * @property string $checked_at
 * @property string $next_check_at
 */
class ContentCheck extends ActiveRecord
{
    /**
     * @inheritdoc
     */
    public static function tableName()
    {
        return 'content_retention_check';
    }

    /**
     * Records that the content is kept for $veto, until a date between
     * $days and 1.25 × $days from now, so that content checked on the same
     * day is not checked again all on the same day.
     */
    public static function remember(int $contentId, string $veto, int $days): void
    {
        $now = time();
        $next = $now + $days * 86400 + random_int(0, max(0, (int)($days * 86400 / 4)));
        Yii::$app->db->createCommand()->upsert(static::tableName(), [
            'content_id' => $contentId,
            'veto' => mb_substr($veto, 0, 255),
            'checked_at' => date('Y-m-d H:i:s', $now),
            'next_check_at' => date('Y-m-d H:i:s', $next),
        ])->execute();
    }

    /**
     * Records that the checks of the content failed with an error. It is
     * checked again after 1 day, then 2, 4… days while the error comes back,
     * at most $maxDays days apart.
     */
    public static function rememberError(int $contentId, string $error, int $maxDays): void
    {
        $previous = static::findOne(['content_id' => $contentId]);
        $days = 1;
        if ($previous !== null && str_starts_with((string)$previous->veto, VetoChecker::CHECK_FAILED)) {
            $last = (int)round((strtotime($previous->next_check_at) - strtotime($previous->checked_at)) / 86400);
            $days = min(max(1, $maxDays), max(1, $last) * 2);
        }
        $now = time();
        Yii::$app->db->createCommand()->upsert(static::tableName(), [
            'content_id' => $contentId,
            'veto' => mb_substr(VetoChecker::CHECK_FAILED . $error, 0, 255),
            'checked_at' => date('Y-m-d H:i:s', $now),
            'next_check_at' => date('Y-m-d H:i:s', $now + $days * 86400),
        ])->execute();
    }

    public static function forget(int $contentId): void
    {
        static::deleteAll(['content_id' => $contentId]);
    }
}
