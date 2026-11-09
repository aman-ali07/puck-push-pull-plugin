<?php
/**
 * Per-target operation lock.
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
 * Serializes push, deploy, and rollback work per repository.
 *
 * The webhook idempotency store makes a *repeated* delivery safe, but it says
 * nothing about two different operations overlapping: a webhook deploy and a
 * manual deploy of the same slug can both start, and both write the same files
 * while the other is mid-restore. Locking is the missing half.
 *
 * Acquire is a single `INSERT IGNORE` against the options table, so the frame
 * that loses the race cannot overwrite the winner. A plain `add_option()` would
 * not do: WordPress inserts with `ON DUPLICATE KEY UPDATE`, which lets a second
 * caller replace the first one's value and both proceed believing they hold it.
 *
 * Locks expire. A process killed mid-deploy would otherwise block its target
 * forever, and a stuck lock that needs database surgery is worse than a lock
 * that lapses — the TTL is the recovery path, so it must be longer than a real
 * deploy and short enough to be tolerable.
 *
 * @package Puck_Push_Pull
 */
class Puck_Operation_Lock {

	/**
	 * Option name prefix. Each repository gets one option.
	 */
	const OPTION_PREFIX = 'puck_lock_';

	/**
	 * Default lifetime in seconds.
	 *
	 * A deploy is a download, an unzip, and a health check; fifteen minutes is
	 * far beyond a healthy run and short enough that a crashed run frees itself
	 * while an operator is still watching.
	 */
	const DEFAULT_TTL = 900;

	/**
	 * Attempts to take the lock for a repository.
	 *
	 * @param string $repo_id   Repository ID.
	 * @param string $operation Operation name for diagnostics ('push', 'deploy', 'rollback').
	 * @param int    $ttl       Lock lifetime in seconds.
	 * @return string|WP_Error Lock token on success, WP_Error when already held.
	 */
	public static function acquire( $repo_id, $operation, $ttl = self::DEFAULT_TTL ) {
		global $wpdb;

		$name  = self::option_name( $repo_id );
		$token = bin2hex( random_bytes( 8 ) );
		$now   = time();

		$payload = wp_json_encode(
			array(
				'operation'  => sanitize_key( $operation ),
				'token'      => $token,
				'expires_at' => $now + max( 1, (int) $ttl ),
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock must be an atomic insert/compare-and-swap, which the options API cannot express; the cache entry is deleted immediately after each write.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$name,
				$payload
			)
		);

		if ( 1 === (int) $inserted ) {
			self::flush_cache( $name );

			return $token;
		}

		$current = self::read( $name );
		$state   = is_string( $current ) ? json_decode( $current, true ) : null;

		if ( is_array( $state ) && isset( $state['expires_at'] ) && (int) $state['expires_at'] > $now ) {
			return new WP_Error(
				'puck_operation_locked',
				sprintf(
					'A %s operation is already running for this repository and is expected to finish by %s. Wait for it to complete, then retry.',
					isset( $state['operation'] ) ? $state['operation'] : 'sync',
					gmdate( 'H:i:s', (int) $state['expires_at'] ) . ' UTC'
				),
				array(
					'operation'  => isset( $state['operation'] ) ? $state['operation'] : '',
					'expires_at' => (int) $state['expires_at'],
				)
			);
		}

		// The existing row is expired, so take it over. The comparison against the
		// exact value just read is what keeps this safe: if another request
		// replaced it in between, this update matches zero rows and we lose.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock must be an atomic insert/compare-and-swap, which the options API cannot express; the cache entry is deleted immediately after each write.
		$stolen = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$payload,
				$name,
				(string) $current
			)
		);

		if ( 1 === (int) $stolen ) {
			self::flush_cache( $name );
			self::log_takeover( $repo_id, $operation );

			return $token;
		}

		return new WP_Error(
			'puck_operation_locked',
			'Another sync operation started for this repository at the same moment. Retry in a few seconds.'
		);
	}

	/**
	 * Releases a lock held by this caller.
	 *
	 * @param string $repo_id Repository ID.
	 * @param string $token   Token returned by acquire().
	 * @return bool True when the lock was released by this caller.
	 */
	public static function release( $repo_id, $token ) {
		global $wpdb;

		if ( ! is_string( $token ) || '' === $token ) {
			return false;
		}

		$name = self::option_name( $repo_id );

		// Only the token holder may delete the row: without this check a caller
		// whose lock already expired could delete the lock its successor holds.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock must be an atomic insert/compare-and-swap, which the options API cannot express; the cache entry is deleted immediately after each write.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s",
				$name,
				'%' . $wpdb->esc_like( $token ) . '%'
			)
		);

		self::flush_cache( $name );

		return 1 === (int) $deleted;
	}

	/**
	 * Returns the option name used for a repository's lock.
	 *
	 * @param string $repo_id Repository ID.
	 * @return string
	 */
	public static function option_name( $repo_id ) {
		return self::OPTION_PREFIX . sanitize_key( (string) $repo_id );
	}

	/**
	 * Reads the raw stored value, bypassing a possibly stale object cache.
	 *
	 * @param string $name Option name.
	 * @return string|null
	 */
	private static function read( $name ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock must be an atomic insert/compare-and-swap, which the options API cannot express; the cache entry is deleted immediately after each write.
		return $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
				$name
			)
		);
	}

	/**
	 * Drops the option cache entry written around the direct SQL.
	 *
	 * @param string $name Option name.
	 * @return void
	 */
	private static function flush_cache( $name ) {
		wp_cache_delete( $name, 'options' );
	}

	/**
	 * Records that an expired lock was taken over.
	 *
	 * Without this the only trace of a crashed deploy is a missing lock, and the
	 * next operator has no way to tell a slow deploy from a dead one.
	 *
	 * @param string $repo_id   Repository ID.
	 * @param string $operation Operation name.
	 * @return void
	 */
	private static function log_takeover( $repo_id, $operation ) {
		Puck_Audit_Logger::log(
			$repo_id,
			Puck_Audit_Logger::ACTION_PULL,
			Puck_Audit_Logger::STATUS_SKIPPED,
			sprintf( 'Took over an expired operation lock for "%s"; the previous run did not finish cleanly.', sanitize_key( $operation ) )
		);
	}
}
