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
use Yii;
use yii\data\ActiveDataProvider;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;

/**
 * Settings, preview, quarantine and log. System administrators only: the
 * module deletes content of every space.
 *
 * @property Module $module
 */
class AdminController extends Controller
{
    /** Candidates shown by the preview. */
    private const PREVIEW_LIMIT = 50;

    /**
     * @inheritdoc
     */
    protected function getAccessRules()
    {
        return [
            [ControllerAccess::RULE_ADMIN_ONLY],
        ];
    }

    /**
     * The tabs of the page; the one to open comes from the tab parameter.
     */
    public const TABS = ['settings', 'quarantine', 'log', 'statistics'];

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

        $statistics = new Statistics($this->module);
        // Filters of the log; an unknown value shows everything.
        $status = (string)Yii::$app->request->get('lstatus', '');
        $reason = (string)Yii::$app->request->get('lreason', '');
        $logFilter = [
            'status' => in_array($status, RetentionItem::LOG_STATUSES, true) ? $status : '',
            'reason' => isset(RetentionItem::reasonLabels()[$reason]) ? $reason : '',
        ];

        return $this->render('index', [
            'tab' => $tab,
            'model' => $form,
            'statistics' => $statistics,
            'runs' => new ActiveDataProvider([
                'query' => RetentionRun::find(),
                'sort' => ['defaultOrder' => ['started_at' => SORT_DESC, 'id' => SORT_DESC], 'attributes' => ['id', 'started_at'], 'params' => $on('statistics')],
                'pagination' => ['pageSize' => 15, 'pageParam' => 'rpage', 'params' => $on('statistics')],
            ]),
            'quarantine' => new ActiveDataProvider([
                'query' => RetentionItem::find()
                    ->where(['status' => [RetentionItem::STATUS_QUARANTINED, RetentionItem::STATUS_FAILED]])
                    ->with(['content.contentContainer', 'createdBy']),
                'sort' => ['defaultOrder' => ['purge_after' => SORT_ASC], 'attributes' => ['purge_after', 'marked_at', 'reason', 'status'], 'params' => $on('quarantine')],
                'pagination' => ['pageSize' => 20, 'pageParam' => 'qpage', 'params' => $on('quarantine')],
            ]),
            'logFilter' => $logFilter,
            'log' => new ActiveDataProvider([
                'query' => RetentionItem::find()
                    ->where(['status' => $logFilter['status'] === '' ? RetentionItem::LOG_STATUSES : $logFilter['status']])
                    ->andFilterWhere(['reason' => $logFilter['reason']])
                    ->with(['updatedBy']),
                // Most recent outcomes first. Content still in the HumHub
                // trash has no end date yet and is listed after them.
                'sort' => ['defaultOrder' => ['finished_at' => SORT_DESC, 'id' => SORT_DESC], 'attributes' => ['id', 'finished_at', 'status', 'reason'], 'params' => $on('log')],
                'pagination' => ['pageSize' => 20, 'pageParam' => 'lpage', 'params' => $on('log')],
            ]),
        ]);
    }

    /**
     * What the age rule would do now. Changes nothing.
     */
    public function actionPreview()
    {
        return $this->render('preview', [
            'result' => (new RetentionService($this->module))->simulate(self::PREVIEW_LIMIT),
            'module' => $this->module,
        ]);
    }

    public function actionRestore($id)
    {
        if (!Yii::$app->request->isPost) {
            throw new BadRequestHttpException('POST required.');
        }
        $item = RetentionItem::findOne(['id' => (int)$id]);
        if ($item === null) {
            throw new NotFoundHttpException();
        }
        if ((new RetentionService($this->module))->restore($item, (int)Yii::$app->user->id)) {
            $this->view->success(Yii::t('ContentRetentionModule.base', 'The content was restored.'));
        } elseif ($item->status === RetentionItem::STATUS_RELEASED) {
            $this->view->error(Yii::t('ContentRetentionModule.base', 'The content was deleted in the meantime by an editor and cannot be restored.'));
        } else {
            $this->view->error(Yii::t('ContentRetentionModule.base', 'The content could not be restored. Content whose space was deleted cannot be restored.'));
        }

        return $this->redirect(['index', 'tab' => 'quarantine']);
    }
}
