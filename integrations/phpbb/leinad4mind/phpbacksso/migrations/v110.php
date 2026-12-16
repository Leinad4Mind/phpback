<?php

/**
 * @copyright (c) PHPBack contributors
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace leinad4mind\phpbacksso\migrations;

class v110 extends \phpbb\db\migration\migration
{
	public static function depends_on()
	{
		return [v100::class];
	}

	public function update_data()
	{
		return [['config.add', ['phpback_board_id', bin2hex(random_bytes(16))]]];
	}
}
