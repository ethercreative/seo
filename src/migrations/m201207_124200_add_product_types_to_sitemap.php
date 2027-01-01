<?php

namespace ether\seo\migrations;

use Craft;
use craft\db\Migration;
use ether\seo\records\SitemapRecord;

/**
 * m201207_124200_add_product_types_to_sitemap migration.
 */
class m201207_124200_add_product_types_to_sitemap extends Migration
{
	/**
	 * @inheritdoc
	 */
	public function safeUp()
	{
		$this->_dropGroupCheck();
		$this->alterColumn(SitemapRecord::$tableName, 'group', $this->enum('group', [
			'sections', 'categories', 'productTypes', 'customUrls',
		])->notNull());
	}

	/**
	 * @inheritdoc
	 */
	public function safeDown()
	{
		$this->_dropGroupCheck();
		$this->alterColumn(SitemapRecord::$tableName, 'group', $this->enum('group', [
			'sections', 'categories', 'customUrls',
		])->notNull());
	}

	/**
	 * Drop group check. Not called `dropCheck`: Yii's migration class has a
	 * public method of that name with different arguments.
	 */
	private function _dropGroupCheck()
	{
		if ($this->db->getIsMysql())
			return;

		// The constraint isn't there on every install, and a failed statement
		// would abort the whole migration on PostgreSQL.
		$this->execute(
			'ALTER TABLE ' . $this->db->quoteTableName(SitemapRecord::$tableName) .
			' DROP CONSTRAINT IF EXISTS ' . $this->db->quoteColumnName('seo_sitemap_group_check')
		);
	}
}
