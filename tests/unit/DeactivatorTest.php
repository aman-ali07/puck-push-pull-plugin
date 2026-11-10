<?php
/**
 * Deactivation cleanup tests.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\TestCase;

/**
 * Deactivation must clear every recurring event the plugin schedules.
 *
 * An event left behind has no callback while the plugin is inactive, so it
 * repeats as a no-op in the cron option forever — including the auto-push event
 * added after the original two.
 */
final class DeactivatorTest extends TestCase {

	/**
	 * The deactivator unschedules all three recurring hooks.
	 */
	public function test_deactivate_clears_every_recurring_event(): void {
		$cleared = array();

		Functions\when( 'delete_site_transient' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			function ( $hook ) use ( &$cleared ) {
				$cleared[] = $hook;

				return true;
			}
		);

		\Puck_Deactivator::deactivate();

		$this->assertContains( \Puck_Cron::HOOK_CHECK_UPDATES, $cleared );
		$this->assertContains( \Puck_Cron::HOOK_AUTO_PUSH, $cleared );
		$this->assertContains( \Puck_Cron::HOOK_PRUNE_LOGS, $cleared );
	}
}
