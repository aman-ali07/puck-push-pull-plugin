<?php
/**
 * Audit Logger
 *
 * Records deployment, push, pull, rollback, and webhook activities to
 * the custom database table {$wpdb->prefix}puck_logs.
 *
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

class Puck_Audit_Logger {

	/**
	 * Log action constants.
	 */
	const ACTION_PULL     = 'pull';
	const ACTION_PUSH     = 'push';
	const ACTION_WEBHOOK  = 'webhook';
	const ACTION_ROLLBACK = 'rollback';
	const ACTION_TEST     = 'test';

	/**
	 * Log status constants.
	 */
	const STATUS_SUCCESS = 'success';
	const STATUS_FAILED  = 'failed';
	const STATUS_SKIPPED = 'skipped';

	/**
	 * Returns table name.
	 *
	 * @return string
	 */
	public static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'puck_logs';
	}

	/**
	 * Inserts a log record into the database.
	 *
	 * @param string      $repo_id Repository ID or slug.
	 * @param string      $action Action performed.
	 * @param string      $status Status result ('success', 'failed', 'skipped').
	 * @param string      $message Human-readable summary.
	 * @param string      $commit_sha Associated commit SHA if applicable.
	 * @param array|null  $payload Additional metadata.
	 * @return int|false Inserted ID or false.
	 */
	public static function log( $repo_id, $action, $status, $message, $commit_sha = '', $payload = null ) {
		global $wpdb;

		$table = self::get_table_name();

		// Sanitize sensitive values out of payload.
		if ( is_array( $payload ) ) {
			array_walk_recursive(
				$payload,
				function( &$value, $key ) {
					if ( preg_match( '/(token|secret|password|key|authorization)/i', (string) $key ) ) {
						$value = Puck_Secret_Vault::mask( (string) $value );
					}
				}
			);
		}

		$data = array(
			'repo_id'    => sanitize_key( $repo_id ),
			'action'     => sanitize_text_field( $action ),
			'status'     => sanitize_text_field( $status ),
			'message'    => sanitize_textarea_field( $message ),
			'commit_sha' => sanitize_text_field( $commit_sha ),
			'payload'    => ! empty( $payload ) ? wp_json_encode( $payload ) : null,
			'created_at' => current_time( 'mysql', true ),
		);

		$format = array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' );

		$result = $wpdb->insert( $table, $data, $format );

		return false !== $result ? $wpdb->insert_id : false;
	}

	/**
	 * Fetches recent audit logs.
	 *
	 * @param int         $limit Number of records.
	 * @param string|null $repo_id Filter by repository.
	 * @param string|null $status Filter by status.
	 * @return array
	 */
	public static function get_recent( $limit = 50, $repo_id = null, $status = null ) {
		global $wpdb;

		$table = self::get_table_name();

		$where  = array( '1=1' );
		$params = array();

		if ( ! empty( $repo_id ) ) {
			$where[]  = 'repo_id = %s';
			$params[] = $repo_id;
		}

		if ( ! empty( $status ) ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}

		$where_clause = implode( ' AND ', $where );
		$limit        = max( 1, min( 200, (int) $limit ) );

		if ( ! empty( $params ) ) {
			$query = $wpdb->prepare( "SELECT * FROM {$table} WHERE {$where_clause} ORDER BY created_at DESC LIMIT %d", array_merge( $params, array( $limit ) ) );
		} else {
			$query = $wpdb->prepare( "SELECT * FROM {$table} ORDER BY created_at DESC LIMIT %d", $limit );
		}

		$results = $wpdb->get_results( $query, ARRAY_A );
		return is_array( $results ) ? $results : array();
	}

	/**
	 * Purges logs older than N days.
	 *
	 * @param int $days Number of retention days.
	 * @return int Rows deleted.
	 */
	public static function prune( $days = 30 ) {
		global $wpdb;
		$table = self::get_table_name();
		$date  = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );

		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $date ) );
	}
}
