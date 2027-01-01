<?php

namespace ether\seo\services;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\base\Field;
use ether\seo\fields\SeoField;
use ether\seo\models\data\SeoData;
use ether\seo\Seo;

class SeoService extends Component
{

	// Resolve metadata only once, without sharing it between requests or sites.
	public function injectHeaders (): void
	{
		[$field, $element] = $this->_getElementAndSeoFields();
		$this->writeRobots($field, $element);
		$this->writeCanonical($field);
	}

	/**
	 * Adds the `X-Robots-Tag` header to the request if needed.
	 */
	public function injectRobots ()
	{
		$this->writeRobots(...$this->_getElementAndSeoFields());
	}

	private function writeRobots (SeoData $field, ?Element $element): void
	{
		$headers = Craft::$app->getResponse()->getHeaders();

		// Always noindex except on production environment
		if (Seo::$i->isIndexingBlocked())
		{
			$headers->set('x-robots-tag', 'none, noimageindex');
			return;
		}

		// Robots
		$robots = $field->robots;

		if ($robots !== null)
			$headers->set('x-robots-tag', $robots);

		// Get Expiry Date
		/** @var \DateTime $expiry */
		if (isset($element->expiryDate))
			$expiry = $element->expiryDate->format(\DATE_RFC850);
		else
			$expiry = null;

		// If we've got an expiry time, add an additional header
		if ($expiry)
			$headers->add('x-robots-tag', 'unavailable_after: ' . $expiry);
	}

	public function injectCanonical ()
	{
		$this->writeCanonical($this->_getElementAndSeoFields()[0]);
	}

	private function writeCanonical (SeoData $field): void
	{
		if (!(Seo::$i->getSettings()->canonicalHeader ?? true))
			return;

		$headers = Craft::$app->getResponse()->getHeaders();
		$url = $field->canonical;
		if (!$url)
			return;

		// Header values are ASCII. Percent-encode anything else (accented slugs,
		// for example), leaving what is already encoded alone.
		$url = preg_replace_callback(
			'/[^\x21-\x7E]/',
			static fn ($m) => rawurlencode($m[0]),
			$url
		);
		foreach ($headers->get('Link', [], false) as $link) {
			if (preg_match('/;\s*rel\s*=\s*"?canonical\b/i', $link))
				return;
		}
		$headers->add('Link', '<' . $url . '>; rel="canonical"');
	}

	// Helpers
	// =========================================================================

	private function _getElementAndSeoFields ()
	{
		$element = null;

		try {
			$resolve = Craft::$app->request->resolve();
		} catch (\Exception $e) {
			$resolve = [null, []];
		}

		$resolve   = $resolve[1];
		$variables = array_key_exists('variables', $resolve)
			? $resolve['variables']
			: [];
		$handle = null;

		// Get all available "top-level" SEO fields
		foreach ($variables as $variable)
		{
			if (!$variable instanceof Element)
				continue;

			/** @var Element $variable */
			$element = $variable;

			/** @var Field $field */
			foreach ($variable->getFieldLayout()?->getCustomFields() ?? [] as $field)
			{
				if (get_class($field) !== SeoField::class)
					continue;

				$handle = $field->handle;
				break;
			}

			break;
		}

		$field = $handle ? $element->{$handle} : null;
		if (!$field instanceof SeoData)
			$field = new SeoData();

		return [$field, $element];
	}

}
