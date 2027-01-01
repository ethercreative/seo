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
		return $this->renderForm();
	}

	private function renderForm ($submitted = null, ?string $error = null)
	{
		$namespace = 'data';

		$this->view->registerAssetBundle(SeoSettingsAsset::class);
		$this->view->registerJs(
			"new SeoSettings('{$namespace}', 'sitemap');"
		);

		$sitemap = Seo::$i->sitemap->getSitemap();
		$revision = Seo::$i->sitemap->revision($sitemap);
		$sitemap = $this->formValues($sitemap, $submitted, $revision);

		return $this->renderTemplate('seo/sitemap', [
			'namespace' => $namespace,
			'crumbs' => [
				['label' => 'SEO', 'url' => 'index'],
			],

			'sitemap' => $sitemap,
			'revision' => $revision,
			'error' => $error,
			'sections' => Seo::$i->sitemap->getValidSections(),
			'categories' => Seo::$i->sitemap->getValidCategories(),
			'productTypes' => Seo::$i->sitemap->getValidProductTypes(),
		]);
	}

	/** Keep correctable input on validation errors, never replay a stale snapshot. */
	private function formValues (array $current, $submitted, string $revision): array
	{
		if (!is_array($submitted) || ($submitted['revision'] ?? null) !== $revision)
			return $current;
		$values = $current;
		foreach (['sections', 'categories', 'productTypes', 'customUrls'] as $group) {
			$rows = $submitted[$group] ?? null;
			if ($rows !== '' && !is_array($rows))
				return $current;
			$custom = $group === 'customUrls';
			if ($custom)
				$values[$group] = [];
			foreach ($rows ?: [] as $key => $row) {
				if (!is_array($row) || !is_scalar($row['url'] ?? null) ||
					!is_scalar($row['id'] ?? null) || !is_scalar($row['frequency'] ?? null) ||
					!is_scalar($row['priority'] ?? null))
					return $current;
				$values[$group][$key] = [
					'id' => $custom ? (int)$row['id'] : ($current[$group][$key]->id ?? -1),
					'url' => (string)$row['url'],
					'frequency' => (string)$row['frequency'],
					'priority' => (string)$row['priority'],
					'enabled' => (bool)($row['enabled'] ?? false),
				];
			}
		}
		return $values;
	}

	/**
	 * @throws \yii\web\BadRequestHttpException
	 */
	public function actionSave ()
	{
		$this->requirePostRequest();
		$craft = \Craft::$app;

		$data = $craft->request->getRequiredBodyParam('data');

		if (!Seo::$i->sitemap->saveSitemap($data, $error)) {
			$craft->session->setError($error);
			return $this->renderForm($data, $error);
		}

		$craft->session->setNotice(\Craft::t('seo', 'Sitemap Updated'));
		return $this->redirectToPostedUrl();
	}

}
