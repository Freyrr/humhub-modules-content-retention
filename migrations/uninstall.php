<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\Migration;

/**
 * Module::disable() puts every content in the quarantine back before this
 * runs, so normally nothing is left in the quarantine state (110). As a last
 * safety net, before the table of the module is dropped:
 *
 * - content of the age rule goes back to the state it had;
 * - content kept in the trash goes to the HumHub trash (100), as the user
 *   deleted it;
 * - content in state 110 that the table does not know becomes a draft
 *   (10): it is kept and only its author sees it, instead of being deleted
 *   or shown to everybody.
 */
class uninstall extends Migration
{
    private const STATE_QUARANTINE = 110;

    public function up()
    {
        $this->restoreContent();
        $this->safeDropTable('content_retention_check');
        $this->safeDropTable('content_retention_run');
        $this->safeDropTable('content_retention_item');
    }

    /**
     * Takes every content out of the quarantine state, as described above.
     * Separate from up() so that it can be tested without dropping tables.
     */
    public function restoreContent(): void
    {
        $command = $this->db->createCommand();
        $restored = 0;
        if ($this->db->getTableSchema('content_retention_item', true) !== null) {
            $rows = (new \yii\db\Query())
                ->select(['content_id', 'reason', 'previous_state'])
                ->from('content_retention_item')
                ->where(['status' => ['quarantined', 'failed']])
                ->andWhere(['IS NOT', 'content_id', null])
                ->all($this->db);
            foreach ($rows as $row) {
                $state = $row['reason'] === 'trash' ? 100 : (int)$row['previous_state'];
                $restored += $command->update('content', ['state' => $state], ['id' => (int)$row['content_id'], 'state' => self::STATE_QUARANTINE])->execute();
            }
        }
        $restored += $command->update('content', ['state' => 10], ['state' => self::STATE_QUARANTINE])->execute();
        if ($restored > 0) {
            // A direct update skips the search index of HumHub.
            Yii::warning("Content Retention: $restored content put back by the uninstall migration; rebuild the search index with 'php yii search/rebuild'.", 'content-retention');
        }
    }

    public function down()
    {
        echo "uninstall does not support migration down.\n";
        return false;
    }
}
