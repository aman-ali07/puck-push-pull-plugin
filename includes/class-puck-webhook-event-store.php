<?php
/**
 * Webhook delivery idempotency store.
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
 * Records provider webhook deliveries so a retried event deploys exactly once.
 *
 * The replay key is the SHA-256 hash of the raw request body. Every provider
 * that retries a delivery resends a byte-identical payload, so the hash is a
 * stable identity without requiring each driver to expose its own delivery-ID
 * concept — which would mean an eight-implementation change to the provider SPI
 * for a detail only this table needs.
 *
 * The provider's delivery ID (`X-GitHub-Delivery` and friends) is stored next to
 * the hash for operator visibility, but correctness never depends on it: a
 * missing or unrecognised header degrades the record, not the guarantee.
 *
 * @package Puck_Push_Pull
 */
class Puck_Webhook_Event_Store {

	/**
	 * How long a delivery is remembered.
	 *
	 * Provider retry windows are bounded (GitHub retries for hours, SNS for up to
	 * three days), so a week covers every realistic replay while keeping the
	 * table small.
	 */
	const RETENTION_DAYS = 7;

	/**
	 * Column width for the provider-supplied event ID.
	 */
	const MAX_EVENT_ID_LENGTH = 191;

	/**
	 * Returns the fully-prefixed table name.
	 *
	 * @return string
	 */
	public static function get_table_name() {
		global $wpdb;

		return $wpdb->prefix . 'puck_webhook_events';
	}

	/**
	 * Records a delivery, reporting whether it is new.
	 *
	 * The unique index on `(repo_id, payload_hash)` is the actual guarantee; this
	 * lookup only produces a clean answer without depending on an insert error.
	 * Two concurrent identical deliveries can both miss the lookup and both
	 * attempt the insert — one loses to the index and is reported as a duplicate,
	 * which is the desired outcome.
	 *
	 * @param string $repo_id          Repository ID.
	 * @param string $payload_hash     SHA-256 of the raw request body.
	 * @param string $provider_event_id Optional provider delivery ID.
	 * @return bool|WP_Error True when new, false when already seen, WP_Error on a database failure.
	 */
	public static function record( $repo_id, $payload_hash, $provider_event_id = '' ) {
		global $wpdb;

		$table        = self::get_table_name();
		$repo_id      = sanitize_key( $repo_id );
		$payload_hash = substr( (string) $payload_hash, 0, 64 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- idempotency lookups must not be cached; a stale hit would silently drop a real delivery.
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE repo_id = %s AND payload_hash = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from $wpdb->prefix, never from input.
				$repo_id,
				$payload_hash
			)
		);

		if ( null !== $existing ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- append-only insert into the plugin's own table.
		$inserted = $wpdb->insert(
			$table,
			array(
				'repo_id'           => $repo_id,
				'provider_event_id' => self::truncate( (string) $provider_event_id ),
				'payload_hash'      => $payload_hash,
				'received_at'       => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%s' )
		);

		if ( false !== $inserted ) {
			return true;
		}

		// A lost unique-key race is a replay; any other insert error is a fault.
		// Calling both "duplicate" makes the controller answer 200 and the
		// provider stops retrying, so a real delivery is never deployed.
		$db_error = strtolower( isset( $wpdb->last_error ) ? (string) $wpdb->last_error : '' );
		if ( false !== strpos( $db_error, 'duplicate' ) || false !== strpos( $db_error, 'unique constraint' ) ) {
			return false;
		}

		return new WP_Error(
			'puck_webhook_event_store_failed',
			'The webhook delivery could not be recorded: ' . ( '' !== $db_error ? $db_error : 'the database insert failed.' )
		);
	}

	/**
	 * Deletes deliveries older than the retention window.
	 *
	 * @param int $days Retention window in days.
	 * @return int Number of deleted rows, or 0 on failure.
	 */
	public static function prune( $days = self::RETENTION_DAYS ) {
		global $wpdb;

		$table  = self::get_table_name();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( (int) $days * DAY_IN_SECONDS ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded maintenance delete on the plugin's own table.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE received_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from $wpdb->prefix, never from input.
				$cutoff
			)
		);

		return false === $deleted ? 0 : (int) $deleted;
	}

	/**
	 * Truncates a provider event ID to the column width.
	 *
	 * @param string $value Event ID.
	 * @return string
	 */
	private static function truncate( $value ) {
		return function_exists( 'mb_substr' )
			? mb_substr( $value, 0, self::MAX_EVENT_ID_LENGTH )
			: substr( $value, 0, self::MAX_EVENT_ID_LENGTH );
	}
}
