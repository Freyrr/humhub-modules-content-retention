<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace contentRetention;

use humhub\components\ActiveRecord;
use humhub\modules\comment\models\Comment;
use humhub\modules\content\models\Content;
use humhub\modules\contentRetention\models\ContentCheck;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\models\RetentionRun;
use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\services\RetentionService;
use humhub\modules\file\models\File;
use humhub\modules\file\models\FileContent;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use tests\codeception\_support\HumHubDbTestCase;
use Yii;

/**
 * Base of the unit tests: settings of the module for the age rule (quarantine
 * only, all spaces, 365 days, no trash), empty module tables, and helpers to
 * create old posts, comments and files.
 */
abstract class RetentionTestCase extends HumHubDbTestCase
{
    protected const OLD = '2020-01-01 10:00:00';

    /** Every setting of the module, reset after each test. */
    private const SETTINGS = ['mode', 'retentionDays', 'ageBasis', 'contentTypes', 'spaceScope', 'spaceGuids', 'excludedSpaceGuids',
        'includeProfiles', 'excludeArchived', 'protectedTopics', 'quarantineDays', 'trashDays', 'maxPerRun', 'logRetentionDays'];

    protected function _before()
    {
        parent::_before();
        $settings = $this->module()->settings;
        $settings->set('mode', Module::MODE_MARK);
        $settings->set('spaceScope', Module::SCOPE_ALL);
        $settings->set('retentionDays', 365);
        $settings->set('trashDays', 0);
        // The tables of the module are not part of the HumHub fixtures.
        ContentCheck::deleteAll();
        RetentionRun::deleteAll();
        RetentionItem::deleteAll();
    }

    protected function _after()
    {
        foreach (self::SETTINGS as $name) {
            $this->module()->settings->delete($name);
        }
        parent::_after();
    }

    /**
     * A post of User2 in space 2, created, edited and last active in 2020.
     */
    protected function oldPost(string $message = 'Old post', ?\humhub\modules\content\components\ContentContainerActiveRecord $container = null): Post
    {
        $post = $this->createPost($message, $container);
        $this->makeOld($post->content);

        return $post;
    }

    protected function makeOld(Content $content): void
    {
        Content::updateAll(
            ['created_at' => self::OLD, 'updated_at' => self::OLD, 'stream_sort_date' => self::OLD],
            ['id' => $content->id],
        );
        $content->refresh();
    }

    protected function createPost(string $message, ?\humhub\modules\content\components\ContentContainerActiveRecord $container = null): Post
    {
        $this->becomeUser('User2');
        $post = new Post($container ?? Space::findOne(['id' => 2]), ['message' => $message]);
        $this->assertTrue($post->save());

        return $post;
    }

    protected function comment(Post $post, string $message): Comment
    {
        $comment = new Comment(['message' => $message, 'content_id' => $post->content->id]);
        $this->assertTrue($comment->save());

        return $comment;
    }

    protected function attachFile(ActiveRecord $record, string $name): File
    {
        $file = new FileContent([
            'file_name' => $name,
            'mime_type' => 'text/plain',
            'newFileContent' => 'Content of ' . $name,
        ]);
        $this->assertTrue($file->save());
        $record->fileManager->attach($file);

        return File::findOne(['id' => $file->id]);
    }

    protected function service(): RetentionService
    {
        return new RetentionService($this->module());
    }

    protected function module(): Module
    {
        return Yii::$app->getModule('content-retention');
    }

    protected function tableExists(string $table): bool
    {
        return Yii::$app->db->getTableSchema($table, true) !== null;
    }
}
