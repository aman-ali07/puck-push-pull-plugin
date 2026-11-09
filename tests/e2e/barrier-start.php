<?php
/**
 * Sets up the barrier state both contenders and the runner read.
 *
 * Run once, immediately before the contenders are launched. It records the
 * contended resource, the mode, and the future instant the race will start at.
 *
 * The instant is a couple of seconds out on purpose: `docker compose run` takes
 * about that long to start a container, and a barrier that has already passed
 * would release every contender as it arrived — which is the sequential test
 * that already exists, not a race.
 *
 * Prints the barrier instant so the runner can quote it in its log.
 *
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit( 1 );

$puck_barrier_mode = isset( $args[0] ) ? sanitize_key( $args[0] ) : '';

if ( ! in_array( $puck_barrier_mode, array( 'event', 'lock' ), true ) ) {
	fwrite( STDERR, "barrier-start: expected mode 'event' or 'lock'\n" );
	exit( 3 );
}

$puck_barrier_repo = 'barrier-' . wp_generate_password( 8, false, false );

update_option( 'puck_barrier_mode', $puck_barrier_mode, false );
update_option( 'puck_barrier_repo', $puck_barrier_repo, false );
update_option( 'puck_barrier_at', microtime( true ) + 6, false );

printf( "BARRIER mode=%s repo=%s\n", $puck_barrier_mode, $puck_barrier_repo );
