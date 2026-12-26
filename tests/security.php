<?php

// Run with php tests/security.php after installing Composer dependencies.
use craft\elements\Entry;
use craft\models\FieldLayout;
use craft\services\Security;
use craft\web\twig\Environment;
use craft\web\View;
use ether\seo\controllers\SeoController;
use ether\seo\fields\SeoField;
use ether\seo\helpers\PreviewContext;
use ether\seo\models\data\SeoData;
use ether\seo\Seo;
use Twig\Loader\ArrayLoader;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;

if (PHP_SAPI !== 'cli') exit;

$vendor = $argv[1] ?? dirname(__DIR__) . '/vendor';
$loader = require "$vendor/autoload.php";
$loader->addPsr4('ether\\seo\\', dirname(__DIR__) . '/src');
require "$vendor/yiisoft/yii2/Yii.php";
require "$vendor/craftcms/cms/src/Craft.php";

function check(bool $condition, string $message): void
{
	if (!$condition)
		throw new RuntimeException($message);
}

function fixture(string $class): object
{
	return (new ReflectionClass($class))->newInstanceWithoutConstructor();
}

// Use Craft's real object template renderer without booting a site or database.
Craft::$app = $app = new class {
	public $request, $view, $assets, $elements, $security;
	public int $id = 1;
	public string $securityKey = 'test-only';
	public function getGeneral() { return $this; }
	public function getConfig() { return $this; }
	public function getUser() { return $this; }
	public function getId() { return $this->id; }
	public function getRequest() { return $this->request; }
	public function getElements() { return $this->elements; }
	public function getSecurity() { return $this->security; }
};
$app->security = fixture(Security::class);
$app->request = new class {
	public bool $isCpRequest = false;
	public bool $post = true;
	public array $body = [];
	public function getIsSiteRequest() { return !$this->isCpRequest; }
	public function getIsCpRequest() { return $this->isCpRequest; }
	public function getIsPost() { return $this->post; }
	public function getBodyParam($name) { return $this->body[$name] ?? null; }
};
$app->view = new class extends View {
	public function init(): void {}
	public function getTemplateMode(): string { return self::TEMPLATE_MODE_SITE; }
	public function setTemplateMode(string $templateMode): void {}
	public function createTwig(): Environment
	{
		$twig = new Environment(new ArrayLoader());
		$twig->addGlobal('siteName', 'Test site');
		return $twig;
	}
};
Seo::$i = fixture(Seo::class);

$text = '{{ 2 + 3 }} {title} {% if true %}text{% endif %} & <test>';
$escaped = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
foreach ([$text, ['1' => $text]] as $title) {
	$seo = new SeoData(null, null, ['titleRaw' => $title]);
	check((string)$seo->title === "$escaped - Test site", 'Literal SEO title');
	check((string)$seo->social['twitter']->title === (string)$seo->title, 'Social fallback');
}
$seo = new SeoData(null, null, ['overrideObject' => ['title' => 'Page']]);
check((string)$seo->title === 'Page - Test site', 'Configured title defaults');
Seo::$i->getSettings()->title = [
	['key' => 'a', 'template' => '{title}', 'locked' => false],
	['key' => 'b', 'template' => ' / {{ siteName }} / ', 'locked' => true],
	['key' => 'c', 'template' => 'Default', 'locked' => false],
];
$seo = new SeoData(null, null, [
	'titleRaw' => ['a' => '{title}', 'c' => '{{ siteName }}'],
	'overrideObject' => ['title' => 'Page'],
]);
check((string)$seo->title === '{title} / Test site / {{ siteName }}', 'Mixed tokens');
echo "Title checks passed.\n";

// Element values and editor input must not reach the page as markup.
$markup = 'A <b>bold</b> & "quoted" \'title\'';
$seo = new SeoData(null, null, [
	'overrideObject' => ['title' => $markup],
	'description' => '"><i>description</i>',
]);
$safe = htmlspecialchars($markup, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
check((string)$seo->title === "$safe / Test site / Default", 'Element title escaped');
check((string)$seo->description === '&quot;&gt;&lt;i&gt;description&lt;/i&gt;', 'Description escaped');
check((string)$seo->social['facebook']->title === (string)$seo->title, 'Social title escaped');
check((string)$seo->social['facebook']->description === (string)$seo->description, 'Social description escaped');
check(SeoData::plainText($seo->title) === "$markup / Test site / Default", 'Plain text title');
check(SeoData::plainText($seo->description) === '"><i>description</i>', 'Plain text description');
check(SeoData::plainText('<b>&amp;</b>') === '<b>&amp;</b>', 'Plain strings are left alone');
Seo::$i->getSettings()->title[1]['template'] = ' &ndash; {{ siteName }} &amp; co / ';
$seo = new SeoData(null, null, ['overrideObject' => ['title' => 'Tom & Jerry']]);
check((string)$seo->title === 'Tom &amp; Jerry &ndash; Test site &amp; co / Default', 'Template entities kept');
echo "Output escaping checks passed.\n";

// Stand in for the database-backed element and permission services.
$entry = new class extends Entry {
	public FieldLayout $layout;
	public function __construct() {}
	public function getTypeId(): int { return 7; }
	public function getFieldLayout(): ?FieldLayout { return $this->layout; }
	public function setFieldValuesFromRequest(string $paramNamespace = ''): void
	{
		$this->setFieldParamNamespace($paramNamespace);
	}
	public function getFieldValue(string $fieldHandle): mixed
	{
		check($fieldHandle === 'seo', 'Unexpected field');
		return (object)['titleAsTokens' => [$this->title, $this->slug]];
	}
};
$entry->id = 12;
$entry->siteId = 2;
$entry->sectionId = 3;
$entry->layout = new class extends FieldLayout {
	public $field;
	public function getCustomFields(): array { return [$this->field]; }
};
$entry->layout->field = fixture(SeoField::class);
$entry->layout->field->handle = 'seo';
$app->elements = new class {
	public $entry;
	public bool $visible = true;
	public bool $allowed = true;
	public array $types = [];
	public int $calls = 0;
	public function getAllElementTypes() { return $this->types; }
	public function canView($element) { return $this->visible; }
	public function canSave($element) { return $this->allowed; }
	public function getElementById($id, $type, $site)
	{
		$this->calls++;
		check([$id, $type, $site] === [12, get_class($this->entry), 2], 'Unexpected lookup');
		return $this->entry;
	}
	public function createElement($config)
	{
		$this->calls++;
		check($config === [
			'type' => get_class($this->entry),
			'siteId' => 2,
			'sectionId' => 3,
			'typeId' => 7,
		], 'Unexpected new element configuration');
		return $this->entry;
	}
};
$app->elements->entry = $entry;
$controller = fixture(SeoController::class);
$controller->request = $request = $app->request;
$controller->response = new stdClass();
$reject = static function (string $exception = BadRequestHttpException::class) use ($controller) {
	try {
		$controller->actionRenderData();
	} catch (Throwable $e) {
		if ($e instanceof $exception) return;
		throw $e;
	}
	throw new RuntimeException('Preview should have been rejected.');
};

$signed = PreviewContext::sign($entry, 'seo');
$request->body = ['seoPreview' => $signed];
$reject(); // Site request
$request->isCpRequest = true;
$request->post = false;
$reject(\yii\web\HttpException::class); // 400 or 405, depending on the Craft version
$request->post = true;
$reject(); // Unregistered type
$app->elements->types = [get_class($entry)];
$app->id = 2;
$reject(); // Other user
$app->id = 1;
foreach ([null, [], $signed . 'x', $app->security->hashData('{}')] as $invalid) {
	$request->body = ['seoPreview' => $invalid];
	$reject();
}
check($app->elements->calls === 0, 'Rejected context reached element service');

$request->body = [
	'seoPreview' => $signed,
	'elementType' => 'Ignored',
	'elementId' => 99,
	'id' => 99,
	'siteId' => 99,
	'sectionId' => 99,
	'fieldsLocation' => 'unexpected',
	'title' => 'Draft',
	'slug' => 'draft',
];
$app->elements->visible = false;
$reject(ForbiddenHttpException::class);
$app->elements->visible = true;
$app->elements->allowed = false;
$reject(ForbiddenHttpException::class);
check($entry->title === null, 'Denied preview changed the element');
$app->elements->allowed = true;
$request->body['seoPreview'] = PreviewContext::sign($entry, 'missing');
$reject();
$request->body['seoPreview'] = $signed;
check($controller->actionRenderData()->data === ['Draft', 'draft'], 'Saved element preview');
check([$entry->id, $entry->siteId, $entry->sectionId] === [12, 2, 3], 'Identity changed');
check($entry->getFieldParamNamespace() === 'fields', 'Unexpected namespace');

$entry->id = null;
$request->body['seoPreview'] = PreviewContext::sign($entry, 'seo');
$request->body['title'] = 'New';
check($controller->actionRenderData()->data === ['New', 'draft'], 'New element preview');
echo "Preview checks passed.\n";
