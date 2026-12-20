<?php
/**
 * The status a REST refusal carries (#691).
 *
 * @package WaitCast\Tests\Functional
 */

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Rest\ConsoleController;
use WaitCast\Rest\DevicesController;
use WaitCast\Rest\Errors;
use WP_Error;
use WP_UnitTestCase;

/**
 * @covers \WaitCast\Rest\Errors
 */
final class ErrorsTest extends WP_UnitTestCase {

	public function test_an_error_without_a_status_takes_the_default_and_keeps_its_data(): void {
		$error = Errors::withStatus( new WP_Error( 'x', 'Message.', array( 'column' => 'url' ) ), 422 );
		self::assertSame( array( 'column' => 'url', 'status' => 422 ), $error->get_error_data() );
		self::assertSame( 'Message.', $error->get_error_message() );

		$bare = Errors::withStatus( new WP_Error( 'x', 'Message.' ), 409 );
		self::assertSame( array( 'status' => 409 ), $bare->get_error_data() );

		$scalar = Errors::withStatus( new WP_Error( 'x', 'Message.', 'text' ), 400 );
		self::assertSame( array( 'status' => 400 ), $scalar->get_error_data(), 'Data that is not an array gives way to the status.' );
	}

	public function test_an_error_with_a_status_keeps_it(): void {
		$error = Errors::withStatus( new WP_Error( 'x', 'Message.', array( 'status' => 404, 'column' => 'id' ) ), 400 );
		self::assertSame( array( 'status' => 404, 'column' => 'id' ), $error->get_error_data() );
	}

	public function test_the_two_controllers_default_as_they_did(): void {
		self::assertSame( 400, DevicesController::badRequest( new WP_Error( 'x', 'm' ) )->get_error_data()['status'] );
		$refused = new \ReflectionMethod( ConsoleController::class, 'refused' );
		$error   = $refused->invoke( null, new WP_Error( 'x', 'm' ) );
		self::assertInstanceOf( WP_Error::class, $error );
		self::assertSame( 409, $error->get_error_data()['status'] );
	}
}
