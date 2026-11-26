<?php
/**
 * Minimal $wpdb double for unit tests.
 *
 * Records inserts/queries so tests can assert what the plugin persisted
 * without a database.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Support;

class WpdbStub {

	/** @var string */
	public $prefix = 'wp_';

	/** @var string */
	public $options = 'wp_options';

	/** @var int */
	public $insert_id = 1;

	/** @var array<int, array{table: string, data: array, format: array|null}> */
	public $inserts = array();

	/** @var array<int, string> */
	public $queries = array();

	/** @var array<int, array> */
	public $results = array();

	/** @var mixed */
	public $get_var_result = null;

	/** @var string Last database error, mirroring wpdb::last_error. */
	public $last_error = '';

	/** @var int Default return value for query(). */
	public $query_result = 1;

	/** @var array<int, int> Queued query() return values, consumed in order. */
	public $query_results = array();

	public function get_charset_collate(): string {
		return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
	}

	/**
	 * @param string $query
	 * @param mixed  ...$args
	 * @return string
	 */
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $query ), $args );
	}

	/**
	 * @param string     $table
	 * @param array      $data
	 * @param array|null $format
	 * @return int
	 */
	public function insert( $table, $data, $format = null ) {
		$this->inserts[] = array(
			'table'  => $table,
			'data'   => $data,
			'format' => $format,
		);
		$this->insert_id++;
		return 1;
	}

	/**
	 * @param string $query
	 * @return int
	 */
	public function query( $query ) {
		$this->queries[] = $query;

		if ( ! empty( $this->query_results ) ) {
			return array_shift( $this->query_results );
		}

		return $this->query_result;
	}

	/**
	 * Mirrors wpdb::esc_like().
	 *
	 * @param string $text Text to escape.
	 * @return string
	 */
	public function esc_like( $text ) {
		return addcslashes( (string) $text, '_%\\' );
	}

	/**
	 * @param string $query
	 * @return mixed
	 */
	public function get_var( $query ) {
		$this->queries[] = $query;
		return $this->get_var_result;
	}

	/**
	 * @param string     $query
	 * @param string|int $output
	 * @return array
	 */
	public function get_results( $query, $output = null ) {
		$this->queries[] = $query;
		return $this->results;
	}

	/**
	 * @param string     $query
	 * @param string|int $output
	 * @param int        $row_offset
	 * @return array|null
	 */
	public function get_row( $query, $output = null, $row_offset = 0 ) {
		$this->queries[] = $query;
		return null;
	}
}
