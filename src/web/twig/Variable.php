<?php

namespace ether\seo\web\twig;

use Craft;
use craft\elements\Asset;
use ether\seo\helpers\PublicUrl;
use craft\helpers\UrlHelper;
use ether\seo\models\data\SeoData;
use yii\base\Exception;

class Variable
{

	/**
	 * @param string|array $title
	 * @param string $description
	 * @param bool   $_ - Deprecated
	 * @param array  $social
	 *
	 * @return SeoData
	 */
	public function custom (
		$title = '',
		$description = '',
		$_ = null,
		$social = []
	) {
		$config = [
			'titleRaw'    => '',
			'description' => $description,
			'social'      => $social,
		];

		if (is_array($title))
			$config['overrideObject'] = $title;
		else
			$config['titleRaw'] = $title;

		return new SeoData(null, null, $config);
	}

	/**
	 * Whether search engines are being kept out of the whole site
	 * (see the `productionEnvironments` setting).
	 */
	public function getIndexingBlocked (): bool
	{
		return \ether\seo\Seo::$i->isIndexingBlocked();
	}

	/**
	 * Whether the canonical tag should be output (the `canonicalTag` setting).
	 */
	public function getCanonicalTag (): bool
	{
		return (bool)(\ether\seo\Seo::$i->getSettings()->canonicalTag ?? true);
	}

	// Social
	// =========================================================================

	// Social: Images
	// -------------------------------------------------------------------------

	/**
	 * @param Asset|int|string|null $image
	 *
	 * @return string
	 * @throws Exception
	 */
	public function twitterImage ($image)
	{
		return $this->_socialImage($image, [
			'width'  => 1200,
			'height' => 600,
		]);
	}

	/**
	 * @param Asset|int|string|null $image
	 *
	 * @return string
	 * @throws Exception
	 */
	public function facebookImage ($image)
	{
		return $this->_socialImage($image, [
			'width'  => 1200,
			'height' => 630,
		]);
	}

	/**
	 * @param Asset|int|string|null $image
	 * @param array      $transform
	 *
	 * @return string
	 * @throws Exception
	 */
	private function _socialImage ($image, array $transform)
	{
		if (!$image)
			return '';

		if (is_array($image))
			$image = $image['id'] ?? $image[0] ?? null;
		if (is_array($image))
			$image = $image['id'] ?? null;
		if (!$image)
			return '';

		if (!($image instanceof Asset)) {
			if (!is_int($image) && !(is_string($image) && ctype_digit($image)))
				return '';
			$image = Craft::$app->assets->getAssetById((int)$image);
		}

		if (!$image)
			return '';

		$transformUrl = $image->getUrl($transform);

		if ($transformUrl === null)
			return '';

		$transformUrl = Craft::parseEnv($transformUrl);
		if (!is_string($transformUrl))
			return '';
		if (str_starts_with($transformUrl, '/'))
			$transformUrl = UrlHelper::urlWithScheme($transformUrl, (Craft::$app->getRequest()->getIsSecureConnection()? 'https': 'http'));

		return PublicUrl::clean($transformUrl);
	}

}
