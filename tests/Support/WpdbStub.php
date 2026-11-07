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
		return 1;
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
