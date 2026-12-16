<?php

/**
 * @copyright (c) PHPBack contributors
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

if (!defined('IN_PHPBB'))
{
	exit;
}

if (empty($lang) || !is_array($lang))
{
	$lang = [];
}

$lang = array_merge($lang, [
	'PHPBACK_SSO_TITLE' => 'Sign in to PHPBack',
	'PHPBACK_SSO_CONFIRM' => 'Continue to %2$s as %1$s?',
	'PHPBACK_SSO_CONTINUE' => 'Continue',
]);
