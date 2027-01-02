<?php

namespace ether\seo\models;

use craft\base\Model;

class Settings extends Model
{

	// Variables
	// =========================================================================

	// Variables: Sitemap
	// -------------------------------------------------------------------------

	/** @var string */
	public $sitemapName = 'sitemap';

	/** @var int */
	public $sitemapLimit = 1000;

	/** @var boolean */
	public $removeAlternateUrls = false;

	// Variables: Field Type
	// -------------------------------------------------------------------------

	/**
	 * @var string
	 * @deprecated
	 */
	public $titleSuffix;

	/** @var array */
	public $title = [
		[
			'key'      => '1',
			'template' => '{title}',
			'locked'   => false,
		],
		[
			'key'      => '2',
			'template' => ' - {{ siteName }}',
			'locked'   => true,
		]
	];

	/** @var string */
	public $description;

	/** @var array */
	public $socialImage;

	/** @var string */
	public $metaTemplate;

	/** @var array */
	public $robots;

	/**
	 * @var string[]|string The environments search engines may index. Everywhere
	 * else (and whenever dev mode is on) every page is marked noindex.
	 * Use `'*'` to never block indexing by environment. Set in `config/seo.php`.
	 */
	public $productionEnvironments = ['production'];

	/**
	 * @var bool Whether the canonical URL is also sent as a `Link` response header.
	 * The `<link rel="canonical">` tag is not affected. Set in `config/seo.php`.
	 */
	public $canonicalHeader = true;

	/**
	 * @var bool Whether the default meta template outputs a
	 *   `<link rel="canonical">` tag. Set in config/seo.php.
	 */
	public $canonicalTag = true;

	// Variables: Robots
	// -------------------------------------------------------------------------

	/** @var string */
	public $robotsTxt = <<<xyzzy
{# Sitemap URL #}
Sitemap: {{ url(seo.sitemapName ~ '.xml') }}

{# Disallows #}
{% if craft.seo.indexingBlocked %}

{# Disallow access to everything when NOT in production #}
User-agent: *
Disallow: /

{% else %}

{# Disallow access to cpresources/ when live #}
User-agent: *
Disallow: /cpresources/

{% endif %}
xyzzy;

	/**
	 * @var string The template for `/llms.txt`, a plain-text guide to the site
	 *   for AI tools. Nothing is served while this is empty.
	 */
	public $llmsTxt = '';

	// Variables: Social
	// -------------------------------------------------------------------------

	/** @var string */
	public $facebookAppId;

	/** @var string */
	public $twitterHandle;

	// Methods
	// =========================================================================

	/**
	 * @return array
	 */
	public function rules (): array
	{
		return [
			[
				['sitemapName', 'sitemapLimit'],
				'required'
			],
			[
				['sitemapName', 'titleSuffix', 'metaTemplate', 'llmsTxt'],
				'string'
			],
			['sitemapName', 'string', 'max' => 255],
			['sitemapName', 'match', 'pattern' => '~^[\pL\pN_-][\pL\pN_.-]*(?:/[\pL\pN_-][\pL\pN_.-]*)*$~uD'],
			[
				['sitemapLimit'],
				'integer', 'min' => 1, 'max' => 50000
			],
			[
				['socialImage'],
				'each', 'rule' => ['integer']
			],
            [
                ['removeAlternateUrls', 'canonicalHeader', 'canonicalTag'],
                'boolean'
            ],
		];
	}

}
