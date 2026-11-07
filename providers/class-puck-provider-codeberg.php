<?php
/**
 * Codeberg Provider Driver
 *
 * Specializes Gitea/Forgejo driver for Codeberg.org infrastructure.
 *
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

/**
 * Codeberg-specific driver built on the shared Gitea/Forgejo implementation.
 *
 * @package Puck_Push_Pull
 */
class Puck_Provider_Codeberg extends Puck_Provider_Gitea {

	/**
	 * Unique provider identifier.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'codeberg';
	}

	/**
	 * Human-readable provider name.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'Codeberg';
	}

	/**
	 * Resolves API base URL.
	 *
	 * @param array $config Repository config.
	 * @return string
	 */
	protected function get_api_base( array $config ) {
		return 'https://codeberg.org/api/v1';
	}
}
