<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\services\ContentLabel;
use humhub\modules\contentRetention\services\DailyRun;
use humhub\modules\contentRetention\services\VetoChecker;
use humhub\widgets\GridView;
use yii\data\ActiveDataProvider;

/* @var $this View */
/* @var $quarantine ActiveDataProvider */

// Empty cells instead of "(not set)".
$formatter = clone Yii::$app->formatter;
$formatter->nullDisplay = '';
$nowrap = ['style' => 'width: 1%; white-space: nowrap;'];
// Headers that may wrap, so that the table fits the page.
$narrow = ['style' => 'width: 1%;'];
?>
<p class="text-body-secondary">
    <?= Yii::t('ContentRetentionModule.base', 'Content in the trash is hidden from streams and search and can be restored. When its days in the trash are over, the daily run checks it again and hands it to HumHub, which deletes it for good at its next daily run (old content only in the mode that deletes). Restored content is left alone by the retention rule from then on.') ?>
    <?php $next = DailyRun::next() ?>
    <?= Yii::t('ContentRetentionModule.base', 'Next daily run of HumHub: {next}.', [
        'next' => Yii::$app->formatter->asDate($next, 'EEE d MMM y') . ', ' . Yii::$app->formatter->asTime($next, 'short'),
    ]) ?>
</p>
<?= GridView::widget([
    'formatter' => $formatter,
    'dataProvider' => $quarantine,
    'options' => ['class' => 'grid-view table-responsive'],
    'tableOptions' => ['class' => 'table table-hover'],
    'columns' => [
        [
            'label' => Yii::t('ContentRetentionModule.base', 'Content'),
            'format' => 'raw',
            'value' => static function (RetentionItem $item) {
                $content = $item->content;
                $text = Html::encode(ContentLabel::text($content, (string)$item->object_model, (int)$item->object_id));
                $url = ContentLabel::url($content);
                $where = ContentLabel::where($content);

                return ($url !== null ? Html::a($text, $url) : $text)
                    . ($where !== null ? '<br><small class="text-body-secondary">' . Html::encode($where) . '</small>' : '');
            },
            'contentOptions' => ['style' => 'min-width: 12em;'],
        ],
        [
            'attribute' => 'reason',
            'value' => static fn(RetentionItem $item) => RetentionItem::reasonLabels()[$item->reason] ?? $item->reason,
            'headerOptions' => $nowrap,
            'contentOptions' => $nowrap,
        ],
        [
            'attribute' => 'created_by',
            'value' => static fn(RetentionItem $item) => $item->createdBy?->displayName ?? '',
            'headerOptions' => $narrow,
            'contentOptions' => $nowrap,
        ],
        [
            'attribute' => 'marked_at',
            'format' => 'date',
            'headerOptions' => $narrow,
            'contentOptions' => $nowrap,
        ],
        [
            'attribute' => 'purge_after',
            'format' => 'date',
            'headerOptions' => $narrow,
            'contentOptions' => $nowrap,
        ],
        [
            'attribute' => 'files_size',
            'format' => 'shortSize',
            'headerOptions' => $narrow,
            'contentOptions' => $nowrap,
        ],
        [
            'attribute' => 'status',
            'value' => static fn(RetentionItem $item) => (RetentionItem::statusLabels()[$item->status] ?? $item->status)
                . ($item->note ? ' (' . VetoChecker::label($item->note) . ')' : '')
                . ((int)$item->attempts > 0 ? ' · ' . Yii::t('ContentRetentionModule.base', 'Attempts: {count}', ['count' => (int)$item->attempts]) : ''),
            'headerOptions' => $narrow,
            'contentOptions' => ['style' => 'min-width: 8em;'],
        ],
        [
            'format' => 'raw',
            'value' => static fn(RetentionItem $item) => Html::a(
                Yii::t('ContentRetentionModule.base', 'Restore'),
                ['restore', 'id' => $item->id],
                [
                    'class' => 'btn btn-sm btn-primary',
                    'data-method' => 'post',
                    'data-confirm' => Yii::t('ContentRetentionModule.base', 'Restore this content? It becomes visible again as before and the retention rule will leave it alone.'),
                ],
            ),
            'contentOptions' => $nowrap,
        ],
    ],
]) ?>
