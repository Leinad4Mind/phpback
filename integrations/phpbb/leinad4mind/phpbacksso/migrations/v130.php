<?php

/**
 * @copyright (c) PHPBack contributors
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace leinad4mind\phpbacksso\migrations;

use phpbb\db\migration\migration;

class v130 extends migration
{
	public static function depends_on()
	{
		return [v110::class];
	}

	public function update_schema()
	{
		return ['add_columns' => [
			$this->table_prefix . 'users' => [
				'phpback_email_challenge' => ['CHAR:64', ''],
				'phpback_verified_email' => ['CHAR:64', ''],
			],
		]];
	}

	public function update_data()
	{
		return [['config.add', ['phpback_email_proof', 1]]];
	}

	public function revert_schema()
	{
		return ['drop_columns' => [
			$this->table_prefix . 'users' => ['phpback_email_challenge', 'phpback_verified_email'],
		]];
	}
}
