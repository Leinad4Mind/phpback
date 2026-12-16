<?php

/**
 * @copyright (c) PHPBack contributors
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace leinad4mind\phpbacksso\event;

use phpbb\config\config;
use phpbb\db\driver\driver_interface;
use phpbb\event\data;
use phpbb\user;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class email_verification implements EventSubscriberInterface
{
	public function __construct(
		private config $config,
		private driver_interface $db,
		private user $user,
	)
	{
	}

	public static function getSubscribedEvents(): array
	{
		return [
			'core.ucp_register_welcome_email_before' => 'record_registration_challenge',
			'core.ucp_profile_reg_details_sql_ary' => 'record_profile_challenge',
			'core.ucp_activate_after' => 'record_confirmed_email',
		];
	}

	public function record_registration_challenge(data $event): void
	{
		if (!$this->uses_email_activation() || $event['user_actkey'] === ''
			|| $event['message'] !== $this->user->lang('ACCOUNT_INACTIVE'))
		{
			return;
		}

		$record = $event['user_row'];
		$id = (int) $event['user_id'];
		$changes = ['phpback_email_challenge' => $this->challenge($record['user_email'], $event['user_actkey'])];
		$where = $this->db->sql_build_array('SELECT', ['user_id' => $id]);
		$this->db->sql_query('UPDATE ' . USERS_TABLE . ' SET ' . $this->db->sql_build_array('UPDATE', $changes)
			. ' WHERE ' . $where);
	}

	public function record_profile_challenge(data $event): void
	{
		$changes = $event['sql_ary'];
		if (empty($this->config['phpback_email_proof']) || !isset($changes['user_email'])
			|| $changes['user_email'] === $this->user->data['user_email'])
		{
			return;
		}

		$changes['phpback_verified_email'] = '';
		$changes['phpback_email_challenge'] = '';
		if ($this->uses_email_activation() && !empty($changes['user_actkey']))
		{
			$changes['phpback_email_challenge'] = $this->challenge($changes['user_email'], $changes['user_actkey']);
		}
		$event['sql_ary'] = $changes;
	}

	public function record_confirmed_email(data $event): void
	{
		$record = $event['user_row'];
		if (!$this->uses_email_activation() || empty($record['user_actkey'])
			|| !in_array($event['message'], ['ACCOUNT_ACTIVE', 'ACCOUNT_ACTIVE_PROFILE'], true))
		{
			return;
		}

		$id = (int) $record['user_id'];
		$email = $record['user_email'];
		$challenge = $this->challenge($email, $record['user_actkey']);
		$changes = ['phpback_verified_email' => hash('sha256', $email), 'phpback_email_challenge' => ''];
		$where = $this->db->sql_build_array('SELECT', [
			'user_id' => $id,
			'phpback_email_challenge' => $challenge,
			'user_email' => $email,
		]);
		$this->db->sql_query('UPDATE ' . USERS_TABLE . ' SET ' . $this->db->sql_build_array('UPDATE', $changes)
			. ' WHERE ' . $where);
	}

	private function uses_email_activation(): bool
	{
		return !empty($this->config['phpback_email_proof']) && !empty($this->config['email_enable'])
			&& (int) $this->config['require_activation'] === USER_ACTIVATION_SELF;
	}

	private function challenge(string $email, string $key): string
	{
		return hash('sha256', $key . "\0" . $email);
	}
}
