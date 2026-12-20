<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\controllers;

use humhub\components\access\ControllerAccess;
use humhub\modules\content\components\ContentContainerController;
use humhub\modules\contentRetention\models\RetentionItem;
use humhub\modules\contentRetention\models\SpaceSettingsForm;
use humhub\modules\contentRetention\Module;
use humhub\modules\contentRetention\services\DailyRun;
use humhub\modules\contentRetention\services\RetentionService;
use humhub\modules\space\models\Space;
use Yii;
use yii\data\ActiveDataProvider;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

/**
 * The page of the module in a space, for its administrators: the content
 * due for deletion, the content they kept, and the settings of the space.
 *
 * @property Module $module
 */
class SpaceController extends ContentContainerController
{
    public const TABS = ['due', 'kept', 'settings'];

    /**
     * The route of the links of paging and sorting: the page may have been
     * opened from another action (the settings of the module in the space).
     */
    private const ROUTE = '/content-retention/space/index';

    /**
     * @inheritdoc
     */
    protected function getAccessRules()
    {
        return [
            [ControllerAccess::RULE_LOGGED_IN_ONLY],
            [ControllerAccess::RULE_POST => ['keep', 'allow', 'reset']],
        ];
    }

    /**
     * @inheritdoc
     */
    public function beforeAction($action)
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        if (!$this->contentContainer instanceof Space) {
            throw new NotFoundHttpException();
        }
        if (!$this->contentContainer->isAdmin()) {
            throw new ForbiddenHttpException(Yii::t('ContentRetentionModule.base', 'Only the administrators of the space can see this page.'));
        }

        return true;
    }

    public function actionIndex($tab = 'due')
    {
        return $this->renderPage(in_array($tab, self::TABS, true) ? $tab : 'due', new SpaceSettingsForm($this->module, $this->contentContainer));
    }

    public function actionSettings()
    {
        $form = new SpaceSettingsForm($this->module, $this->contentContainer);
        if ($form->load(Yii::$app->request->post()) && $form->save()) {
            $this->view->saved();

            return $this->redirect($this->contentContainer->createUrl('/content-retention/space/settings'));
        }

        return $this->renderPage('settings', $form);
    }

    public function actionReset()
    {
        (new SpaceSettingsForm($this->module, $this->contentContainer))->reset();
        $this->view->saved();

        return $this->redirect($this->contentContainer->createUrl('/content-retention/space/settings'));
    }

    public function actionKeep($id)
    {
        $item = $this->findItem((int)$id);
        if ((new RetentionService($this->module))->keep($item, (int)Yii::$app->user->id)) {
            $this->view->success(Yii::t('ContentRetentionModule.base', 'The content is kept and will not be listed again.'));
        } else {
            $this->view->error(Yii::t('ContentRetentionModule.base', 'The content is no longer due for deletion.'));
        }

        return $this->redirect($this->contentContainer->createUrl('/content-retention/space'));
    }

    public function actionAllow($id)
    {
        $item = $this->findItem((int)$id);
        if ((new RetentionService($this->module))->allowAgain($item, (int)Yii::$app->user->id)) {
            $this->view->success(Yii::t('ContentRetentionModule.base', 'The content may be listed again by the rule.'));
        }

        return $this->redirect($this->contentContainer->createUrl('/content-retention/space', ['tab' => 'kept']));
    }

    private function findItem(int $id): RetentionItem
    {
        $item = RetentionItem::findOne(['id' => $id, 'contentcontainer_id' => $this->contentContainer->contentcontainer_id]);
        if ($item === null) {
            throw new NotFoundHttpException();
        }

        return $item;
    }

    private function renderPage(string $tab, SpaceSettingsForm $form)
    {
        $space = $this->contentContainer;
        // The links of paging and sorting keep the request (other lists of
        // the page) and must point into the space: the parameters are also
        // where the current page and order are read from.
        $on = static fn(string $tab) => array_merge(Yii::$app->request->getQueryParams(), ['tab' => $tab, 'cguid' => $space->guid]);

        return $this->render('index', [
            'space' => $space,
            'tab' => $tab,
            'mode' => $this->module->getMode(),
            'rule' => $this->module->getRule($space),
            'form' => $form,
            'nextRun' => DailyRun::next(),
            'due' => new ActiveDataProvider([
                'query' => RetentionItem::find()
                    ->where(['contentcontainer_id' => $space->contentcontainer_id, 'status' => RetentionItem::ACTIVE_STATUSES])
                    ->with(['content.contentContainer']),
                'sort' => ['defaultOrder' => ['delete_after' => SORT_ASC], 'attributes' => ['delete_after', 'listed_at'], 'sortParam' => 'dsort', 'route' => self::ROUTE, 'params' => $on('due')],
                'pagination' => ['pageSize' => 25, 'pageParam' => 'dpage', 'route' => self::ROUTE, 'params' => $on('due')],
            ]),
            'kept' => new ActiveDataProvider([
                'query' => RetentionItem::find()
                    ->where(['contentcontainer_id' => $space->contentcontainer_id, 'status' => RetentionItem::STATUS_SAVED])
                    ->with(['content.contentContainer', 'updatedBy']),
                'sort' => ['defaultOrder' => ['finished_at' => SORT_DESC], 'attributes' => ['finished_at'], 'sortParam' => 'ksort', 'route' => self::ROUTE, 'params' => $on('kept')],
                'pagination' => ['pageSize' => 25, 'pageParam' => 'kpage', 'route' => self::ROUTE, 'params' => $on('kept')],
            ]),
        ]);
    }
}
