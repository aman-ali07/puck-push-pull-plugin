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

if ( ! function_exists( 'wp_parse_url' ) ) {
	/**
	 * Polyfills WordPress's `parse_url()` wrapper.
	 *
	 * Core normalises scheme-relative and path-only inputs before delegating to
	 * `parse_url()`; production always has the real function, so this only needs
	 * to match it for the absolute URLs the plugin parses (repository and
	 * certificate addresses).
	 *
	 * @param string $url       URL to parse.
	 * @param int    $component Optional component constant.
	 * @return mixed Parsed parts, the requested component, or false.
	 */
	function wp_parse_url( $url, $component = -1 ) {
		if ( -1 === $component ) {
			return parse_url( $url );
		}

		return parse_url( $url, $component );
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	/**
	 * Minimal REST request double: exactly the surface the provider webhook
	 * checks touch, so signature verification can be tested without WordPress.
	 */
	class WP_REST_Request {

		/**
		 * Request headers, keyed by lower-case name.
		 *
		 * @var array<string, string>
		 */
		private $headers;

		/**
		 * Query/body parameters.
		 *
		 * @var array<string, mixed>
		 */
		private $params;

		/**
		 * Raw request body.
		 *
		 * @var string
		 */
		private $body;

		/**
		 * @param array<string, string> $headers Header map (any case).
		 * @param array<string, mixed>  $params  Parameter map.
		 * @param string                $body    Raw body.
		 */
		public function __construct( array $headers = array(), array $params = array(), $body = '' ) {
			$this->headers = array_change_key_case( $headers, CASE_LOWER );
			$this->params  = $params;
			$this->body    = $body;
		}

		/**
		 * @param string $name Header name (any case).
		 * @return string
		 */
		public function get_header( $name ) {
			$name = strtolower( (string) $name );
			return isset( $this->headers[ $name ] ) ? $this->headers[ $name ] : '';
		}

		/**
		 * @param string $name Parameter name.
		 * @return mixed
		 */
		public function get_param( $name ) {
			return isset( $this->params[ $name ] ) ? $this->params[ $name ] : null;
		}

		/**
		 * @return string
		 */
		public function get_body() {
			return $this->body;
		}

		/**
		 * @return array<string, mixed>
		 */
		public function get_json_params() {
			$decoded = json_decode( $this->body, true );
			return is_array( $decoded ) ? $decoded : array();
		}
	}
}
