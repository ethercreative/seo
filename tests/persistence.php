<?php

// Real ActiveRecord writes in a disposable in-memory database. No Craft site.
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/security.php';

use ether\seo\records\RedirectRecord;
use ether\seo\services\RedirectsService;
use ether\seo\services\SitemapService;
use ether\seo\fields\SeoField;
use ether\seo\Seo;

$site = Craft::$app = new class {
	public $db, $sites, $currentSite, $config, $general, $request, $assets, $view;
	public array $body = [];
	public function getBodyParam($name, $default = null) { return $this->body[$name] ?? $default; }
	public function getRequiredBodyParam($name) { return $this->body[$name]; }
	public $response, $env = 'production';
	public function getResponse() { return $this->response; }
	public function resolve() { return ['test', ['variables' => []]]; }
	public function getAbsoluteUrl() { return 'https://example.org/path?a=1&testToken=test&x-craft-preview=draft&b=2'; }
	public function getFullPath() { return 'news/p2'; }
	public function getPathInfo() { return 'news'; }
	public $pathParam = null;
	public $charset = "UTF-8";
	public $id = 1, $language = 'en-US', $devMode = false, $hasUrls = true;
	public $tokenParam = 'testToken', $siteToken = 'siteToken';
	public $omitScriptNameInUrls = true, $addTrailingSlashesToUrls = false;
	public $isCpRequest = false;
	public function getDb() { return $this->db; }
	public function getConfig() { return $this; }
	public function getGeneral() { return $this; }
	public function getRequest() { return $this; }
	public function getSites() { return $this; }
	public function getCurrentSite() { return $this; }
	public function getBaseUrl() { return 'https://example.org/'; }
	public function getIsSiteRequest() { return true; }
	public function getSiteToken() { return null; }
	public function getToken() { return null; }
	public function getIsPreview() { return false; }
	public function getSiteById($id) { return in_array($id, [1, 2]) ? $this : null; }
	public bool $withFolderSite = false;
	public function getAllSites($disabled) {
		$sites = [$this, new class {
			public $id = 2, $language = 'fr', $hasUrls = true;
			public function getBaseUrl() { return 'https://example.fr/'; }
		}];
		if ($this->withFolderSite) $sites[] = new class {
			public $id = 3, $language = 'nl', $hasUrls = true;
			public function getBaseUrl() { return 'https://example.nl/nl/'; }
		};
		return $sites;
	}
	public function format($message) { return $message; }
	public function getI18n() { return $this; }
	public function translate($category, $message) { return $message; }
	public function getTimeZone() { return 'UTC'; }
};
$site->sites = $site->currentSite = $site->config = $site->general = $site->request = $site;
$site->view = $app->view;
$db = $site->db = new yii\db\Connection(['dsn' => 'sqlite::memory:']);
$db->createCommand('CREATE TABLE seo_redirects (
	id INTEGER PRIMARY KEY, uri TEXT, "to" TEXT, type TEXT, siteId INTEGER, "order" INTEGER,
	dateCreated TEXT, dateUpdated TEXT, uid TEXT
)')->execute();
$db->createCommand('CREATE TABLE seo_sitemap (
	id INTEGER PRIMARY KEY, "group" TEXT, url TEXT, frequency TEXT, priority REAL, enabled BOOLEAN,
	dateCreated TEXT, dateUpdated TEXT, uid TEXT
)')->execute();

$rules = new RedirectsService();
$id = $rules->save(0, 'start', 'home', 301, 'null');
check(is_numeric($id), "Single save: $id");
check($rules->save('0', 'start', 'welcome', '302', false, $id) == $id, 'Retain ID');
check(is_numeric($rules->save(0, 'start', 'another', '301', 2)), 'Same path on another site');
check($rules->findRedirectByPath('start') === ['to' => 'https://example.org/welcome', 'type' => 302], 'Site scope');
check(!is_numeric($rules->save(1, 'start', 'other', '301')), 'Duplicate URI');
check(!is_numeric($rules->save(1, 'unknown', 'other', '301', 9)), 'Unknown site');
check(!is_numeric($rules->save(1, 'unknown', 'other', '303')), 'Status');
check(!is_numeric($rules->save(1, 'unknown', '//example.org', '301')), 'Ambiguous target');
check(!is_numeric($rules->save(1, 'unknown', str_repeat('a', 256), 301)), 'Column length');
[$rows, $error] = $rules->bulk("\"old,1\",new,302\r\nold/([0-9]+),https://example.net/new/$1\n", ',', 301, 'null');
check(!$error && count($rows) === 2, "CSV: $error");
check($rules->findRedirectByPath('old/12')['to'] === 'https://example.net/new/12', 'External capture');
check($rules->findRedirectByPath('old,1')['type'] === 302, 'Quoted path');
check(!is_numeric($rules->save(2, 'start', 'new', 301, false, $rows[0]['id'])), 'Duplicate edit');
check(!$rules->sort([['id' => $id, 'order' => 1], ['id' => $rows[0]['id'], 'order' => 0]]), 'Sort');
check($rules->sort([['id' => $id, 'order' => 2], ['id' => 999, 'order' => 0]]) !== false, 'Missing sort ID');
check(RedirectRecord::findOne($id)->order == 1, 'Sort rollback');

$db->pdo->exec("CREATE TRIGGER reject_redirect BEFORE INSERT ON seo_redirects
	WHEN NEW.uri = 'stop' BEGIN SELECT RAISE(ABORT, 'fixture'); END");
foreach (["a,b\nstop,c", "a,b\na,c", "a,b\nincomplete", "a,b\nsecond,c,400"] as $csv) {
	[$rows, $error] = $rules->bulk($csv, ',', 301, null);
	check($error && !$rows && !RedirectRecord::findOne(['uri' => 'a']), 'Import must be atomic');
}
check(!$rules->delete($id) && !RedirectRecord::findOne($id), 'Delete');
check(is_numeric($rules->save(2, '/docs/index', '/new/docs', '301')), 'Leading slash and normal path');
check($rules->findRedirectByPath('docs/index')['to'] === 'https://example.org/new/docs', 'Literal redirect');
check(is_numeric($rules->save(2, '/docs/regions/us', 'usa', '301')), 'Path ending with modifier letters');
check(is_numeric($rules->save(3, '/^archive-([0-9]+)$/i', 'past/$1', '302')), 'Delimited pattern');
check($rules->findRedirectByPath('ARCHIVE-99')['to'] === 'https://example.org/past/99', 'Explicit capture');
check(!is_numeric($rules->save(4, '/^broken($/i', 'past', '302')), 'Invalid pattern');
check(is_numeric($rules->save(4, 'from/(.*)', '$1', '301')), 'Local capture');
check(!$rules->findRedirectByPath('from/https://example.org/'), 'Local capture stays local');
check(!is_numeric($rules->save(4, 'host/(.*)', 'https://$1/path', '301')), 'Fixed external host');
check(is_numeric($rules->save(5, str_repeat('a', 255), 'home', 301)), 'Exact column limit');

// Visitors arrive with campaign tags, and rules are often written with a leading slash.
check($rules->findRedirectByPath('docs/index?utm_source=mail')['to'] === 'https://example.org/new/docs?utm_source=mail',
	'Query string carried to the destination');
check($rules->findRedirectByPath('docs/regions/us')['to'] === 'https://example.org/usa', 'Modifier letters are a path');
check(is_numeric($rules->save(6, '/contact/us', 'contact', '301')), 'Short path ending with modifier letters');
check($rules->findRedirectByPath('contact/us')['to'] === 'https://example.org/contact', 'Short path matches itself');
check(!$rules->findRedirectByPath('we/contact/them'), 'Path rule is not a loose pattern');
check(is_numeric($rules->save(7, '/old-shop/(.*)', 'shop/$1', '301')), 'Leading slash pattern');
check($rules->findRedirectByPath('old-shop/hats?size=l')['to'] === 'https://example.org/shop/hats?size=l',
	'Leading slash capture');
check(is_numeric($rules->save(8, 'promo?code=1', 'offers', '301')), 'Rule with its own query');
check($rules->findRedirectByPath('promo?code=1')['to'] === 'https://example.org/offers', 'Query rule matches exactly');
check(!$rules->findRedirectByPath('promo?code=2'), 'Query rule ignores other queries');
// A destination that starts with another site's folder goes to that site
$site->withFolderSite = true;
$rules->save(26, 'en/home', 'nl/home', 301, 'null');
$rules->save(27, 'en/(.*)', 'nl/$1', 302, 'null');
$rules->save(28, 'netherlands', 'nl', 301, 'null');
$rules->save(29, 'nlnews', 'nlnews/latest', 301, 'null');
check($rules->findRedirectByPath('en/home')['to'] === 'https://example.nl/nl/home', 'Redirect to another site');
check($rules->findRedirectByPath('en/a/b?x=1')['to'] === 'https://example.nl/nl/a/b?x=1', 'Pattern to another site');
check($rules->findRedirectByPath('netherlands')['to'] === 'https://example.nl/nl', 'Another site\'s home');
check($rules->findRedirectByPath('nlnews')['to'] === 'https://example.org/nlnews/latest', 'Similar folder name stays on this site');
$site->withFolderSite = false;

// The control panel reads redirects a page at a time.
$everything = $rules->findPage('null', 0, null);
$first = $rules->findPage('null', 0, 2);
$second = $rules->findPage('null', 2, 2);
check($first['all'] === count($everything['rows']) && $first['total'] === $first['all'] && count($first['rows']) === 2,
	'First page of redirects');
check(array_column(array_merge($first['rows'], $second['rows']), 'id') === array_slice(array_column($everything['rows'], 'id'), 0, 4),
	'Pages follow on in matching order');
check($first['nextOrder'] === max(array_column($everything['rows'], 'order')) + 1, 'Next order is after every redirect');
$found = $rules->findPage('null', 0, 100, 'netherlands');
check($found['total'] === 1 && $found['rows'][0]['uri'] === 'netherlands' && $found['all'] === $first['all'],
	'Redirect search');
check($rules->findPage('null', 0, 100, 'nl/home')['total'] >= 1, 'Search covers destinations');
check($rules->findPage(2, 0, 100)['all'] === count(RedirectRecord::findAll(['siteId' => 2])), 'Page is per site');

// /llms.txt is only claimed once there is a template for it.
$routes = new craft\events\RegisterUrlRulesEvent();
Seo::$i->onRegisterSiteUrlRules($routes);
check(!isset($routes->rules['llms.txt']) && isset($routes->rules['robots.txt']), 'No llms.txt route by default');
Seo::$i->getSettings()->llmsTxt = "# {{ siteName }}";
$routes = new craft\events\RegisterUrlRulesEvent();
Seo::$i->onRegisterSiteUrlRules($routes);
check(($routes->rules['llms.txt'] ?? null) === 'seo/seo/llms', 'llms.txt route');
Seo::$i->getSettings()->llmsTxt = '';
Seo::$i->set('redirects', $rules);
$redirects = fixture(ether\seo\controllers\RedirectsController::class);
$redirects->response = new yii\web\Response();
$site->body = ['order' => '0', 'uri' => ' cp ', 'to' => 'destination', 'type' => '302', 'siteId' => '2'];
$result = $redirects->actionSave()->data;
check($result['success'] && $result['redirect']['uri'] === 'cp' && $result['redirect']['siteId'] === 2, 'Saved response');
unset($site->body['siteId']);
$site->body['id'] = $result['id'];
$site->body['to'] = 'updated';
check($redirects->actionSave()->data['redirect']['siteId'] === 2, 'Edit retained its original site');
$site->body = ['redirects' => "cp-a,ok\ncp-b", 'separator' => ',', 'siteId' => 'null', 'type' => '301'];
$result = $redirects->actionBulk()->data;
check(str_contains($result['error'], 'Row 2') && empty($result['success']), 'Import error contract');
$site->body['redirects'] = 'cp-a,ok';
$result = $redirects->actionBulk()->data;
check($result['success'] && $result['redirects'][0]['to'] === 'ok', 'Import success contract');
$site->body = ['id' => $result['redirects'][0]['id']];
check($redirects->actionDelete()->data['success'], 'Delete contract');
echo "Redirect persistence checks passed.\n";

// Substitute only Craft element lookups. Exercise the actual config records,
// transactions, DOM generation, site URLs and SEO layout checks.
$map = new class extends SitemapService {
	public $items = [];
	public function getValidSections() { return [(object)['id' => 7]]; }
	public function getValidCategories() { return []; }
	public function getValidProductTypes() { return []; }
	protected function criteria(string $group, int $id, int $siteId) {
		check($group === 'sections' && $id === 7, 'Unexpected group');
		return new class($this->items[$siteId]) {
			public $start = 0, $size = null;
			public function __construct(public array $items) {}
			public function id($ids) {
				$this->items = array_filter($this->items, fn($item) => in_array($item->id, $ids));
				return $this;
			}
			public function offset($offset) { $this->start = $offset; return $this; }
			public function limit($limit) { $this->size = $limit; return $this; }
			public function all() { return array_slice($this->items, $this->start, $this->size); }
			public function count() { return count($this->items); }
			public function orderBy($by) { return $this; }
			public function one() { return $this->items[0] ?? null; }
		};
	}
};
function item($id, $url, $handle, $hidden = false) {
	return new class($id, $url, $handle, $hidden) {
		public $dateUpdated;
		public function __construct(public $id, public $url, public $handle, public $hidden) {
			$this->dateUpdated = new DateTime('2026-01-01', new DateTimeZone('UTC'));
		}
		public function getFieldLayout() { return $this; }
		public function getCustomFields() {
			$field = fixture(SeoField::class);
			$field->handle = $this->handle;
			return [$field];
		}
		public function getFieldValue($key) {
			check($key === $this->handle, 'Wrong layout');
			return (object)['advanced' => ['robots' => $this->hidden ? ['noindex'] : []]];
		}
	};
}
function xmlValues($xml, $name) {
	$doc = new DOMDocument();
	check($doc->loadXML($xml, LIBXML_NONET), 'Invalid sitemap XML');
	$values = [];
	foreach ($doc->getElementsByTagName($name) as $node)
		$values[] = $name === 'link' ? $node->getAttribute('href') : $node->textContent;
	return $values;
}
$map->items[1] = [
	item(1, 'https://example.org/story?a=1&b=2', 'seo'),
	item(2, 'https://example.org/private', 'other', true),
	item(3, 'https://example.org/third', 'pageSeo'),
];
$map->items[2] = [
	item(1, 'https://example.fr/story', 'other'),
	item(3, 'https://example.fr/private', 'seo', true),
];
Seo::$i->getSettings()->sitemapLimit = 2;
$defaults = ['id' => '-1', 'frequency' => 'weekly', 'priority' => '0.0', 'enabled' => '1'];
$data = [
	'sections' => [7 => ['url' => '7'] + $defaults],
	'categories' => '', 'productTypes' => '',
	'customUrls' => [['url' => 'offers?a=1&b=2'] + $defaults],
	'revision' => $map->revision([]),
];
check($map->saveSitemap($data, $error), 'First sitemap save ' . $error);
check(!$map->saveSitemap($data), 'Stale revision');
$current = $map->getSitemap();
$data['sections'][7]['id'] = $current['sections'][7]->id;
$data['revision'] = $map->revision($current);
check(xmlValues($map->custom(), 'loc') === ['https://example.org/offers?a=1&b=2'], 'Custom XML');
// Full URLs saved by earlier versions stay published on our own hosts only.
$legacy = ['group' => 'customUrls', 'frequency' => 'weekly', 'priority' => 0.5, 'enabled' => 1];
foreach (['https://EXAMPLE.org/landing?a=1&testToken=x', 'https://example.fr/offre', 'https://example.net/away', '//example.org/x'] as $url)
	$db->createCommand()->insert('seo_sitemap', ['url' => $url] + $legacy)->execute();
check(xmlValues($map->custom(), 'loc') === [
	'https://example.org/offers?a=1&b=2', 'https://EXAMPLE.org/landing?a=1', 'https://example.fr/offre',
], 'Legacy absolute custom URLs');
$db->createCommand()->delete('seo_sitemap', ['like', 'url', '//'])->execute();
$absolute = $data;
$absolute['customUrls'] = [['url' => 'https://example.fr/offre'] + $defaults];
check($map->saveSitemap($absolute, $error), 'Save same-site absolute custom URL ' . $error);
check(xmlValues($map->custom(), 'loc') === ['https://example.fr/offre'], 'Same-site absolute custom XML');
$absolute = ['customUrls' => [['url' => 'offers?a=1&b=2'] + $defaults], 'revision' => $map->revision($map->getSitemap())] + $data;
check($map->saveSitemap($absolute, $error), 'Restore custom URL ' . $error);
$data['revision'] = $map->revision($map->getSitemap());
$first = ['section' => 'sections', 'id' => '7', 'page' => '0'];
check(xmlValues($map->core($first), 'loc') === ['https://example.org/story?a=1&b=2'], 'Per-layout noindex');
check(xmlValues($map->core($first), 'link') === ['https://example.fr/story'], 'Published alternate');
check(xmlValues($map->core(['page' => 1] + $first), 'link') === [], 'Noindex alternate');
check(xmlValues($map->core(['page' => 1] + $first), 'loc') === ['https://example.org/third'], 'Second page');
foreach ([['section' => 'productTypes'], ['page' => -1], ['page' => 2], ['page' => 'invalid'], ['id' => []]] as $change)
	check(xmlValues($map->core($change + $first), 'loc') === [], 'Invalid or empty page');
check(xmlValues($map->index(), 'loc') === [
	'https://example.org/sitemap_sections_7_0.xml',
	'https://example.org/sitemap_sections_7_1.xml',
	'https://example.org/sitemap_custom.xml',
], 'Index pagination');

$db->pdo->exec("CREATE TRIGGER reject_sitemap BEFORE INSERT ON seo_sitemap
	WHEN NEW.url = 'stop' BEGIN SELECT RAISE(ABORT, 'fixture'); END");
$data['sections'][7]['priority'] = '0.7';
$data['customUrls'][0]['url'] = 'stop';
check(!$map->saveSitemap($data, $error) && str_contains($error, 'retained'), 'Failed insert');
check($map->revision($map->getSitemap()) === $data['revision'], 'Rollback deletion and update');
$cp = fixture(ether\seo\controllers\SitemapController::class);
$form = new ReflectionMethod($cp, 'formValues');
$pending = $form->invoke($cp, $current, $data, $data['revision']);
check($pending['customUrls'][0]['url'] === 'stop' && $pending['sections'][7]['priority'] === '0.7', 'Retain submitted edits');
check($form->invoke($cp, $current, $data, 'newer') === $current, 'Reload stale submissions');
foreach ([
	['frequency' => 'invalid'], ['priority' => -1], ['priority' => 1.1],
	['enabled' => 'sometimes'], ['url' => 'https://example.net/'], ['id' => 9999],
] as $change) {
	$invalid = $data;
	$invalid['customUrls'] = [$change + ['url' => 'local'] + $defaults];
	check(!$map->saveSitemap($invalid, $error) && str_contains($error, '1'), 'Report invalid custom row');
	check($map->revision($map->getSitemap()) === $data['revision'], 'Unchanged after invalid row');
}
foreach (['sections', 'categories', 'productTypes', 'customUrls'] as $group) {
	$model = new ether\seo\models\Sitemap(['group' => $group, 'url' => '1',
		'priority' => 0, 'enabled' => false, 'frequency' => 'never']);
	check($model->validate(), "Valid sitemap group $group");
}
$config = new ether\seo\models\Settings();
foreach ([0, '1.5', 50001, 1, 50000] as $limit) {
	$config->sitemapLimit = $limit;
	check($config->validate(['sitemapLimit']) === in_array($limit, [1, 50000], true), 'Limit bounds');
}
$config->sitemapName = 'news/site-map';
check($config->validate(['sitemapName']), 'Nested sitemap name');
$config->sitemapName = 'news?query';
check(!$config->validate(['sitemapName']), 'Invalid sitemap name');
foreach (['sections', 'productTypes', 'customUrls', 'revision'] as $key) {
	$partial = $data;
	unset($partial[$key]);
	check(!$map->saveSitemap($partial), 'Incomplete snapshot');
}
$data['customUrls'] = '';
check($map->saveSitemap($data), 'Intentional clear');
check(xmlValues($map->custom(), 'loc') === [], 'Cleared custom URLs');
check((float)$map->getSitemap()['sections'][7]->priority === 0.7, 'Updated priority');
echo "Sitemap transaction and XML checks passed.\n";

Seo::$i->getSettings()->title = (new ether\seo\models\Settings())->title;
$meta = new ether\seo\models\data\SeoData();
check($meta->absolute === 'https://example.org/path?a=1&b=2', 'Public URL excludes preview parameters');
check($meta->canonical === 'https://example.org/news/p2', 'Keep pagination');
$site->response = new yii\web\Response();
$headers = $site->response->getHeaders();
$headers->add('Link', '<https://example.org/theme.css>; rel="preload"');
$service = new ether\seo\services\SeoService();
$service->injectCanonical();
$service->injectCanonical();
check($headers->get('Link', [], false) === [
	'<https://example.org/theme.css>; rel="preload"',
	'<https://example.org/news/p2>; rel="canonical"',
], 'Preserve preload and prevent duplicate canonical');
$query = 'https://example.org/page?tag=1&test%54oken=private&tag=2&v.x=+%20#top';
check(ether\seo\helpers\PublicUrl::clean($query) === 'https://example.org/page?tag=1&tag=2&v.x=+%20#top',
	'Preserve repeated query keys, encoding and fragment');
$asset = new class extends craft\elements\Asset {
	public array $transforms = [];
	public function __construct() {}
	public function getUrl(mixed $transform = null, ?bool $immediately = null): ?string {
		$this->transforms[] = $transform;
		return 'https://example.org/image?w=1200&h=' . $transform['height'];
	}
};
$variable = new ether\seo\web\twig\Variable();
check($variable->facebookImage($asset) === 'https://example.org/image?w=1200&h=630', 'Facebook URL');
check($variable->twitterImage($asset) === 'https://example.org/image?w=1200&h=600', 'Twitter URL');
check($asset->transforms === [
	['width' => 1200, 'height' => 630], ['width' => 1200, 'height' => 600],
], 'Social transform dimensions');
Seo::$i->set('seo', $service);
foreach ([
	[yii\web\Response::FORMAT_XML, 200, false],
	[yii\web\Response::FORMAT_JSON, 200, false],
	[yii\web\Response::FORMAT_HTML, 404, false],
	[yii\web\Response::FORMAT_HTML, 200, true],
	[craft\web\TemplateResponseFormatter::FORMAT, 200, true],
] as [$format, $status, $expected]) {
	$site->response = new yii\web\Response(['format' => $format, 'statusCode' => $status]);
	Seo::$i->onAfterRequest();
	check($site->response->headers->has('Link') === $expected, "Response $format $status");
	check(!$site->response->headers->has('x-robots-tag') || $expected, "Production robots $format $status");

	// Away from production every response is kept out of search indexes.
	$site->env = 'staging';
	$site->response = new yii\web\Response(['format' => $format, 'statusCode' => $status]);
	Seo::$i->onAfterRequest();
	check($site->response->headers->get('x-robots-tag', null, false) === ['none, noimageindex'], "Staging robots $format $status");
	check($site->response->headers->has('Link') === $expected, "Staging canonical $format $status");
	$site->env = 'production';
}

// One rule decides whether the site is kept out of search indexes.
$settings = Seo::$i->getSettings();
$html = fn() => $site->response = new yii\web\Response(['format' => yii\web\Response::FORMAT_HTML, 'statusCode' => 200]);
$site->env = 'live';
check(Seo::$i->isIndexingBlocked(), 'Unlisted environment is blocked');
$settings->productionEnvironments = ['production', 'live'];
check(!Seo::$i->isIndexingBlocked(), 'Listed environment is indexable');
$site->devMode = true;
check(Seo::$i->isIndexingBlocked(), 'Dev mode is blocked');
check((new ether\seo\models\data\SeoData())->robots === 'none, noimageindex', 'Meta tag follows the same rule');
$settings->productionEnvironments = 'staging, *';
check(!Seo::$i->isIndexingBlocked(), 'Wildcard never blocks');
$site->devMode = false;
$site->env = 'production';
$settings->productionEnvironments = ['production'];

$settings->canonicalHeader = false;
$html();
Seo::$i->onAfterRequest();
check(!$site->response->headers->has('Link'), 'Canonical header can be turned off');
$settings->canonicalHeader = true;
echo "Public URL and header checks passed.\n";
