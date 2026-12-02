<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\Migration;

/**
 * Creates the table of the quarantine and of its log.
 *
 * One row per content handled by the module. While the content is in the
 * quarantine the row has the status "quarantined"; afterwards it keeps the
 * outcome (restored, purged, released...) as a log entry until the log
 * retention expires. content_id is set to NULL when the content is deleted,
 * so the log entry survives the content.
 */
class m261202_000000_initial extends Migration
{
    public function safeUp()
    {
        $this->safeCreateTable('content_retention_item', [
            'id' => $this->primaryKey(),
            'content_id' => $this->integer()->null(),
            'object_model' => $this->string(100)->notNull(),
            'object_id' => $this->integer()->notNull(),
            'contentcontainer_id' => $this->integer()->null(),
            'reason' => $this->string(16)->notNull(),
            'status' => $this->string(16)->notNull(),
            'previous_state' => $this->smallInteger()->notNull(),
            'marked_at' => $this->dateTime()->notNull(),
            'purge_after' => $this->dateTime()->notNull(),
            'finished_at' => $this->dateTime()->null(),
            'files_count' => $this->integer()->notNull()->defaultValue(0),
            'files_size' => $this->bigInteger()->notNull()->defaultValue(0),
            'note' => $this->string(255)->null(),
            'created_by' => $this->integer()->null(),
            'updated_by' => $this->integer()->null(),
        ]);
        $this->safeCreateIndex('idx_content_retention_item_status', 'content_retention_item', ['status', 'purge_after']);
        $this->safeCreateIndex('idx_content_retention_item_content', 'content_retention_item', 'content_id');
        $this->safeCreateIndex('idx_content_retention_item_container', 'content_retention_item', 'contentcontainer_id');
        $this->safeCreateIndex('idx_content_retention_item_finished', 'content_retention_item', 'finished_at');
        $this->safeAddForeignKey('fk_content_retention_item_content', 'content_retention_item', 'content_id', 'content', 'id', 'SET NULL', 'CASCADE');
        $this->safeAddForeignKey('fk_content_retention_item_created_by', 'content_retention_item', 'created_by', 'user', 'id', 'SET NULL', 'CASCADE');
        $this->safeAddForeignKey('fk_content_retention_item_updated_by', 'content_retention_item', 'updated_by', 'user', 'id', 'SET NULL', 'CASCADE');
    }

    public function safeDown()
    {
        $this->safeDropTable('content_retention_item');
    }
}
