<?php
/**
 * Clears the barrier state after a run.
 *
 * Kept separate from the worker so that "did the race happen" and "is the
 * install clean" are different questions: a failed run must still clean up, or
 * the next run inherits a barrier instant in the past and silently degrades to
 * the sequential behaviour this test exists to escape.
 *
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit( 1 );

$puck_barrier_repo = (string) get_option( 'puck_barrier_repo', '' );

delete_option( 'puck_barrier_mode' );
delete_option( 'puck_barrier_repo' );
delete_option( 'puck_barrier_at' );

if ( '' !== $puck_barrier_repo ) {
	global $wpdb;

	// The event row is a fixture, not evidence: the evidence is already in the
	// runner's verdict by the time this runs.
	$wpdb->delete(
		Puck_Webhook_Event_Store::get_table_name(),
		array( 'repo_id' => $puck_barrier_repo ),
		array( '%s' )
	);

	// Deleted directly rather than through release(): release() requires the
	// holder's token and refuses an empty one, which is exactly right in
	// production and useless for cleaning up after a worker that exited
	// without releasing.
	delete_option( Puck_Operation_Lock::option_name( $puck_barrier_repo ) );
}

echo "BARRIER cleared\n";
