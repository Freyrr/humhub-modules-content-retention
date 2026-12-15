<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\services;

use humhub\modules\space\models\Space;

/**
 * The rule in effect in one space: its settings within the global limits.
 */
final class Rule
{
    /**
     * @param string[] $contentTypes
     */
    public function __construct(
        public readonly Space $space,
        public readonly int $retentionDays,
        public readonly int $noticeDays,
        public readonly array $contentTypes,
        public readonly string $ageBasis,
        public readonly bool $excludeArchived,
    ) {
    }

    /** Date before which content is old enough. */
    public function limitDate(?int $now = null): string
    {
        return date('Y-m-d H:i:s', ($now ?? time()) - $this->retentionDays * 86400);
    }
}
