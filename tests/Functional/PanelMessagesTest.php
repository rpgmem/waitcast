<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Board;
use WaitCast\Panel\Config;
use WaitCast\Panel\Messages;
use WaitCast\Rest\DevicesController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Panel messages (#88): what is stored and refused, what a panel is told,
 * and the contract another plugin sends through.
 *
 * @covers \WaitCast\Panel\Messages
 * @covers \WaitCast\Panel\Board
 * @covers \WaitCast\Rest\PanelController
 */
final class PanelMessagesTest extends WP_UnitTestCase {

	private int $location;

	private int $panel;

	private string $token;

	private int $other;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		delete_option( Messages::OPTION );
		$this->location               = (int) Locations::insert( array( 'name' => 'Reception' ) );
		[ $this->panel, $this->token ] = $this->pair( Devices::KIND_PANEL, 'Hall' );
		[ $this->other ]              = $this->pair( Devices::KIND_PANEL, 'Annex' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
	}

	/**
	 * Pair a device at the location.
	 *
	 * @return array{0: int, 1: string} Id and token.
	 */
	private function pair( string $kind, string $label ): array {
		$pairing = Pairing::create( $kind, $this->location, $label, 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		return array( (int) $claim['device']['id'], $claim['token'] );
	}

	/**
	 * Ask the panel route.
	 */
	private function poll( string $etag = '' ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/panel' );
		$request->set_header( DeviceAuth::HEADER, $this->token );
		if ( '' !== $etag ) {
			$request->set_header( 'If-None-Match', $etag );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_a_message_reaches_the_chosen_panels_as_plain_text_until_its_time(): void {
		$now  = time();
		$sent = Messages::send( array( $this->panel, $this->panel, 999 ), " <b>System</b>\n down ", "Please\twait <script>x</script>", 15, 'ffc', $now );
		self::assertSame( array( $this->panel ), $sent, 'Kept once, and an unknown id is left out.' );

		$current = Messages::current( $this->panel, $now + 60 );
		self::assertIsArray( $current );
		self::assertSame( 'System down', $current['title'] );
		self::assertSame( 'Please wait', $current['body'] );
		self::assertSame( 15 * MINUTE_IN_SECONDS - 60, $current['seconds'] );
		self::assertNull( Messages::current( $this->other, $now ), 'A panel not chosen shows nothing.' );
		self::assertNull( Messages::current( $this->panel, $now + 15 * MINUTE_IN_SECONDS ), 'It leaves when its time is up.' );

		$stored = get_option( Messages::OPTION );
		self::assertSame( 'ffc', $stored[ $this->panel ]['source'] );
		self::assertSame( get_current_user_id(), $stored[ $this->panel ]['sent_by'] );
		self::assertFalse( wp_load_alloptions()[ Messages::OPTION ] ?? false, 'The option is not autoloaded.' );
	}

	public function test_a_new_message_replaces_the_current_one_and_end_takes_it_off(): void {
		$now   = time();
		$first = Messages::send( array( $this->panel, $this->other ), 'First', '', 10, 'waitcast', $now );
		self::assertIsArray( $first );
		$id = Messages::current( $this->panel, $now )['id'] ?? '';
		self::assertIsArray( Messages::send( array( $this->panel ), 'Second', '', 5, 'waitcast', $now ) );
		self::assertSame( 'Second', Messages::current( $this->panel, $now )['title'] ?? '' );
		self::assertNotSame( $id, Messages::current( $this->panel, $now )['id'] ?? '' );
		self::assertSame( 'First', Messages::current( $this->other, $now )['title'] ?? '', 'The other panel keeps its own.' );

		self::assertTrue( Messages::end( $this->panel, $now ) );
		self::assertNull( Messages::current( $this->panel, $now ) );
		self::assertFalse( Messages::end( $this->panel, $now ), 'Nothing left to end.' );
		self::assertNotNull( Messages::current( $this->other, $now ) );
	}

	public function test_an_expired_message_is_dropped_on_the_next_write(): void {
		$now = time();
		self::assertIsArray( Messages::send( array( $this->other ), 'Old', '', 1, 'waitcast', $now - HOUR_IN_SECONDS ) );
		self::assertIsArray( Messages::send( array( $this->panel ), 'New', '', 1, 'waitcast', $now ) );
		self::assertSame( array( $this->panel ), array_keys( get_option( Messages::OPTION ) ) );
	}

	public function test_what_is_refused(): void {
		$now = time();
		self::assertSame( 'waitcast_message_title', $this->code( Messages::send( array( $this->panel ), ' <i></i> ', 'Body', 5, 'waitcast', $now ) ) );
		self::assertSame( 'waitcast_message_minutes', $this->code( Messages::send( array( $this->panel ), 'T', '', 0, 'waitcast', $now ) ) );
		self::assertSame( 'waitcast_message_minutes', $this->code( Messages::send( array( $this->panel ), 'T', '', Messages::MINUTES_MAX + 1, 'waitcast', $now ) ) );
		self::assertSame( 'waitcast_message_panels', $this->code( Messages::send( array(), 'T', '', 5, 'waitcast', $now ) ) );

		Devices::update( $this->panel, array( 'revoked_at' => $now ) );
		self::assertSame( 'waitcast_message_panels', $this->code( Messages::send( array( $this->panel ), 'T', '', 5, 'waitcast', $now ) ), 'A revoked panel is not a choice.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		$refused = Messages::send( array( $this->other ), 'T', '', 5, 'waitcast', $now );
		self::assertSame( 'waitcast_message_forbidden', $this->code( $refused ) );
		self::assertSame( 403, $refused instanceof WP_Error ? $refused->get_error_data()['status'] : 0 );
		self::assertFalse( get_option( Messages::OPTION ), 'Nothing was stored.' );
	}

	public function test_lengths_and_the_source_are_bounded(): void {
		$now = time();
		self::assertIsArray( Messages::send( array( $this->panel ), str_repeat( 'á', 200 ), str_repeat( 'b', 500 ), 5, 'Not A Source!', $now ) );
		$current = Messages::current( $this->panel, $now );
		self::assertSame( Messages::TITLE_MAX, mb_strlen( $current['title'] ?? '' ) );
		self::assertSame( Messages::BODY_MAX, mb_strlen( $current['body'] ?? '' ) );
		self::assertSame( 'waitcast', get_option( Messages::OPTION )[ $this->panel ]['source'] );
	}

	public function test_a_stored_entry_out_of_shape_is_ignored(): void {
		update_option(
			Messages::OPTION,
			array(
				$this->panel => array( 'id' => 'x' ),
				'nope'       => array(),
				$this->other => array(
					'id'    => 'ok',
					'title' => 'Kept',
					'body'  => '',
					'until' => time() + 60,
				),
			),
			false
		);
		self::assertNull( Messages::current( $this->panel, time() ) );
		self::assertSame( 'Kept', Messages::current( $this->other, time() )['title'] ?? '' );
		self::assertSame( 'waitcast', Messages::live( time() )[ $this->other ]['source'] );
	}

	public function test_the_panels_are_the_active_ones_of_active_locations(): void {
		$closed = (int) Locations::insert(
			array(
				'name'   => 'Closed',
				'active' => false,
			)
		);
		$pairing = Pairing::create( Devices::KIND_PANEL, $closed, 'Away', 1, time() );
		self::assertIsArray( $pairing );
		self::assertIsArray( Pairing::claim( $pairing['code'], '', time() ) );
		$this->pair( Devices::KIND_ISSUER, 'Totem' );

		self::assertSame(
			array(
				array(
					'id'          => $this->other,
					'label'       => 'Annex',
					'location'    => 'Reception',
					'location_id' => $this->location,
				),
				array(
					'id'          => $this->panel,
					'label'       => 'Hall',
					'location'    => 'Reception',
					'location_id' => $this->location,
				),
			),
			Messages::panels()
		);
	}

	public function test_the_board_carries_the_message_on_every_layout_and_the_tag_follows_it(): void {
		$device = Devices::find( $this->panel );
		self::assertIsArray( $device );
		self::assertNull( Board::view( $device, (string) wp_date( 'Y-m-d' ) )['message'] );

		$first = $this->poll();
		$etag  = (string) $first->get_headers()['ETag'];
		self::assertSame( 304, $this->poll( $etag )->get_status() );

		self::assertIsArray( Messages::send( array( $this->panel ), 'Notice', 'Body', 5, 'waitcast', time() ) );
		$moved = $this->poll( $etag );
		self::assertSame( 200, $moved->get_status(), 'A message changes the tag.' );
		self::assertSame( 'Notice', $moved->get_data()['message']['title'] );
		self::assertGreaterThan( 0, $moved->get_data()['message']['seconds'] );

		self::assertTrue( is_array( Config::save( $this->panel, array( 'layout' => Config::LAYOUT_CONTENT_ONLY ) ) ) );
		$device = Devices::find( $this->panel );
		self::assertIsArray( $device );
		self::assertSame( 'Notice', Board::view( $device, (string) wp_date( 'Y-m-d' ) )['message']['title'] ?? '', 'A content-only panel shows it too.' );

		$etag = (string) $this->poll()->get_headers()['ETag'];
		Messages::end( $this->panel, time() );
		self::assertSame( 200, $this->poll( $etag )->get_status(), 'Ending it changes the tag.' );
	}

	public function test_the_contract_lists_and_sends_for_a_manager_only(): void {
		self::assertSame( Messages::API_VERSION, apply_filters( Messages::PANELS_FILTER, null )['api'] );
		self::assertCount( 2, apply_filters( Messages::PANELS_FILTER, null )['panels'] );

		$sent = apply_filters(
			Messages::SEND_FILTER,
			null,
			array(
				'panels'  => array( (string) $this->panel, 'x' ),
				'title'   => 'From a plugin',
				'body'    => 'Text',
				'minutes' => '3',
				'source'  => 'ffc',
			)
		);
		self::assertSame( array( $this->panel ), $sent );
		self::assertSame( 'ffc', get_option( Messages::OPTION )[ $this->panel ]['source'] );
		self::assertSame( 'waitcast_message_title', $this->code( apply_filters( Messages::SEND_FILTER, null, 'not an array' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		self::assertSame( array(), apply_filters( Messages::PANELS_FILTER, null )['panels'] );
		self::assertSame(
			'waitcast_message_forbidden',
			$this->code(
				apply_filters(
					Messages::SEND_FILTER,
					null,
					array(
						'panels'  => array( $this->panel ),
						'title'   => 'T',
						'minutes' => 3,
					)
				)
			)
		);
	}

	public function test_a_message_ends_on_every_panel_it_reached(): void {
		$now = time();
		self::assertIsArray( Messages::send( array( $this->panel, $this->other ), 'Both', '', 5, 'waitcast', $now ) );
		self::assertIsArray( Messages::send( array( $this->other ), 'Other', '', 5, 'waitcast', $now ) );
		$id = Messages::current( $this->panel, $now )['id'] ?? '';

		self::assertTrue( Messages::endMessage( $id, $now ) );
		self::assertNull( Messages::current( $this->panel, $now ) );
		self::assertSame( 'Other', Messages::current( $this->other, $now )['title'] ?? '', 'A message that replaced it stays.' );
		self::assertFalse( Messages::endMessage( $id, $now ), 'Nothing left to end.' );
	}

	public function test_the_hooks_are_registered(): void {
		self::assertSame( 10, has_filter( Messages::PANELS_FILTER, array( Messages::class, 'panelsFilter' ) ) );
		self::assertSame( 10, has_filter( Messages::SEND_FILTER, array( Messages::class, 'sendFilter' ) ) );
	}

	/**
	 * The code of a refusal, or '' when there is none.
	 *
	 * @param mixed $answer What a send answered.
	 */
	private function code( mixed $answer ): string {
		return $answer instanceof WP_Error ? (string) $answer->get_error_code() : '';
	}
}
