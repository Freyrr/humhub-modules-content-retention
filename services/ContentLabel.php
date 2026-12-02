<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\services;

use humhub\modules\content\models\Content;
use Throwable;
use Yii;

/**
 * The text shown for a content in the Trash tab and in the preview. A
 * content whose module is broken or gone still gets a line: an error in one
 * record must not take down the whole page.
 */
class ContentLabel
{
    /**
     * "Post: first words of the text", or "Class #id" when the record cannot
     * be loaded or described.
     */
    public static function text(?Content $content, string $objectModel = '', int $objectId = 0): string
    {
        $fallback = ($content->object_model ?? $objectModel) . ' #' . ($content->object_id ?? $objectId);
        if ($content === null) {
            return $fallback;
        }
        try {
            $record = $content->getPolymorphicRelation();
            if ($record === null) {
                return $fallback;
            }

            return $record->getContentName() . ': ' . mb_strimwidth(strip_tags((string)$record->getContentDescription()), 0, 80, '…');
        } catch (Throwable $e) {
            Yii::warning($e, 'content-retention');

            return $fallback;
        }
    }

    /**
     * The name of the space or profile of the content, or null.
     */
    public static function where(?Content $content): ?string
    {
        try {
            return $content?->container?->getDisplayName();
        } catch (Throwable $e) {
            Yii::warning($e, 'content-retention');

            return null;
        }
    }

    /**
     * The URL of the content, or null.
     */
    public static function url(?Content $content): ?string
    {
        try {
            return $content?->getUrl();
        } catch (Throwable $e) {
            Yii::warning($e, 'content-retention');

            return null;
        }
    }
}
