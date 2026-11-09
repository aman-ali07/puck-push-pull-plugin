<?php
/**
 * Codeberg Provider Driver
 *
 * Specializes Gitea/Forgejo driver for Codeberg.org infrastructure.
 *
 * This file is part of Puck Push & Pull.
 *
 * Puck Push & Pull is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 2 of the License, or
 * (at your option) any later version.
 *
 * Puck Push & Pull is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Puck Push & Pull. If not, see <https://www.gnu.org/licenses/>.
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
