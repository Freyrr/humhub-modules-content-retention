<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\Migration;

/**
 * Tables of the module.
 *
 * - content_retention_item: content listed as due for deletion in a space,
 *   and what happened to it (the log). The text of the content is never
 *   stored.
 * - content_retention_check: content kept by a check, and when to check it
 *   again. Only reasons to keep content are stored, never "may be deleted".
 * - content_retention_run: one row per daily run, for the statistics.
 */
class m261215_000000_initial extends Migration
{
    public function safeUp()
    {
        $this->safeCreateTable('content_retention_item', [
            'id' => $this->primaryKey(),
            'content_id' => $this->integer()->null(),
            'object_model' => $this->string(100)->notNull(),
            'object_id' => $this->integer()->notNull(),
            'contentcontainer_id' => $this->integer()->null(),
            'status' => $this->string(16)->notNull(),
            'listed_at' => $this->dateTime()->notNull(),
            'delete_after' => $this->dateTime()->notNull(),
            'notified_at' => $this->dateTime()->null(),
            'handed_at' => $this->dateTime()->null(),
            'finished_at' => $this->dateTime()->null(),
            'files_count' => $this->integer()->notNull()->defaultValue(0),
            'files_size' => $this->bigInteger()->notNull()->defaultValue(0),
            'attempts' => $this->integer()->notNull()->defaultValue(0),
            'note' => $this->string(255)->null(),
            'updated_by' => $this->integer()->null(),
        ]);
        $this->safeCreateIndex('idx_content_retention_item_status', 'content_retention_item', ['status', 'delete_after']);
        $this->safeCreateIndex('idx_content_retention_item_content', 'content_retention_item', 'content_id');
        $this->safeCreateIndex('idx_content_retention_item_container', 'content_retention_item', ['contentcontainer_id', 'status']);
        $this->safeCreateIndex('idx_content_retention_item_finished', 'content_retention_item', 'finished_at');
        $this->safeAddForeignKey('fk_content_retention_item_content', 'content_retention_item', 'content_id', 'content', 'id', 'SET NULL', 'CASCADE');
        $this->safeAddForeignKey('fk_content_retention_item_updated_by', 'content_retention_item', 'updated_by', 'user', 'id', 'SET NULL', 'CASCADE');

        $this->safeCreateTable('content_retention_check', [
            'content_id' => $this->integer()->notNull(),
            'veto' => $this->string(255)->notNull(),
            'checked_at' => $this->dateTime()->notNull(),
            'next_check_at' => $this->dateTime()->notNull(),
        ]);
        $this->safeAddPrimaryKey('pk_content_retention_check', 'content_retention_check', 'content_id');
        $this->safeCreateIndex('idx_content_retention_check_next', 'content_retention_check', 'next_check_at');
        $this->safeAddForeignKey('fk_content_retention_check_content', 'content_retention_check', 'content_id', 'content', 'id', 'CASCADE', 'CASCADE');

        $this->safeCreateTable('content_retention_run', [
            'id' => $this->primaryKey(),
            'started_at' => $this->dateTime()->notNull(),
            'finished_at' => $this->dateTime()->null(),
            'trigger' => $this->string(16)->notNull(),
            'mode' => $this->string(16)->notNull(),
            'spaces' => $this->integer()->notNull()->defaultValue(0),
            'checked' => $this->integer()->notNull()->defaultValue(0),
            'listed' => $this->integer()->notNull()->defaultValue(0),
            'vetoed' => $this->integer()->notNull()->defaultValue(0),
            'check_errors' => $this->integer()->notNull()->defaultValue(0),
            'handed' => $this->integer()->notNull()->defaultValue(0),
            'kept' => $this->integer()->notNull()->defaultValue(0),
            'failed' => $this->integer()->notNull()->defaultValue(0),
            'released' => $this->integer()->notNull()->defaultValue(0),
            'deleted' => $this->integer()->notNull()->defaultValue(0),
            'restored' => $this->integer()->notNull()->defaultValue(0),
            'gone' => $this->integer()->notNull()->defaultValue(0),
            'notified' => $this->integer()->notNull()->defaultValue(0),
            'files_count' => $this->integer()->notNull()->defaultValue(0),
            'files_size' => $this->bigInteger()->notNull()->defaultValue(0),
            'log_purged' => $this->integer()->notNull()->defaultValue(0),
            'vetoes' => $this->text()->null(),
            'error' => $this->text()->null(),
        ]);
        $this->safeCreateIndex('idx_content_retention_run_started', 'content_retention_run', 'started_at');
    }

    public function safeDown()
    {
        $this->safeDropTable('content_retention_run');
        $this->safeDropTable('content_retention_check');
        $this->safeDropTable('content_retention_item');
    }
}
