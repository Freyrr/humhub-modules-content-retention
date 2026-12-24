<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace contentRetention\functional;

use contentRetention\FunctionalTester;
use humhub\modules\space\models\Space;
use Yii;

/**
 * The web event of config.php, through a real request of the core: the
 * entry "Due for deletion" in the menu of a space, for its administrators.
 * An event that the core stops triggering fails nowhere else — the entry
 * just disappears — so this is the regression test of a new HumHub release
 * for it (tests/bin/run-humhub-matrix.sh runs it on every version). The
 * daily run of the cron is in unit/HumHubContractTest.
 */
class CoreEventsCest
{
    public function testTheMenuOfASpaceHasTheListDueForDeletion(FunctionalTester $I): void
    {
        // User1 is administrator of space 4.
        $space = Space::findOne(4);
        $space->moduleManager->enable('content-retention');
        Yii::$app->runtimeCache->flush();
        try {
            $I->amUser1();
            $I->amOnSpace($space->guid);
            $I->seeElement('a[href*="r=content-retention%2Fspace"]');
        } finally {
            Yii::$app->db->createCommand()->delete('contentcontainer_module', ['module_id' => 'content-retention'])->execute();
            Yii::$app->runtimeCache->flush();
        }
    }
}
