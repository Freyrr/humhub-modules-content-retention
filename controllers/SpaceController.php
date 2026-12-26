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

    /** Page and order of the lists: an action goes back to where it was started. */
    private const LIST_PARAMS = ['due' => ['dpage', 'dsort'], 'kept' => ['kpage', 'ksort']];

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
            [ControllerAccess::RULE_POST => ['keep', 'keep-selected', 'allow', 'reset']],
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

        return $this->redirectToList('due');
    }

    /** Keeps the content chosen in the list. */
    public function actionKeepSelected()
    {
        $ids = Yii::$app->request->post('ids');
        $ids = is_array($ids) ? array_filter($ids, 'is_scalar') : [];
        $service = new RetentionService($this->module);
        $kept = 0;
        // Only the list of this space, whatever was sent.
        foreach ($ids === [] ? [] : RetentionItem::findAll(['id' => array_map('intval', $ids), 'contentcontainer_id' => $this->contentContainer->contentcontainer_id]) as $item) {
            $kept += $service->keep($item, (int)Yii::$app->user->id) ? 1 : 0;
        }
        if ($kept > 0) {
            $this->view->success(Yii::t('ContentRetentionModule.base', '{count, plural, =1{One content is kept} other{# content are kept}} and will not be listed again.', ['count' => $kept]));
        } else {
            $this->view->error(Yii::t('ContentRetentionModule.base', 'No content was kept.'));
        }

        return $this->redirectToList('due');
    }

    public function actionAllow($id)
    {
        $item = $this->findItem((int)$id);
        if ((new RetentionService($this->module))->allowAgain($item, (int)Yii::$app->user->id)) {
            $this->view->success(Yii::t('ContentRetentionModule.base', 'The content may be listed again by the rule.'));
        }

        return $this->redirectToList('kept');
    }

    private function redirectToList(string $tab)
    {
        return $this->redirect($this->contentContainer->createUrl('/content-retention/space', ['tab' => $tab] + $this->listParams($tab)));
    }

    /** @return array<string, string> the page and the order of a list in this request */
    private function listParams(string $tab): array
    {
        return array_filter(Yii::$app->request->getQueryParams(),
            static fn($value, $name) => in_array($name, self::LIST_PARAMS[$tab], true) && is_string($value), ARRAY_FILTER_USE_BOTH);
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
            'dueParams' => $this->listParams('due'),
            'keptParams' => $this->listParams('kept'),
            'due' => new ActiveDataProvider([
                'query' => RetentionItem::findListed((int)$space->contentcontainer_id)
                    ->with(['content.contentContainer']),
                'sort' => ['defaultOrder' => ['delete_after' => SORT_ASC], 'attributes' => ['delete_after', 'listed_at'], 'sortParam' => 'dsort', 'route' => self::ROUTE, 'params' => $on('due')],
                'pagination' => ['pageSize' => 50, 'pageParam' => 'dpage', 'route' => self::ROUTE, 'params' => $on('due')],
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
