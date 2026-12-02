<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace contentRetention\unit;

use contentRetention\RetentionTestCase;
use humhub\modules\content\models\Content;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\Module;
use Yii;

/**
 * The last safety net of the uninstall migration: nothing may stay in the
 * quarantine state once the tables of the module are gone. The tables are
 * not dropped here (DDL would end the test transaction): only the part that
 * puts content back runs.
 */
class UninstallMigrationTest extends RetentionTestCase
{
    public function testEveryContentLeavesTheQuarantineState(): void
    {
        // Age rule, previously published.
        $published = $this->oldPost('Published');
        $this->service()->markCandidates(1000);
        $this->assertSame(Module::STATE_QUARANTINE, $this->state($published->content->id));

        // Age rule, previously a draft (written by hand: the selection only
        // takes published content).
        $draft = $this->oldPost('Draft');
        $this->quarantineByHand($draft->content, RetentionItem::REASON_AGE, Content::STATE_DRAFT, RetentionItem::STATUS_FAILED);

        // Trash.
        $this->module()->settings->set('trashDays', 10);
        $deleted = $this->createPost('Deleted by its author');
        $deleted->delete();
        $this->assertSame(Module::STATE_QUARANTINE, $this->state($deleted->content->id));

        // State 110 without an item, or with a finished one.
        $unknown = $this->oldPost('Unknown');
        Content::updateAll(['state' => Module::STATE_QUARANTINE], ['id' => $unknown->content->id]);
        $finished = $this->oldPost('Finished item');
        $this->quarantineByHand($finished->content, RetentionItem::REASON_AGE, Content::STATE_PUBLISHED, RetentionItem::STATUS_RESTORED);

        // An item in the quarantine whose content was changed by someone.
        $changed = $this->oldPost('Changed');
        $this->quarantineByHand($changed->content, RetentionItem::REASON_TRASH, Content::STATE_PUBLISHED, RetentionItem::STATUS_QUARANTINED);
        Content::updateAll(['state' => Content::STATE_PUBLISHED], ['id' => $changed->content->id]);

        $this->migration()->restoreContent();

        $this->assertSame(Content::STATE_PUBLISHED, $this->state($published->content->id));
        $this->assertSame(Content::STATE_DRAFT, $this->state($draft->content->id));
        $this->assertSame(Content::STATE_DELETED, $this->state($deleted->content->id));
        // Unknown: kept as a draft, never deleted nor shown to everybody.
        $this->assertSame(Content::STATE_DRAFT, $this->state($unknown->content->id));
        $this->assertSame(Content::STATE_DRAFT, $this->state($finished->content->id));
        $this->assertSame(Content::STATE_PUBLISHED, $this->state($changed->content->id));
        $this->assertFalse(Content::find()->where(['state' => Module::STATE_QUARANTINE])->exists());
    }

    public function testWithoutTheTableOnlyTheDraftRuleApplies(): void
    {
        $post = $this->oldPost();
        Content::updateAll(['state' => Module::STATE_QUARANTINE], ['id' => $post->content->id]);

        $this->migration()->restoreContent();

        $this->assertSame(Content::STATE_DRAFT, $this->state($post->content->id));
    }

    private function quarantineByHand(Content $content, string $reason, int $previousState, string $status): void
    {
        (new RetentionItem([
            'content_id' => $content->id,
            'object_model' => $content->object_model,
            'object_id' => $content->object_id,
            'contentcontainer_id' => $content->contentcontainer_id,
            'reason' => $reason,
            'status' => $status,
            'previous_state' => $previousState,
            'marked_at' => date('Y-m-d H:i:s'),
            'purge_after' => date('Y-m-d H:i:s'),
        ]))->save(false);
        Content::updateAll(['state' => Module::STATE_QUARANTINE], ['id' => $content->id]);
    }

    private function state(int $contentId): int
    {
        return (int)Content::find()->select('state')->where(['id' => $contentId])->scalar();
    }

    private function migration(): \uninstall
    {
        require_once $this->module()->getBasePath() . '/migrations/uninstall.php';

        return new \uninstall(['db' => Yii::$app->db]);
    }
}
