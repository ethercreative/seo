<?php

namespace ether\seo\controllers;

use craft\helpers\DateTimeHelper;
use craft\web\Controller;
use ether\seo\fields\SeoField;
use ether\seo\helpers\PreviewContext;
use ether\seo\Seo;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;

class SeoController extends Controller
{

	protected array|int|bool $allowAnonymous = ['robots', 'llms'];

	public function actionIndex ()
	{
		$this->requireCpRequest();
		return $this->renderTemplate('seo/index');
	}

	public function actionRobots ()
	{
		$settings = clone Seo::$i->getSettings();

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
	 * Serves /llms.txt from the template in the plugin's settings.
	 */
	public function actionLlms ()
	{
		$settings = clone Seo::$i->getSettings();
		$template = (string)$settings->llmsTxt;

		if (trim($template) === '')
			throw new \yii\web\NotFoundHttpException();

		unset($settings->llmsTxt, $settings->robotsTxt);

		\Craft::$app->response->headers->set(
			'Content-Type',
			'text/plain; charset=UTF-8'
		);

		return $this->asRaw(trim(\Craft::$app->view->renderString($template, [
			'seo' => $settings,
		])) . "\n");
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
			if ($element->siteId !== $context['siteId'])
				throw new ForbiddenHttpException();
		} else {
			$attributes = array_intersect_key($context, array_flip([
				'siteId', 'sectionId', 'typeId', 'groupId', 'calendarId',
			]));
			$element = $elements->createElement(['type' => $type] + $attributes);
		}

		// Some elements (e.g. global sets) enforce access in canView alone.
		$isNew = $context['elementId'] === null;
		if (method_exists($elements, 'canSave')) {
			$allowed = ($isNew || $elements->canView($element))
				&& $elements->canSave($element);
		} else {
			// Craft 4.0–4.2 only exposes these checks on the element.
			$user = $craft->getUser()->getIdentity();
			$allowed = ($isNew || $element->canView($user))
				&& $element->canSave($user);
		}

		if (!$allowed)
			throw new ForbiddenHttpException();

		$field = $element->getFieldLayout()?->getFieldByHandle($handle);
		if (!$field instanceof SeoField ||
			(isset($context['fieldId']) && $field->id !== $context['fieldId']))
			throw new BadRequestHttpException('Invalid SEO preview field.');

		// Only copy editable values. Never mass-assign the serialized form.
		foreach (['title', 'slug'] as $name) {
			$value = $request->getBodyParam($name);
			if (is_string($value))
				$element->$name = $value;
		}

		foreach (['postDate', 'expiryDate'] as $name) {
			$value = $request->getBodyParam($name);
			if ((!is_string($value) && !is_array($value)) || !property_exists($element, $name))
				continue;

			$date = DateTimeHelper::toDateTime($value);
			if ($date !== false)
				$element->$name = $date;
		}

		$element->setFieldValuesFromRequest($context['fields']);

		return $this->asJson($element->getFieldValue($handle)->titleAsTokens);
	}

}
