<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Admin\DevicesPage;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\DeviceHealth;
use WaitCast\Devices\Pairing;
use WaitCast\Issuer\Issuer;
use WaitCast\Issuer\Printing;
use WaitCast\Issuer\PrintTest;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Signal;
use WaitCast\Rest\DevicesController;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The test print a manager asks of an issuer from Devices (#605): when the
 * button may ask, the request the issuer reads through its state and the
 * signal, what it reports, and the card that shows it.
 *
 * @covers \WaitCast\Issuer\PrintTest
 * @covers \WaitCast\Issuer\Printing
 * @covers \WaitCast\Rest\IssuerController
 * @covers \WaitCast\Rest\DevicesController
 * @covers \WaitCast\Admin\DevicesPage
 */
final class IssuerPrintTestTest extends WP_UnitTestCase {

	private int $location;

	public function set_up(): void {
		parent::set_up();
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception of the Central Unit of Education' ) );
		$_GET           = array();
		wp_set_current_user( 0 );
	}

	/**
	 * A paired issuer: its token and id.
	 *
	 * @param string $kind The kind.
	 * @return array{token: string, id: int}
	 */
	private function issuer( string $kind = Devices::KIND_ISSUER ): array {
		$pairing = Pairing::create( $kind, $this->location, 'Entrance', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', time() );
		self::assertIsArray( $claim );
		$device = DeviceAuth::authenticate( $claim['token'], time() );
		self::assertIsArray( $device );
		return array(
			'token' => $claim['token'],
			'id'    => (int) $device['device']['id'],
		);
	}

	/**
	 * An issuer that prints, whose printer was configured and which reported
	 * just now: the button may ask.
	 *
	 * @param int    $id      The device's id.
	 * @param int    $now     Unix UTC seconds.
	 * @param string $printer The printer's state it reports.
	 */
	private function ready( int $id, int $now, string $printer = 'ready' ): void {
		self::assertTrue( Printing::save( $id, true, 'usb', 80, 'cp860' ) );
		DeviceHealth::report( (array) Devices::find( $id ), array( 'printer' => $printer ), $now );
	}

	/**
	 * Report a result as the issuer.
	 *
	 * @param string $token   The device's token.
	 * @param string $request The request's id.
	 * @param string $result  The result.
	 */
	private function answer( string $token, string $request, string $result ): WP_REST_Response {
		$rest = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/issuer/printer/test' );
		$rest->set_param( 'request', $request );
		$rest->set_param( 'result', $result );
		$rest->set_header( DeviceAuth::HEADER, $token );
		return rest_get_server()->dispatch( $rest );
	}

	/**
	 * Call the card's route as the current user.
	 *
	 * @param string $method GET or POST.
	 * @param int    $id     The device's id.
	 */
	private function card( string $method, int $id ): WP_REST_Response {
		return rest_get_server()->dispatch( new WP_REST_Request( $method, '/' . DevicesController::NAMESPACE . '/devices/' . $id . '/print-test' ) );
	}

	public function test_the_button_asks_only_what_can_happen(): void {
		$issuer = $this->issuer();
		$id     = $issuer['id'];
		$now    = time();

		self::assertSame( 'Printing is off on this issuer.', PrintTest::blocked( (array) Devices::find( $id ), $now ) );

		Printing::save( $id, true, 'usb', 80, 'cp860' );
		DeviceHealth::report( (array) Devices::find( $id ), array(), $now );
		self::assertStringStartsWith( 'No printer was configured', PrintTest::blocked( (array) Devices::find( $id ), $now ), 'never reported a printer' );
		DeviceHealth::report( (array) Devices::find( $id ), array( 'printer' => 'none' ), $now );
		self::assertStringStartsWith( 'No printer was configured', PrintTest::blocked( (array) Devices::find( $id ), $now ) );

		foreach ( array( 'ready', 'no_paper', 'disconnected' ) as $state ) {
			DeviceHealth::report( (array) Devices::find( $id ), array( 'printer' => $state ), $now );
			self::assertSame( '', PrintTest::blocked( (array) Devices::find( $id ), $now ), $state . ': health lags, so the issuer is asked and says why' );
		}

		$later = $now + 2 * \WaitCast\Settings::seenInterval() + 1;
		self::assertStringStartsWith( 'The issuer has been offline since ', PrintTest::blocked( (array) Devices::find( $id ), $later ) );
		$view = PrintTest::view( (array) Devices::find( $id ), $later );
		self::assertFalse( $view['active'] );
		self::assertSame( '', $view['status'], 'no test was ever asked' );

		$fresh = $this->issuer();
		Printing::save( $fresh['id'], true, 'usb', 80, 'cp860' );
		$device           = (array) Devices::find( $fresh['id'] );
		$device['health'] = (string) wp_json_encode( array( 'printer' => 'ready' ) );
		self::assertSame( 'The issuer has not connected yet.', PrintTest::blocked( $device, $now ) );

		$refused = PrintTest::request( $id, $later );
		self::assertInstanceOf( \WP_Error::class, $refused );
		self::assertSame( 409, $refused->get_error_data()['status'] );
		self::assertNull( PrintTest::pending( (array) Devices::find( $id ), $later ), 'a refusal writes nothing' );
	}

	public function test_a_request_reaches_the_issuer_once_and_waits_its_time(): void {
		$issuer = $this->issuer();
		$id     = $issuer['id'];
		$now    = time();
		$this->ready( $id, $now );
		Signal::flush();
		$file = Signal::path() . '/' . Signal::name( $this->location ) . '.txt';
		if ( file_exists( $file ) ) {
			unlink( $file );
		}

		$view = PrintTest::request( $id, $now );
		self::assertIsArray( $view );
		self::assertSame(
			array(
				'active'  => false,
				'reason'  => '',
				'waiting' => true,
				'status'  => 'waiting',
				'message' => 'Sent to the issuer. It answers in a few seconds.',
				'paper'   => 'ticket',
			),
			$view
		);
		Signal::flush();
		self::assertFileExists( $file, 'asking tells the issuer at once' );

		$test = Issuer::state( (array) Devices::find( $id ), $now )['printing']['test'];
		self::assertIsArray( $test );
		self::assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', $test['id'] );
		self::assertSame( $now + PrintTest::TTL, $test['until'] );
		self::assertSame( 'ticket', $test['paper'], 'a request that names no paper is a ticket' );
		self::assertSame( 'cp860', Printing::of( (array) Devices::find( $id ) )['codepage'], 'the other settings stay' );

		$again = PrintTest::request( $id, $now + 1 );
		self::assertInstanceOf( \WP_Error::class, $again );
		self::assertSame( 'waitcast_print_test_waiting', $again->get_error_code() );

		$end = $now + PrintTest::TTL;
		DeviceHealth::report( (array) Devices::find( $id ), array( 'printer' => 'ready' ), $end );
		self::assertNull( Issuer::state( (array) Devices::find( $id ), $end )['printing']['test'], 'an issuer that comes back late does not print it' );
		$expired = PrintTest::view( (array) Devices::find( $id ), $end );
		self::assertTrue( $expired['active'] );
		self::assertSame( 'expired', $expired['status'] );
		self::assertSame( 'The issuer did not answer within 10 minutes. The request expired.', $expired['message'] );

		$next = PrintTest::request( $id, $end );
		self::assertIsArray( $next, 'a new request replaces an expired one' );
		self::assertNotSame( $test['id'], Issuer::state( (array) Devices::find( $id ), $end )['printing']['test']['id'] ?? '' );
	}

	public function test_the_issuer_reports_once_for_the_request_it_was_given(): void {
		$issuer = $this->issuer();
		$id     = $issuer['id'];
		$now    = time();
		$this->ready( $id, $now );
		self::assertIsArray( PrintTest::request( $id, $now ) );
		$test = PrintTest::pending( (array) Devices::find( $id ), $now );
		self::assertIsArray( $test );

		$wrong = $this->answer( $issuer['token'], 'ffffffffffffffff', 'printed' );
		self::assertSame( 409, $wrong->get_status(), 'only the request it was given' );
		self::assertSame( 400, $this->answer( $issuer['token'], $test['id'], 'smoking' )->get_status() );
		self::assertInstanceOf( \WP_Error::class, PrintTest::report( $id, $test['id'], 'smoking', $now ) );
		self::assertNotNull( PrintTest::pending( (array) Devices::find( $id ), $now ), 'a refused answer spends nothing' );

		$ok = $this->answer( $issuer['token'], $test['id'], 'printed' );
		self::assertSame( 200, $ok->get_status() );
		self::assertSame( array( 'ok' => true ), $ok->get_data() );
		self::assertNull( PrintTest::pending( (array) Devices::find( $id ), $now ) );
		self::assertSame( 409, $this->answer( $issuer['token'], $test['id'], 'failed' )->get_status(), 'once' );

		$view = PrintTest::view( (array) Devices::find( $id ), $now );
		self::assertTrue( $view['active'] );
		self::assertSame( 'printed', $view['status'] );
		self::assertStringStartsWith( 'Printed at ', $view['message'] );

		$panel = $this->issuer( Devices::KIND_PANEL );
		self::assertSame( 403, $this->answer( $panel['token'], $test['id'], 'printed' )->get_status(), 'only an issuer answers' );
		self::assertInstanceOf( \WP_Error::class, PrintTest::report( $panel['id'], $test['id'], 'printed', $now ) );
	}

	public function test_the_tables_paper_reaches_the_issuer_and_is_kept_with_its_answer(): void {
		$issuer = $this->issuer();
		$id     = $issuer['id'];
		$now    = time();
		$this->ready( $id, $now );

		$wrong = PrintTest::request( $id, $now, 'poster' );
		self::assertInstanceOf( \WP_Error::class, $wrong );
		self::assertSame( 'waitcast_print_test_paper', $wrong->get_error_code() );
		self::assertSame( 'This is not a test paper.', $wrong->get_error_message() );
		self::assertSame( 400, $wrong->get_error_data()['status'] ?? 0 );
		self::assertNull( PrintTest::pending( (array) Devices::find( $id ), $now ), 'a refused paper asks nothing' );

		$view = PrintTest::request( $id, $now, 'tables' );
		self::assertIsArray( $view );
		self::assertSame( 'tables', $view['paper'] );
		$test = Issuer::state( (array) Devices::find( $id ), $now )['printing']['test'];
		self::assertIsArray( $test );
		self::assertSame( 'tables', $test['paper'], 'the issuer is told which paper' );

		self::assertSame( 200, $this->answer( $issuer['token'], $test['id'], 'printed' )->get_status() );
		$done = PrintTest::view( (array) Devices::find( $id ), $now );
		self::assertSame( 'printed', $done['status'] );
		self::assertSame( 'tables', $done['paper'], 'the answer keeps the paper it was for' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$post = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/devices/' . $id . '/print-test' );
		$post->set_param( 'paper', 'poster' );
		self::assertSame( 400, rest_get_server()->dispatch( $post )->get_status(), 'the route takes only a known paper' );
		$post->set_param( 'paper', 'tables' );
		$asked = rest_get_server()->dispatch( $post );
		self::assertSame( 202, $asked->get_status() );
		self::assertSame( 'tables', $asked->get_data()['paper'] );
		self::assertSame( 'tables', PrintTest::pending( (array) Devices::find( $id ), $now )['paper'] ?? '' );
	}

	public function test_each_failure_says_what_to_do_and_a_late_answer_still_counts(): void {
		$issuer   = $this->issuer();
		$id       = $issuer['id'];
		$now      = time();
		$messages = array(
			'no_paper'     => 'The printer is out of paper. Load a roll and test again.',
			'disconnected' => 'The printer is not connected to the issuer. Open the printer panel on the issuer to connect it.',
			'none'         => 'No printer was ever connected on the issuer. Use Configure printer.',
			'no_sample'    => 'The location has no active service to print as a sample.',
			'failed'       => 'The printer did not take the paper. Check its cable or Bluetooth and test again.',
		);
		self::assertSame( array_keys( $messages ), array_values( array_diff( PrintTest::RESULTS, array( 'printed' ) ) ), 'every failure has its words' );
		foreach ( $messages as $result => $message ) {
			$this->ready( $id, $now );
			self::assertIsArray( PrintTest::request( $id, $now ) );
			$test = PrintTest::pending( (array) Devices::find( $id ), $now );
			self::assertIsArray( $test );
			self::assertTrue( PrintTest::report( $id, $test['id'], $result, $now + PrintTest::TTL + 5 ), 'a late answer is still the truth' );
			$view = PrintTest::view( (array) Devices::find( $id ), $now + PrintTest::TTL + 5 );
			self::assertSame( 'failed', $view['status'], $result );
			self::assertSame( $message, $view['message'], $result );
		}

		$device           = (array) Devices::find( $id );
		$device['settings'] = (string) wp_json_encode( array( 'print' => true, PrintTest::KEY => array( 'id' => 'x' ) ) );
		self::assertSame( '', PrintTest::view( $device, $now )['status'], 'a request out of shape reads as none' );
		$device['settings'] = (string) wp_json_encode( array( PrintTest::KEY => array( 'id' => 'x', 'until' => $now + 60, 'result' => 'smoking', 'at' => $now ) ) );
		self::assertSame( array( 'id' => 'x', 'until' => $now + 60, 'paper' => 'ticket' ), PrintTest::pending( $device, $now ), 'a result out of shape reads as none yet, and a request stored before the papers is a ticket' );
		$device['settings'] = (string) wp_json_encode( array( PrintTest::KEY => array( 'id' => 'x', 'until' => $now + 60, 'paper' => 'tables' ) ) );
		self::assertSame( 'tables', PrintTest::pending( $device, $now )['paper'] ?? '' );
		$device['settings'] = (string) wp_json_encode( array( PrintTest::KEY => array( 'id' => 'x', 'until' => $now + 60, 'paper' => 'poster' ) ) );
		self::assertSame( 'ticket', PrintTest::pending( $device, $now )['paper'] ?? '', 'a paper out of shape reads as a ticket' );
	}

	public function test_the_card_s_route_asks_and_reads_for_who_manages_devices(): void {
		$issuer = $this->issuer();
		$id     = $issuer['id'];
		$this->ready( $id, time() );

		self::assertSame( 401, $this->card( 'POST', $id )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		self::assertSame( 403, $this->card( 'POST', $id )->get_status() );
		self::assertSame( 403, $this->card( 'GET', $id )->get_status() );
		self::assertNull( PrintTest::pending( (array) Devices::find( $id ), time() ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$asked = $this->card( 'POST', $id );
		self::assertSame( 202, $asked->get_status() );
		self::assertTrue( $asked->get_data()['waiting'] );
		self::assertSame( 'no-store', $asked->get_headers()['Cache-Control'] );
		self::assertSame( 409, $this->card( 'POST', $id )->get_status(), 'one at a time' );

		$read = $this->card( 'GET', $id );
		self::assertSame( 200, $read->get_status() );
		self::assertSame( 'waiting', $read->get_data()['status'] );

		$panel = $this->issuer( Devices::KIND_PANEL );
		self::assertSame( 404, $this->card( 'GET', $panel['id'] )->get_status() );
		self::assertSame( 400, $this->card( 'POST', $panel['id'] )->get_status() );
	}

	public function test_the_printing_card_shows_the_button_and_why_it_waits(): void {
		$issuer = $this->issuer();
		$id     = $issuer['id'];
		Printing::save( $id, true, 'usb', 80, 'cp860' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['issuer'] = (string) $id;

		ob_start();
		DevicesPage::render();
		$html = (string) ob_get_clean();
		self::assertSame( 2, preg_match_all( '/data-wc-print-test-button="(ticket|tables)"[^>]*disabled/', $html ), 'both papers wait for a printer' );
		self::assertStringContainsString( 'No printer was configured on this issuer yet. Use Configure printer.</p>', $html );
		self::assertStringContainsString( 'data-wc-print-test="' . $id . '"', $html );

		$this->ready( $id, time() );
		self::assertIsArray( PrintTest::request( $id, time(), 'tables' ) );
		ob_start();
		DevicesPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'data-wc-print-test-waiting="1"', $html );
		self::assertStringContainsString( 'data-wc-print-test-paper="tables"', $html );
		self::assertStringContainsString( 'is-waiting', $html );
		self::assertSame( 1, substr_count( $html, '<span data-wc-print-test-label>Printing…</span>' ), 'only the paper that waits says so' );
		self::assertStringContainsString( '<span data-wc-print-test-label>Print test</span>', $html );

		$test = PrintTest::pending( (array) Devices::find( $id ), time() );
		self::assertIsArray( $test );
		PrintTest::report( $id, $test['id'], 'printed', time() );
		ob_start();
		DevicesPage::render();
		$html = (string) ob_get_clean();
		self::assertDoesNotMatchRegularExpression( '/data-wc-print-test-button="[a-z]+"[^>]*disabled/', $html );
		self::assertStringContainsString( '<span data-wc-print-test-label>Test tables</span>', $html );
		self::assertStringContainsString( 'is-printed', $html );
		$_GET = array();
	}
}
