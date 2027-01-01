<?php

namespace ether\seo\helpers;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Category;
use craft\elements\Entry;
use craft\helpers\Json;
use yii\web\BadRequestHttpException;

final class PreviewContext
{
	public static function sign (ElementInterface $element, string $handle, ?int $fieldId = null): string
	{
		$context = [
			'elementType' => get_class($element),
			'elementId' => $element->getId(),
			'siteId' => $element->siteId,
			'seoHandle' => $handle,
			'fieldId' => $fieldId,
			'fields' => $element->getFieldParamNamespace() ?: 'fields',
		];

		// Unsaved elements need their original layout and permission context.
		if ($context['elementId'] === null) {
			if ($element instanceof Entry) {
				$context['sectionId'] = $element->sectionId;
				$context['typeId'] = $element->getTypeId();
			} elseif ($element instanceof Category)
				$context['groupId'] = $element->groupId;
			elseif ($element instanceof \Solspace\Calendar\Elements\Event)
				$context['calendarId'] = $element->calendarId;
			elseif (isset($element->typeId))
				$context['typeId'] = $element->typeId;
		}

		return Craft::$app->getSecurity()->hashData(
			Json::encode($context),
			self::key()
		);
	}

	public static function verify (mixed $value): array
	{
		$data = is_string($value)
			? Craft::$app->getSecurity()->validateData($value, self::key())
			: false;

		if ($data === false)
			throw new BadRequestHttpException('Invalid SEO preview context.');

		$context = Json::decodeIfJson($data);
		if (!is_array($context) || !array_key_exists('elementId', $context) ||
			!is_int($context['siteId'] ?? null) || $context['siteId'] < 1)
			throw new BadRequestHttpException('Invalid SEO preview context.');

		foreach (['elementType', 'seoHandle', 'fields'] as $name) {
			if (!is_string($context[$name] ?? null) || trim($context[$name]) === '')
				throw new BadRequestHttpException('Invalid SEO preview context.');
		}
		foreach (['elementId', 'fieldId', 'sectionId', 'typeId', 'groupId', 'calendarId'] as $name) {
			if (isset($context[$name]) && (!is_int($context[$name]) || $context[$name] < 1))
				throw new BadRequestHttpException('Invalid SEO preview context.');
		}
		return $context;
	}

	// Signatures from other Craft forms or other users must not be reusable.
	private static function key (): string
	{
		return hash_hkdf(
			'sha256',
			Craft::$app->getConfig()->getGeneral()->securityKey,
			32,
			'ether/seo/preview/' . Craft::$app->getUser()->getId()
		);
	}
}
