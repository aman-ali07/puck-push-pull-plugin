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

if ( ! class_exists( 'WP_REST_Response' ) ) {
	/**
	 * Minimal REST response double: the data and the status code, which is all
	 * a unit test can observe about a controller's answer.
	 */
	class WP_REST_Response {

		/**
		 * Response payload.
		 *
		 * @var mixed
		 */
		private $data;

		/**
		 * HTTP status.
		 *
		 * @var int
		 */
		private $status;

		/**
		 * @param mixed $data   Response payload.
		 * @param int   $status HTTP status.
		 */
		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}

		/**
		 * @return mixed
		 */
		public function get_data() {
			return $this->data;
		}

		/**
		 * @return int
		 */
		public function get_status() {
			return $this->status;
		}
	}
}

if ( ! class_exists( 'Puck_Test_Cli_Halt' ) ) {
	/**
	 * Thrown by the WP_CLI::halt() double so a test can observe the exit code
	 * instead of terminating the process.
	 */
	class Puck_Test_Cli_Halt extends \RuntimeException {
	}
}

if ( ! class_exists( 'WP_CLI' ) ) {
	/**
	 * Minimal WP_CLI double. Records output and the exit code a command asked
	 * for; halt() throws so control never returns to the command under test.
	 */
	class WP_CLI {

		/**
		 * Printed lines.
		 *
		 * @var string[]
		 */
		public static $messages = array();

		/**
		 * Last requested exit code, or null when the command never halted.
		 *
		 * @var int|null
		 */
		public static $exit_code = null;

		/**
		 * Clears recorded state between tests.
		 *
		 * @return void
		 */
		public static function reset() {
			self::$messages  = array();
			self::$exit_code = null;
		}

		/**
		 * @param string $message  Message.
		 * @param bool   $exit_now Whether to terminate.
		 * @return bool
		 */
		public static function error( $message, $exit_now = true ) {
			self::$messages[] = 'Error: ' . $message;

			if ( $exit_now ) {
				self::$exit_code = 1;
				throw new Puck_Test_Cli_Halt( 'WP_CLI::error', 1 );
			}

			return true;
		}

		/**
		 * @param string $message Message.
		 * @return void
		 */
		public static function success( $message ) {
			self::$messages[] = 'Success: ' . $message;
		}

		/**
		 * @param string $message Message.
		 * @return void
		 */
		public static function line( $message = '' ) {
			self::$messages[] = (string) $message;
		}

		/**
		 * @param string $message Message.
		 * @return string
		 */
		public static function colorize( $message ) {
			return preg_replace( '/%[a-zA-Z]/', '', (string) $message );
		}

		/**
		 * @param int $code Exit code.
		 * @return void
		 */
		public static function halt( $code = 0 ) {
			self::$exit_code = (int) $code;
			throw new Puck_Test_Cli_Halt( 'WP_CLI::halt', (int) $code );
		}

		/**
		 * @param string $name     Command name.
		 * @param mixed  $callable Callback.
		 * @param array  $args     Arguments.
		 * @return void
		 */
		public static function add_command( $name, $callable, $args = array() ) {}
	}
}

if ( ! function_exists( 'puck_test_normalize_path' ) ) {
	/**
	 * Mirrors WordPress's `wp_normalize_path()` for tests.
	 *
	 * The real function converts Windows separators to forward slashes and
	 * collapses repeated separators. Stubbing it as `returnArg()` used to make
	 * the suite pass on Linux and fail on Windows, because production code
	 * relies on normalization to produce manifest keys that match across
	 * platforms — a Windows install would otherwise emit `\a.php` keys that
	 * never match the remote's `a.php`.
	 *
	 * @param string $path Path to normalize.
	 * @return string
	 */
	function puck_test_normalize_path( $path ) {
		$path = str_replace( '\\', '/', (string) $path );
		$path = preg_replace( '|(?<=.)/+|', '/', $path );

		if ( ':' === substr( $path, 1, 1 ) ) {
			$path = ucfirst( $path );
		}

		return $path;
	}

	/**
	 * Mirrors the directory-stripping part of WordPress's `sanitize_file_name()`.
	 *
	 * Core starts from `wp_basename()`, so a name carrying directory components
	 * (`../../etc`) keeps only its final segment. Stubbing this as `returnArg()`
	 * would let a traversal assertion pass or fail for the wrong reason, because
	 * the class under test calls `basename()` a second time.
	 *
	 * @param string $filename File name to sanitize.
	 * @return string
	 */
	function puck_test_sanitize_file_name( $filename ) {
		$filename = str_replace( '\\', '/', (string) $filename );

		return basename( $filename );
	}
}
