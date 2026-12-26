<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace contentRetention;

use humhub\commands\CronController;
use humhub\modules\comment\models\Comment;
use humhub\modules\content\components\ContentActiveRecord;
use humhub\modules\content\components\ContentContainerController;
use humhub\modules\content\components\ContentContainerModule;
use humhub\modules\content\components\ContentContainerModuleManager;
use humhub\modules\content\jobs\PurgeDeletedContents;
use humhub\modules\content\models\Content;
use humhub\modules\content\models\ContentContainerModuleState;
use humhub\modules\content\models\ContentType;
use humhub\modules\content\widgets\richtext\RichText;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\models\RetentionRun;
use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\services\DailyRun;
use humhub\modules\contentRetention\services\Statistics;
use humhub\modules\contentRetention\services\VetoChecker;
use humhub\modules\file\models\File;
use humhub\modules\like\models\Like;
use humhub\modules\notification\components\BaseNotification;
use humhub\modules\notification\models\Notification;
use humhub\modules\post\models\Post;
use humhub\modules\queue\LongRunningActiveJob;
use humhub\modules\space\models\Membership;
use humhub\modules\space\models\Space;
use humhub\modules\space\widgets\HeaderControlsMenu;
use humhub\modules\topic\models\Topic;
use Yii;
use yii\db\Query;
use yii\log\Logger;
use yii\log\Target;

require_once __DIR__ . '/../_support/RetentionTestCase.php';

/**
 * What the module takes for granted in HumHub: the tables and columns of its
 * own queries, the classes and methods it calls, the form of the links.
 *
 * Run it on every new version of HumHub. The other tests may then fail in
 * many places, or worse, still pass: a check that cannot read a renamed
 * column is skipped, or keeps every content. This one names what changed.
 */
class HumHubContractTest extends RetentionTestCase
{
    private const INTEGER = ['integer', 'bigint', 'smallint', 'tinyint', 'boolean'];
    private const TEXT = ['string', 'char', 'text', 'mediumtext', 'longtext', 'json'];
    private const DATE = ['datetime', 'timestamp'];

    /**
     * The tables and columns of HumHub named in the queries of the module.
     *
     * @return array<string, array<string, string[]>> table => column => accepted types
     */
    private static function tables(): array
    {
        return [
            'content' => [
                'id' => self::INTEGER, 'object_model' => self::TEXT, 'object_id' => self::INTEGER,
                'contentcontainer_id' => self::INTEGER, 'state' => self::INTEGER, 'pinned' => self::INTEGER,
                'archived' => self::INTEGER, 'created_at' => self::DATE, 'updated_at' => self::DATE,
                'stream_sort_date' => self::DATE, 'created_by' => self::INTEGER,
            ],
            'comment' => [
                'id' => self::INTEGER, 'content_id' => self::INTEGER, 'message' => self::TEXT,
                'created_at' => self::DATE, 'updated_at' => self::DATE,
            ],
            'like' => ['content_id' => self::INTEGER, 'created_at' => self::DATE],
            'post' => ['id' => self::INTEGER, 'message' => self::TEXT],
            'file' => [
                'id' => self::INTEGER, 'guid' => self::TEXT, 'object_model' => self::TEXT,
                // Text in HumHub 1.19, though it holds ids.
                'object_id' => [...self::INTEGER, ...self::TEXT], 'size' => [...self::INTEGER, ...self::TEXT],
            ],
            'content_tag' => ['id' => self::INTEGER, 'name' => self::TEXT, 'module_id' => self::TEXT],
            'content_tag_relation' => ['content_id' => self::INTEGER, 'tag_id' => self::INTEGER],
            'contentcontainer_module' => [
                'contentcontainer_id' => self::INTEGER, 'module_id' => self::TEXT, 'module_state' => self::INTEGER,
            ],
            'space' => [
                'id' => self::INTEGER, 'guid' => self::TEXT, 'status' => self::INTEGER,
                'visibility' => self::INTEGER, 'contentcontainer_id' => self::INTEGER,
            ],
            'space_membership' => [
                'space_id' => self::INTEGER, 'user_id' => self::INTEGER, 'group_id' => self::TEXT, 'status' => self::INTEGER,
            ],
            'user' => ['id' => self::INTEGER, 'status' => self::INTEGER],
            'notification' => ['class' => self::TEXT, 'source_class' => self::TEXT, 'source_pk' => self::INTEGER],
            'migration' => ['version' => self::TEXT, 'apply_time' => self::INTEGER],
            'setting' => ['module_id' => self::TEXT, 'name' => self::TEXT, 'value' => self::TEXT],
        ];
    }

    public function testTheColumnsOfTheQueriesExist(): void
    {
        $problems = [];
        foreach (self::tables() as $table => $columns) {
            $schema = Yii::$app->db->getTableSchema($table, true);
            if ($schema === null) {
                $problems[] = "table $table is gone";
                continue;
            }
            foreach ($columns as $name => $types) {
                $column = $schema->getColumn($name);
                if ($column === null) {
                    $problems[] = "$table.$name is gone; the table has " . implode(', ', $schema->getColumnNames());
                } elseif (!in_array($column->type, $types, true)) {
                    $problems[] = "$table.$name is now {$column->type} ({$column->dbType})";
                }
            }
        }
        $this->assertSame([], $problems, 'The schema of HumHub changed: the queries of the module must change too.');
    }

    public function testTheModelsUseTheseTables(): void
    {
        $this->assertSame(
            ['content', 'comment', 'like', 'post', 'file', 'content_tag', 'space', 'space_membership', 'notification'],
            [Content::tableName(), Comment::tableName(), Like::tableName(), Post::tableName(), File::tableName(),
                Topic::tableName(), Space::tableName(), Membership::tableName(), Notification::tableName()],
        );
    }

    /**
     * A missing column is skipped by the checks, because its module may not
     * be installed. Those of the core are always there: were one renamed,
     * links would no longer keep any content, without an error.
     */
    public function testTheReferenceColumnsOfTheCoreAreSearched(): void
    {
        $columns = $this->module()->referenceColumns;
        foreach (['post', 'comment'] as $table) {
            $this->assertArrayHasKey($table, $columns);
            $this->assertNotNull(Yii::$app->db->getTableSchema($table, true)?->getColumn($columns[$table]), "$table.{$columns[$table]}");
        }
    }

    /** The ids and class names of HumHub fit in the tables of the module, and the foreign keys are there. */
    public function testTheTablesOfTheModuleFitThoseOfHumHub(): void
    {
        $db = Yii::$app->db;
        $content = $db->getTableSchema('content', true);
        $item = $db->getTableSchema('content_retention_item', true);
        $check = $db->getTableSchema('content_retention_check', true);
        $this->assertSame($content->getColumn('id')->type, $item->getColumn('content_id')->type);
        $this->assertSame($content->getColumn('id')->type, $check->getColumn('content_id')->type);
        $this->assertSame($content->getColumn('object_id')->type, $item->getColumn('object_id')->type);
        $this->assertGreaterThanOrEqual($content->getColumn('object_model')->size, $item->getColumn('object_model')->size);

        $keys = static function (\yii\db\TableSchema $table): array {
            $found = [];
            foreach ($table->foreignKeys as $key) {
                $target = array_shift($key);
                foreach ($key as $column => $foreign) {
                    $found[$column] = "$target.$foreign";
                }
            }
            ksort($found);

            return $found;
        };
        $this->assertSame(['content_id' => 'content.id', 'updated_by' => 'user.id'], $keys($item));
        $this->assertSame(['content_id' => 'content.id'], $keys($check));
    }

    /**
     * The classes and methods the module calls or extends.
     */
    public function testTheApiOfHumHubIsThere(): void
    {
        $methods = [
            [Content::class, ['getPolymorphicRelation', 'canView', 'getUrl', 'getContainer']],
            [ContentActiveRecord::class, ['softDelete', 'getContentName', 'getContentDescription']],
            [ContentContainerModule::class, ['getContentContainerTypes', 'getContentContainerName', 'getContentContainerDescription',
                'getContentContainerConfigUrl', 'disableContentContainer']],
            [ContentContainerModuleManager::class, ['isEnabled', 'enable', 'disable', 'getDefaultState']],
            [ContentContainerController::class, ['getAccessRules', 'beforeAction']],
            [ContentType::class, ['getContentTypes']],
            [Space::class, ['isAdmin', 'canAccessPrivateContent', 'createUrl', 'getDisplayName']],
            [Membership::class, ['getSpaceMembersQuery']],
            [\humhub\modules\user\models\User::class, ['canManageAllContent']],
            [BaseNotification::class, ['about', 'sendBulk', 'getViewParams', 'getMailSubject', 'html', 'category', 'getUrl']],
            [LongRunningActiveJob::class, ['run']],
            [PurgeDeletedContents::class, ['run']],
            [RichText::class, ['convert']],
            [\humhub\components\SettingsManager::class, ['get', 'getUncached', 'set', 'delete', 'isFixed']],
            [\humhub\modules\content\components\ContentContainerSettingsManager::class, ['get', 'set', 'delete']],
        ];
        $missing = [];
        foreach ($methods as [$class, $names]) {
            foreach ($names as $name) {
                // Also the methods of the behaviors (Space::isAdmin()).
                if (!method_exists($class, $name)
                    && !(in_array($class, [Content::class, Space::class], true) && (new $class())->hasMethod($name))) {
                    $missing[] = "$class::$name()";
                }
            }
        }
        $constants = [
            Content::class => ['STATE_PUBLISHED', 'STATE_DELETED'],
            Space::class => ['STATUS_ENABLED', 'VISIBILITY_NONE', 'USERGROUP_OWNER', 'USERGROUP_ADMIN'],
            ContentContainerModuleState::class => ['STATE_ENABLED', 'STATE_FORCE_ENABLED', 'STATE_NOT_AVAILABLE'],
            CronController::class => ['EVENT_ON_DAILY_RUN'],
            HeaderControlsMenu::class => ['EVENT_INIT'],
            RichText::class => ['FORMAT_PLAINTEXT'],
        ];
        foreach ($constants as $class => $names) {
            foreach ($names as $name) {
                if (!defined("$class::$name")) {
                    $missing[] = "$class::$name";
                }
            }
        }
        if (!property_exists(HeaderControlsMenu::class, 'space')) {
            $missing[] = HeaderControlsMenu::class . '::$space';
        }

        $this->assertSame([], $missing, 'HumHub changed: the module uses what is no longer there.');
        // The time of the daily run, shown to the administrators.
        $this->assertMatchesRegularExpression('/^\d{1,2}:\d{2}$/', (string)(Yii::$app->params['dailyCronExecutionTime'] ?? ''));
        $this->assertGreaterThanOrEqual(time() - 5, DailyRun::next());
    }

    /**
     * The daily run of the cron, triggered as "cron/run" triggers it, by a
     * real controller of the core: the other handlers of the core write to
     * its output. A constant renamed fails at the loading of config.php, but
     * an event the core stops triggering, or triggers with another shape,
     * fails nowhere: the content is simply never purged. The job the
     * handler pushes runs at once in the tests (Instant queue) and records
     * its run. The menu of the space is in functional/CoreEventsCest.
     */
    public function testTheDailyRunOfTheCronRunsTheRetention(): void
    {
        $this->assertSame(0, (int)RetentionRun::find()->count());
        (new CronController('cron', Yii::$app))->trigger(CronController::EVENT_ON_DAILY_RUN);
        $this->assertSame(1, (int)RetentionRun::find()->where(['trigger' => RetentionRun::TRIGGER_CRON])->count(),
            'The daily run of the cron did not run the retention.');
    }

    /**
     * The groups of the administrators of a space, as HumHub stores them.
     */
    public function testAdministratorsOfASpaceAreFound(): void
    {
        $groups = array_unique((new Query())->select('group_id')->from('space_membership')->column());
        $this->assertContains(Space::USERGROUP_ADMIN, $groups);
        $ids = \humhub\modules\contentRetention\services\RetentionService::adminQuery($this->space())->select('user.id')->column();
        $this->assertNotEmpty($ids);
        foreach ($ids as $id) {
            $this->assertTrue($this->space()->isAdmin((int)$id));
        }
    }

    /**
     * The links HumHub makes today, not the ones written in the other tests.
     */
    public function testTheLinksOfHumHubAreRecognised(): void
    {
        $post = $this->oldPost('Linked');
        $comment = $this->comment($post, 'An answer');
        $file = $this->attachFile($post, 'linked.txt');
        $this->makeOld($post->content);
        $checker = new VetoChecker($this->module());
        $this->assertNull($checker->veto($post->content));

        $links = [
            'page' => $post->content->getUrl(true),
            'permalink' => \yii\helpers\Url::to(['/content/perma', 'id' => $post->content->id], true),
            'comment' => $comment->getUrl(true),
            'space' => $post->content->container->createUrl(null, ['contentId' => $post->content->id, 'commentId' => $comment->id], true),
            'file' => $file->getUrl([], true),
        ];
        foreach ($links as $kind => $link) {
            $other = $this->createPost('See ' . $link);
            // As a new run does: the texts are read again.
            $checker->reset();
            $this->assertSame('Referenced in post', $checker->veto($post->content), "$kind: $link");
            $this->assertNotFalse($other->hardDelete());
            $checker->reset();
            $this->assertNull($checker->veto($post->content), $kind);
        }
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function rules(): array
    {
        // Not the constants of the module: it is not loaded yet here.
        return [
            'activity, archived kept' => ['activity', true],
            'activity, archived listed' => ['activity', false],
            'creation, archived kept' => ['created', true],
            'creation, archived listed' => ['created', false],
        ];
    }

    /**
     * The whole life of a content, with every form of the rule. The module
     * catches the errors of its queries, so that one content cannot stop a
     * run: here none may be hidden, neither in the counters nor in the log.
     *
     * @dataProvider rules
     */
    public function testEveryQueryRunsWithoutAnError(string $ageBasis, bool $excludeArchived): void
    {
        $log = new class (['categories' => ['content-retention', 'yii\db\*'], 'levels' => Logger::LEVEL_ERROR | Logger::LEVEL_WARNING, 'exportInterval' => 1, 'logVars' => []]) extends Target {
            public array $lines = [];

            public function export()
            {
                foreach ($this->messages as $message) {
                    $this->lines[] = $message[2] . ': ' . mb_substr((string)$message[0], 0, 500);
                }
            }
        };
        Yii::$app->log->targets['contract'] = $log;
        try {
            $settings = $this->module()->settings;
            $settings->set('ageBasis', $ageBasis);
            $settings->set('excludeArchived', $excludeArchived ? 1 : 0);
            $settings->set('protectedTopics', 'Policy');
            $settings->set('mode', Module::MODE_DELETE);

            $deleted = $this->oldPost('To delete');
            $comment = $this->comment($deleted, 'Old comment');
            Comment::updateAll(['created_at' => self::OLD, 'updated_at' => self::OLD], ['id' => $comment->id]);
            $this->attachFile($deleted, 'contract.txt');
            $this->makeOld($deleted->content);
            $kept = $this->oldPost('To keep');

            $this->assertGreaterThanOrEqual(2, $this->service()->simulate(100)['toList']['count']);
            $first = $this->service()->run();
            $this->assertGreaterThanOrEqual(2, $first['listed']);
            $this->assertSame(1, $first['notified']);
            $this->assertTrue($this->service()->keep(RetentionItem::findOne(['content_id' => $kept->content->id]), 2));

            RetentionItem::updateAll(['delete_after' => self::OLD], ['status' => RetentionItem::STATUS_DUE]);
            $second = $this->service()->run(RetentionRun::TRIGGER_CONSOLE);
            $this->assertGreaterThanOrEqual(1, $second['handed']);
            $this->assertSame(Content::STATE_DELETED, (int)Content::findOne(['id' => $deleted->content->id])->state);

            (new PurgeDeletedContents())->run();
            $third = $this->service()->run(RetentionRun::TRIGGER_CONSOLE);
            $this->assertSame($second['handed'], $third['deleted']);
            $this->assertNull(Post::findOne(['id' => $deleted->id]));
            $this->assertNotNull(Post::findOne(['id' => $kept->id]));

            foreach ([$first, $second, $third] as $counts) {
                $this->assertSame([0, 0], [$counts['check_errors'], $counts['failed']]);
            }
            $this->assertSame([], RetentionRun::find()->select('error')->where(['NOT', ['error' => null]])->column());
            $statistics = new Statistics($this->module());
            $this->assertNotEmpty($statistics->monthly());
            $this->assertNotNull($statistics->installedAt());
            $this->assertSame([], $statistics->warnings());
            Yii::getLogger()->flush(true);
        } finally {
            unset(Yii::$app->log->targets['contract']);
        }
        $this->assertSame([], $log->lines, 'Errors hidden by the module');
    }
}
