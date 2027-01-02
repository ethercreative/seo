<?php

// Run with php tests/controls.php [vendor directory]. No site or server needed.
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/security.php';

use ether\seo\controllers\RedirectsController;
use ether\seo\controllers\SitemapController;
use ether\seo\controllers\SettingsController;
use ether\seo\models\data\SeoData;
use ether\seo\Seo;
use ether\seo\web\twig\Variable;
use yii\web\HttpException;

$app->request->isCpRequest = false;
Seo::$i->getSettings()->title = (new ether\seo\models\Settings())->title;
$var = new Variable();
foreach ([$text, ['title' => $text]] as $input) {
	$s = $var->custom($input, $markup);
	check((string)$s->title === $escaped . ' - Test site', 'custom title');
	check((string)$s->description === $safe, 'custom description');
	check(SeoData::plainText($s->title) === $text . ' - Test site', 'custom text');
}
echo "Custom helper checks passed.\n";

$fake = Craft::$app = new class extends yii\web\Request {
	public bool $cp = true;
	public bool $admin = false;
	public bool $allowAdminChanges = true;
	public string $method = 'POST';
	public string $permission = '';
	public $exception = null;
	public $security;
	public $language = 'en-US';
	public function getRequest() { return $this; }
	public function getConfig() { return $this; }
	public function getGeneral() { return $this; }
	public function getUser() { return $this; }
	public function getIsLive() { return true; }
	public function getIsLivePreview() { return false; }
	public function getIsGuest() { return false; }
	public function getIsAdmin() { return $this->admin; }
	public function hasValidSiteToken() { return false; }
	public function getIsCpRequest() { return $this->cp; }
	public function getMethod() { return $this->method; }
	public function checkPermission($name) { return in_array($name, ['accessCp', $this->permission], true); }
	public function getErrorHandler() { return $this; }
	public function getI18n() { return $this; }
	public function translate($category, $message) { return $message; }
	protected function loadCsrfToken() { return 'test-only-session'; }
};
$fake->security = $app->security;
$csrf = [$fake->csrfParam => $fake->getCsrfToken()];
$count = 0;
$matrix = [
	[RedirectsController::class, 'manageRedirects', 'manageSitemap', [
		'index' => 'GET', 'save' => 'POST', 'bulk' => 'PUT', 'sort' => 'POST', 'delete' => 'DELETE',
	]],
	[SitemapController::class, 'manageSitemap', 'manageRedirects', [
		'index' => 'GET', 'save' => 'POST',
	]],
];

foreach ($matrix as [$class, $required, $other, $actions]) {
	$c = fixture($class);
	$c->request = $fake;
	foreach ($actions as $id => $method) {
		check(method_exists($c, 'action' . ucfirst($id)), $id);
		$action = new yii\base\Action($id, $c);
		$expect = function ($expected) use ($c, $action, &$count) {
			try {
				$result = $c->beforeAction($action) ? 200 : 0;
			} catch (HttpException $e) {
				$result = $e->statusCode;
			}
			check($result === $expected, get_class($c) . " $action->id returned $result instead of $expected");
			++$count;
		};
		$fake->setBodyParams($csrf);
		$fake->method = $method;
		$fake->permission = '';
		$expect(403);
		$fake->permission = $other;
		$expect(403);
		$fake->permission = $required;
		$expect(200);
		$fake->cp = false;
		$expect(400);
		$fake->cp = true;
		if ($method === 'GET')
			continue;

		$fake->setBodyParams([]);
		$expect(400);
		$fake->setBodyParams($csrf);
		if ($class === RedirectsController::class) {
			foreach (['GET', 'HEAD', 'OPTIONS', 'PATCH'] as $verb) {
				$fake->method = $verb;
				$expect(400);
			}
		} else {
			$fake->method = 'GET';
			try {
				$c->actionSave();
				throw new RuntimeException('Sitemap GET must be rejected');
			} catch (HttpException $e) {
				check(in_array($e->statusCode, [400, 405], true), 'Sitemap GET');
				$count++;
			}
		}
	}
}
$settings = fixture(SettingsController::class);
$settings->request = $fake;
foreach ([[false, true], [true, false]] as [$admin, $changes]) {
	$fake->admin = $admin;
	$fake->allowAdminChanges = $changes;
	try {
		$settings->actionIndex();
		throw new RuntimeException('Settings read should have been denied');
	} catch (yii\web\ForbiddenHttpException $e) {
		$count++;
	}
}
$fake->admin = $fake->allowAdminChanges = true;
$settings->requireAdmin();
$count++;
$xml = fixture(ether\seo\controllers\sitemap\XmlController::class);
$xml->request = $fake;
$fake->cp = false;
foreach (['index', 'core', 'custom'] as $id) {
	$action = new yii\base\Action($id, $xml);
	foreach (['GET', 'HEAD', 'POST'] as $verb) {
		$fake->method = $verb;
		$fake->setBodyParams($csrf);
		try {
			check($xml->beforeAction($action) && $verb !== 'POST', "Unexpected XML method $verb");
		} catch (yii\web\MethodNotAllowedHttpException $e) {
			check($verb === 'POST', 'XML read was rejected');
		}
		$count++;
	}
}
echo "Passed $count permission, method and CSRF checks.\n";

Craft::$app = new class {
	public $volumes;
	public $prefixGqlRootTypes = false;
	public function getConfig() { return $this; }
	public function getGeneral() { return $this; }
};
Craft::$app->volumes = new class {
	public function getAllVolumes() { return []; }
	public function getPublicVolumes() { return []; }
};
craft\gql\GqlEntityRegistry::setPrefix('');
foreach ([
	[ether\seo\gql\SeoData::getType(), $s],
	[ether\seo\gql\SeoSocialData::getType(), $s->social['twitter']],
] as [$type, $source]) {
	foreach (['title' => $text . ' - Test site', 'description' => $markup] as $name => $expected) {
		$fn = $type->getField($name)->resolveFn;
		check($fn($source) === $expected, "GraphQL $name");
	}
}
Craft::$app = $app;
echo "GraphQL resolver checks passed.\n";
$field = fixture(ether\seo\fields\SeoField::class);
check($field->getSearchKeywords($s, $entry) === $text . ' - Test site ' . $markup, 'search');
echo "Search checks passed.\n";

$view = new Twig\Environment(new Twig\Loader\FilesystemLoader(dirname(__DIR__) . '/src/templates/_seo'), [
	'autoescape' => 'html',
]);
$view->addFilter(new Twig\TwigFilter('without', fn($items, $item) => array_diff($items, [$item])));
$view->addFilter(new Twig\TwigFilter('replace', fn($val, $a, $b) => str_replace($a, $b, $val)));
$view->addFunction(new Twig\TwigFunction('getSeoField', fn() => [
	'title' => $s->title, 'description' => $s->description,
	'social' => [
		'facebook' => ['title' => $markup, 'description' => $markup],
		'twitter' => ['title' => $s->title, 'description' => $s->description],
	],
	'absolute' => 'https://example.org/', 'canonical' => 'https://example.org/',
	'robots' => 'index', 'expiry' => null,
]));
$html = $view->render('meta.twig', [
	'craft' => ['seo' => $var, 'app' => ['locale' => 'en', 'i18n' => ['siteLocaleIds' => ['en']]]],
	'siteName' => 'Test site', 'siteUrl' => 'https://example.org/',
]);
foreach ([
	"<title>$escaped - Test site</title>",
	'name="description" content="' . $safe . '"',
	'property="og:title" content="' . $safe . '"',
	'name="twitter:title" content="' . $escaped . ' - Test site"',
] as $expected)
	check(str_contains($html, $expected), 'Meta output ' . $expected);
check(str_contains($html, 'property="og:type" content="website"'), 'Default og:type');
foreach (['article' => 'article', 'video.movie' => 'video.movie', '"><script>' => 'website', '' => 'website'] as $given => $expected) {
	$typed = $view->render('meta.twig', [
		'craft' => ['seo' => $var, 'app' => ['language' => 'en', 'i18n' => ['siteLocaleIds' => ['en']]]],
		'siteName' => 'Test site', 'siteUrl' => 'https://example.org/', 'ogType' => (string)$given,
	]);
	check(str_contains($typed, 'property="og:type" content="' . $expected . '"'), 'og:type ' . $given);
}
check(str_contains($html, '<link rel="canonical" href="https://example.org/">'), 'Canonical tag');
Seo::$i->getSettings()->canonicalTag = false;
check(!str_contains($view->render('meta.twig', [
	'craft' => ['seo' => $var, 'app' => ['language' => 'en', 'i18n' => ['siteLocaleIds' => ['en']]]],
	'siteName' => 'Test site', 'siteUrl' => 'https://example.org/',
]), 'rel="canonical"'), 'Canonical tag can be turned off');
Seo::$i->getSettings()->canonicalTag = true;
echo "Default Twig meta template checks passed.\n";
check(!str_contains($html, 'og:image'), 'Omit unavailable image');

// Confirm the template/element distinction and backwards-compatible field shapes.
$legacy = new SeoData(null, null, ['titleRaw' => ['0'], 'description' => '0']);
check((string)$legacy->title === '0 - Test site' && (string)$legacy->description === '0', 'Literal zero');
$locked = new SeoData(null, null, [
	'titleRaw' => ['1' => 'Article', '2' => 'Override'],
	'keywords' => '[{"keyword":"one","rating":"other"},null]',
	'advanced' => ['robots' => ['nofollow', 'nofollow', 'unknown']],
]);
check((string)$locked->title === 'Article - Test site', 'Locked template token');
check($locked->keywords === [['keyword' => 'one', 'rating' => 'neutral']], 'Keyword normalization');
check($locked->advanced['robots'] === ['nofollow'], 'Robot directives');

// A field's own default directives apply until an element sets its own.
$defaults = fixture(ether\seo\fields\SeoField::class);
$defaults->handle = 'seo';
$defaults->robots = ['noindex', 'bogus'];
check((new SeoData($defaults, null, []))->advanced['robots'] === ['noindex'], 'Field robots default');
check((new SeoData($defaults, null, ['advanced' => ['robots' => ['nofollow']]]))->advanced['robots'] === ['nofollow'],
	'Element robots win');

// Text left at its default keeps following the element instead of being frozen.
$page = new class extends craft\base\Element {
	public function __construct() {}
	public function getFieldLayout(): ?craft\models\FieldLayout { return null; }
	public function behaviors(): array { return []; }
	public function getSite(): craft\models\Site { return fixture(craft\models\Site::class); }
};
$page->title = 'Article';
$stored = $defaults->serializeValue(new SeoData($defaults, $page, [
	'titleRaw' => ['1' => 'Article'],
	'social' => ['twitter' => ['title' => 'Article - Test site', 'description' => 'Own words']],
]), $page);
check($stored->titleRaw === [], 'Default title token is not stored');
check($stored->social['twitter']->title === '' && $stored->social['twitter']->description === 'Own words',
	'Inherited social title is not stored');
$stored = $defaults->serializeValue(new SeoData($defaults, $page, ['titleRaw' => ['1' => 'Custom']]), $page);
check($stored->titleRaw === ['1' => 'Custom'], 'Custom title is stored');

// A token the author emptied stays empty, and is saved as such.
$blank = new SeoData($defaults, $page, ['titleRaw' => ['1' => ' ']]);
check(!str_contains((string)$blank->title, 'Article') && (string)$blank->title === trim((string)$blank->title),
	'Emptied title token stays empty: ' . $blank->title);
check($defaults->serializeValue($blank, $page)->titleRaw === ['1' => ' '], 'Emptied title token is stored');
check(str_contains((string)(new SeoData($defaults, $page, ['titleRaw' => ['1' => '']]))->title, 'Article'),
	'Unset title token still follows the element');

// with() replaces what it is given and keeps the rest.
$base = new SeoData($defaults, $page, [
	'description' => 'Original',
	'social' => ['twitter' => ['title' => 'Own title']],
]);
$changed = $base->with([
	'description' => 'New <b>words</b>',
	'robots' => 'nofollow, bogus',
	'social' => ['facebook' => ['title' => 'For Facebook', 'image' => 42]],
]);
check((string)$changed->title === (string)$base->title, 'with() keeps the title');
check((string)$changed->description === 'New &lt;b&gt;words&lt;/b&gt;', 'with() escapes its text: ' . $changed->description);
check($changed->advanced['robots'] === ['nofollow'], 'with() filters robots');
check($changed->social['facebook']->title === 'For Facebook' && $changed->social['facebook']->imageId === 42,
	'with() sets social values');
check($changed->social['facebook']->description === 'New <b>words</b>', 'Inherited social text follows with()');
check($changed->social['twitter']->title === 'Own title', 'with() keeps the author\'s social title');
check((string)$base->description === 'Original' && $base->social['facebook']->imageId === null, 'with() leaves the original alone');

// The element's own image field can supply the social image.
$image = fixture(craft\elements\Asset::class);
$image->kind = craft\elements\Asset::KIND_IMAGE;
$pdf = fixture(craft\elements\Asset::class);
$pdf->kind = 'pdf';
$withImage = new class extends craft\base\Element {
	public array $values = [];
	public function __construct() {}
	public function getFieldLayout(): ?craft\models\FieldLayout { return null; }
	public function behaviors(): array { return []; }
	public function getSite(): craft\models\Site { return fixture(craft\models\Site::class); }
	public function getFieldValue(string $fieldHandle): mixed {
		if (!array_key_exists($fieldHandle, $this->values)) throw new craft\errors\InvalidFieldException($fieldHandle);
		return $this->values[$fieldHandle];
	}
};
$withImage->values = ['hero' => new ArrayIterator([$image, $pdf]), 'files' => [$pdf], 'none' => []];
$elementImage = new ReflectionMethod(SeoData::class, '_getElementImage');
foreach (['hero' => $image, 'files' => null, 'none' => null, 'missing' => null, '' => null] as $handle => $expected) {
	$defaults->socialImageField = $handle;
	check($elementImage->invoke(new SeoData($defaults, $withImage, [])) === $expected, "Element image from '$handle'");
}
$defaults->socialImageField = null;

$extension = new ether\seo\web\twig\Extension();
foreach (['entry', 'product', 'category'] as $key) {
	check($extension->getSeoField([$key => ['custom' => $s]], 'custom') === $s, "Context $key");
	check($extension->getSeoField(['seo' => $locked, $key => ['seo' => $s]]) === $locked, 'Direct precedence');
}
check($extension->getSeoField([]) === null && $extension->getSeoField(['seo' => 'other']) === null, 'Missing context');
$field->handle = 'seo';
foreach (['Article', '{"titleRaw":{"1":"Article","2":"ignored"}}'] as $input)
	check((string)$field->normalizeValue($input)->title === 'Article - Test site', 'Stored field normalization');

$app->request->isCpRequest = true;
$entry->layout->field->id = 72;
$app->request->body['seoPreview'] = ether\seo\helpers\PreviewContext::sign($entry, 'seo', 71);
$reject();
$app->request->body['seoPreview'] = ether\seo\helpers\PreviewContext::sign($entry, 'seo', 72);
check($controller->actionRenderData()->data === ['New', 'draft'], 'Current field identity');

$category = fixture(craft\elements\Category::class);
$category->id = null;
$category->siteId = 2;
$category->groupId = 3;
$category->setFieldParamNamespace('blocks.5.fields');
$context = ether\seo\helpers\PreviewContext::verify(ether\seo\helpers\PreviewContext::sign($category, 'meta', 42));
check($context['groupId'] === 3 && $context['fields'] === 'blocks.5.fields' &&
	$context['seoHandle'] === 'meta' && $context['fieldId'] === 42, 'Nested category preview');
$entry->id = 12;
$request->body['seoPreview'] = ether\seo\helpers\PreviewContext::sign($entry, 'seo', 72);
$entry->siteId = 3;
$reject(yii\web\ForbiddenHttpException::class);
$entry->siteId = 2;
$app->elements->allowed = false;
$reject(yii\web\ForbiddenHttpException::class);
$app->elements->allowed = true;
check($controller->actionRenderData()->data === ['New', 'draft'], 'Valid signed edit after permission restored');

// Exercise the failure path with real Twig parsing and a second render.
$renderApp = Craft::$app = new class {
	public $request, $sites, $view, $currentSite = 'original';
	public function setCurrentSite($site) { $this->currentSite = $site; }
};
$renderApp->request = $app->request;
$renderApp->sites = $renderApp;
$renderApp->view = new class extends craft\web\View {
	public $mode = 'cp';
	public function init(): void {}
	public function getTemplateMode(): string { return $this->mode; }
	public function setTemplateMode(string $templateMode): void { $this->mode = $templateMode; }
	public function createTwig(): craft\web\twig\Environment {
		return new craft\web\twig\Environment(new Twig\Loader\ArrayLoader());
	}
	public function renderTemplate(string $template, array $variables = [], ?string $templateMode = null): string {
		throw new RuntimeException('test-only render failure');
	}
};
$object = fixture(SeoData::class);
(new ReflectionProperty($object, '_element'))->setValue($object, (object)['site' => 'other']);
$render = new ReflectionMethod($object, '_render');
check($render->invoke($object, '{{ unknown_test_function() }}', []) === '', 'Failure fallback');
check($renderApp->currentSite === 'original' && $renderApp->view->mode === 'cp', 'Restore CP state');
check($render->invoke($object, '{{ 2 + 4 }}', []) === '6', 'Render after failure');
$renderApp->view->mode = 'site';
$context = [];
try {
	Seo::$i->onRegisterSeoHook($context);
	throw new RuntimeException('Template was expected to fail');
} catch (RuntimeException $e) {
	check($e->getMessage() === 'test-only render failure', 'Template exception');
}
check($renderApp->view->mode === 'site', 'Restore hook mode');
Craft::$app = $app;
// Element indexes show one dot per keyword, and Craft 5 asks through getPreviewHtml().
$scored = new SeoData(null, null, ['keywords' => [
	['keyword' => 'Tide', 'rating' => 'good'], ['keyword' => '"><b>x', 'rating' => 'poor'],
]]);
$column = $defaults->getPreviewHtml($scored, $page);
check(substr_count($column, '<span') === 2, 'One dot per keyword');
check(str_contains($column, 'title="Tide: Good"') && str_contains($column, '#3eda80') && str_contains($column, '#ff4750'), 'Keyword ratings');
check(!str_contains($column, '<b>'), 'Keyword is escaped in the column');
check($defaults->getTableAttributeHtml($scored, $page) === $column, 'Legacy column method');
$many = new SeoData(null, null, ['keywords' => array_map(
	static fn ($n) => ['keyword' => 'k' . $n, 'rating' => 'good'], range(1, 6)
)]);
$column = $defaults->getPreviewHtml($many, $page);
check(substr_count($column, '<span') === 4 && str_contains($column, 'k4 (+2 more): Good'), 'At most four dots');
check(substr_count($column, 'margin-inline-start: -5px') === 3, 'Later dots overlap');
$column = $defaults->getPreviewHtml(new SeoData(null, null, []), $page);
check(substr_count($column, '<span') === 1 && str_contains($column, 'title="Unranked"'), 'No keywords');
echo "Field identity, normalization and render recovery checks passed.\n";

// Parse all shipped templates with Craft's namespace tag. Rendering the complete
// control panel requires a site, so supply the remaining named filters here.
$templates = dirname(__DIR__) . '/src/templates/';
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader($templates));
$twig->addTokenParser(new craft\web\twig\tokenparsers\NamespaceTokenParser());
$twig->addFilter(new Twig\TwigFilter('filter', [fixture(craft\web\twig\Extension::class), 'filterFilter'], [
	'needs_environment' => true, 'needs_is_sandboxed' => true,
]));
foreach (['namespaceInputId', 't', 'datetime', 'without'] as $name)
	$twig->addFilter(new Twig\TwigFilter($name, 'strval'));
$twig->addExtension(new ether\seo\web\twig\Extension());
foreach (['redirectInput', 'url'] as $name)
	$twig->addFunction(new Twig\TwigFunction($name, fn(...$values) => ''));
foreach (array_merge(glob($templates . '*.twig'), glob($templates . '*/*.twig')) as $file)
	$twig->load(substr($file, strlen($templates)));
echo "Twig template compilation passed.\n";

$forms = new Twig\Loader\ArrayLoader([
	'_includes/forms' => '{% macro text(opts) %}{% endmacro %}{% macro lightswitch(opts) %}{{ opts.value }}{% endmacro %}',
	'seo/_seo/robots' => file_get_contents($templates . '_seo/robots.twig'),
]);
$twig->setLoader(new Twig\Loader\ChainLoader([$twig->getLoader(), $forms]));
foreach (['first', 'second'] as $id) {
	$rendered = $twig->render('_seo/fieldtype.twig', [
		'id' => $id, 'name' => $id, 'value' => [
			'titleRaw' => ['1' => $text, '2' => 'IGNORED'],
			'titleAsTokens' => ['1' => 'Original', '2' => 'Locked & safe'],
			'keywords' => [], 'advanced' => ['robots' => []],
			'social' => ['facebook' => [], 'twitter' => []],
		],
		'titleTemplate' => Seo::$i->getSettings()->title,
		'isHome' => true, 'isPro' => true, 'hasPreview' => true,
		'urlPrefix' => 'https://second.example/fr/news/', 'slugInUrl' => true, 'slug' => 'story',
		'indexingBlocked' => $id === 'second',
	]);
	check(preg_match('~<span class="seo--snippet-url">https://second\.example/fr/news/<span id="' . $id . 'Slug">story</span></span>~', $rendered) === 1,
		'Snippet URL');
	check(str_contains($rendered, 'seo--panel seo--keywords-panel seo--keywords-panel-empty'), 'Keyword placeholder');
	check(str_contains($rendered, 'class="warning with-icon"') === ($id === 'second'), 'Indexing notice');
	check(str_contains($rendered, 'id="' . $id . 'Field"'), 'Field root');
	check(str_contains($rendered, 'value="' . $escaped . '"'), 'Literal editable input');
	check(str_contains($rendered, 'Locked &amp; safe') && !str_contains($rendered, 'IGNORED'), 'Locked input');
	foreach (['noindex', 'nofollow', 'noarchive', 'nosnippet', 'notranslate', 'noimageindex'] as $robot)
		check(str_contains($rendered, $robot), "Robot choice $robot");
}
echo "Rendered field template checks passed.\n";
