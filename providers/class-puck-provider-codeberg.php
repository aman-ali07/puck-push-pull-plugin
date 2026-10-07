<?php
/**
 * Codeberg Provider Driver
 *
 * Specializes Gitea/Forgejo driver for Codeberg.org infrastructure.
 *
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

class Puck_Provider_Codeberg extends Puck_Provider_Gitea {

	public function get_id() {
		return 'codeberg';
	}

	public function get_name() {
		return 'Codeberg';
	}

	protected function get_api_base( array $config ) {
		return 'https://codeberg.org/api/v1';
	}
}
