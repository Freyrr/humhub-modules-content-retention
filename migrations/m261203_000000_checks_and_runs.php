<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\Migration;

/**
 * Adds the outcome of the checks per content, the history of the runs, and
 * the number of attempts and the hand-over date of the items.
 *
 * The tables are created without explicit options: HumHub 1.19 creates them
 * with the collation of the "user" table (Migration::createTable()).
 */
class m261203_000000_checks_and_runs extends Migration
{
    public function safeUp()
    {
        // Content kept by a check of the age rule, and when to check it again.
        // Only reasons to keep content are stored, never "may be deleted".
        $this->safeCreateTable('content_retention_check', [
            'content_id' => $this->integer()->notNull(),
            'veto' => $this->string(255)->notNull(),
            'checked_at' => $this->dateTime()->notNull(),
            'next_check_at' => $this->dateTime()->notNull(),
        ]);
        $this->safeAddPrimaryKey('pk_content_retention_check', 'content_retention_check', 'content_id');
        $this->safeCreateIndex('idx_content_retention_check_next', 'content_retention_check', 'next_check_at');
        $this->safeAddForeignKey('fk_content_retention_check_content', 'content_retention_check', 'content_id', 'content', 'id', 'CASCADE', 'CASCADE');

        // One row per run of the module.
        $this->safeCreateTable('content_retention_run', [
            'id' => $this->primaryKey(),
            'started_at' => $this->dateTime()->notNull(),
            'finished_at' => $this->dateTime()->null(),
            'trigger' => $this->string(16)->notNull(),
            'mode' => $this->string(16)->notNull(),
            'checked' => $this->integer()->notNull()->defaultValue(0),
            'marked' => $this->integer()->notNull()->defaultValue(0),
            'vetoed' => $this->integer()->notNull()->defaultValue(0),
            'check_errors' => $this->integer()->notNull()->defaultValue(0),
            'trashed' => $this->integer()->notNull()->defaultValue(0),
            'kept' => $this->integer()->notNull()->defaultValue(0),
            'failed' => $this->integer()->notNull()->defaultValue(0),
            'released' => $this->integer()->notNull()->defaultValue(0),
            'deleted' => $this->integer()->notNull()->defaultValue(0),
            'restored' => $this->integer()->notNull()->defaultValue(0),
            'gone' => $this->integer()->notNull()->defaultValue(0),
            'files_count' => $this->integer()->notNull()->defaultValue(0),
            'files_size' => $this->bigInteger()->notNull()->defaultValue(0),
            'log_purged' => $this->integer()->notNull()->defaultValue(0),
            'vetoes' => $this->text()->null(),
            'error' => $this->text()->null(),
        ]);
        $this->safeCreateIndex('idx_content_retention_run_started', 'content_retention_run', 'started_at');

        $this->safeAddColumn('content_retention_item', 'attempts', $this->integer()->notNull()->defaultValue(0));
        $this->safeAddColumn('content_retention_item', 'handed_at', $this->dateTime()->null());
    }

    public function safeDown()
    {
        $this->safeDropColumn('content_retention_item', 'handed_at');
        $this->safeDropColumn('content_retention_item', 'attempts');
        $this->safeDropTable('content_retention_run');
        $this->safeDropTable('content_retention_check');
    }
}
