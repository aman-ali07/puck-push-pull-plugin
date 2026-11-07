<?php
/**
 * Base test case wiring Brain Monkey set up/tear down.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests;

use Brain\Monkey;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

abstract class TestCase extends PHPUnitTestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}
}
