<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\services;

use humhub\modules\content\components\ContentActiveRecord;
use humhub\modules\content\models\Content;
use humhub\modules\content\widgets\richtext\RichText;
use humhub\modules\space\models\Space;
use Throwable;
use Yii;

/**
 * The text shown for a content in the lists of the module. A content whose
 * module is broken or gone still gets a line: an error in one record must
 * not take down the whole page.
 *
 * The text and the link of a content are shown only to users who may see it
 * in HumHub: a system administrator is not a reader of every private space.
 */
class ContentLabel
{
    /**
     * "Post: first words of the text" as plain text, "Post #id" when the
     * record cannot be described, or "Post #id (text hidden…)" when the
     * current user may not read the content.
     */
    public static function text(?Content $content, string $objectModel = '', int $objectId = 0): string
    {
        $model = $content->object_model ?? $objectModel;
        $fallback = self::typeName($model) . ' #' . ($content->object_id ?? $objectId);
        if ($content === null) {
            return $fallback;
        }
        try {
            $record = $content->getPolymorphicRelation();
            if ($record === null) {
                return $fallback;
            }
            if (!self::canRead($content)) {
                return self::typeName($model) . ' #' . $content->object_id . ' ('
                    . Yii::t('ContentRetentionModule.base', 'text hidden: you do not have access to this content') . ')';
            }
            // Mentions, links and formatting of the rich text as plain text.
            $text = RichText::convert((string)$record->getContentDescription(), RichText::FORMAT_PLAINTEXT);
            $text = trim(preg_replace('/\s+/u', ' ', strip_tags($text)));

            return self::typeName($model) . ': ' . mb_strimwidth($text, 0, 80, '…');
        } catch (Throwable $e) {
            Yii::warning($e, 'content-retention');

            return $fallback;
        }
    }

    /**
     * The readable name of a content type ("Post"), also when there is no
     * content of that type yet; the short class name when its module is
     * gone.
     */
    public static function typeName(string $class): string
    {
        try {
            if (class_exists($class) && is_subclass_of($class, ContentActiveRecord::class)) {
                $name = (new $class())->getContentName();
                if (is_string($name) && $name !== '') {
                    // "post" in English: the first letter upper case.
                    return mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
                }
            }
        } catch (Throwable) {
        }
        $short = substr(strrchr('\\' . $class, '\\'), 1);

        return $short !== '' ? $short : $class;
    }

    /**
     * Whether the current user may read the content, by the rules of HumHub.
     * When in doubt the answer is no.
     */
    public static function canRead(Content $content): bool
    {
        try {
            if (!Yii::$app->has('user') || Yii::$app->user->isGuest) {
                return false;
            }
            $container = $content->container;
            if ($container === null) {
                // Its space is gone: HumHub would show it to every user.
                return false;
            }
            $user = Yii::$app->user->identity;
            // Public content of a space that became private keeps its
            // visibility: canView() alone would let everybody read it.
            if ($container instanceof Space
                && (int)$container->visibility === Space::VISIBILITY_NONE
                && (int)$content->created_by !== (int)$user->id
                && !$container->canAccessPrivateContent($user)
                && !$user->canManageAllContent()) {
                return false;
            }

            return $content->canView($user);
        } catch (Throwable $e) {
            Yii::warning($e, 'content-retention');

            return false;
        }
    }

    /**
     * The name of the space of the content, or null.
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
     * The URL of the content, or null when there is none or the current user
     * could not open it.
     */
    public static function url(?Content $content): ?string
    {
        try {
            return $content !== null && self::canRead($content) ? $content->getUrl() : null;
        } catch (Throwable $e) {
            Yii::warning($e, 'content-retention');

            return null;
        }
    }
}
