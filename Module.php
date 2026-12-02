<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention;

use humhub\modules\contentRetention\services\RetentionService;
use humhub\modules\post\models\Post;
use Yii;
use yii\helpers\Url;

/**
 * Content Retention module.
 *
 * Settings (stored with the module settings):
 * - mode: one of the MODE_* constants
 * - retentionDays: age after which content is moved to the quarantine
 * - ageBasis: one of the AGE_* constants
 * - contentTypes: comma-separated content classes the rule applies to
 * - spaceScope: one of the SCOPE_* constants
 * - spaceGuids: comma-separated spaces for SCOPE_SELECTED
 * - excludedSpaceGuids: comma-separated spaces that are never touched
 * - includeProfiles: also apply the rule to user profile content
 * - excludeArchived: never touch archived content
 * - protectedTopics: comma-separated topic names that protect content
 * - quarantineDays: days content stays in the quarantine before deletion
 * - trashDays: days deleted content is kept (0 = HumHub default, purged at its next daily run)
 * - maxPerRun: most items marked and most items deleted per run
 * - logRetentionDays: days finished entries are kept
 */
class Module extends \humhub\components\Module
{
    /**
     * Content state of the quarantine. Content in this state is hidden like
     * deleted content, but the "purge deleted contents" job of HumHub, which
     * only purges Content::STATE_DELETED (100), leaves it alone.
     *
     * The `content.state` column is a signed TINYINT: the value must stay
     * below 128, or MySQL silently stores 127.
     *
     * Never change it once the module has been used: content already in the
     * quarantine would be left in an unknown state.
     */
    public const STATE_QUARANTINE = 110;

    /** Only report what the rule would do, change nothing. */
    public const MODE_SIMULATE = 'simulate';
    /** Move content to the quarantine; never delete it automatically. */
    public const MODE_MARK = 'mark';
    /** Move content to the quarantine, then hand it to the HumHub trash after the waiting period. */
    public const MODE_PURGE = 'purge';

    /** Age counted from the last activity: edit, comment, new stream position. */
    public const AGE_ACTIVITY = 'activity';
    /** Age counted from the creation. */
    public const AGE_CREATED = 'created';

    public const SCOPE_NONE = 'none';
    public const SCOPE_ALL = 'all';
    public const SCOPE_SELECTED = 'selected';

    public const DEFAULT_CONTENT_TYPES = [Post::class];
    public const DEFAULT_RETENTION_DAYS = 365;
    public const MIN_RETENTION_DAYS = 30;
    public const DEFAULT_QUARANTINE_DAYS = 30;
    public const MIN_QUARANTINE_DAYS = 7;
    public const DEFAULT_TRASH_DAYS = 0;
    public const DEFAULT_MAX_PER_RUN = 200;
    public const DEFAULT_LOG_RETENTION_DAYS = 180;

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
     * Text columns searched for references to a content (its permalink) or
     * to its files (their GUID). A content referenced from any of them is
     * never deleted. Tables that do not exist are skipped.
     *
     * @var array<string, string> table => column
     */
    public array $referenceColumns = [
        'post' => 'message',
        'comment' => 'message',
        'wiki_page_revision' => 'content',
        'mail_message_entry' => 'content',
        'custom_pages_page' => 'page_content',
    ];

    /**
     * Content kept by a check of the age rule is checked again after this
     * many days (up to a quarter more, spread so that it does not all come
     * back on the same day). Saving the settings checks everything again.
     */
    public int $recheckDays = 30;

    /**
     * Days the history of the runs is kept, for the statistics (at least as
     * long as the log).
     */
    public int $runHistoryDays = 730;

    /**
     * Content that could not be handed to the HumHub trash is tried again
     * after 1, 2, 4, 8... days, at most this many days apart.
     */
    public int $maxRetryDays = 30;

    /**
     * A run longer than this many minutes is shown as a warning on the
     * module page: the reference searches grow with the size of the
     * platform.
     */
    public int $slowRunMinutes = 30;

    public function getMode(): string
    {
        $mode = $this->settings->get('mode', self::MODE_SIMULATE);

        return in_array($mode, [self::MODE_SIMULATE, self::MODE_MARK, self::MODE_PURGE], true)
            ? $mode : self::MODE_SIMULATE;
    }

    public function getRetentionDays(): int
    {
        return max(self::MIN_RETENTION_DAYS, (int)$this->settings->get('retentionDays', self::DEFAULT_RETENTION_DAYS));
    }

    public function getAgeBasis(): string
    {
        return $this->settings->get('ageBasis', self::AGE_ACTIVITY) === self::AGE_CREATED
            ? self::AGE_CREATED : self::AGE_ACTIVITY;
    }

    /**
     * Content classes the age rule applies to, structural types excluded.
     *
     * @return string[]
     */
    public function getContentTypes(): array
    {
        $value = $this->settings->get('contentTypes');
        $types = $value === null ? self::DEFAULT_CONTENT_TYPES : self::splitList($value);

        return array_values(array_diff($types, $this->structuralContentTypes));
    }

    public function getSpaceScope(): string
    {
        $scope = $this->settings->get('spaceScope', self::SCOPE_NONE);

        return in_array($scope, [self::SCOPE_NONE, self::SCOPE_ALL, self::SCOPE_SELECTED], true)
            ? $scope : self::SCOPE_NONE;
    }

    /** @return string[] */
    public function getSpaceGuids(): array
    {
        return self::splitList($this->settings->get('spaceGuids'));
    }

    /** @return string[] */
    public function getExcludedSpaceGuids(): array
    {
        return self::splitList($this->settings->get('excludedSpaceGuids'));
    }

    public function getIncludeProfiles(): bool
    {
        return (bool)$this->settings->get('includeProfiles', false);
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

    public function getQuarantineDays(): int
    {
        return max(self::MIN_QUARANTINE_DAYS, (int)$this->settings->get('quarantineDays', self::DEFAULT_QUARANTINE_DAYS));
    }

    public function getTrashDays(): int
    {
        return max(0, (int)$this->settings->get('trashDays', self::DEFAULT_TRASH_DAYS));
    }

    public function getMaxPerRun(): int
    {
        return max(1, (int)$this->settings->get('maxPerRun', self::DEFAULT_MAX_PER_RUN));
    }

    public function getLogRetentionDays(): int
    {
        return max(1, (int)$this->settings->get('logRetentionDays', self::DEFAULT_LOG_RETENTION_DAYS));
    }

    /**
     * True when the age rule can select anything at all.
     */
    public function hasAgeScope(): bool
    {
        return $this->getContentTypes() !== []
            && ($this->getSpaceScope() !== self::SCOPE_NONE || $this->getIncludeProfiles());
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

    /**
     * Disabling the module drops its tables. Content in the quarantine is
     * first put back: content moved there by the age rule returns to its
     * previous state, content kept in the trash returns to the HumHub trash
     * (purged at the next daily run of HumHub). Without this, it would stay hidden for
     * good in a state nobody handles. When this fails the module stays
     * enabled.
     *
     * @inheritdoc
     */
    public function disable()
    {
        (new RetentionService($this))->releaseAll();

        return parent::disable();
    }

    /**
     * @inheritdoc
     */
    public function getDescription()
    {
        return Yii::t('ContentRetentionModule.base', 'Moves old content to a trash and has HumHub delete it after a waiting period; keeps content deleted by users in the trash too.');
    }

    /**
     * @inheritdoc
     */
    public function getConfigUrl()
    {
        return Url::to(['/content-retention/admin']);
    }
}
