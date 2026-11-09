<?php
/**
 * Audit Logger
 *
 * Records deployment, push, pull, rollback, and webhook activities to
 * the custom database table {$wpdb->prefix}puck_logs.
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
 * Writes append-only audit records for every push, pull, deploy, rollback,
 * and webhook event handled by the plugin.
 *
 * @package Puck_Push_Pull
 */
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
	 * @param string     $repo_id Repository ID or slug.
	 * @param string     $action Action performed.
	 * @param string     $status Status result ('success', 'failed', 'skipped').
	 * @param string     $message Human-readable summary.
	 * @param string     $commit_sha Associated commit SHA if applicable.
	 * @param array|null $payload Additional metadata.
	 * @param string     $correlation_id Operation ID shared by related records (generated when empty).
	 * @param float|null $duration Operation duration in seconds.
	 * @return int|false Inserted ID or false.
	 */
	public static function log( $repo_id, $action, $status, $message, $commit_sha = '', $payload = null, $correlation_id = '', $duration = null ) {
		global $wpdb;

		$table = self::get_table_name();

		$correlation_id = ! empty( $correlation_id ) ? sanitize_text_field( $correlation_id ) : self::new_correlation_id();
		$duration       = null !== $duration ? (float) $duration : null;

		// Sanitize sensitive values out of payload.
		if ( is_array( $payload ) ) {
			array_walk_recursive(
				$payload,
				static function ( &$value, $key ) {
					if ( preg_match( '/(token|secret|password|key|authorization)/i', (string) $key ) ) {
						$value = Puck_Secret_Vault::mask( (string) $value );
					}
				}
			);
		}

		$data = array(
			'repo_id'        => sanitize_key( $repo_id ),
			'action'         => sanitize_text_field( $action ),
			'status'         => sanitize_text_field( $status ),
			'message'        => sanitize_textarea_field( $message ),
			'commit_sha'     => sanitize_text_field( $commit_sha ),
			'payload'        => ! empty( $payload ) ? wp_json_encode( $payload ) : null,
			'correlation_id' => $correlation_id,
			'actor'          => get_current_user_id(),
			'duration'       => $duration,
			'created_at'     => current_time( 'mysql', true ),
		);

		$format = array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%f', '%s' );

		$result = $wpdb->insert( $table, $data, $format ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- audit records are append-only inserts into the plugin's own table; caching writes would be counterproductive.

		return false !== $result ? $wpdb->insert_id : false;
	}

	/**
	 * Generates a UUID v4 used to correlate related audit records.
	 *
	 * @return string
	 */
	public static function new_correlation_id() {
		$bytes = random_bytes( 16 );

		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );

		$hex = bin2hex( $bytes );

		return sprintf(
			'%s-%s-%s-%s-%s',
			substr( $hex, 0, 8 ),
			substr( $hex, 8, 4 ),
			substr( $hex, 12, 4 ),
			substr( $hex, 16, 4 ),
			substr( $hex, 20, 12 )
		);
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
		$joiner = '';

		if ( ! empty( $repo_id ) ) {
			$where[]  = 'repo_id = %s';
			$params[] = $repo_id;
			$joiner   = ' AND';
		}

		if ( ! empty( $status ) ) {
			// The leading joiner is empty for the first predicate, ' AND' afterwards.
			$where[]  = $joiner . ' status = %s';
			$params[] = $status;
		}

		$where_clause = implode( ' ', $where );
		$limit        = max( 1, min( 200, (int) $limit ) );

		$query = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table comes from $wpdb->prefix; $where_clause is assembled only from literal predicates.
			"SELECT * FROM {$table} WHERE {$where_clause} ORDER BY created_at DESC LIMIT %d",
			array_merge( $params, array( $limit ) )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- reads from the plugin's own table with a fully prepared statement.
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

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- retention purge on the plugin's own table; prepared statement.
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $date ) );
	}
}
