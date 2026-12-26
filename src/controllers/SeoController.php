<?php

namespace ether\seo\controllers;

use craft\helpers\DateTimeHelper;
use craft\web\Controller;
use ether\seo\fields\SeoField;
use ether\seo\helpers\PreviewContext;
use ether\seo\Seo;
use yii\web\BadRequestHttpException;

class SeoController extends Controller
{

	protected $allowAnonymous = ['robots'];

	public function actionIndex ()
	{
		$this->renderTemplate('seo/index');
	}

	public function actionRobots ()
	{
		$settings = Seo::$i->getSettings();

		\Craft::$app->response->headers->set(
			'Content-Type',
			'text/plain; charset=UTF-8'
		);

		$template = $settings->robotsTxt;
		unset($settings->robotsTxt);

		return $this->asRaw(\Craft::$app->view->renderString($template, [
			'seo' => $settings,
		]));
	}

	/**
	 * @throws \yii\web\BadRequestHttpException
	 * @throws \yii\web\ForbiddenHttpException
	 * @throws \yii\base\InvalidConfigException
	 * @throws \Exception
	 */
	public function actionRenderData ()
	{
		$this->requirePostRequest();
		$this->requireCpRequest();
		$craft = \Craft::$app;
		$request = $craft->getRequest();
		$elements = $craft->getElements();

		// The context is signed for the current user when Craft renders the
		// element's edit form, so it can only name an element (or, for a new
		// element, a section / group / calendar) that Craft let them edit.
		$context = PreviewContext::verify($request->getBodyParam('seoPreview'));
		$type = $context['elementType'];
		$handle = $context['seoHandle'];

		if (!in_array($type, $elements->getAllElementTypes(), true))
			throw new BadRequestHttpException('Invalid preview element type.');

		if ($context['elementId'] !== null) {
			$element = $elements->getElementById(
				$context['elementId'],
				$type,
				$context['siteId']
			);

			if (!$element)
				return $this->asJson([]);
		} else {
			$attributes = array_intersect_key($context, array_flip([
				'siteId', 'sectionId', 'typeId', 'groupId', 'calendarId',
			]));
			$element = $elements->createElement(['type' => $type] + $attributes);
		}

		$field = null;
		$layout = $element->getFieldLayout();
		foreach ($layout ? $layout->getFields() : [] as $layoutField)
			if ($layoutField->handle === $handle)
				$field = $layoutField;

		if (!$field instanceof SeoField)
			throw new BadRequestHttpException('Invalid SEO preview field.');

		// Only copy editable values. Never mass-assign the serialized form.
		foreach (['title', 'slug'] as $name) {
			$value = $request->getBodyParam($name);
			if (is_string($value))
				$element->$name = $value;
		}

		foreach (['postDate', 'expiryDate'] as $name) {
			$value = $request->getBodyParam($name);
			if ($value === null || !property_exists($element, $name))
				continue;

			$date = DateTimeHelper::toDateTime($value);
			if ($date !== false)
				$element->$name = $date;
		}

		$element->setFieldValuesFromRequest($context['fields']);

		return $this->asJson($element->getFieldValue($handle)->titleAsTokens);
	}

}
