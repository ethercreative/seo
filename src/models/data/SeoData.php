<?php
/**
 * SEO for Craft CMS
 *
 * @link      https://ethercreative.co.uk
 * @copyright Copyright (c) 2018 Ether Creative
 */

namespace ether\seo\models\data;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\web\View;
use ether\seo\fields\SeoField;
use ether\seo\helpers\PublicUrl;
use ether\seo\models\Settings;
use ether\seo\Seo;
use Twig\Markup;
use yii\base\BaseObject;
use yii\base\Exception;

/**
 * Class SeoData
 *
 * @property string|array $title
 * @property string       $description
 *
 * @author  Ether Creative
 * @package ether\seo\models\data
 */
class SeoData extends BaseObject
{

	// Properties
	// =========================================================================

	// Properties: Public
	// -------------------------------------------------------------------------

	/** @var array|string */
	public $titleRaw = [];

	public $descriptionRaw = '';

	/** @var array */
	public $keywords = [];

	/** @var string */
	public $score = 'neutral';

	/** @var array */
	public $social = [
		'twitter'  => null,
		'facebook' => null,
	];

	/** @var array */
	public $advanced = [
		'robots' => [],
		'canonical' => null,
	];

	// Properties: Private
	// -------------------------------------------------------------------------

	/** @var string */
	private $_handle;

	/** @var Element */
	private $_element;

	/** @var array */
	private $_overrideObject = [];

	/** @var array */
	private $_fieldSettings;

	/** @var Settings */
	private $_seoSettings;

	/** @var string */
	private $_titleTemplate = '';

	/** @var string[] */
	private $_titleValues = [];

	/** @var string */
	private $_renderedTitle;

	/** @var string */
	private $_descriptionTemplate = '';

	/** @var string */
	private $_renderedDescription;

	// Constructor
	// =========================================================================

	/** @var array Fallback social images already looked up in this request */
	private static $_fallbackImages = [];

	public function __construct (SeoField $seo = null, ElementInterface $element = null, array $config = [])
	{
		// Only the template helper supplies an override object. Stored field data
		// can contain legacy names, but never arbitrary object configuration.
		if (!$seo && is_array($config['overrideObject'] ?? null))
			$this->_overrideObject = $config['overrideObject'];
		$config = array_intersect_key($config, array_flip([
			'title', 'titleRaw', 'description', 'descriptionRaw', 'social',
			'advanced', 'keyword', 'keywords', 'score',
		]));

		$this->_handle = $seo !== null ? $seo->handle : null;
		$this->_element = $element;
		$this->_seoSettings = Seo::$i->getSettings();
		$this->_fieldSettings =
			$seo === null
				? SeoField::$defaultFieldSettings
				: $seo->getSettings();

		// Backwards compatibility for titles in SEO v3.4.x or lower
		if (
			isset($config['titleRaw']) &&
			is_array($config['titleRaw']) &&
			isset($config['titleRaw'][0])
		) {
			$config['titleRaw'] = $config['titleRaw'][0];
		}

		$title = $config['title'] ?? $config['titleRaw'] ?? [];
		unset($config['title']);
		$config['titleRaw'] = [];
		foreach ($this->_getSetting('title') as $token) {
			if (!empty($token['locked']))
				continue;
			$key = $token['key'];
			$value = is_array($title) ? ($title[$key] ?? null) : $title;
			if (is_scalar($value) && (string)$value !== '')
				$config['titleRaw'][$key] = (string)$value;
			if (!is_array($title))
				break;
		}

		// Backwards compatibility for descriptions in SEO v3.4.x or lower
		$description = $config['description'] ?? $config['descriptionRaw'] ?? '';
		unset($config['description']);
		$config['descriptionRaw'] = is_scalar($description) ? (string)$description : '';

		if (!is_string($config['score'] ?? null))
			$config['score'] = 'neutral';

		// Backwards compatibility for Keywords in SEO v1 / Craft v2
		if (array_key_exists('keyword', $config))
		{
			if (!empty($config['keyword'])) {
				$config['keywords'] = [[
					'keyword' => $config['keyword'],
					'rating' => [
						''     => 'neutral',
						'good' => 'good',
						'ok'   => 'average',
						'bad'  => 'poor',
					][$config['score'] ?? ''] ?? 'neutral',
				]];
			}

			unset($config['keyword']);
		}

		// Decode keywords JSON string (when saving)
		if (isset($config['keywords']) && is_string($config['keywords']))
			$config['keywords'] = Json::decodeIfJson($config['keywords']);

		$ratings = ['neutral', 'good', 'average', 'poor'];
		$this->keywords = [];
		foreach (is_array($config['keywords'] ?? null) ? $config['keywords'] : [] as $item) {
			if (!is_array($item) || !is_string($item['keyword'] ?? null))
				continue;
			$this->keywords[] = [
				'keyword' => $item['keyword'],
				'rating' => in_array($item['rating'] ?? null, $ratings, true) ? $item['rating'] : 'neutral',
			];
		}
		unset($config['keywords']);

		$social = is_array($config['social'] ?? null) ? $config['social'] : [];
		foreach ($this->social as $network => $_) {
			$data = $social[$network] ?? null;
			if ($data instanceof SocialData)
				$this->social[$network] = $data;
			elseif (is_array($data))
				$this->social[$network] = array_intersect_key($data, array_flip([
					'title', 'description', 'image', 'imageId', 'handle',
				]));
		}
		unset($config['social']);

		$advanced = is_array($config['advanced'] ?? null) ? $config['advanced'] : [];
		unset($config['advanced']);
		$this->advanced['robots'] = self::directives($advanced['robots'] ?? []);
		if (PublicUrl::valid($advanced['canonical'] ?? null))
			$this->advanced['canonical'] = $advanced['canonical'];

		parent::__construct($config);
	}

	// Init
	// =========================================================================

	public function init ()
	{

		// Title
		// ---------------------------------------------------------------------

		foreach ($this->_getSetting('title') as $token) {
			$value = $this->titleRaw[$token['key']] ?? null;
			if (!is_scalar($value) || $value === '') {
				$this->_titleTemplate .= $token['template'];
				continue;
			}

			// A token saved as nothing but whitespace was emptied on purpose,
			// e.g. to drop the site name from one page's title.
			if (trim((string) $value) === '')
				continue;

			// HTML escaping alone does not stop Twig or Craft shorthand.
			// Only the generated index belongs in the template source.
			$index = count($this->_titleValues);
			$this->_titleTemplate .= '{{ object._seoTitleValues[' . $index . ']|e }}';
			$this->_titleValues[] = (string) $value;
		}

		// Description
		// ---------------------------------------------------------------------

		if ($this->descriptionRaw !== '')
			$this->_renderedDescription = $this->descriptionRaw;

		$this->_descriptionTemplate = $this->_getSetting('description');

		// Keywords
		// ---------------------------------------------------------------------

		if (!is_array($this->keywords))
			$this->keywords = [];

		// Social
		// ---------------------------------------------------------------------

		$fallback = $this->_getSocialFallback();

		foreach ($this->social as $key => $value)
		{
			if ($value === null)
				$this->social[$key] = new SocialData($key, $fallback);
			elseif (is_array($value))
				// FIXME
				$this->social[$key] = new SocialData($key, $fallback, $value);
		}

		// Robots
		// ---------------------------------------------------------------------

		// Fallback if robots empty: the field's own defaults, then the global ones
		if (empty($this->advanced['robots']))
			$this->advanced['robots'] = self::directives($this->_fieldSettings['robots'] ?? []);

		if (empty($this->advanced['robots']))
			$this->advanced['robots'] = Seo::$i->getSettings()->robots ?? [];

		$this->advanced['robots'] = self::directives($this->advanced['robots']);
	}

	private static function directives ($values): array
	{
		$allowed = ['noindex', 'nofollow', 'noarchive', 'nosnippet', 'notranslate', 'noimageindex'];
		return array_values(array_unique(array_filter(
			is_array($values) ? $values : [],
			static fn ($value) => in_array($value, $allowed, true)
		)));
	}

	// Getters / Setters
	// =========================================================================

	/**
	 * @return array|string
	 * @throws \Throwable
	 */
	public function getTitle ()
	{
		if ($this->_renderedTitle === null) {
			// Trimmed, as a token that was emptied leaves its spacing behind
			$this->_renderedTitle = trim((string) $this->_render(
				$this->_titleTemplate,
				['_seoTitleValues' => $this->_titleValues] + $this->_getVariables()
			));
		}

		return self::_markup($this->_renderedTitle);
	}

	/**
	 * @return array
	 * @throws \Throwable
	 */
	public function getTitleAsTokens ()
	{
		if (
			$this->_element === null
			|| $this->_handle === null
			|| !Craft::$app->request->isCpRequest
		) return [];

		$template = $this->_getSetting('title');
		$elementArray = $this->_getVariables();

		$tokens = [];

		foreach ($template as $token)
		{
			// Plain text: the field template and script escape it on output.
			$tokens[$token['key']] = self::plainText(self::_markup(
				$this->_render($token['template'], $elementArray)
			));
		}

		return $tokens;
	}

	/**
	 * What each editable title token renders to when the author hasn't
	 * written their own text for it, keyed by token.
	 *
	 * @return string[]
	 */
	public function getDefaultTitleTokens (): array
	{
		if ($this->_element === null)
			return [];

		$variables = $this->_getVariables();
		$tokens = [];

		foreach ($this->_getSetting('title') as $token) {
			if (!empty($token['locked']))
				continue;

			$tokens[$token['key']] = (string)self::plainText(self::_markup(
				$this->_render($token['template'], $variables)
			));
		}

		return $tokens;
	}

	/**
	 * @return string
	 * @throws \Throwable
	 */
	public function getDescription ()
	{
		if ($this->_renderedDescription === null) {
			$this->_renderedDescription = $this->_render(
				$this->_descriptionTemplate,
				$this->_getVariables()
			);
		}

		return self::_markup($this->_renderedDescription);
	}

	/**
	 * Returns a copy with some values replaced, and everything else as the
	 * editor saved it:
	 *
	 *     {% set seo = entry.seo.with({
	 *         description: 'Something else',
	 *         social: { facebook: { image: entry.heroImage.one() } },
	 *     }) %}
	 *
	 * Accepts `title`, `description`, `robots`, `canonical` and, per network
	 * under `social`, `title`, `description` and `image`. Text is escaped on
	 * output like any other value.
	 *
	 * @param array $overrides
	 *
	 * @return SeoData
	 * @throws \Throwable
	 */
	public function with (array $overrides): self
	{
		$copy = clone $this;
		$text = static fn ($value) => is_scalar($value) || $value instanceof \Stringable
			? trim((string) self::plainText($value))
			: null;

		// Social text the editor left alone follows the title and description
		$before = [
			'title' => (string) self::plainText($this->getTitle()),
			'description' => (string) self::plainText($this->getDescription()),
		];
		$after = [];

		if (($title = $text($overrides['title'] ?? null)) !== null)
			$after['title'] = $copy->_renderedTitle = $title;

		if (($description = $text($overrides['description'] ?? null)) !== null)
			$after['description'] = $copy->_renderedDescription = $description;

		if (array_key_exists('robots', $overrides))
			$copy->advanced['robots'] = self::directives(
				is_string($overrides['robots'])
					? array_map('trim', explode(',', $overrides['robots']))
					: $overrides['robots']
			);

		if (($canonical = $text($overrides['canonical'] ?? null)) !== null)
			$copy->advanced['canonical'] = $canonical;

		$social = is_array($overrides['social'] ?? null) ? $overrides['social'] : [];

		foreach ($copy->social as $network => $data) {
			if (!$data instanceof SocialData)
				continue;

			$copy->social[$network] = $data = clone $data;

			foreach ($after as $name => $value)
				if (trim((string) $data->$name) === $before[$name])
					$data->$name = $value;

			$values = is_array($social[$network] ?? null) ? $social[$network] : [];

			foreach (['title', 'description'] as $name)
				if (($value = $text($values[$name] ?? null)) !== null)
					$data->$name = $value;

			if (!empty($values['image']))
				$data->imageId = $values['image'];
		}

		return $copy;
	}

	/**
	 * @return string
	 */
	public function getRobots ()
	{
		if (Seo::$i->isIndexingBlocked())
			return 'none, noimageindex';

		if (!empty($this->advanced['robots']))
			return implode(', ', $this->advanced['robots']);

		return null;
	}

	/**
	 * @return string|null
	 */
	public function getExpiry ()
	{
		if (!$this->_element || !isset($this->_element->expiryDate))
			return null;

		return $this->_element->expiryDate->format(DATE_RFC850);
	}

	/**
	 * Returns the canonical URL (falling back to the current URL if not set)
	 *
	 * @return string
	 * @throws Exception
	 */
	public function getCanonical ()
	{
		if (empty($this->advanced['canonical'])) {
			$fullPathWithPagination = Craft::$app->request->getFullPath();
			$pathInfo = Craft::$app->request->getPathInfo();
			$url = ($subPath = strpos($fullPathWithPagination, $pathInfo . '/')) === false
				? UrlHelper::siteUrl($pathInfo)
				: UrlHelper::siteUrl(substr($fullPathWithPagination, $subPath));
		} else {
			$url = UrlHelper::siteUrl($this->advanced['canonical']);
		}
		return PublicUrl::clean($url);
	}

	public function getAbsolute ()
	{
		return PublicUrl::clean(Craft::$app->getRequest()->getAbsoluteUrl());
	}

	// Helpers
	// =========================================================================

	/**
	 * Returns the plain text of a title or description, for contexts that
	 * are not HTML (GraphQL, search keywords) or that escape for themselves.
	 *
	 * @param mixed $value
	 *
	 * @return string|null
	 */
	public static function plainText ($value)
	{
		if ($value === null)
			return null;

		if (!$value instanceof Markup)
			return (string) $value;

		return html_entity_decode(
			(string) $value,
			ENT_QUOTES | ENT_HTML5,
			'UTF-8'
		);
	}

	/**
	 * Element values (titles, custom fields) and editor input end up in
	 * rendered titles and descriptions, so they must never reach the page as
	 * markup. Existing entities (e.g. `&ndash;` in a title template) are kept.
	 */
	private static function _markup (?string $text): Markup
	{
		return new Markup(
			htmlspecialchars(
				(string) $text,
				ENT_QUOTES | ENT_SUBSTITUTE,
				'UTF-8',
				false
			),
			'utf8'
		);
	}

	private function _getSetting ($handle)
	{
		return empty($this->_fieldSettings[$handle])
			? $this->_seoSettings[$handle]
			: $this->_fieldSettings[$handle];
	}

	/**
	 * Gets the social metadata fallback
	 *
	 * @return array
	 */
	private function _getSocialFallback ()
	{
		$image = null;

		if (Craft::$app->getRequest()->getIsSiteRequest())
		{
			$assets        = Craft::$app->assets;
			$fieldFallback = $this->_fieldSettings['socialImage'];

			$id = !empty($fieldFallback)
				? (int) $fieldFallback[0]
				: (int) ($this->_seoSettings['socialImage'][0] ?? 0);

			// An image the element already has comes before the stock fallback
			$image = $this->_getElementImage();

			if ($image === null && $id) {
				// Every element in a listing shares the same fallback image.
				$key = $id . ':' . Craft::$app->getSites()->getCurrentSite()->id;
				if (!array_key_exists($key, self::$_fallbackImages))
					self::$_fallbackImages[$key] = $assets->getAssetById($id);
				$image = self::$_fallbackImages[$key];
			}
		}

		return [
			'title'       => $this->title,
			'description' => $this->description,
			'image'       => $image,
		];
	}

	/**
	 * The first image in the element's own assets field named by the SEO
	 * field's "Social Image Field" setting, if it has one.
	 */
	private function _getElementImage (): ?Asset
	{
		$handle = $this->_fieldSettings['socialImageField'] ?? null;

		if ($this->_element === null || !is_string($handle) || trim($handle) === '')
			return null;

		try {
			$value = $this->_element->getFieldValue(trim($handle));
		} catch (\Throwable $e) {
			// Not every element the SEO field is on has to have that field
			return null;
		}

		if ($value instanceof ElementQueryInterface)
			$value = $value->one();
		elseif ($value instanceof \Traversable || is_array($value)) {
			$first = null;
			foreach ($value as $first)
				break;
			$value = $first;
		}

		return $value instanceof Asset && $value->kind === Asset::KIND_IMAGE
			? $value
			: null;
	}

	/**
	 * Returns an array for variables for rendering
	 *
	 * @return array
	 */
	private function _getVariables ()
	{
		$variables = $this->_overrideObject;

		if ($this->_element !== null)
		{
			foreach ($this->_element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
				// Resolving another SEO field here would recursively normalise both fields.
				if ($field instanceof SeoField)
					continue;
				$name = $field->handle;

				if ($name !== $this->_handle)
					$variables[$name] = $this->_element->$name ?? null;
			}

			if (!array_key_exists('title', $variables) && $this->_element->hasProperty('title'))
				$variables['title'] = $this->_element->title;

			if (!array_key_exists('type', $variables) && $this->_element->hasMethod('getType'))
				$variables['type'] = $this->_element->getType();

			if (!array_key_exists('section', $variables) && $this->_element->hasMethod('getSection'))
				$variables['section'] = $this->_element->getSection();

			if (!array_key_exists('site', $variables) && $this->_element->hasMethod('getSite'))
				$variables['site'] = $this->_element->getSite();

			if (!array_key_exists('author', $variables) && $this->_element->hasMethod('getAuthor'))
				$variables['author'] = $this->_element->getAuthor();
		}

		return $variables;
	}

	/**
	 * @param $template
	 * @param $variables
	 *
	 * @return string
	 * @throws \Throwable
	 */
	private function _render ($template, $variables)
	{
		$craft = Craft::$app;

		if ($template === null)
			return '';

		try {
			if (!$craft->request->isCpRequest || !$this->_element)
				return $this->_renderObjectTemplate($template, $variables);

			$site = $craft->sites->currentSite;
			$mode = $craft->view->getTemplateMode();
			try {
				$craft->sites->setCurrentSite($this->_element->site);
				$craft->view->setTemplateMode(View::TEMPLATE_MODE_SITE);
				return $this->_renderObjectTemplate($template, $variables);
			} finally {
				$craft->sites->setCurrentSite($site);
				$craft->view->setTemplateMode($mode);
			}
		} catch (\Exception $e) {
			Craft::warning('Unable to render SEO template (' . get_class($e) . ').', __METHOD__);
			return '';
		}
	}

	private function _renderObjectTemplate (string $template, mixed $object): string
	{
		$str = Craft::$app->view->renderObjectTemplate($template, $object);

		// Craft trims whitespace which isn't what we want, so we'll restore it
		preg_match_all('/^(?<s>\s+)|(?<e>\s+)$/m', $template, $matches, PREG_SET_ORDER);

		return @$matches[0]['s'] . $str . @$matches[1]['e'];
	}

}
