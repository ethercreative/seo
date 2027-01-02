<?php

namespace ether\seo;

use Craft;
use craft\base\Model;
use craft\base\Plugin;
use craft\events\ExceptionEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\events\RegisterGqlTypesEvent;
use craft\helpers\UrlHelper;
use craft\services\Fields;
use craft\services\Gql;
use craft\services\UserPermissions;
use craft\web\Application;
use craft\web\ErrorHandler;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\web\View;
use ether\seo\fields\SeoField;
use ether\seo\gql\SeoAdvanced;
use ether\seo\gql\SeoData;
use ether\seo\gql\SeoSocialData;
use ether\seo\gql\SeoSocialNetworks;
use ether\seo\integrations\craftql\GetCraftQLSchema;
use ether\seo\models\Settings;
use ether\seo\services\RedirectsService;
use ether\seo\services\SeoService;
use ether\seo\services\SitemapService;
use ether\seo\services\UpgradeService;
use ether\seo\web\twig\Extension;
use ether\seo\web\twig\Variable;
use yii\base\Event;

/**
 * Class Seo
 *
 * @package ether\seo
 *
 * @property SeoService         $seo
 * @property SitemapService     $sitemap
 * @property RedirectsService   $redirects
 * @property UpgradeService     $upgrade
 */
class Seo extends Plugin
{

	// Variables
	// =========================================================================

	/** @var Seo */
	public static self $i;

	public static bool $commerceInstalled = false;

	public bool $hasCpSection        = true;
	public bool $hasCpSettings       = true;

	public ?string $changelogUrl =
		'https://raw.githubusercontent.com/ethercreative/seo/v5/CHANGELOG.md';
	public ?string $downloadUrl  =
		'https://github.com/ethercreative/seo/archive/v5.zip';
	public ?string $documentationUrl =
		'https://github.com/ethercreative/seo/blob/v5/README.md';

	public string $schemaVersion = '3.2.0';

	// Craft
	// =========================================================================

	public function init ()
	{
		parent::init();
		self::$i = self::getInstance();

		$craft = Craft::$app;

		// Components
		// ---------------------------------------------------------------------

		$this->setComponents([
			'seo' => SeoService::class,
			'sitemap' => SitemapService::class,
			'redirects' => RedirectsService::class,
			'upgrade' => UpgradeService::class,
		]);

		// Events
		// ---------------------------------------------------------------------

		// User Permissions
		if ($craft->getEdition() !== Craft::Solo) {
			Event::on(
				UserPermissions::class,
				UserPermissions::EVENT_REGISTER_PERMISSIONS,
				[$this, 'onRegisterPermissions']
			);
		}

		// CP URLs
		Event::on(
			UrlManager::class,
			UrlManager::EVENT_REGISTER_CP_URL_RULES,
			[$this, 'onRegisterCPUrlRules']
		);

		// Site URLs
		Event::on(
			UrlManager::class,
			UrlManager::EVENT_REGISTER_SITE_URL_RULES,
			[$this, 'onRegisterSiteUrlRules']
		);

		// Field type
		Event::on(
			Fields::class,
			Fields::EVENT_REGISTER_FIELD_TYPES,
			[$this, 'onRegisterFieldTypes']
		);

		// GraphQL type
        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_TYPES, static function(RegisterGqlTypesEvent $event) {
            $event->types[] = SeoData::class;
            $event->types[] = SeoAdvanced::class;
            $event->types[] = SeoSocialData::class;
            $event->types[] = SeoSocialNetworks::class;
        });

		// Variable
		Event::on(
			CraftVariable::class,
			CraftVariable::EVENT_INIT,
			[$this, 'onRegisterVariable']
		);

		// Check if commerce is installed
		self::$commerceInstalled = $craft->plugins->getPlugin('commerce') != null;

		// 404 Exceptions
		if (
			$craft->request->isSiteRequest
			&& !$craft->request->isConsoleRequest
			&& !$craft->request->isLivePreview
		) {
			Event::on(
				ErrorHandler::class,
				ErrorHandler::EVENT_BEFORE_HANDLE_EXCEPTION,
				[$this, 'onBeforeHandleException']
			);
		}

		if ($craft->request->isSiteRequest)
		{
			// Request Headers
			Event::on(
				Application::class,
				Application::EVENT_AFTER_REQUEST,
				[$this, 'onAfterRequest']
			);

			// Template Hook
			$craft->view->hook('seo', [$this, 'onRegisterSeoHook']);
		}

		if ($craft->request->isSiteRequest || $craft->request->isCpRequest)
		{
			// Twig Extension
			$craft->view->registerTwigExtension(new Extension());
		}

		// CraftQL Support
		/** @noinspection PhpFullyQualifiedNameUsageInspection */
		if (class_exists(\markhuot\CraftQL\CraftQL::class)) {
			Event::on(
				SeoField::class,
				'craftQlGetFieldSchema',
				[new GetCraftQLSchema, 'handle']
			);
		}
	}

	public function getCpNavItem (): ?array
	{
		$item = parent::getCpNavItem();
		$currentUser = Craft::$app->user;

		$subNav = [
			'dashboard' => ['label' => 'Dashboard', 'url' => 'seo'],
		];

		if ($currentUser->getIsAdmin() || $currentUser->checkPermission('manageSitemap'))
			$subNav['sitemap'] =
				['label' => 'Sitemap', 'url' => 'seo/sitemap'];

		if ($currentUser->getIsAdmin() || $currentUser->checkPermission('manageRedirects'))
			$subNav['redirects'] =
				['label' => 'Redirects', 'url' => 'seo/redirects'];

		if (Craft::$app->getConfig()->general->allowAdminChanges && $currentUser->getIsAdmin())
			$subNav['settings'] =
				['label' => 'Settings', 'url' => 'seo/settings'];

		$item['subnav'] = $subNav;

		return $item;
	}

	// Craft: Settings
	// -------------------------------------------------------------------------

	protected function createSettingsModel (): ?Model
	{
		return new Settings();
	}

	public function getSettingsResponse(): mixed
	{
		// Redirect to our settings page
		Craft::$app->controller->redirect(
			UrlHelper::cpUrl('seo/settings')
		);

		return null;
	}

	// Events
	// =========================================================================

    public function onRegisterPermissions (RegisterUserPermissionsEvent $event): void
    {
        $event->permissions[] = [
            'heading' => 'SEO',
            'permissions' => [
                'manageSitemap' => [
                    'label' => Craft::t('seo', 'Manage Sitemap'),
                ],
                'manageRedirects' => [
                    'label' => Craft::t('seo', 'Manage Redirects'),
                ],
            ]
        ];
    }

	public function onRegisterCPUrlRules (RegisterUrlRulesEvent $event): void
	{
		$event->rules['seo'] = 'seo/seo/index';

		// Sitemap
		// ---------------------------------------------------------------------
		$event->rules['POST seo/sitemap'] = 'seo/sitemap/save';
		$event->rules['seo/sitemap'] = 'seo/sitemap/index';

		// Redirects
		// ---------------------------------------------------------------------
		$event->rules['DELETE seo/redirects'] = 'seo/redirects/delete';
		//$event->rules['POST seo/redirects'] = 'seo/redirects/save';
		$event->rules['PUT seo/redirects'] = 'seo/redirects/bulk';
		$event->rules['seo/redirects'] = 'seo/redirects/index';

		// Schema
		// ---------------------------------------------------------------------
//		$event->rules['seo/schema'] = 'seo/schema/index';

		// Settings
		// -------------------------------------------------------------------------
		$event->rules['seo/settings'] = 'seo/settings/index';
	}

	public function onRegisterSiteUrlRules (RegisterUrlRulesEvent $event): void
	{
		$sitemapName = $this->getSettings()->sitemapName;

		$event->rules[$sitemapName . '.xml'] = 'seo/sitemap/xml/index';
		$event->rules[$sitemapName . '_<section:\w+>_<id:\d+>_<page:\d+>.xml'] = 'seo/sitemap/xml/core';
		$event->rules[$sitemapName . '_custom.xml'] = 'seo/sitemap/xml/custom';

		$event->rules['robots.txt'] = 'seo/seo/robots';

		// Only claim /llms.txt once there is something to serve, so a file or
		// route of the site's own keeps working otherwise.
		if (trim((string)$this->getSettings()->llmsTxt) !== '')
			$event->rules['llms.txt'] = 'seo/seo/llms';
	}

	public function onRegisterFieldTypes (RegisterComponentTypesEvent $event): void
	{
		$event->types[] = SeoField::class;
	}

	/**
	 * @param Event $event
	 *
	 * @throws \yii\base\InvalidConfigException
	 */
	public function onRegisterVariable (Event $event): void
	{
		/** @var CraftVariable $variable */
		$variable = $event->sender;
		$variable->set('seo', Variable::class);
	}

	/**
	 * @param ExceptionEvent $event
	 *
	 * @throws \yii\base\Exception
	 * @throws \yii\base\ExitException
	 */
	public function onBeforeHandleException (ExceptionEvent $event): void
	{
		$this->redirects->onException($event);
	}

	/**
	 * Fired after an application request is handled
	 * (but before the response is send)
	 */
	public function onAfterRequest (): void
	{
		$response = Craft::$app->getResponse();

		$this->allowPreviewOrigin();

		// Keep every response out of search indexes away from production,
		// including files, feeds, JSON and error pages.
		if ($this->isIndexingBlocked())
			$response->getHeaders()->set('x-robots-tag', 'none, noimageindex');

		if (!in_array($response->format, [\yii\web\Response::FORMAT_HTML, \craft\web\TemplateResponseFormatter::FORMAT], true) ||
			!$response->isSuccessful)
			return;

		$this->seo->injectHeaders();
	}

	/**
	 * Whether search engines are being kept out of the whole site: outside the
	 * production environments, or whenever dev mode is on. The robots meta
	 * tag, the `X-Robots-Tag` header and robots.txt all follow this one rule.
	 */
	public function isIndexingBlocked (): bool
	{
		$environments = $this->getSettings()->productionEnvironments ?? ['production'];
		if (is_string($environments))
			$environments = preg_split('/[\s,]+/', $environments, -1, PREG_SPLIT_NO_EMPTY);
		if (!is_array($environments) || !$environments)
			$environments = ['production'];

		if (in_array('*', $environments, true))
			return false;

		return Craft::$app->config->general->devMode
			|| !in_array(Craft::$app->env, $environments, true);
	}

	/**
	 * The keyword checklist reads a tokenised preview of the page from the
	 * control panel. When the control panel and the site are on different
	 * hosts the browser needs our permission for that. Give it only to this
	 * install's own control panel and site hosts, and only for previews.
	 */
	private function allowPreviewOrigin (): void
	{
		$request = Craft::$app->getRequest();
		if (!$request->getIsSiteRequest() || !$request->getIsPreview() || $request->getToken() === null)
			return;

		$origin = $request->getOrigin();
		if (!is_string($origin) || $origin === '')
			return;

		$urls = [Craft::$app->config->general->baseCpUrl];
		foreach (Craft::$app->getSites()->getAllSites(true) as $site)
			$urls[] = $site->getBaseUrl();

		foreach ($urls as $url) {
			$parts = is_string($url) ? parse_url($url) : false;
			if (!$parts || empty($parts['scheme']) || empty($parts['host']))
				continue;
			$allowed = strtolower($parts['scheme'] . '://' . $parts['host']) .
				(isset($parts['port']) ? ':' . $parts['port'] : '');
			if ($allowed !== strtolower($origin))
				continue;

			$headers = Craft::$app->getResponse()->getHeaders();
			$headers->set('Access-Control-Allow-Origin', $origin);
			$headers->add('Vary', 'Origin');
			return;
		}
	}

	/**
	 * @param $context
	 *
	 * @return string
	 * @throws \Twig\Error\LoaderError
	 * @throws \yii\base\Exception
	 */
	public function onRegisterSeoHook (&$context)
	{
		$craft = Craft::$app;
		$metaTemplateName = $this->getSettings()['metaTemplate'];

		if ($metaTemplateName)
			return $craft->view->renderTemplate(
				$metaTemplateName,
				$context
			);

		$oldTemplateMode = $craft->view->getTemplateMode();
		try {
			$craft->view->setTemplateMode(View::TEMPLATE_MODE_CP);
			return $craft->view->renderTemplate('seo/_seo/meta', $context);
		} finally {
			$craft->view->setTemplateMode($oldTemplateMode);
		}
	}

	// Misc
	// =========================================================================

	public static function getFieldTypeSettingsVariables ()
	{
		$volumes = Craft::$app->volumes->getViewableVolumes();

		return compact(
			'volumes'
		);
	}

}
