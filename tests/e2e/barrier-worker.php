<?php
/**
 * One contender in a simultaneous-access barrier test.
 *
 * Every earlier check that touches the operation lock or the webhook
 * idempotency store runs its contenders *sequentially* — the second caller
 * loses because it runs after the first has already inserted. That proves the
 * insert path, not the race. A real race needs two processes already inside the
 * attempt when the gate opens.
 *
 * This script is one such process. It takes no arguments from the shell; it
 * reads its role from two WordPress options that `barrier-boot.php` has already
 * written, then spins on the server's own clock until the shared start instant
 * passes, and only then performs the contended operation. Spinning rather than
 * sleeping in whole seconds is deliberate: `sleep()` granularity would leave up
 * to a second of skew between contenders, which is wider than the race window
 * this test exists to examine.
 *
 * Output is a single `RESULT won=1|0` line. The runner counts those lines; the
 * pass/fail verdict belongs to the runner because a single process cannot see
 * its competitors.
 *
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit( 1 );

$puck_barrier_mode = (string) get_option( 'puck_barrier_mode', '' );
$puck_barrier_at   = (float) get_option( 'puck_barrier_at', 0 );
$puck_barrier_repo = (string) get_option( 'puck_barrier_repo', '' );

if ( '' === $puck_barrier_mode || $puck_barrier_at <= 0 ) {
	fwrite( STDERR, "barrier-worker: no barrier configured\n" );
	exit( 3 );
}

/*
 * Spin until the barrier instant on the wall clock. Two independent conditions
 * end the wait: the clock reaching the instant (the normal path) and a short
 * cap so a bad option value cannot hang the harness. The cap is generous
 * relative to how far ahead barrier-boot.php sets the instant.
 */
$puck_barrier_deadline = microtime( true ) + 30;
while ( microtime( true ) < $puck_barrier_at && microtime( true ) < $puck_barrier_deadline ) {
	usleep( 200 );
}

/*
 * The contended operation. Each mode returns true only for the contender that
 * actually won the race, which is the whole point: exactly one must.
 */
$puck_barrier_won = false;

switch ( $puck_barrier_mode ) {
	case 'event':
		// The same payload hash from every contender: a replayed delivery.
		$puck_barrier_won = Puck_Webhook_Event_Store::record( $puck_barrier_repo, hash( 'sha256', 'barrier-payload' ), '' );
		break;

	case 'lock':
		$puck_barrier_lock = Puck_Operation_Lock::acquire( $puck_barrier_repo, 'barrier' );
		$puck_barrier_won  = is_string( $puck_barrier_lock );

		// Deliberately not released here. Releasing inside the contender re-opens
		// the race: the winner can free the row before a slower contender reaches
		// its INSERT, and that contender then "wins" too — which is a property of
		// the test, not of the lock. `barrier-clear.php` removes the row after all
		// contenders have exited.
		break;

	default:
		fwrite( STDERR, "barrier-worker: unknown mode '{$puck_barrier_mode}'\n" );
		exit( 3 );
}

printf( "RESULT won=%d\n", $puck_barrier_won ? 1 : 0 );

exit( 0 );
