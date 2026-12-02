<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace contentRetention\unit;

use contentRetention\RetentionTestCase;
use humhub\modules\content\models\Content;
use humhub\modules\contentRetention\commands\RetentionController;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\models\RetentionRun;
use humhub\modules\contentRetention\Module;
use yii\console\ExitCode;

/**
 * php yii content-retention/{status,simulate,run,restore}
 */
class ConsoleCommandsTest extends RetentionTestCase
{
    public function testStatusShowsTheSettingsAndTheItems(): void
    {
        $this->oldPost();
        $this->service()->markCandidates(1000);
        $console = $this->console();

        $this->assertSame(ExitCode::OK, $console->actionStatus());

        $this->assertStringContainsString('Mode:            ' . Module::MODE_MARK, $console->out);
        $this->assertStringContainsString('365 days', $console->out);
        $this->assertStringContainsString('Last run:        never', $console->out);
        $this->assertMatchesRegularExpression('/quarantined\s+\d+/', $console->out);
    }

    public function testSimulateListsCandidatesAndChangesNothing(): void
    {
        $post = $this->oldPost();
        $console = $this->console();
        $console->limit = 100000;

        $this->assertSame(ExitCode::OK, $console->actionSimulate());

        $this->assertStringContainsString('#' . $post->content->id . ' ', $console->out);
        $this->assertStringContainsString('-> trash', $console->out);
        $this->assertSame(Content::STATE_PUBLISHED, (int)Content::findOne(['id' => $post->content->id])->state);
        $this->assertFalse(RetentionItem::find()->exists());
    }

    public function testRunIsRecordedAsAConsoleRun(): void
    {
        $this->oldPost();
        $console = $this->console();

        $this->assertSame(ExitCode::OK, $console->actionRun());

        $run = RetentionRun::find()->one();
        $this->assertSame(RetentionRun::TRIGGER_CONSOLE, $run->trigger);
        $this->assertGreaterThanOrEqual(1, $run->marked);
        $this->assertMatchesRegularExpression('/marked\s+[1-9]/', $console->out);
    }

    public function testRunInDeleteModeAsksForConfirmation(): void
    {
        $this->module()->settings->set('mode', Module::MODE_PURGE);
        $console = $this->console();
        $console->interactive = true;

        $this->assertSame(ExitCode::OK, $console->actionRun());

        $this->assertStringContainsString('backup', (string)$console->asked);
        $this->assertFalse(RetentionRun::find()->exists());
    }

    public function testRestore(): void
    {
        $post = $this->oldPost();
        $this->service()->markCandidates(1000);
        $item = RetentionItem::findActive($post->content->id);
        $console = $this->console();

        $this->assertSame(ExitCode::DATAERR, $console->actionRestore(999999));
        $this->assertSame(ExitCode::OK, $console->actionRestore($item->id));
        $this->assertSame(Content::STATE_PUBLISHED, (int)Content::findOne(['id' => $post->content->id])->state);
        // Already restored.
        $this->assertSame(ExitCode::DATAERR, $console->actionRestore($item->id));
    }

    /**
     * The controller with its output captured and confirmations answered
     * "no".
     */
    private function console(): RetentionController
    {
        $console = new class ('content-retention', $this->module()) extends RetentionController {
            public string $out = '';
            public ?string $asked = null;

            public function stdout($string)
            {
                $this->out .= $string;

                return strlen($string);
            }

            public function stderr($string)
            {
                $this->out .= $string;

                return strlen($string);
            }

            public function confirm($message, $default = false)
            {
                if (!$this->interactive) {
                    return true;
                }
                $this->asked = $message;

                return false;
            }
        };
        $console->interactive = false;

        return $console;
    }
}
