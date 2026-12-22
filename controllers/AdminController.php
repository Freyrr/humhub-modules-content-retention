<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\controllers;

use humhub\components\access\ControllerAccess;
use humhub\modules\admin\components\Controller;
use humhub\modules\contentRetention\models\ConfigureForm;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\models\RetentionRun;
use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\services\RetentionService;
use humhub\modules\contentRetention\services\Statistics;
use humhub\modules\space\models\Space;
use Yii;
use yii\data\ActiveDataProvider;
use yii\data\ArrayDataProvider;
use yii\db\Query;

/**
 * Global settings, the spaces that use the module, the log and the
 * statistics, and the preview. System administrators only.
 *
 * The lists of this page show no text of content: the text is shown only
 * in the page of each space, to its administrators, and in the preview to
 * those who may read it.
 *
 * @property Module $module
 */
class AdminController extends Controller
{
    /** Candidates shown by the preview. */
    private const PREVIEW_LIMIT = 50;

    public const TABS = ['settings', 'spaces', 'log', 'statistics'];

    /**
     * @inheritdoc
     */
    protected function getAccessRules()
    {
        return [
            [ControllerAccess::RULE_ADMIN_ONLY],
        ];
    }

    public function actionIndex($tab = 'settings')
    {
        $tab = in_array($tab, self::TABS, true) ? $tab : 'settings';
        // The page and sort links of a table open the page again on its tab.
        $on = static fn(string $tab) => array_merge(Yii::$app->request->getQueryParams(), ['tab' => $tab]);
        $form = new ConfigureForm($this->module);
        if ($form->load(Yii::$app->request->post()) && $form->save()) {
            $this->view->saved();

            return $this->redirect(['index']);
        }

        $status = Yii::$app->request->get('lstatus');
        // Strict: an array (lstatus[]=...) is no status either.
        $logStatus = in_array($status, RetentionItem::LOG_STATUSES, true) ? $status : '';

        return $this->render('index', [
            'tab' => $tab,
            'model' => $form,
            'statistics' => new Statistics($this->module),
            'spaces' => new ArrayDataProvider([
                'allModels' => $this->spaceRows(),
                'pagination' => ['pageSize' => 25, 'pageParam' => 'spage', 'params' => $on('spaces')],
            ]),
            'runs' => new ActiveDataProvider([
                'query' => RetentionRun::find(),
                'sort' => ['defaultOrder' => ['started_at' => SORT_DESC, 'id' => SORT_DESC], 'attributes' => ['id', 'started_at'], 'sortParam' => 'rsort', 'params' => $on('statistics')],
                'pagination' => ['pageSize' => 15, 'pageParam' => 'rpage', 'params' => $on('statistics')],
            ]),
            'logStatus' => $logStatus,
            'log' => new ActiveDataProvider([
                'query' => RetentionItem::find()
                    ->where(['status' => $logStatus === '' ? RetentionItem::LOG_STATUSES : $logStatus])
                    ->with(['updatedBy']),
                // Most recent outcomes first; deleted content not purged yet
                // has no end date and comes after them.
                'sort' => ['defaultOrder' => ['finished_at' => SORT_DESC, 'id' => SORT_DESC], 'attributes' => ['id', 'finished_at', 'status'], 'sortParam' => 'lsort', 'params' => $on('log')],
                'pagination' => ['pageSize' => 20, 'pageParam' => 'lpage', 'params' => $on('log')],
            ]),
        ]);
    }

    /**
     * What the rule would do now in every space that uses the module.
     * Changes nothing.
     */
    public function actionPreview()
    {
        return $this->render('preview', [
            'result' => (new RetentionService($this->module))->simulate(self::PREVIEW_LIMIT),
            'module' => $this->module,
        ]);
    }

    /**
     * One row per space that uses the module: its rule and its counts.
     *
     * @return array<int, array{space: Space, retentionDays: int, noticeDays: int, due: int, failed: int, kept: int, next: ?string}>
     */
    private function spaceRows(): array
    {
        $counts = [];
        $rows = (new Query())
            ->select(['contentcontainer_id', 'status', 'n' => 'COUNT(*)', 'next' => 'MIN([[delete_after]])'])
            ->from(RetentionItem::tableName())
            ->where(['OR',
                ['AND', ['status' => RetentionItem::ACTIVE_STATUSES], RetentionItem::stillThere()],
                ['status' => RetentionItem::STATUS_SAVED],
            ])
            ->groupBy(['contentcontainer_id', 'status'])
            ->all();
        foreach ($rows as $row) {
            $counts[(int)$row['contentcontainer_id']][$row['status']] = $row;
        }
        $deletes = $this->module->getMode() === Module::MODE_DELETE;
        $result = [];
        foreach ($this->module->getEnabledSpaces() as $space) {
            $rule = $this->module->getRule($space);
            $own = $counts[(int)$space->contentcontainer_id] ?? [];
            $next = array_filter([$own[RetentionItem::STATUS_DUE]['next'] ?? null, $own[RetentionItem::STATUS_FAILED]['next'] ?? null]);
            $result[] = [
                'space' => $space,
                'retentionDays' => $rule->retentionDays,
                'noticeDays' => $rule->noticeDays,
                'due' => (int)($own[RetentionItem::STATUS_DUE]['n'] ?? 0),
                'failed' => (int)($own[RetentionItem::STATUS_FAILED]['n'] ?? 0),
                'kept' => (int)($own[RetentionItem::STATUS_SAVED]['n'] ?? 0),
                // Nothing is deleted in the other modes.
                'next' => $deletes && $next !== [] ? min($next) : null,
            ];
        }

        return $result;
    }
}
