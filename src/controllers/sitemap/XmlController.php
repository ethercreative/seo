<?php

namespace ether\seo\controllers\sitemap;

use craft\web\Controller;
use ether\seo\Seo;
use yii\web\Response;

class XmlController extends Controller
{

	protected array|int|bool $allowAnonymous = ['index', 'core', 'custom'];

	public function beforeAction ($action): bool
	{
		if (!parent::beforeAction($action))
			return false;
		if (!in_array($this->request->getMethod(), ['GET', 'HEAD'], true))
			throw new \yii\web\MethodNotAllowedHttpException();
		return true;
	}

	/**
	 * @throws \yii\base\Exception
	 */
	public function actionIndex ()
	{
		return $this->_asXml(Seo::$i->sitemap->index());
	}

	public function actionCore ()
	{
		return $this->_asXml(
			Seo::$i->sitemap->core(\Craft::$app->urlManager->getRouteParams())
		);
	}

	public function actionCustom ()
	{
		return $this->_asXml(Seo::$i->sitemap->custom());
	}

	// Helpers
	// =========================================================================

	private function _asXml ($data)
	{
		$response = \Craft::$app->getResponse();

		// Anything already echoed (a stray blank line in a config file or
		// module, say) would land before the XML declaration and break the file.
		$response->clearOutputBuffers();

		$response->content = $data;
		$response->format = Response::FORMAT_XML;

		return $response;
	}

}
