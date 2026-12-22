<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\services;

use humhub\modules\comment\models\Comment;
use humhub\modules\like\models\Like;
use humhub\modules\content\components\ContentActiveRecord;
use humhub\modules\content\models\Content;
use humhub\modules\contentRetention\Module;
use humhub\modules\file\models\File;
use humhub\modules\topic\models\Topic;
use Yii;
use yii\db\Query;

/**
 * The checks that keep a content out of the rule.
 *
 * They run when a content is listed and again right before it is deleted,
 * because things change during the notice period. Every check is
 * conservative: when in doubt, the content is kept. A check that fails with
 * an error also keeps the content.
 */
class VetoChecker
{
    private Module $module;

    /** @var array<string, bool> table => exists */
    private array $tables = [];

    public function __construct(Module $module)
    {
        $this->module = $module;
    }

    /**
     * Returns why the content must be kept, or null when the age rule may
     * handle it.
     *
     * @param string|null $since only at deletion time: the content is kept
     *        when it was edited, commented or liked after this date
     */
    public function check(Content $content, ?string $since = null): ?string
    {
        try {
            return $this->veto($content, $since);
        } catch (\Throwable $e) {
            Yii::error($e, 'content-retention');

            return self::CHECK_FAILED . mb_substr($e->getMessage(), 0, 200);
        }
    }

    /**
     * The reasons and notes are stored in English, so that they do not
     * depend on the language of the run (cron job or console). This turns
     * one into the language of the reader.
     */
    public static function label(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }
        $fixed = [
            'Structural content type' => Yii::t('ContentRetentionModule.base', 'Structural content type'),
            'Content type not selected' => Yii::t('ContentRetentionModule.base', 'Content type not selected'),
            'No space' => Yii::t('ContentRetentionModule.base', 'Not in a space'),
            'Pinned' => Yii::t('ContentRetentionModule.base', 'Pinned'),
            'Archived' => Yii::t('ContentRetentionModule.base', 'Archived'),
            'Content record not found' => Yii::t('ContentRetentionModule.base', 'Content record not found'),
            'New activity' => Yii::t('ContentRetentionModule.base', 'Edited, commented or liked while listed'),
            'Reported' => Yii::t('ContentRetentionModule.base', 'Reported'),
            'Protected topic' => Yii::t('ContentRetentionModule.base', 'Protected topic'),
            'No longer matches the rule' => Yii::t('ContentRetentionModule.base', 'No longer matches the rule'),
            'Deleted in the meantime' => Yii::t('ContentRetentionModule.base', 'Deleted in the meantime'),
            'Not published any more' => Yii::t('ContentRetentionModule.base', 'Not published any more'),
            'Moved to another space' => Yii::t('ContentRetentionModule.base', 'Moved to another space'),
            'Module disabled in the space' => Yii::t('ContentRetentionModule.base', 'Module disabled in the space'),
            'Keeping withdrawn' => Yii::t('ContentRetentionModule.base', 'Keeping withdrawn'),
            'Could not be deleted' => Yii::t('ContentRetentionModule.base', 'Could not be deleted'),
        ];
        if (isset($fixed[$text])) {
            return $fixed[$text];
        }
        if (preg_match('/^Referenced in (.+)$/s', $text, $m)) {
            // The place is the table where the reference was found.
            $places = [
                'post' => Yii::t('ContentRetentionModule.base', 'Referenced in a post'),
                'comment' => Yii::t('ContentRetentionModule.base', 'Referenced in a comment'),
                'wiki_page_revision' => Yii::t('ContentRetentionModule.base', 'Referenced in a wiki page'),
                'message_entry' => Yii::t('ContentRetentionModule.base', 'Referenced in a message'),
                'custom_pages_page' => Yii::t('ContentRetentionModule.base', 'Referenced in a custom page'),
                'custom_pages_template_element_content' => Yii::t('ContentRetentionModule.base', 'Referenced in a custom page'),
                'gallery_gallery' => Yii::t('ContentRetentionModule.base', 'Cover of a gallery'),
            ];

            return $places[$m[1]] ?? Yii::t('ContentRetentionModule.base', 'Referenced in {place}', ['place' => $m[1]]);
        }
        if (str_starts_with($text, self::CHECK_FAILED)) {
            return Yii::t('ContentRetentionModule.base', 'Check failed: {error}', ['error' => substr($text, strlen(self::CHECK_FAILED))]);
        }

        return $text;
    }

    /** Prefix of the reason returned by check() when a check failed with an error. */
    public const CHECK_FAILED = 'Check failed: ';

    /**
     * Like check(), but an error is thrown instead of being turned into a
     * reason, so that the caller can tell a real reason to keep the content
     * from a check that could not be done.
     *
     * @throws \Throwable when a check fails
     */
    public function veto(Content $content, ?string $since = null): ?string
    {
        if (in_array($content->object_model, $this->module->structuralContentTypes, true)) {
            return 'Structural content type';
        }
        if (!in_array($content->object_model, $this->module->getContentTypes(), true)) {
            return 'Content type not selected';
        }
        if (empty($content->contentcontainer_id)) {
            return 'No space';
        }
        if ((bool)$content->pinned) {
            return 'Pinned';
        }
        if ($this->module->getExcludeArchived() && (bool)$content->archived) {
            return 'Archived';
        }
        $record = $content->getPolymorphicRelation();
        if (!$record instanceof ContentActiveRecord) {
            // The module that owns the content is disabled or the record is
            // damaged: HumHub could not delete it properly.
            return 'Content record not found';
        }
        if ($since !== null && $this->hasActivitySince($content, $since)) {
            return 'New activity';
        }
        if ($this->isReported($content)) {
            return 'Reported';
        }
        if ($this->hasProtectedTopic($content)) {
            return 'Protected topic';
        }
        $reference = $this->findReference($content, $record);
        if ($reference !== null) {
            return 'Referenced in ' . $reference;
        }

        return null;
    }

    /**
     * An edit, a comment or a like (of the content or of one of its
     * comments) since the content was listed: someone still uses it.
     */
    private function hasActivitySince(Content $content, string $since): bool
    {
        if (($content->updated_at !== null && $content->updated_at > $since)
            || ($content->stream_sort_date !== null && $content->stream_sort_date > $since)) {
            return true;
        }

        return Comment::find()
                ->where(['content_id' => $content->id])
                ->andWhere(['OR', ['>=', 'created_at', $since], ['>=', 'updated_at', $since]])
                ->exists()
            || Like::find()
                ->where(['content_id' => $content->id])
                ->andWhere(['>=', 'created_at', $since])
                ->exists();
    }

    /**
     * Any report, open or not, keeps the content: the moderators may still
     * need it, and the report itself would be deleted with it.
     */
    private function isReported(Content $content): bool
    {
        if (!$this->tableExists('report_content')) {
            return false;
        }

        return (new Query())->from('report_content')->where(['content_id' => $content->id])->exists();
    }

    private function hasProtectedTopic(Content $content): bool
    {
        $topics = $this->module->getProtectedTopics();
        if ($topics === []) {
            return false;
        }

        return (new Query())
            ->from('content_tag_relation r')
            ->innerJoin('content_tag t', 't.id = r.tag_id')
            ->where(['r.content_id' => $content->id, 't.module_id' => (new Topic())->moduleId])
            ->andWhere(['t.name' => $topics])
            ->exists();
    }

    /**
     * Looks for links to the content (its permalink) or to its files (their
     * GUID, as used by the rich text "file-guid:" links and the download
     * URLs) in the text of other records, and for galleries that use one of
     * its files as cover. A text match is enough: a false match keeps the
     * content, which is the safe side.
     *
     * @return string|null where the reference was found
     */
    public function findReference(Content $content, ContentActiveRecord $record): ?string
    {
        $files = $this->files($content, $record);
        // Permalinks with pretty URLs (/content/perma?id=5) and without
        // (index.php?r=content%2Fperma&id=5).
        // The link to a comment opens the space with contentId=5&commentId=7:
        // what users then copy from the browser.
        $patterns = ['perma?id=' . $content->id, 'perma&id=' . $content->id, 'contentId=' . $content->id];
        $pagePattern = $this->pageUrlPattern($record);
        if ($pagePattern !== null) {
            $patterns[] = $pagePattern;
            if (str_contains($pagePattern, '/')) {
                // As written in a JSON column (pages made from a template).
                $patterns[] = str_replace('/', '\\/', $pagePattern);
            }
        }
        foreach ($files as $file) {
            $patterns[] = (string)$file['guid'];
        }

        $hasComments = Comment::find()->where(['content_id' => $content->id])->exists();

        foreach ($this->module->referenceColumns as $table => $column) {
            if (!$this->tableExists($table, $column)) {
                continue;
            }
            $condition = ['OR'];
            foreach ($patterns as $pattern) {
                $condition[] = ['like', $column, $pattern];
            }
            // The content itself and its own comments do not count.
            $others = [];
            if ($table === 'comment') {
                $others = ['<>', 'content_id', $content->id];
            } elseif ($table === $record::tableName()) {
                $others = ['<>', 'id', $record->getPrimaryKey()];
            }
            if ((new Query())->from($table)->where($condition)->andWhere($others)->exists()
                || ($hasComments && $this->hasLinkToComment($content, $table, $column, $others))) {
                return $table;
            }
        }

        if ($files !== [] && $this->tableExists('gallery_gallery', 'thumb_file_id')) {
            $used = (new Query())->from('gallery_gallery')
                ->where(['thumb_file_id' => array_column($files, 'id')])
                ->exists();
            if ($used) {
                return 'gallery_gallery';
            }
        }

        return null;
    }

    /**
     * Looks for permalinks to the comments of the content
     * (/comment/perma?id=7, or index.php?r=comment%2Fperma&id=7 without
     * pretty URLs). The texts with such links are few: their ids are read
     * here, rather than searching the text once for each comment.
     *
     * @param array $others condition that leaves out the content itself
     */
    private function hasLinkToComment(Content $content, string $table, string $column, array $others): bool
    {
        $texts = (new Query())->select([$column])->from($table)
            ->where(['OR',
                ['like', $column, 'comment/perma'],
                ['like', $column, 'comment\\/perma'],
                ['like', $column, 'comment%2Fperma'],
            ])
            ->andWhere($others);
        foreach ($texts->batch(200) as $rows) {
            preg_match_all('~comment(?:\\\\?/|%2F)perma(?:\?|&|&amp;)id=(\d+)~i', implode("\n", array_column($rows, $column)), $matches);
            if ($matches[1] !== [] && Comment::find()
                ->where(['content_id' => $content->id, 'id' => array_unique($matches[1])])
                ->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The link users copy from the browser is the URL of the page of the
     * record (/s/my-space/post/post/view?id=15, or
     * index.php?r=post%2Fpost%2Fview&id=15&cguid=... without pretty URLs),
     * not the permalink. Returns the part of that URL that ends with the id
     * and starts up to 30 characters before it: it holds the route and the
     * id, and does not depend on the host, the script name or the
     * parameters that follow.
     */
    private function pageUrlPattern(ContentActiveRecord $record): ?string
    {
        try {
            $url = (string)$record->getUrl();
        } catch (\Throwable) {
            return null;
        }
        $parts = parse_url($url);
        $relative = ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        // The parameter id itself: ?id=15 or &id=15, followed by & or the
        // end, not pid=15 or id=150.
        $needle = 'id=' . $record->getPrimaryKey();
        if (!preg_match('/[?&]' . preg_quote($needle, '/') . '(?=&|$)/', $relative, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $pos = $match[0][1] + 1;
        $start = max(0, $pos - 30);

        return substr($relative, $start, $pos - $start + strlen($needle));
    }

    /**
     * Files of the content and of its comments.
     *
     * @return array<int, array{id: int, guid: string, size: int}>
     */
    public function files(Content $content, ContentActiveRecord $record): array
    {
        // The comments in a subquery: a content with thousands of comments
        // does not build a list of ids in PHP.
        $comments = Comment::find()->select('id')->where(['content_id' => $content->id]);
        $condition = [
            'OR',
            ['object_model' => get_class($record), 'object_id' => $record->getPrimaryKey()],
            ['AND', ['object_model' => Comment::class], ['IN', 'object_id', $comments]],
        ];

        return (new Query())
            ->select(['id', 'guid', 'size'])
            ->from(File::tableName())
            ->where($condition)
            ->all();
    }

    private function tableExists(string $table, ?string $column = null): bool
    {
        $key = $table . '.' . $column;
        if (!isset($this->tables[$key])) {
            $schema = Yii::$app->db->getTableSchema($table, true);
            $this->tables[$key] = $schema !== null && ($column === null || $schema->getColumn($column) !== null);
        }

        return $this->tables[$key];
    }
}
