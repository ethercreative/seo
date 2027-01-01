<?php

namespace ether\seo\models;

use craft\base\Model;

class Redirect extends Model
{

	// Props
	// =========================================================================

	// Props: Public Instance
	// -------------------------------------------------------------------------

	/** @var int */
	public $order;

	/** @var string */
	public $uri;

	/** @var string */
	public $to;

	/** @var string */
	public $type;

	public $siteId;

	public function rules (): array
	{
		return [
			[['order', 'uri', 'to', 'type'], 'required'],
			['order', 'integer', 'min' => 0, 'max' => 2147483647],
			[['uri', 'to'], 'string', 'max' => 255],
			['type', 'in', 'range' => ['301', '302'], 'strict' => true],
			['siteId', 'integer', 'min' => 1],
		];
	}
}
