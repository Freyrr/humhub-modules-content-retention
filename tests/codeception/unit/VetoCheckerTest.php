<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace contentRetention\unit;

use contentRetention\RetentionTestCase;
use humhub\modules\content\models\Content;
use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\services\ReferenceIndex;
use humhub\modules\contentRetention\services\VetoChecker;
use humhub\modules\space\models\Space;
use humhub\modules\topic\models\Topic;
use Yii;

/**
 * Each check that keeps a content out of the age rule.
 */
class VetoCheckerTest extends RetentionTestCase
{
    public function testFreeContentHasNoVeto(): void
    {
        $this->assertNull($this->checker()->veto($this->oldPost()->content));
    }

    public function testStructuralType(): void
    {
        $content = $this->oldPost()->content;
        $content->object_model = 'humhub\modules\wiki\models\WikiPage';

        $this->assertSame('Structural content type', $this->checker()->veto($content));
    }

    public function testTypeNotSelected(): void
    {
        $content = $this->oldPost()->content;
        $this->module()->settings->set('contentTypes', 'humhub\modules\some\models\Other');

        $this->assertSame('Content type not selected', $this->checker()->veto($content));
    }

    public function testGlobalContent(): void
    {
        $content = $this->oldPost()->content;
        $content->contentcontainer_id = null;

        $this->assertSame('No space', $this->checker()->veto($content));
    }

    public function testPinned(): void
    {
        $content = $this->oldPost()->content;
        $content->pinned = 1;

        $this->assertSame('Pinned', $this->checker()->veto($content));
    }

    public function testArchivedUnlessAllowed(): void
    {
        $content = $this->oldPost()->content;
        $content->archived = 1;

        $this->assertSame('Archived', $this->checker()->veto($content));

        $this->module()->settings->set('excludeArchived', 0);
        $this->assertNull($this->checker()->veto($content));
    }

    public function testRecordNotFound(): void
    {
        $content = $this->oldPost()->content;
        Content::updateAll(['object_id' => 999999], ['id' => $content->id]);
        $content = Content::findOne(['id' => $content->id]);

        $this->assertSame('Content record not found', $this->checker()->veto($content));
    }

    public function testNewActivitySinceTheContentWasListed(): void
    {
        $post = $this->oldPost();
        $this->comment($post, 'Written now');
        $this->makeOld($post->content);
        $content = Content::findOne(['id' => $post->content->id]);

        $this->assertSame('New activity', $this->checker()->veto($content, date('Y-m-d H:i:s', time() - 3600)));
        $this->assertNull($this->checker()->veto($content, date('Y-m-d H:i:s', time() + 3600)));
    }

    public function testReportedOpenOrClosed(): void
    {
        $this->requireTable('report_content');
        $content = $this->oldPost()->content;
        Yii::$app->db->createCommand()->insert('report_content', ['content_id' => $content->id])->execute();

        $this->assertSame('Reported', $this->checker()->veto($content));
    }

    public function testProtectedTopic(): void
    {
        $post = $this->oldPost();
        $space = Space::findOne(['id' => 2]);
        $keep = new Topic(['name' => 'Keep forever', 'contentcontainer_id' => $space->contentcontainer_id]);
        $this->assertTrue($keep->save());
        $other = new Topic(['name' => 'Ordinary', 'contentcontainer_id' => $space->contentcontainer_id]);
        $this->assertTrue($other->save());

        Topic::attach($post->content, [$other]);
        $this->module()->settings->set('protectedTopics', 'Keep forever, Archive');
        $this->assertNull($this->checker()->veto($post->content));

        Topic::attach($post->content, [$keep]);
        $this->assertSame('Protected topic', $this->checker()->veto($post->content));
    }

    public function testReferencedByFileGuid(): void
    {
        $post = $this->oldPost();
        $file = $this->attachFile($post, 'shared.txt');
        $this->createPost('See [the file](file-guid:' . $file->guid . ')');

        $this->assertSame('Referenced in post', $this->checker()->veto($post->content));
    }

    public function testReferencedByFileGuidOfOneOfItsComments(): void
    {
        $post = $this->oldPost();
        $comment = $this->comment($post, 'With a file');
        $file = $this->attachFile($comment, 'comment.txt');
        $this->makeOld($post->content);
        $this->createPost('Download: /file/file/download?guid=' . $file->guid);

        $this->assertSame('Referenced in post', $this->checker()->veto($post->content));
    }

    public function testReferencedInACommentOfAnotherContent(): void
    {
        $post = $this->oldPost();
        $other = $this->createPost('Another post');
        $this->comment($other, 'As said in ' . $post->content->getUrl());

        $this->assertSame('Referenced in comment', $this->checker()->veto($post->content));
    }

    /** @dataProvider commentLinks */
    public function testReferencedByALinkToOneOfItsComments(string $link): void
    {
        $post = $this->oldPost('With an answer');
        $free = $this->oldPost('Free');
        $comment = $this->comment($post, 'The answer');
        $this->comment($free, 'Not linked');
        // Its own comments do not count.
        $text = strtr($link, ['{comment}' => $comment->id, '{content}' => $post->content->id]);
        $this->comment($post, $text);
        $this->assertNull($this->checker()->veto($post->content));

        $this->createPost($text);

        $this->assertSame('Referenced in post', $this->checker()->veto($post->content));
        $this->assertNull($this->checker()->veto($free->content));
    }

    public static function commentLinks(): array
    {
        return [
            'permalink' => ['See [this](https://example.com/comment/perma?id={comment}).'],
            'no pretty URL' => ['See https://example.com/index.php?r=comment%2Fperma&id={comment}'],
            'JSON' => ['{"text":"https:\/\/example.com\/comment\/perma?id={comment}"}'],
            'copied from the browser' => ['See https://example.com/s/team/?contentId={content}&commentId={comment}'],
        ];
    }

    public function testReferencedInAPrivateMessage(): void
    {
        $this->requireTable('message_entry');
        $linked = $this->oldPost('Linked');
        $withFile = $this->oldPost('With a file');
        $file = $this->attachFile($withFile, 'sent.txt');
        $free = $this->oldPost('Free');
        foreach (['See ' . $linked->content->getUrl(), 'See [the file](file-guid:' . $file->guid . ')'] as $text) {
            Yii::$app->db->createCommand()->insert('message_entry', ['content' => $text])->execute();
        }

        $this->assertSame('Referenced in message_entry', $this->checker()->veto($linked->content));
        $this->assertSame('Referenced in message_entry', $this->checker()->veto($withFile->content));
        $this->assertNull($this->checker()->veto($free->content));
    }

    public function testReferencedInACustomPageMadeFromATemplate(): void
    {
        $this->requireTable('custom_pages_template_element_content');
        $linked = $this->oldPost('Linked');
        $withFile = $this->oldPost('With a file');
        $file = $this->attachFile($withFile, 'shown.txt');
        foreach (['<a href="' . $linked->content->getUrl() . '">', 'file-guid:' . $file->guid] as $text) {
            // Stored by the module as JSON, with escaped slashes.
            Yii::$app->db->createCommand()
                ->insert('custom_pages_template_element_content', ['dyn_attributes' => new \yii\db\Expression(':json', [':json' => json_encode(['content' => $text])])])
                ->execute();
        }

        $this->assertSame('Referenced in custom_pages_template_element_content', $this->checker()->veto($linked->content));
        $this->assertSame('Referenced in custom_pages_template_element_content', $this->checker()->veto($withFile->content));
    }

    public function testUsedAsGalleryCover(): void
    {
        $this->requireTable('gallery_gallery');
        $post = $this->oldPost();
        $file = $this->attachFile($post, 'cover.jpg');
        Yii::$app->db->createCommand()->insert('gallery_gallery', ['thumb_file_id' => $file->id])->execute();

        $this->assertSame('Referenced in gallery_gallery', $this->checker()->veto($post->content));
    }

    public function testMissingReferenceTablesAreSkipped(): void
    {
        $post = $this->oldPost();
        $module = $this->module();
        $columns = $module->referenceColumns;
        try {
            $module->referenceColumns = ['no_such_table' => 'message', 'post' => 'no_such_column'] + $columns;

            $this->assertNull($this->checker()->veto($post->content));
        } finally {
            $module->referenceColumns = $columns;
        }
    }

    public function testFilesOfTheContentAndOfItsComments(): void
    {
        $post = $this->oldPost();
        $own = $this->attachFile($post, 'own.txt');
        $comment = $this->comment($post, 'With a file');
        $ofComment = $this->attachFile($comment, 'comment.txt');
        $unrelated = $this->attachFile($this->createPost('Unrelated'), 'other.txt');

        $ids = array_map('intval', array_column($this->checker()->files($post->content, $post), 'id'));
        sort($ids);

        $this->assertSame([(int)$own->id, (int)$ofComment->id], $ids);
        $this->assertNotContains((int)$unrelated->id, $ids);
    }

    public function testCheckTurnsAnErrorIntoAReasonToKeep(): void
    {
        $failing = new class ($this->module()) extends VetoChecker {
            public function veto(Content $content, ?string $since = null): ?string
            {
                throw new \RuntimeException('Broken');
            }
        };

        $this->assertSame(VetoChecker::CHECK_FAILED . 'Broken', $failing->check($this->oldPost()->content));
    }

    private function checker(): VetoChecker
    {
        return new VetoChecker($this->module());
    }

    private function requireTable(string $table): void
    {
        if (!$this->tableExists($table)) {
            $this->markTestSkipped("Table $table not found: run the tests with tests/bin/run-humhub-tests.sh.");
        }
    }

    public function testReasonsAreShownInTheLanguageOfTheReader(): void
    {
        $language = Yii::$app->language;
        Yii::$app->language = 'it';
        try {
            $this->assertSame('Argomento protetto', VetoChecker::label('Protected topic'));
            $this->assertSame('Citato in un commento', VetoChecker::label('Referenced in comment'));
            $this->assertSame('Citato in un messaggio', VetoChecker::label('Referenced in message_entry'));
            $this->assertSame('Copertina di una galleria', VetoChecker::label('Referenced in gallery_gallery'));
            $this->assertSame('Citato in other_table', VetoChecker::label('Referenced in other_table'));
            $this->assertSame('Controllo fallito: timeout', VetoChecker::label(VetoChecker::CHECK_FAILED . 'timeout'));
            $this->assertSame('Something else', VetoChecker::label('Something else'));
            $this->assertSame('', VetoChecker::label(null));
        } finally {
            Yii::$app->language = $language;
        }
    }

    /**
     * Every fixed note and reason the module writes to the log is shown
     * translated: read from the source, so that a new one cannot be missed.
     */
    public function testEveryStoredNoteIsTranslated(): void
    {
        $dir = dirname(__DIR__, 3) . '/services/';
        preg_match_all("/(?:finish|fail|release)\\(\\\$item,\\s*(?:RetentionItem::\\w+,\\s*)?'([^']+)'\\)/", file_get_contents($dir . 'RetentionService.php'), $notes);
        // Reasons are sentences: "Pinned", not table names such as gallery_gallery.
        preg_match_all("/^\\s+return '([A-Z][^']*)';\\r?$/m", file_get_contents($dir . 'VetoChecker.php'), $reasons);
        $texts = array_unique(array_merge($notes[1], $reasons[1], ['Module disabled in the space']));
        $this->assertContains('Deleted in the meantime', $texts);
        $this->assertContains('Keeping withdrawn', $texts);
        $this->assertContains('Pinned', $texts);

        $language = Yii::$app->language;
        Yii::$app->language = 'it';
        try {
            foreach ($texts as $text) {
                $this->assertNotSame($text, VetoChecker::label($text), "Not translated: $text");
            }
        } finally {
            Yii::$app->language = $language;
        }
    }

    /**
     * The page of a record is recognised by its route and its whole id, in
     * every form its link can have.
     *
     * @dataProvider pageLinks
     */
    public function testPageKey(string $url, ?string $key): void
    {
        $this->assertSame($key, ReferenceIndex::pageKey($url));
    }

    public static function pageLinks(): array
    {
        $key = 'post/post/view#15';

        return [
            'pretty' => ['https://example.com/s/team/post/post/view?id=15', $key],
            'other space, more parameters' => ['/s/other/post/post/view?x=1&id=15&cguid=abc', $key],
            'not pretty' => ['https://example.com/index.php?r=post%2Fpost%2Fview&id=15', $key],
            'not pretty, HTML' => ['/index.php?r=post%2Fpost%2Fview&amp;cguid=a-b&amp;id=15', $key],
            'JSON' => ['https:\/\/example.com\/s\/team\/post\/post\/view?id=15', $key],
            'a parameter that ends with id' => ['/s/team/post/post/view?pid=7&id=15', $key],
            'only a parameter that ends with id' => ['/s/team/post/post/view?pid=15', null],
            'longer id' => ['/s/team/post/post/view?id=150', 'post/post/view#150'],
            'a hash in the route' => ['/app#/s/team/post/post/view?id=15', $key],
            'no id' => ['/s/team/wiki/page', null],
        ];
    }

    /**
     * A link to content 1599 does not keep content 15: the oldest content
     * has the shortest ids.
     */
    public function testALinkToALongerIdIsNoReference(): void
    {
        $post = $this->oldPost();
        $id = $post->content->id;
        $comment = $this->comment($post, 'An answer');
        $this->makeOld($post->content);
        $this->createPost("See /content/perma?id={$id}99, /s/team/?contentId={$id}99, /comment/perma?id={$comment->id}99 and "
            . str_replace('id=' . $post->id, 'id=' . $post->id . '99', $post->content->getUrl()));
        // A comment with the same number as the content is not the content.
        $this->createPost("See https://example.com/comment/perma?id=$id");
        $sameNumber = \humhub\modules\comment\models\Comment::findOne(['id' => $id]);

        $expected = $sameNumber !== null && (int)$sameNumber->content_id === (int)$id ? 'Referenced in post' : null;
        $this->assertSame($expected, $this->checker()->veto($post->content));

        $this->createPost("Among others,/content/perma?id=$id.");
        $this->assertSame('Referenced in post', $this->checker()->veto($post->content));
    }

    /** The texts are read once; before a deletion, those written since too. */
    public function testLinksWrittenDuringTheRunAreFoundBeforeTheDeletion(): void
    {
        $post = $this->oldPost();
        $other = $this->oldPost('Other');
        $file = $this->attachFile($other, 'later.txt');
        $this->makeOld($other->content);
        $since = date('Y-m-d H:i:s', time() + 3600);
        $checker = $this->checker();
        $this->assertNull($checker->veto($post->content, $since));
        $this->assertNull($checker->veto($other->content, $since));

        $text = $this->createPost('See https://example.com/content/perma?id=' . $post->content->id);
        $this->comment($text, 'and file-guid:' . $file->guid);

        $this->assertSame('Referenced in post', $checker->veto($post->content, $since));
        $this->assertSame('Referenced in comment', $checker->veto($other->content, $since));
    }

    /** An old text that gets the link by an edit, right before the deletion. */
    public function testLinksAddedByAnEditAreFoundBeforeTheDeletion(): void
    {
        $post = $this->oldPost();
        $old = $this->oldPost('Text without links');
        $comment = $this->comment($old, 'Comment without links');
        $second = $this->oldPost('Second');
        $since = date('Y-m-d H:i:s', time() + 3600);
        $checker = $this->checker();
        $this->module()->editedTextsSeconds = 2;
        $this->assertNull($checker->veto($post->content, $since));
        $this->assertNull($checker->veto($second->content, $since));

        $old = \humhub\modules\post\models\Post::findOne(['id' => $old->id]);
        $old->message = 'Now see https://example.com/content/perma?id=' . $post->content->id;
        $this->assertTrue($old->save());
        $comment = \humhub\modules\comment\models\Comment::findOne(['id' => $comment->id]);
        $comment->message = 'Now see https://example.com/content/perma?id=' . $second->content->id;
        $this->assertTrue($comment->save());

        try {
            // Not for each deletion, but again after the interval.
            sleep(3);
            $this->assertSame('Referenced in post', $checker->veto($post->content, $since));
            $this->assertSame('Referenced in comment', $checker->veto($second->content, $since));

            // New texts are read each time, whatever the interval.
            $this->module()->editedTextsSeconds = 3600;
            $third = $this->oldPost('Third');
            $this->assertNull($checker->veto($third->content, $since));
            $this->createPost('See https://example.com/content/perma?id=' . $third->content->id);
            $this->assertSame('Referenced in post', $checker->veto($third->content, $since));
        } finally {
            $this->module()->editedTextsSeconds = 10;
        }
    }

    /** Links written one after the other without a space. */
    public function testEveryLinkOfAListIsFound(): void
    {
        foreach ([',', ';', '|', '\\n', '&quot;,&quot;', '`'] as $separator) {
            $post = $this->oldPost();
            $this->createPost('/content/perma?id=999999' . $separator . '/content/perma?id=' . $post->content->id . $separator . '/x');
            $this->assertSame('Referenced in post', $this->checker()->veto($post->content), $separator);
        }
    }

    /** Long texts are read a few at a time: PHP has 128 MB by default. */
    public function testLongTextsDoNotFillTheMemory(): void
    {
        $post = $this->oldPost();
        $other = $this->createPost('Other');
        $row = [str_repeat('Long text. ', 5800), $other->content->id, self::OLD, self::OLD];
        for ($i = 0; $i < 12; $i++) {
            Yii::$app->db->createCommand()->batchInsert('comment', ['message', 'content_id', 'created_at', 'updated_at'], array_fill(0, 50, $row))->execute();
        }
        unset($row);
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $this->assertNull($this->checker()->veto($post->content));
        $this->assertLessThan(25, (memory_get_peak_usage() - $before) / 1048576);
    }

    /** A query that fails once does not keep every content of the run. */
    public function testATransientErrorIsTriedAgain(): void
    {
        $failures = 1;
        $index = new ReferenceIndex($this->module(), function () use (&$failures): bool {
            if ($failures-- > 0) {
                throw new \RuntimeException('Connection lost');
            }

            return false;
        });
        $this->assertNull($index->find(1, null, [], []));

        // One that stays is thrown, and not tried for each content.
        $calls = 0;
        $index = new ReferenceIndex($this->module(), function () use (&$calls): bool {
            $calls++;
            throw new \RuntimeException('Broken');
        });
        for ($i = 0; $i < 3; $i++) {
            try {
                $index->find(1, null, [], []);
                $this->fail('No error');
            } catch (\RuntimeException $e) {
                $this->assertSame('Broken', $e->getMessage());
            }
        }
        $this->assertSame(2, $calls);
    }

    /** Its own text, its own comments and many of both do not count; one more does. */
    public function testOwnTextsNeverCount(): void
    {
        $post = $this->oldPost();
        $link = 'https://example.com/content/perma?id=' . $post->content->id;
        Yii::$app->db->createCommand()->update('post', ['message' => "$link $link"], ['id' => $post->id])->execute();
        foreach (['a', 'b', 'c', 'd'] as $text) {
            $this->comment($post, "$text $link");
        }
        $this->makeOld($post->content);
        $this->assertNull($this->checker()->veto($post->content));

        $this->comment($this->createPost('Another'), $link);
        $this->assertSame('Referenced in comment', $this->checker()->veto($post->content));
    }

    /** A file whose GUID has another form (imported) is still searched. */
    public function testFileWithAnUnusualGuid(): void
    {
        $post = $this->oldPost();
        $file = $this->attachFile($post, 'imported.txt');
        \humhub\modules\file\models\File::updateAll(['guid' => 'imported_file_77'], ['id' => $file->id]);
        $this->assertNull($this->checker()->veto($post->content));

        $this->createPost('See file-guid:imported_file_77');
        $this->assertSame('Referenced in post', $this->checker()->veto($post->content));
    }

    /** More texts than are read at a time. */
    public function testEveryTextIsRead(): void
    {
        $post = $this->oldPost();
        $other = $this->createPost('Other');
        $row = ['Text', $other->content->id, self::OLD, self::OLD];
        $rows = array_fill(0, 1100, $row);
        $rows[1050][0] = 'https://example.com/content/perma?id=' . $post->content->id;
        Yii::$app->db->createCommand()->batchInsert('comment', ['message', 'content_id', 'created_at', 'updated_at'], $rows)->execute();

        $this->assertSame('Referenced in comment', $this->checker()->veto($post->content));
    }

    /**
     * Pages made from a template store their text as JSON, with "\/" for "/".
     */
    public function testPageUrlIsFoundInJson(): void
    {
        $this->requireTable('custom_pages_template_element_content');
        $post = $this->oldPost();
        $record = new class (['id' => $post->id]) extends \humhub\modules\post\models\Post {
            public function getUrl($scheme = false)
            {
                return 'https://example.com/s/team/post/post/view?id=' . $this->id;
            }
        };
        $this->assertNull($this->checker()->findReference($post->content, $record));

        $json = json_encode(['content' => '<a href="' . $record->getUrl() . '">']);
        $this->assertStringContainsString('\/post\/view', $json);
        Yii::$app->db->createCommand()
            ->insert('custom_pages_template_element_content', ['dyn_attributes' => new \yii\db\Expression(':json', [':json' => $json])])
            ->execute();

        $this->assertSame('custom_pages_template_element_content', $this->checker()->findReference($post->content, $record));
    }

    /**
     * The label of a content in the lists and the preview: an error in its
     * record gives "Type #id" instead of breaking the page.
     */
    public function testContentLabelSurvivesABrokenRecord(): void
    {
        $content = $this->oldPost()->content;
        $this->assertStringEndsWith(': Old post', \humhub\modules\contentRetention\services\ContentLabel::text($content));
        $this->assertNotNull(\humhub\modules\contentRetention\services\ContentLabel::where($content));

        // A content of a module that is gone.
        $content = Content::findOne(['id' => $content->id]);
        $content->object_model = 'humhub\\modules\\missing\\models\\Gone';
        $this->assertSame('Gone #' . $content->object_id, \humhub\modules\contentRetention\services\ContentLabel::text($content));

        $this->assertSame('Y #5', \humhub\modules\contentRetention\services\ContentLabel::text(null, 'x\\Y', 5));
    }
}
