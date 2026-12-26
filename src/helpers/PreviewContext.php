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
	/**
	 * @param ElementInterface $element
	 * @param string           $handle
	 *
	 * @return string
	 */
	public static function sign (ElementInterface $element, $handle)
	{
		$context = [
			'elementType' => get_class($element),
			'elementId' => $element->getId(),
			'siteId' => $element->siteId,
			'seoHandle' => $handle,
			'fields' => $element->getFieldParamNamespace() ?: 'fields',
		];

		// Unsaved elements need their original layout context.
		if ($context['elementId'] === null) {
			if ($element instanceof Entry) {
				$context['sectionId'] = $element->sectionId;
				$context['typeId'] = $element->typeId;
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

	/**
	 * @param mixed $value
	 *
	 * @return array
	 * @throws BadRequestHttpException
	 */
	public static function verify ($value)
	{
		$data = is_string($value)
			? Craft::$app->getSecurity()->validateData($value, self::key())
			: false;

		$context = $data === false ? null : Json::decode($data);

		if (!is_array($context))
			throw new BadRequestHttpException('Invalid SEO preview context.');

		return $context;
	}

	// Signatures from other Craft forms or other users must not be reusable.
	private static function key ()
	{
		return hash_hmac(
			'sha256',
			'ether/seo/preview/' . Craft::$app->getUser()->getId(),
			Craft::$app->getConfig()->getGeneral()->securityKey
		);
	}
}
