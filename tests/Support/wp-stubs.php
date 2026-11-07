<?php
/**
 * Minimal WordPress error primitives for unit tests.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {

		/** @var array<string, array<int, string>> */
		private $errors = array();

		/** @var array<string, mixed> */
		private $error_data = array();

		/**
		 * @param string $code
		 * @param string $message
		 * @param mixed  $data
		 */
		public function __construct( $code = '', $message = '', $data = '' ) {
			if ( '' !== $code ) {
				$this->errors[ $code ][] = $message;
			}
			if ( '' !== $data && null !== $data ) {
				$this->error_data[ $code ] = $data;
			}
		}

		/** @return string */
		public function get_error_code() {
			$codes = array_keys( $this->errors );
			return isset( $codes[0] ) ? $codes[0] : '';
		}

		/**
		 * @param string $code
		 * @return string
		 */
		public function get_error_message( $code = '' ) {
			if ( '' === $code ) {
				$code = $this->get_error_code();
			}
			return isset( $this->errors[ $code ][0] ) ? $this->errors[ $code ][0] : '';
		}

		/**
		 * @param string $code
		 * @return mixed
		 */
		public function get_error_data( $code = '' ) {
			if ( '' === $code ) {
				$code = $this->get_error_code();
			}
			return isset( $this->error_data[ $code ] ) ? $this->error_data[ $code ] : null;
		}

		/** @return array<int, string> */
		public function get_error_codes() {
			return array_keys( $this->errors );
		}

		/** @return bool */
		public function has_errors() {
			return ! empty( $this->errors );
		}

		/**
		 * @param string $code
		 * @param string $message
		 * @param mixed  $data
		 * @return void
		 */
		public function add( $code, $message, $data = '' ) {
			$this->errors[ $code ][] = $message;
			if ( '' !== $data && null !== $data ) {
				$this->error_data[ $code ] = $data;
			}
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	/**
	 * @param mixed $thing
	 * @return bool
	 */
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}
