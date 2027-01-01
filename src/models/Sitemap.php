<?php

namespace ether\seo\models;

use craft\base\Model;

class Sitemap extends Model
{

	// Props
	// =========================================================================

	/** @var string */
	public $group;

	/** @var string */
	public $url;

	/** @var string */
	public $frequency;

	/** @var float */
	public $priority;

	/** @var bool */
	public $enabled = false;

	// Methods
	// =========================================================================

	public function rules (): array
	{
		$rules = parent::rules();

		$rules[] = [
			['group', 'url', 'frequency', 'priority'],
			'required',
		];

		$rules[] = [
			['group', 'url', 'frequency'],
			'string', 'max' => 255,
		];

		$rules[] = [
			['priority'],
			'double',
			'min' => 0,
			'max' => 1,
		];

		$rules[] = [
			['enabled'],
			'boolean',
		];

		$rules[] = [
			['group'],
			'in',
			'range' => [
				'sections',
				'categories',
				'customUrls',
				'productTypes',
			],
		];

		$rules[] = [
			'frequency', 'in', 'strict' => true,
			'range' => ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'],
		];

		return $rules;
	}

}
