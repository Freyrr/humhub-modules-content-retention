<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention;

use humhub\modules\content\components\ContentContainerActiveRecord;
use humhub\modules\content\components\ContentContainerModule;
use humhub\modules\content\components\ContentContainerModuleManager;
use humhub\modules\content\models\ContentContainerModuleState;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\models\RetentionRun;
use humhub\modules\contentRetention\services\Rule;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use Yii;
use yii\db\Query;
use yii\helpers\Url;

/**
 * Content Retention: a space module that lists old content as due for
 * deletion, lets the space administrators keep what should stay, and
 * deletes the rest the normal way of HumHub after a notice period.
 *
 * Global settings (system administrators), stored with the module settings:
 * - mode: one of the MODE_* constants
 * - retentionDays, minRetentionDays, maxRetentionDays (0 = no maximum)
 * - noticeDays, minNoticeDays
 * - ageBasis: one of the AGE_* constants
 * - contentTypes: comma-separated content classes the spaces may choose
 * - excludeArchived, protectedTopics, maxPerRun, logRetentionDays
 *
 * Space settings (space administrators), stored per space, within the
 * global limits: retentionDays, noticeDays, contentTypes. A missing value
 * means the global default. alwaysOwn: store the values also when they equal
 * the global default, so that they stay when it changes.
 */
class Module extends ContentContainerModule
{
    /** Only show what the rule would do, list and delete nothing. */
    public const MODE_SIMULATE = 'simulate';
    /** List content as due for deletion, never delete it. */
    public const MODE_LIST = 'list';
    /** List content, then delete it after the notice period. */
    public const MODE_DELETE = 'delete';

    /** Age counted from the last activity: edit, comment, new stream position. */
    public const AGE_ACTIVITY = 'activity';
    /** Age counted from the creation. */
    public const AGE_CREATED = 'created';

    public const DEFAULT_CONTENT_TYPES = [Post::class];
    /** Lowest age that can ever be set, by anybody. */
    public const MIN_RETENTION_DAYS = 30;
    public const DEFAULT_RETENTION_DAYS = 365;
    public const DEFAULT_MIN_RETENTION_DAYS = 90;
    /** Lowest notice period that can ever be set, by anybody. */
    public const MIN_NOTICE_DAYS = 7;
    public const DEFAULT_NOTICE_DAYS = 30;
    public const DEFAULT_MIN_NOTICE_DAYS = 14;
    public const DEFAULT_MAX_PER_RUN = 200;
    public const DEFAULT_LOG_RETENTION_DAYS = 180;
    public const MAX_DAYS = 36500;

    /**
     * Content types that hold or structure other content (folders,
     * galleries, pages, wiki pages): deleting them by age would take away
     * content that is still in use. They can never be selected.
     *
     * @var string[]
     */
    public array $structuralContentTypes = [
        'humhub\modules\cfiles\models\Folder',
        'humhub\modules\gallery\models\CustomGallery',
        'humhub\modules\gallery\models\StreamGallery',
        'humhub\modules\custom_pages\models\Page',
        'humhub\modules\custom_pages\models\Snippet',
        'humhub\modules\custom_pages\models\CustomPage',
        'humhub\modules\wiki\models\WikiPage',
    ];

    /**
     * Text columns searched for references to a content (its page URL or
     * permalink) or to its files (their GUID). A content referenced from any
     * of them is never deleted. Tables that do not exist are skipped.
     *
     * @var array<string, string> table => column
     */
    public array $referenceColumns = [
        'post' => 'message',
        'comment' => 'message',
        'wiki_page_revision' => 'content',
        'message_entry' => 'content', // Mail module
        'custom_pages_page' => 'page_content',
        'custom_pages_template_element_content' => 'dyn_attributes', // pages made from a template
    ];

    /**
     * Content kept by a check is checked again after this many days (up to a
     * quarter more, spread so that it does not all come back on the same
     * day). Saving the settings checks again what depends on them.
     */
    public int $recheckDays = 30;

    /** Days the history of the runs is kept, for the statistics. */
    public int $runHistoryDays = 730;

    /**
     * Content whose deletion failed is tried again after 1, 2, 4, 8... days,
     * at most this many days apart.
     */
    public int $maxRetryDays = 30;

    /**
     * A run stops after this many minutes and the next one goes on from
     * there. Less than the hour after which the queue of HumHub kills a job
     * (longRunningJobTtr of the queue module): change them together.
     */
    public int $maxRunMinutes = 45;

    /**
     * The administrators of a space are told about newly listed content at
     * most once in this many days. The notice period of a content starts
     * when they are told.
     */
    public int $noticeIntervalDays = 7;

    /**
     * The administrators of a space are reminded this many days before
     * listed content is deleted, at most once per $noticeIntervalDays.
     * 0: no reminder.
     */
    public int $reminderDays = 3;

    /**
     * While a run deletes, the texts are searched for links added by an
     * edit at most once in this many seconds: on a large platform each
     * search takes a while. New texts are read before every deletion. 0:
     * edited texts too.
     */
    public int $editedTextsSeconds = 10;

    /** A run longer than this many minutes is shown as a warning. */
    public int $slowRunMinutes = 30;

    /**
     * At most this many content are checked by a run in all the spaces
     * together (deletions and listing). When it is reached, the next run
     * goes on from the space where this one stopped, so that on a platform
     * with many spaces every space gets its turn.
     */
    public int $maxChecksPerRun = 5000;

    /**
     * A daily run queued less than this many hours after the last one is
     * skipped (several jobs left in a queue that was stuck).
     */
    public int $minHoursBetweenRuns = 20;

    public function getMode(): string
    {
        $mode = $this->settings->get('mode', self::MODE_SIMULATE);

        return in_array($mode, [self::MODE_SIMULATE, self::MODE_LIST, self::MODE_DELETE], true)
            ? $mode : self::MODE_SIMULATE;
    }

    /**
     * The mode as it is stored now: a run that takes long must notice that
     * an administrator changed it, and stop.
     */
    public function getCurrentMode(): string
    {
        if ($this->settings->isFixed('mode')) {
            return $this->getMode();
        }
        $mode = $this->settings->getUncached('mode', self::MODE_SIMULATE);

        return in_array($mode, [self::MODE_SIMULATE, self::MODE_LIST, self::MODE_DELETE], true)
            ? $mode : self::MODE_SIMULATE;
    }

    public function getMinRetentionDays(): int
    {
        return self::days($this->settings->get('minRetentionDays'), self::DEFAULT_MIN_RETENTION_DAYS, self::MIN_RETENTION_DAYS);
    }

    /** 0 when the spaces may keep content as long as they want. */
    public function getMaxRetentionDays(): int
    {
        $max = (int)$this->settings->get('maxRetentionDays', 0);

        return $max <= 0 ? 0 : max($this->getMinRetentionDays(), min(self::MAX_DAYS, $max));
    }

    /** The default age, within the limits. */
    public function getRetentionDays(): int
    {
        return $this->clampRetentionDays((int)$this->settings->get('retentionDays', self::DEFAULT_RETENTION_DAYS));
    }

    public function clampRetentionDays(int $days): int
    {
        $days = max($this->getMinRetentionDays(), min(self::MAX_DAYS, $days));
        $max = $this->getMaxRetentionDays();

        return $max > 0 ? min($max, $days) : $days;
    }

    public function getMinNoticeDays(): int
    {
        return self::days($this->settings->get('minNoticeDays'), self::DEFAULT_MIN_NOTICE_DAYS, self::MIN_NOTICE_DAYS);
    }

    /** The default notice period, within the limits. */
    public function getNoticeDays(): int
    {
        return $this->clampNoticeDays((int)$this->settings->get('noticeDays', self::DEFAULT_NOTICE_DAYS));
    }

    public function clampNoticeDays(int $days): int
    {
        return max($this->getMinNoticeDays(), min(3650, $days));
    }

    public function getAgeBasis(): string
    {
        return $this->settings->get('ageBasis', self::AGE_ACTIVITY) === self::AGE_CREATED
            ? self::AGE_CREATED : self::AGE_ACTIVITY;
    }

    /**
     * Content classes the spaces may choose (and the default choice),
     * structural types excluded.
     *
     * @return string[]
     */
    public function getContentTypes(): array
    {
        $value = $this->settings->get('contentTypes');
        $types = $value === null ? self::DEFAULT_CONTENT_TYPES : self::splitList($value);

        return array_values(array_diff($types, $this->structuralContentTypes));
    }

    public function getExcludeArchived(): bool
    {
        return (bool)$this->settings->get('excludeArchived', true);
    }

    /** @return string[] */
    public function getProtectedTopics(): array
    {
        return self::splitList($this->settings->get('protectedTopics'));
    }

    /** Most content listed, and most content deleted, per space and run. */
    public function getMaxPerRun(): int
    {
        return max(1, min(10000, (int)$this->settings->get('maxPerRun', self::DEFAULT_MAX_PER_RUN)));
    }

    public function getLogRetentionDays(): int
    {
        return max(1, min(3650, (int)$this->settings->get('logRetentionDays', self::DEFAULT_LOG_RETENTION_DAYS)));
    }

    /**
     * The rule of a space: its own settings, kept within the global limits.
     * A limit changed later applies at once, also to the spaces that chose
     * another value before.
     */
    public function getRule(Space $space): Rule
    {
        $settings = $this->settings->contentContainer($space);
        $days = $settings->get('retentionDays');
        $notice = $settings->get('noticeDays');
        $types = $settings->get('contentTypes');
        $allowed = $this->getContentTypes();

        return new Rule(
            $space,
            $days === null || $days === '' ? $this->getRetentionDays() : $this->clampRetentionDays((int)$days),
            $notice === null || $notice === '' ? $this->getNoticeDays() : $this->clampNoticeDays((int)$notice),
            $types === null ? $allowed : array_values(array_intersect(self::splitList($types), $allowed)),
            $this->getAgeBasis(),
            $this->getExcludeArchived(),
        );
    }

    /**
     * Whether the space takes part: the module is enabled in it (or always
     * activated) and the space is active. Archived spaces are left alone.
     */
    public function isEnabledIn(Space $space): bool
    {
        return (int)$space->status === Space::STATUS_ENABLED && $space->moduleManager->isEnabled($this->id);
    }

    /**
     * The spaces that take part, in id order.
     *
     * @return iterable<Space>
     */
    public function getEnabledSpaces(): iterable
    {
        // The same answer as isEnabledIn(), in one query: the state stored
        // for the space, or else the default state of the module.
        $on = [ContentContainerModuleState::STATE_ENABLED, ContentContainerModuleState::STATE_FORCE_ENABLED];
        $default = ContentContainerModuleManager::getDefaultState(Space::class, $this->id);
        if ($default === ContentContainerModuleState::STATE_NOT_AVAILABLE) {
            return;
        }
        $query = Space::find()->where(['space.status' => Space::STATUS_ENABLED])->orderBy(['space.id' => SORT_ASC]);
        if (in_array($default, $on, true)) {
            // Every space but the ones that disabled the module.
            $query->andWhere(['NOT IN', 'space.contentcontainer_id', (new Query())
                ->select('contentcontainer_id')
                ->from('contentcontainer_module')
                ->where(['module_id' => $this->id])
                ->andWhere(['NOT IN', 'module_state', $on])]);
        } else {
            // Only the spaces that enabled the module themselves.
            $query->andWhere(['space.contentcontainer_id' => (new Query())
                ->select('contentcontainer_id')
                ->from('contentcontainer_module')
                ->where(['module_id' => $this->id, 'module_state' => $on])]);
        }
        foreach ($query->each(100) as $space) {
            yield $space;
        }
    }

    /**
     * Whether a daily run was started less than Module::$minHoursBetweenRuns
     * ago: a queue that was stuck for days must not run the work of every
     * missed day at once.
     */
    public function ranRecently(): bool
    {
        return RetentionRun::find()
            ->where(['trigger' => RetentionRun::TRIGGER_CRON])
            ->andWhere(['>=', 'started_at', date('Y-m-d H:i:s', time() - $this->minHoursBetweenRuns * 3600)])
            ->exists();
    }

    /**
     * @return string[]
     */
    public static function splitList(?string $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), static fn($v) => $v !== '')));
    }

    private static function days($value, int $default, int $floor): int
    {
        return max($floor, min(self::MAX_DAYS, $value === null || $value === '' ? $default : (int)$value));
    }

    /**
     * @inheritdoc
     */
    public function getContentContainerTypes()
    {
        return [Space::class];
    }

    /**
     * @inheritdoc
     */
    public function getContentContainerName(ContentContainerActiveRecord $container)
    {
        return Yii::t('ContentRetentionModule.base', 'Content Retention');
    }

    /**
     * @inheritdoc
     */
    public function getContentContainerDescription(ContentContainerActiveRecord $container)
    {
        return Yii::t('ContentRetentionModule.base', 'Lists old content of the space as due for deletion, so that its administrators can keep what should stay, and deletes the rest after a notice period.');
    }

    /**
     * @inheritdoc
     */
    public function getContentContainerConfigUrl(ContentContainerActiveRecord $container)
    {
        return $container->createUrl('/content-retention/space/settings');
    }

    /**
     * Disabled in a space: its content is no longer due for deletion. The
     * log stays.
     *
     * @inheritdoc
     */
    public function disableContentContainer(ContentContainerActiveRecord $container)
    {
        parent::disableContentContainer($container);
        RetentionItem::releaseContainer((int)$container->contentcontainer_id, 'Module disabled in the space');
    }

    /**
     * @inheritdoc
     */
    public function getDescription()
    {
        return Yii::t('ContentRetentionModule.base', 'Lists old content of the spaces as due for deletion, lets the space administrators keep what should stay, and deletes the rest after a notice period.');
    }

    /**
     * @inheritdoc
     */
    public function getConfigUrl()
    {
        return Url::to(['/content-retention/admin']);
    }
}
