<?php

namespace ether\seo\services;

use Craft;
use craft\base\Component;
use craft\elements\Category;
use craft\elements\Entry;
use craft\helpers\DateTimeHelper;
use craft\helpers\UrlHelper;
use ether\seo\helpers\PublicUrl;
use ether\seo\models\Sitemap;
use ether\seo\fields\SeoField;
use ether\seo\records\SitemapRecord;
use ether\seo\Seo;
use DOMDocument;
use DOMElement;
use DomainException;
use RuntimeException;
use Throwable;

class SitemapService extends Component
{

	// Get & Save Sitemap
	// =========================================================================

	public function getSitemap ()
	{
		$sitemapRaw = SitemapRecord::find()->all();
		$sitemap = [];

		/** @var SitemapRecord $row */
		foreach ($sitemapRaw as $row)
		{
			if (!array_key_exists($row->group, $sitemap))
				$sitemap[$row->group] = [];

			if ($row->group === 'customUrls')
				$sitemap[$row->group][] = $row;
			else
				$sitemap[$row->group][$row->url] = $row;
		}

		return $sitemap;
	}

	/** A deterministic revision for the form, including removed custom URLs. */
	public function revision (array $sitemap): string
	{
		$rows = [];
		foreach ($sitemap as $group) {
			foreach ($group as $record)
				$rows[$record->id] = $record->getAttributes(['group', 'url', 'frequency', 'priority', 'enabled']);
		}
		ksort($rows);
		return hash('sha256', serialize($rows));
	}

	public function saveSitemap ($data, ?string &$error = null)
	{
		try {
			Craft::$app->getDb()->transaction(function () use ($data) {
				$current = $this->getSitemap();
				if (!is_array($data) || ($data['revision'] ?? null) !== $this->revision($current))
					throw new DomainException('Incomplete or outdated sitemap. Reload before saving.');

				$groups = [
					'sections' => $this->getValidSections(),
					'categories' => $this->getValidCategories(),
					'productTypes' => $this->getValidProductTypes(),
					'customUrls' => [],
				];
				$old = [];
				foreach ($current as $group => $records) {
					foreach ($records as $record)
						$old[$record->id] = $record;
				}

				$pending = [];
				foreach ($groups as $group => $sources) {
					$rows = $data[$group] ?? null;
					if ($rows === '')
						$rows = [];
					if (!is_array($rows))
						throw new DomainException('Incomplete sitemap. Reload before saving.');

					$custom = $group === 'customUrls';
					$expected = [];
					foreach ($sources as $source)
						$expected[$source->id] = true;

					$position = 0;
					foreach ($rows as $key => $row) {
						$position++;
						$message = "Check sitemap row $position in $group.";
						if (!is_array($row) || !is_scalar($row['id'] ?? null) ||
							!is_scalar($row['url'] ?? null) || !is_string($row['frequency'] ?? null) ||
							!is_numeric($row['priority'] ?? null) ||
							!in_array($row['enabled'] ?? false, [true, false, 0, 1, '0', '1', 'on', ''], true))
							throw new DomainException($message);

						$id = (string)$row['id'];
						$url = (string)$row['url'];
						if ($custom) {
							if (!PublicUrl::onSite($url))
								throw new DomainException("Use a site path or a URL on one of your sites for custom URL $position.");
						} else {
							if (!isset($expected[$key]) || $url !== (string)$key ||
								$id !== (string)($current[$group][$key]->id ?? -1))
								throw new DomainException($message);
							unset($expected[$key]);
						}

						$model = new Sitemap([
							'group' => $group,
							'url' => $url,
							'frequency' => $row['frequency'],
							'priority' => $row['priority'],
							'enabled' => (bool)($row['enabled'] ?? false),
						]);
						if (!$model->validate())
							throw new DomainException($message);

						$record = $id === '-1' ? new SitemapRecord() : ($old[$id] ?? null);
						if (!$record || (!$record->isNewRecord && $record->group !== $group))
							throw new DomainException($message);
						unset($old[$id]);
						$record->setAttributes($model->getAttributes(), false);
						$pending[] = $record;
					}

					if ($expected)
						throw new DomainException('Incomplete sitemap group. Reload before saving.');
				}

				// Do not delete settings for temporarily unavailable sections or plugins.
				foreach ($old as $record) {
					if ($record->group === 'customUrls' && $record->delete() !== 1)
						throw new RuntimeException();
				}
				foreach ($pending as $record) {
					if (($record->isNewRecord || $record->getDirtyAttributes()) && !$record->save())
						throw new RuntimeException();
				}
			});
			return true;
		} catch (DomainException $e) {
			$error = $e->getMessage();
		} catch (Throwable $e) {
			Craft::error('Sitemap update rolled back.', __METHOD__);
			$error = 'Could not save sitemap. The previous configuration was retained.';
		}
		return false;
	}

	// Get Sections
	// =========================================================================

	public function getValidSections ()
	{
		return array_filter(
			Craft::$app->entries->getAllSections(),
			[$this, '_filterOutNoUrls']
		);
	}

	public function getValidCategories ()
	{
		return array_filter(
			Craft::$app->categories->getAllGroups(),
			[$this, '_filterOutNoUrls']
		);
	}

	public function getValidProductTypes ()
	{
		if (!Seo::$commerceInstalled) return [];

		return array_filter(
			\craft\commerce\Plugin::getInstance()->productTypes->getAllProductTypes(),
			[$this, '_filterOutNoUrls']
		);
	}

	// Sitemap XML
	// =========================================================================

	/** @var DOMDocument */
	private $_document;

	/** @var DOMElement */
	private $_urlSet;

	// Index
	// -------------------------------------------------------------------------

	/** @var DOMElement */
	private $_index;

	/**
	 * @throws \yii\base\Exception
	 */
	public function index ()
	{
		$this->_createDocument(false);

		// Add the Sitemap Index
		$this->_index = $this->_document->createElement('sitemapindex');
		$this->_index->setAttribute(
			'xmlns',
			'http://www.sitemaps.org/schemas/sitemap/0.9'
		);
		$this->_index->setAttribute(
			'xmlns:xhtml',
			'http://www.w3.org/1999/xhtml'
		);
		$this->_document->appendChild($this->_index);

		// Get the saved sitemap data
		$sitemapData = $this->getSitemap();

		// Generate Loop: Sections
		$this->_generateLoop(
			'sections',
			$this->getValidSections(),
			$sitemapData
		);

		// Generate Loop: Categories
		$this->_generateLoop(
			'categories',
			$this->getValidCategories(),
			$sitemapData
		);

		// Generate Loop: Product Types
		$this->_generateLoop(
			'productTypes',
			$this->getValidProductTypes(),
			$sitemapData
		);

		// Generate: Custom
		if (array_key_exists('customUrls', $sitemapData))
			$this->_generateIndex('custom', 0);

		return $this->_document->saveXML();
	}

	// Core
	// -------------------------------------------------------------------------

	/**
	 * @param array $variables
	 *
	 * @return string
	 * @throws \yii\base\Exception
	 */
	public function core (array $variables)
	{
		$this->_createDocument();
		$group = $variables['section'] ?? null;
		$id = $variables['id'] ?? null;
		$page = $variables['page'] ?? null;
		$limit = $this->pageSize();
		if (!in_array($group, ['sections', 'categories', 'productTypes'], true) ||
			($group === 'productTypes' && !Seo::$commerceInstalled) ||
			!$this->validNumber($id, 1) || !$this->validNumber($page, 0) ||
			$page > intdiv(2147483647, $limit))
			return $this->_document->saveXML();

		$config = $this->getSitemap()[$group][$id] ?? null;
		if (!$config || !$config->enabled)
			return $this->_document->saveXML();

		$site = Craft::$app->sites->currentSite;
		$query = $this->criteria($group, (int)$id, $site->id);
		$items = $query->offset($page * $limit)->limit($limit)->all();
		$nodes = [];
		foreach ($items as $item) {
			if (!$this->eligible($item))
				continue;
			$node = $nodes[$item->id] = $this->_document->createElement('url');
			$this->_urlSet->appendChild($node);
			$this->appendText($node, 'loc', $item->url);
			$this->appendText($node, 'lastmod', DateTimeHelper::toIso8601($item->dateUpdated));
			$this->appendText($node, 'changefreq', $config->frequency);
			$this->appendText($node, 'priority', $config->priority);
		}

		if ($nodes && !Seo::$i->getSettings()->removeAlternateUrls) {
			// Resolve actual published translations, including their own SEO field layout.
			foreach (Craft::$app->sites->getAllSites(false) as $other) {
				if ($other->id === $site->id || $other->language === $site->language || !$other->hasUrls)
					continue;
				$translations = $this->criteria($group, (int)$id, $other->id)
					->id(array_keys($nodes))->all();
				foreach ($translations as $translation) {
					if (!$this->eligible($translation))
						continue;
					$alt = $this->_document->createElement('xhtml:link');
					$alt->setAttribute('rel', 'alternate');
					$alt->setAttribute('hreflang', str_replace('_', '-', $other->language));
					$alt->setAttribute('href', PublicUrl::clean($translation->url));
					$nodes[$translation->id]->appendChild($alt);
				}
			}
		}

		return $this->_document->saveXML();
	}

	private function eligible ($item): bool
	{
		if (!PublicUrl::valid($item->url))
			return false;
		foreach ($item->getFieldLayout()?->getCustomFields() ?? [] as $field) {
			if ($field instanceof SeoField) {
				$seo = $item->getFieldValue($field->handle);
				if (in_array('noindex', $seo->advanced['robots'] ?? [], true))
					return false;
			}
		}
		return true;
	}

	public function custom ()
	{
		$this->_createDocument();
		foreach ($this->getSitemap()['customUrls'] ?? [] as $custom) {
			if (!$custom->enabled || !PublicUrl::onSite($custom->url))
				continue;
			// Earlier versions published full URLs as entered. Keep those on our own hosts.
			$loc = preg_match('~^https?://~i', $custom->url)
				? $custom->url
				: UrlHelper::siteUrl($custom->url);
			$node = $this->_document->createElement('url');
			$this->appendText($node, 'loc', $loc);
			$this->appendText($node, 'changefreq', $custom->frequency);
			$this->appendText($node, 'priority', $custom->priority);
			$this->_urlSet->appendChild($node);
		}
		return $this->_document->saveXML();
	}

	private function appendText (DOMElement $parent, string $name, string $value): void
	{
		$node = $this->_document->createElement($name);
		$node->appendChild($this->_document->createTextNode(
			$name === 'loc' ? PublicUrl::clean($value) : $value
		));
		$parent->appendChild($node);
	}

	private function _filterOutNoUrls ($thing)
	{
		foreach ($thing->getSiteSettings() as $siteSettings)
			if ($siteSettings->hasUrls)
				return true;

		return false;
	}

	// Helpers: XML
	// -------------------------------------------------------------------------

	/**
	 * Creates the XML document
	 *
	 * @param bool $withUrlSet - Will append the URLSet if true
	 */
	private function _createDocument ($withUrlSet = true)
	{
		// Create the XML Document
		$document = new DOMDocument('1.0', 'utf-8');

		// Pretty print for debugging
		if (Craft::$app->config->general->devMode)
			$document->formatOutput = true;

		if ($withUrlSet)
		{
			$urlSet = $document->createElement('urlset');
			$urlSet->setAttribute(
				'xmlns',
				'http://www.sitemaps.org/schemas/sitemap/0.9'
			);
			$urlSet->setAttribute(
				'xmlns:xhtml',
				'http://www.w3.org/1999/xhtml'
			);
			$document->appendChild($urlSet);
			$this->_urlSet = $urlSet;
		}

		$this->_document = $document;
	}

	private function validNumber ($value, int $min): bool
	{
		return (is_int($value) || is_string($value)) &&
			filter_var($value, FILTER_VALIDATE_INT, ['options' => [
				'min_range' => $min, 'max_range' => 2147483647,
			]]) !== false;
	}

	private function pageSize (): int
	{
		$limit = Seo::$i->getSettings()->sitemapLimit;
		return $this->validNumber($limit, 1) ? min((int)$limit, 50000) : 1000;
	}

	protected function criteria (string $group, int $id, int $siteId)
	{
		$query = match ($group) {
			'sections' => Entry::find()->sectionId($id),
			'categories' => Category::find()->groupId($id),
			'productTypes' => \craft\commerce\elements\Product::find()->typeId($id),
		};
		return $query->siteId($siteId);
	}

	private function _generateLoop ($handle, $data, $sitemapData)
	{
		if (!array_key_exists($handle, $sitemapData))
			return;

		foreach ($data as $item)
			if (array_key_exists($item->id, $sitemapData[$handle]))
				if ($sitemapData[$handle][$item->id]->enabled)
					$this->_generateIndex($handle, $item->id);
	}

	/**
	 * @param $group
	 * @param $id
	 *
	 * @throws \yii\base\Exception
	 */
	private function _generateIndex ($group, $id)
	{
		if ($group === 'custom') {
			$record = SitemapRecord::find()->where(['group' => 'customUrls', 'enabled' => true])
				->orderBy(['dateUpdated' => SORT_DESC])->one();
			if (!$record)
				return;
			$last = DateTimeHelper::toIso8601($record->dateUpdated);
			$pages = 1;
		} else {
			$query = $this->criteria($group, (int)$id, Craft::$app->sites->currentSite->id);
			$pages = ceil($query->count() / $this->pageSize());
			$last = $query->orderBy(['elements.dateUpdated' => SORT_DESC])->one()?->dateUpdated?->format('c');
		}

		for ($i = 0; $i < $pages; ++$i)
		{
			$sitemap = $this->_document->createElement('sitemap');
			$this->_index->appendChild($sitemap);

			$this->appendText($sitemap, 'loc', $this->_indexUrl($group, $id, $i));
			if ($last)
				$this->appendText($sitemap, 'lastmod', $last);
		}
	}

	/**
	 * @param $group
	 * @param $id
	 * @param $page
	 *
	 * @return string
	 * @throws \yii\base\Exception
	 */
	private function _indexUrl ($group, $id, $page)
	{
		$sitemapName = Seo::$i->getSettings()->sitemapName;

		return UrlHelper::siteUrl(
			$sitemapName . '_' . $group
			. ($id > 0 ? '_' . $id : '')
			. ($id > 0 ? '_' . $page : '')
			. '.xml'
		);
	}

}
