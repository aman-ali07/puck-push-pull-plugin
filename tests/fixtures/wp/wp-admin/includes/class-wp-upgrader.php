<?php
/**
 * Fixture: minimal WordPress upgrader classes.
 *
 * Only the surface `Puck_Silent_Upgrader` touches is provided. The outcome of
 * `upgrade()` is controlled through `$GLOBALS['puck_test_upgrade_result']` so a
 * test can drive both the success and the failure path without WordPress, which
 * is what previously made the deployment-failure path untestable.
 */

declare( strict_types=1 );

if ( ! class_exists( 'Automatic_Upgrader_Skin' ) ) {
	/**
	 * Stand-in for WordPress's silent skin.
	 */
	class Automatic_Upgrader_Skin {

		/**
		 * @param array $args Skin arguments.
		 */
		public function __construct( $args = array() ) {}
	}
}

if ( ! class_exists( 'Theme_Upgrader' ) ) {
	/**
	 * Stand-in for WordPress's theme upgrader.
	 */
	class Theme_Upgrader {

		/**
		 * Skin instance.
		 *
		 * @var Automatic_Upgrader_Skin|null
		 */
		protected $skin;

		/**
		 * @param Automatic_Upgrader_Skin|null $skin Skin instance.
		 */
		public function __construct( $skin = null ) {
			$this->skin = $skin;
		}

		/**
		 * Returns the scripted result, defaulting to success.
		 *
		 * @param string $theme Theme slug.
		 * @return true|WP_Error
		 */
		public function upgrade( $theme ) {
			return array_key_exists( 'puck_test_upgrade_result', $GLOBALS )
				? $GLOBALS['puck_test_upgrade_result']
				: true;
		}

		/**
		 * Records an install request and returns the scripted result.
		 *
		 * @param string $package Package path handed to the upgrader.
		 * @param array  $args    Install arguments.
		 * @return true|WP_Error
		 */
		public function install( $package, $args = array() ) {
			$GLOBALS['puck_test_install_calls'][] = array(
				'type'    => 'theme',
				'package' => $package,
				'args'    => $args,
			);

			return array_key_exists( 'puck_test_install_result', $GLOBALS )
				? $GLOBALS['puck_test_install_result']
				: true;
		}
	}
}

if ( ! class_exists( 'Plugin_Upgrader' ) ) {
	/**
	 * Stand-in for WordPress's plugin upgrader.
	 */
	class Plugin_Upgrader {

		/**
		 * Skin instance.
		 *
		 * @var Automatic_Upgrader_Skin|null
		 */
		protected $skin;

		/**
		 * @param Automatic_Upgrader_Skin|null $skin Skin instance.
		 */
		public function __construct( $skin = null ) {
			$this->skin = $skin;
		}

		/**
		 * Returns the scripted result, defaulting to success.
		 *
		 * @param string $plugin Plugin entry file.
		 * @return true|WP_Error
		 */
		public function upgrade( $plugin ) {
			return array_key_exists( 'puck_test_upgrade_result', $GLOBALS )
				? $GLOBALS['puck_test_upgrade_result']
				: true;
		}

		/**
		 * Records an install request and returns the scripted result.
		 *
		 * @param string $package Package path handed to the upgrader.
		 * @param array  $args    Install arguments.
		 * @return true|WP_Error
		 */
		public function install( $package, $args = array() ) {
			$GLOBALS['puck_test_install_calls'][] = array(
				'type'    => 'plugin',
				'package' => $package,
				'args'    => $args,
			);

			return array_key_exists( 'puck_test_install_result', $GLOBALS )
				? $GLOBALS['puck_test_install_result']
				: true;
		}
	}
}
