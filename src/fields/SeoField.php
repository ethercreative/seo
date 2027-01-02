<?php

namespace ether\seo\fields;

use craft\base\ElementInterface;
use craft\base\Field;
use craft\base\PreviewableFieldInterface;
use craft\elements\Entry;
use craft\errors\GqlException;
use craft\gql\TypeLoader;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\helpers\Html;
use craft\models\Section;
use ether\seo\helpers\PreviewContext;
use ether\seo\models\data\SeoData;
use ether\seo\models\data\SocialData;
use ether\seo\Seo;
use ether\seo\web\assets\SeoFieldAsset;
use ether\seo\web\assets\SeoFieldSettingsAsset;
use yii\base\InvalidConfigException;
use yii\db\Schema;

class SeoField extends Field implements PreviewableFieldInterface
{

	// Props
	// =========================================================================

	// Static
	// -------------------------------------------------------------------------

	public static $defaultFieldSettings = [
		'titleSuffix' => null,
		'suffixAsPrefix' => false,

		'title' => [],
		'description' => '',

		'socialImage' => null,
		'socialImageField' => null,
		'hideSocial' => false,
		'robots' => [],
	];

	// Instance
	// -------------------------------------------------------------------------

	/**
	 * @var string
	 * @deprecated
	 */
	public $titleSuffix;

	/**
	 * @var bool
	 * @deprecated
	 */
	public $suffixAsPrefix;

	/** @var array */
	public $title;

	/** @var string */
	public $description;

	/** @var mixed */
	public $socialImage;

	/**
	 * @var string|null Handle of an assets field on the element. Its first
	 *   image is used when the author hasn't chosen a social image.
	 */
	public $socialImageField;

	/** @var boolean */
	public $hideSocial;

	/** @var array */
	public $robots;

	// Public Functions
	// =========================================================================

	// Static
	// -------------------------------------------------------------------------

	public static function displayName (): string
	{
		return \Craft::t('seo', 'SEO');
	}

	public static function hasContentColumn (): bool
	{
		return true;
	}

	public static function icon (): string
	{
		return 'award';
	}

	// Instance
	// -------------------------------------------------------------------------

	public function getContentColumnType (): array|string
	{
		return Schema::TYPE_TEXT;
	}

    /**
     * @return array
     */
	public function getContentGqlType (): \GraphQL\Type\Definition\Type|array
    {
        return [
            'name' => $this->handle,
            'type' => \ether\seo\gql\SeoData::getType(),
        ];
    }

	public function normalizeValue (mixed $value, ?\craft\base\ElementInterface $element = null): mixed
	{
		if ($value instanceof SeoData)
			return $value;

		if (is_string($value))
			$value = Json::decodeIfJson($value);

		if (is_string($value))
			$value = ['title' => $value];

		return new SeoData($this, $element, is_array($value) ? $value : []);
	}

	/**
	 * @param SeoData               $value
	 * @param ElementInterface|null $element
	 *
	 * @return string
	 * @throws InvalidConfigException
	 * @throws \Twig\Error\LoaderError
	 * @throws \yii\base\Exception
	 */
	public function getInputHtml (mixed $value, ?\craft\base\ElementInterface $element = null): string
	{
		if (!$element) return '';

		// Variables
		// ---------------------------------------------------------------------
		$craft = \Craft::$app;
		$namespaceId = $craft->view->namespaceInputId($this->id);

		$settings = $this->getSettings();
		$settingsGlobal = Seo::$i->getSettings();

		$isHome = $element->getIsHomepage();
		$isNew = $element->getId() === null;
		$isSingle = $element instanceof Entry
			&& $element->sectionId
			&& $element->getSection()?->type === Section::TYPE_SINGLE;

		// The keyword checklist reads the element's first preview target, so it
		// works for anything Craft can preview: entries, categories, products...
		try {
			$hasPreview = !empty($element->getPreviewTargets());
		} catch (\Throwable $e) {
			$hasPreview = false;
		}

		// URL & Title Suffix
		// ---------------------------------------------------------------------

		$titleTemplate = $settings['title'] ?? $settingsGlobal['title'];

		// Always the element's own site, which is not necessarily the site the
		// control panel is being browsed on.
		try {
			$siteUrl = $element->getSite()->getBaseUrl();
		} catch (\Throwable $e) {
			$siteUrl = null;
		}
		$siteUrl = $siteUrl ?: UrlHelper::siteUrl();

		$url = (string)($element->getUrl() ?? $siteUrl);
		$slug = (string)$element->slug;

		// Only offer the slug as its own (live-updating) part of the snippet URL
		// when the URL really ends with it. Singles and custom URI formats don't.
		$urlPrefix = $url;
		$trimmedUrl = rtrim($url, '/');
		$slugInUrl = !$isHome && $slug !== '' && str_ends_with($trimmedUrl, '/' . $slug);
		if ($slugInUrl)
			$urlPrefix = substr($trimmedUrl, 0, -strlen($slug));

		// Social URL
		// ---------------------------------------------------------------------

		$socialPreviewUrl = parse_url($siteUrl, PHP_URL_HOST) ?: '';
		if (str_starts_with($socialPreviewUrl, 'www.'))
			$socialPreviewUrl = substr($socialPreviewUrl, 4);

		// Advanced
		// ---------------------------------------------------------------------

		$defaultRobots = array_key_exists('robots', $settings)
			? $settings['robots']
			: [];

		// Render
		// ---------------------------------------------------------------------

		$hideSocial = array_key_exists('hideSocial', $settings)
			? $settings['hideSocial']
			: false;

		$renderData = [
			'seoPreview' => PreviewContext::sign($element, $this->handle, $this->id),
		];

		$fieldNamespace = $element->getFieldParamNamespace() ?: 'fields';
		$seoOptions = Json::htmlEncode([$namespaceId, compact(
			'fieldNamespace',
			'hasPreview',
			'isNew',
			'renderData'
		)]);

		$craft->view->registerAssetBundle(SeoFieldAsset::class);
		$craft->view->registerJs(
			"new SeoField(...{$seoOptions})"
		);

		return $craft->view->renderTemplate(
			'seo/_seo/fieldtype',
			[
				'id' => $this->id,
				'name' => $this->handle,
				'value' => $value,
				'titleTemplate' => $titleTemplate,
				'hasPreview' => $hasPreview,
				'url' => $url,
				'urlPrefix' => $urlPrefix,
				'slugInUrl' => $slugInUrl,
				'slug' => $slug,
				'indexingBlocked' => Seo::$i->isIndexingBlocked(),
				'isPro' => true,

				'isNew' => $isNew,
				'isHome' => $isHome,
				'isSingle' => $isSingle,

				'siteUrl' => $siteUrl,
				'socialPreviewUrl' => $socialPreviewUrl,
				'hideSocial' => $hideSocial,

				'defaultRobots' => $defaultRobots,
			]
		);
	}

	/**
	 * @return null|string
	 * @throws \Twig\Error\LoaderError
	 * @throws \yii\base\Exception
	 */
	public function getSettingsHtml (): ?string
	{
		$view = \Craft::$app->view;
		$namespace = $view->getNamespace();
		$namespaceId = Html::namespaceId('', $namespace);

		$view->registerAssetBundle(SeoFieldSettingsAsset::class);
		$view->registerJs('new SeoFieldSettings(' . Json::htmlEncode($namespaceId) . ');');

		return $view->renderTemplate(
			'seo/_seo/settings',
			array_merge(
				[
					'settings' => $this,
					'globalSettings' => Seo::$i->getSettings(),
				],
				Seo::getFieldTypeSettingsVariables()
			)
		);
	}

	/**
	 * Text the author left at its default is not stored, so it keeps following
	 * the element from then on: title tokens follow the element's title, and
	 * social titles and descriptions follow the SEO title and description.
	 */
	public function serializeValue (mixed $value, ?ElementInterface $element = null): mixed
	{
		if (!$value instanceof SeoData)
			return parent::serializeValue($value, $element);

		$titleRaw = is_array($value->titleRaw) ? $value->titleRaw : [];
		if ($titleRaw) {
			$defaults = $value->getDefaultTitleTokens();
			foreach ($titleRaw as $key => $text) {
				if (isset($defaults[$key]) && is_scalar($text) && trim((string)$text) === trim($defaults[$key]))
					unset($titleRaw[$key]);
			}
		}

		$social = is_array($value->social) ? $value->social : [];
		$inherited = [
			'title' => trim((string)SeoData::plainText($value->title)),
			'description' => trim((string)SeoData::plainText($value->description)),
		];
		foreach ($social as $network => $data) {
			if (!$data instanceof SocialData)
				continue;
			foreach ($inherited as $name => $text) {
				if ($text === '' || !is_scalar($data->$name) || trim((string)$data->$name) !== $text)
					continue;
				if ($data === $value->social[$network])
					$social[$network] = $data = clone $data;
				$data->$name = '';
			}
		}

		if ($titleRaw !== $value->titleRaw || $social !== $value->social) {
			$value = clone $value;
			$value->titleRaw = $titleRaw;
			$value->social = $social;
		}

		return parent::serializeValue($value, $element);
	}

	public function getSearchKeywords (mixed $value, ElementInterface $element): string {
		/** @var SeoData $value */
		return SeoData::plainText($value->title) . ' ' . SeoData::plainText($value->description);
	}

	public function getTableAttributeHtml (
		mixed $value,
		ElementInterface $element
	): string {
		return $this->getPreviewHtml($value, $element);
	}

	/**
	 * What element indexes and cards show for the field: one dot per focus
	 * keyword, in the colour of its rating. Craft 5 asks for this in place of
	 * `getTableAttributeHtml()`.
	 */
	public function getPreviewHtml (mixed $value, ElementInterface $element): string
	{
		$ratings = [
			'poor'    => ['#ff4750', 'Poor'],
			'average' => ['#ffab47', 'Average'],
			'good'    => ['#3eda80', 'Good'],
			'neutral' => ['#ccc', 'Unranked'],
		];

		// Dots after the first sit over the edge of the one before, each with
		// a white ring so they stay distinct.
		$dot = static function (string $rating, string $title, bool $overlap = false) use ($ratings) {
			[$colour, $label] = $ratings[$rating] ?? $ratings['neutral'];
			$title = $title === '' ? $label : $title . ': ' . $label;

			return Html::tag('span', '', [
				'class' => 'status active',
				'style' => [
					'position' => 'relative',
					'background' => $colour,
					'margin-inline-start' => $overlap ? '-5px' : '0',
					'margin-inline-end' => '0',
					'box-shadow' => '0 0 0 2px #fff',
				],
				'title' => $title,
				'role'  => 'img',
				'aria-label' => $title,
			]);
		};

		$keywords = $value instanceof SeoData && is_array($value->keywords) ? $value->keywords : [];
		$keywords = array_values(array_filter(
			$keywords,
			static fn ($keyword) => is_array($keyword) && is_string($keyword['keyword'] ?? null) && $keyword['keyword'] !== ''
		));

		// Show the first four; the last dot's tooltip says how many more there are
		$more = count($keywords) - 4;
		$html = '';

		foreach (array_slice($keywords, 0, 4) as $i => $keyword) {
			$title = $keyword['keyword'];
			if ($i === 3 && $more > 0)
				$title .= ' (+' . $more . ' more)';
			$html .= $dot((string)($keyword['rating'] ?? 'neutral'), $title, $i > 0);
		}

		if ($html !== '')
			return $html;

		return $dot($value instanceof SeoData ? (string)$value->score : 'neutral', '');
	}

}
