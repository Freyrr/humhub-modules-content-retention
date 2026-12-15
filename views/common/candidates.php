<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\content\models\Content;
use humhub\modules\contentRetention\services\ContentLabel;
use humhub\modules\contentRetention\services\VetoChecker;
use humhub\widgets\bootstrap\Badge;

/* @var $this View */
/* @var $items array<int, array{content: Content, veto: string|null}> */
?>
<?php if ($items === []): ?>
    <p class="text-body-secondary"><?= Yii::t('ContentRetentionModule.base', 'No old content found.') ?></p>
<?php else: ?>
    <table class="table table-hover">
        <thead>
        <tr>
            <th><?= Yii::t('ContentRetentionModule.base', 'Content') ?></th>
            <th class="cr-fit"><?= Yii::t('ContentRetentionModule.base', 'Created') ?></th>
            <th class="cr-fit"><?= Yii::t('ContentRetentionModule.base', 'Outcome') ?></th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($items as $row): ?>
            <?php
            $content = $row['content'];
            $text = Html::encode(ContentLabel::text($content));
            $url = ContentLabel::url($content);
            ?>
            <tr>
                <td>
                    <?= $url !== null ? Html::a($text, $url) : $text ?>
                    <br><small class="text-body-secondary"><?= Html::encode(ContentLabel::where($content) ?? '') ?></small>
                </td>
                <td class="cr-fit"><?= Yii::$app->formatter->asDate($content->created_at) ?></td>
                <td class="cr-fit">
                    <?php if ($row['veto'] === null): ?>
                        <?= Badge::warning(Yii::t('ContentRetentionModule.base', 'Would be listed')) ?>
                    <?php else: ?>
                        <?= Badge::light(Yii::t('ContentRetentionModule.base', 'Kept')) ?>
                        <small><?= Html::encode(VetoChecker::label($row['veto'])) ?></small>
                    <?php endif ?>
                </td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
<?php endif ?>
