<?php

namespace ether\seo\controllers;

use Craft;
use craft\helpers\DateTimeHelper;
use craft\web\Controller;
use ether\seo\Seo;
use ether\seo\web\assets\RedirectsAsset;
use Exception;
use Throwable;
use yii\base\InvalidConfigException;
use yii\db\StaleObjectException;
use yii\web\BadRequestHttpException;
use yii\web\HttpException;

class RedirectsController extends Controller
{

	/** How many redirects each site's table shows before "Show more" */
	const PAGE_SIZE = 100;

	/**
	 * Every action here reads or changes redirects, so none of them may be
	 * reachable by a user who merely has an account.
	 *
	 * @throws HttpException
	 */
	public function beforeAction ($action): bool
	{
		if (!parent::beforeAction($action))
			return false;

		$this->requireCpRequest();
		$this->requirePermission('manageRedirects');

		$method = match ($action->id) {
			'index', 'list' => ['GET', 'HEAD'],
			'save', 'sort' => ['POST'],
			'bulk' => ['PUT'],
			'delete' => ['DELETE'],
			default => [],
		};
		if (!in_array($this->request->getMethod(), $method, true))
			throw new BadRequestHttpException('Invalid request method.');

		return true;
	}

	/**
	 * @throws HttpException
	 * @throws InvalidConfigException
	 */
	public function actionIndex ()
	{
		$namespace = 'data';
		$csrfn = Craft::$app->config->general->csrfTokenName;
		$csrf  = Craft::$app->request->csrfToken;

		$this->view->registerAssetBundle(RedirectsAsset::class);
		$args = \yii\helpers\Json::htmlEncode([$namespace, 'redirects', [$csrfn, $csrf]]);
		$this->view->registerJs("new SeoSettings(...$args);");

		$sites = ['null' => 'All Sites'];
		foreach (Craft::$app->sites->getAllSites() as $site)
			$sites[$site->id] = $site->name;

		return $this->renderTemplate('seo/redirects', [
			'namespace' => $namespace,
			'crumbs' => [
				['label' => 'SEO', 'url' => 'index'],
			],
			'pages' => array_combine(array_keys($sites), array_map(
				static fn ($siteId) => Seo::$i->redirects->findPage($siteId, 0, self::PAGE_SIZE),
				array_keys($sites)
			)),
			'pageSize' => self::PAGE_SIZE,
			'sites' => $sites,
		]);
	}

	/**
	 * More rows of one site's redirects: the next page, a search, or
	 * (with `all`) everything, which reordering needs.
	 */
	public function actionList ()
	{
		$request = Craft::$app->getRequest();
		$siteId = $request->getQueryParam('siteId', 'null');
		$offset = $request->getQueryParam('offset', 0);
		$search = $request->getQueryParam('q', '');

		if (($siteId !== 'null' && !ctype_digit((string)$siteId)) ||
			!ctype_digit((string)$offset) || !is_string($search) || mb_strlen($search) > 255)
			throw new BadRequestHttpException('Invalid redirect list request.');

		$page = Seo::$i->redirects->findPage(
			$siteId,
			(int)$offset,
			$request->getQueryParam('all') ? null : self::PAGE_SIZE,
			$search
		);

		$formatter = Craft::$app->getFormatter();
		$page['rows'] = array_map(static fn (array $row) => [
			'id' => (int)$row['id'],
			'order' => (int)$row['order'],
			'uri' => (string)$row['uri'],
			'to' => (string)$row['to'],
			'type' => (string)($row['type'] ?: '301'),
			'added' => ($date = DateTimeHelper::toDateTime($row['dateCreated']))
				? $formatter->asDatetime($date, 'short')
				: '',
		], $page['rows']);

		return $this->asJson(['success' => true] + $page);
	}

	/**
	 * @throws BadRequestHttpException
	 */
	public function actionSave ()
	{
		$request  = Craft::$app->request;

		$order  = $request->getRequiredBodyParam('order');
		$uri    = $request->getRequiredBodyParam('uri');
		$to     = $request->getRequiredBodyParam('to');
		$type   = $request->getRequiredBodyParam('type');
		$siteId = $request->getBodyParam('siteId', false);
		$id     = $request->getBodyParam('id');

		$err = Seo::$i->redirects->save($order, $uri, $to, $type, $siteId, $id, $saved);

		if (is_numeric($err))
		{
			return $this->asJson([
				'success' => true,
				'id' => $err,
				'redirect' => $saved,
			]);
		}
		else
		{
			return $this->asErrorJson($err);
		}
	}

	/**
	 * @throws BadRequestHttpException
	 */
	public function actionBulk ()
	{
		$request  = Craft::$app->request;

		$redirects = $request->getRequiredBodyParam('redirects');
		$separator = $request->getRequiredBodyParam('separator');
		$type      = $request->getRequiredBodyParam('type');
		$siteId    = $request->getRequiredBodyParam('siteId');

		list($success, $error) =
			Seo::$i->redirects->bulk($redirects, $separator, $type, $siteId);

		if ($error)
		{
			return $this->asErrorJson($error);
		}
		else
		{
			return $this->asJson([
				'success' => true,
				'redirects' => $success,
			]);
		}
	}

	public function actionSort ()
	{
		$order = Craft::$app->getRequest()->getBodyParam('order');

		$error = Seo::$i->redirects->sort($order);

		if ($error) return $this->asErrorJson($error);
		else {
			return $this->asJson([
				'success' => true,
			]);
		}
	}

	/**
	 * @throws Exception
	 * @throws Throwable
	 * @throws StaleObjectException
	 * @throws BadRequestHttpException
	 */
	public function actionDelete ()
	{
		$id = Craft::$app->request->getRequiredBodyParam('id');

		if ($err = Seo::$i->redirects->delete($id))
			return $this->asErrorJson($err);
		else
			return $this->asJson([ 'success' => true ]);
	}

}
