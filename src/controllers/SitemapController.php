<?php

namespace ether\seo\controllers;

use craft\web\Controller;
use ether\seo\Seo;
use ether\seo\web\assets\SeoSettingsAsset;
use yii\web\HttpException;

class SitemapController extends Controller
{

	/**
	 * @throws HttpException
	 */
	public function beforeAction ($action): bool
	{
		if (!parent::beforeAction($action))
			return false;

		$this->requireCpRequest();
		$this->requirePermission('manageSitemap');

		return true;
	}

	/**
	 * @throws HttpException
	 * @throws \yii\base\InvalidConfigException
	 */
	public function actionIndex ()
	{
		$namespace = 'data';

		$this->view->registerAssetBundle(SeoSettingsAsset::class);
		$this->view->registerJs(
			"new SeoSettings('{$namespace}', 'sitemap');"
		);

		return $this->renderTemplate('seo/sitemap', [
			'namespace' => $namespace,
			'crumbs' => [
				['label' => 'SEO', 'url' => 'index'],
			],

			'sitemap' => Seo::$i->sitemap->getSitemap(),
			'sections' => Seo::$i->sitemap->getValidSections(),
			'categories' => Seo::$i->sitemap->getValidCategories(),
			'productTypes' => Seo::$i->sitemap->getValidProductTypes(),
		]);
	}

	/**
	 * @throws \yii\web\BadRequestHttpException
	 */
	public function actionSave ()
	{
		$this->requirePostRequest();
		$craft = \Craft::$app;

		$data = $craft->request->getRequiredBodyParam('data');

		if (Seo::$i->sitemap->saveSitemap($data))
		{
			$craft->session->setNotice(
				\Craft::t('seo', 'Sitemap Updated')
			);
		}
		else
		{
			$craft->session->setNotice(
				\Craft::t('seo', 'Couldn\'t save sitemap')
			);
		}


		$this->redirectToPostedUrl();
	}

}