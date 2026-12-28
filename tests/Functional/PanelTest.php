<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Color;
use WaitCast\Access\Roles;
use WaitCast\Console\Shift;
use WaitCast\Database\Schema;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\Closures;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Panel\Board;
use WaitCast\Panel\Config;
use WaitCast\Queue\Estimate;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\TicketService;
use WaitCast\Rest\DevicesController;
use WaitCast\Rest\PanelController;
use WaitCast\Settings;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The panel's backend: the board's version, a panel's configuration, what a
 * panel is told and when it is told nothing changed.
 *
 * @covers \WaitCast\Panel\Config
 * @covers \WaitCast\Panel\Board
 * @covers \WaitCast\Rest\PanelController
 * @covers \WaitCast\Queue\Tickets
 * @covers \WaitCast\Queue\TicketFigures
 */
final class PanelTest extends WP_UnitTestCase {

	use SiteClockAtNoon;

	private int $location;
	private int $queue;
	private int $service;
	private int $desk;
	private int $operator;
	private int $panel;
	private string $token;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->queue    = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Enrolment' ) );
		$this->desk     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2' ) );
		$this->operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, time() ) );
		[ $this->panel, $this->token ] = $this->pair( Devices::KIND_PANEL, $this->location );
	}

	/**
	 * Pair a device.
	 *
	 * @return array{0: int, 1: string} Id and token.
	 */
	private function pair( string $kind, int $location ): array {
		$pairing = Pairing::create( $kind, $location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		return array( (int) $claim['device']['id'], $claim['token'] );
	}

	/**
	 * Ask the panel route.
	 */
	private function poll( string $token, string $etag = '' ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/panel' );
		$request->set_header( DeviceAuth::HEADER, $token );
		if ( '' !== $etag ) {
			$request->set_header( 'If-None-Match', $etag );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Issue a ticket.
	 *
	 * @return array<string, mixed>
	 */
	private function issue( string $name = 'Maria Silva Oliveira', string $type = TicketService::TYPE_GENERAL ): array {
		$issued = TicketService::issue( $this->service, $type, $name, TicketService::SOURCE_ISSUER );
		self::assertIsArray( $issued );
		return $issued['ticket'];
	}

	public function test_every_ticket_change_moves_its_own_locations_version_only(): void {
		$day   = (string) wp_date( 'Y-m-d' );
		$other = (int) Locations::insert( array( 'name' => 'Annex' ) );
		self::assertSame( 0, Tickets::boardVersion( $this->location, $day ) );

		$this->issue();
		$after_issue = Tickets::boardVersion( $this->location, $day );
		self::assertGreaterThan( 0, $after_issue );
		self::assertSame( 0, Tickets::boardVersion( $other, $day ) );

		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET changed_at = 1', Schema::table( Schema::TICKETS ) ) );
		$called = TicketService::callNext( $this->desk, $this->operator );
		self::assertIsArray( $called );
		self::assertGreaterThan( 1, Tickets::boardVersion( $this->location, $day ), 'A call stamps the ticket again.' );
	}

	public function test_the_configuration_reads_leniently_and_saves_strictly(): void {
		self::assertSame( Config::defaults(), Config::of( array( 'settings' => null ) ) );
		self::assertSame( Config::defaults(), Config::of( array( 'settings' => '{not json' ) ) );
		$odd = Config::of( array( 'settings' => (string) wp_json_encode( array( 'layout' => 'z', 'accent' => '#111111', 'background' => '#121212', 'next_count' => 99, 'repeat' => 7, 'logo' => 'yes', 'queues' => array( 3, '3', -1, 'x' ) ) ) ) );
		self::assertSame( 'a', $odd['layout'] );
		self::assertSame( Config::ACCENT_DEFAULT, $odd['accent'], 'A stored pair that fails contrast falls back.' );
		self::assertSame( Config::NEXT_MAX, $odd['next_count'] );
		self::assertSame( Config::REPEAT_MAX, $odd['repeat'] );
		self::assertSame( 20, $odd['highlight'], 'A call stays highlighted for 20 seconds by default (#239).' );
		self::assertSame( Config::HIGHLIGHT_MIN, Config::of( array( 'settings' => (string) wp_json_encode( array( 'highlight' => 2 ) ) ) )['highlight'], 'A stored value out of range is held to the range.' );
		self::assertTrue( $odd['logo'] );
		self::assertTrue( $odd['dots_media'], 'The dots are on by default (#119).' );
		self::assertTrue( $odd['dots_posts'] );
		self::assertSame( array( true, true, false ), array( $odd['track_title'], $odd['track_artist'], $odd['track_album'] ), 'The track\'s name and artist show, the album does not (#121).' );
		self::assertFalse( $odd['now_playing'], '"Now playing" is off by default (#133).' );
		self::assertSame( array( 3 ), $odd['queues'] );

		$saved = Config::save( $this->panel, array( 'layout' => 'c', 'orientation' => 'portrait', 'accent' => '#FFFFFF', 'background' => '#1D4F9C', 'next_count' => 0, 'repeat' => 2, 'names' => 'show', 'clock' => false, 'dots_posts' => false, 'queues' => array( $this->queue ), 'unknown' => 1 ) );
		self::assertIsArray( $saved );
		self::assertFalse( $saved['dots_posts'] );
		self::assertTrue( $saved['dots_media'] );
		$lead = Config::save( $this->panel, array( 'now_playing' => true ) );
		self::assertIsArray( $lead );
		self::assertTrue( $lead['now_playing'] );
		self::assertSame( 'c', $lead['layout'], 'A partial save keeps the rest.' );
		$saved['now_playing'] = true;
		self::assertSame( '#ffffff', $saved['accent'] );
		self::assertSame( 'portrait', $saved['orientation'] );
		self::assertArrayNotHasKey( 'unknown', $saved );
		self::assertSame( $saved, Config::of( (array) Devices::find( $this->panel ) ) );

		$kept = Config::save( $this->panel, array( 'layout' => 'b' ) );
		self::assertIsArray( $kept );
		self::assertSame( 'portrait', $kept['orientation'], 'A partial save keeps the rest.' );

		$refusals = array(
			array( 'layout' => 'e' ),
			array( 'orientation' => 'square' ),
			array( 'names' => 'maybe' ),
			array( 'accent' => 'red' ),
			array( 'background' => '#12345' ),
			array( 'next_count' => 11 ),
			array( 'next_count' => -1 ),
			array( 'repeat' => 3 ),
			array( 'repeat' => -1 ),
			array( 'repeat' => 'twice' ),
			array( 'highlight' => 9 ),
			array( 'highlight' => 121 ),
			array( 'highlight' => 'long' ),
			array( 'dots_media' => 'no' ),
			array( 'track_album' => 1 ),
			array( 'now_playing' => 'on' ),
			array( 'logo' => 'yes' ),
			array( 'queues' => array( 999999 ) ),
			array( 'queues' => 'all' ),
		);
		foreach ( $refusals as $input ) {
			$error = Config::save( $this->panel, $input );
			self::assertWPError( $error, (string) wp_json_encode( $input ) );
			self::assertSame( 'waitcast_invalid_setting', $error->get_error_code() );
		}

		$elsewhere = (int) Queues::insert( array( 'location_id' => (int) Locations::insert( array( 'name' => 'Annex' ) ), 'name' => 'Other' ) );
		self::assertWPError( Config::save( $this->panel, array( 'queues' => array( $elsewhere ) ) ), 'A queue of another location.' );

		$contrast = Config::save( $this->panel, array( 'accent' => '#1e2a38', 'background' => '#0f1720' ) );
		self::assertWPError( $contrast );
		self::assertSame( 'waitcast_contrast', $contrast->get_error_code() );

		[ $issuer ] = $this->pair( Devices::KIND_ISSUER, $this->location );
		self::assertSame( 'waitcast_not_panel', Config::save( $issuer, array() )->get_error_code() );
	}

	public function test_contrast_and_ink_follow_wcag(): void {
		self::assertEqualsWithDelta( 21.0, Color::contrast( '#000000', '#ffffff' ), 0.01 );
		self::assertEqualsWithDelta( 1.0, Color::contrast( '#f5b942', '#f5b942' ), 0.01 );
		self::assertGreaterThanOrEqual( Config::GRAPHIC_RATIO, Color::contrast( Config::ACCENT_DEFAULT, Config::BACKGROUND_DEFAULT ) );
		self::assertSame( '#000000', Color::ink( Config::ACCENT_DEFAULT ) );
		self::assertSame( '#ffffff', Color::ink( Config::BACKGROUND_DEFAULT ) );
		foreach ( array( '#777777', '#1d4f9c', '#f5b942', '#808080', '#00ff00' ) as $color ) {
			self::assertGreaterThanOrEqual( Config::TEXT_RATIO, Color::contrast( $color, Color::ink( $color ) ), $color );
		}
	}

	public function test_names_follow_the_panel_then_the_global_setting(): void {
		$values = Config::defaults();
		self::assertFalse( Config::showsName( $values ) );
		Settings::update( array( 'panel_names' => true ) );
		self::assertTrue( Config::showsName( $values ) );
		$values['names'] = 'hide';
		self::assertFalse( Config::showsName( $values ) );
		Settings::update( array( 'panel_names' => false ) );
		$values['names'] = 'show';
		self::assertTrue( Config::showsName( $values ) );
	}

	public function test_the_board_shows_the_call_the_previous_one_and_the_next(): void {
		$this->siteClockAtNoon();
		self::assertIsArray( Config::save( $this->panel, array( 'show_service' => true ) ), 'This test reads the service, which a new panel leaves out (#589).' );
		$first  = $this->issue( 'Maria Silva Oliveira' );
		$second = $this->issue( 'João Pedro dos Santos' );
		$this->issue( 'Ana Souza' );
		$this->issue( 'Rui Costa' );
		Config::save( $this->panel, array( 'next_count' => 1 ) );
		$day = (string) wp_date( 'Y-m-d' );

		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( 'Reception', $view['location'] );
		self::assertSame( array( 'chime' => 0.9, 'content' => 0.7, 'stream' => 0.45 ), $view['volumes'], 'The site\'s volumes, 0–1, so a change reaches a panel on its next board (#1015).' );
		Settings::update( array( 'call_volume' => 80, 'content_volume' => 50, 'stream_volume' => 30 ) );
		self::assertSame( array( 'chime' => 0.8, 'content' => 0.5, 'stream' => 0.3 ), Board::view( (array) Devices::find( $this->panel ), $day )['volumes'] );
		Config::save( $this->panel, array( 'chime_volume' => 60, 'stream_volume' => 15 ) );
		self::assertSame( array( 'chime' => 0.6, 'content' => 0.4, 'stream' => 0.15 ), Board::view( (array) Devices::find( $this->panel ), $day )['volumes'], 'The panel\'s own volumes (#1019), the site\'s content held to its chime\'s cap.' );
		Config::save( $this->panel, array( 'chime_volume' => null, 'stream_volume' => null ) );
		self::assertNull( $view['current'] );
		self::assertSame( array( array( 'code' => $first['code'], 'service' => 'Enrolment', 'priority' => false, 'level' => '', 'level_color' => '', 'level_mark' => '' ) ), $view['next'] );
		self::assertSame( 3, $view['more'] );
		self::assertSame( '#000000', $view['config']['accent_ink'] );
		self::assertFalse( $view['config']['show_name'] );

		global $wpdb;
		$table = Schema::table( Schema::TICKETS );
		TicketService::callNext( $this->desk, $this->operator, time() - 120 );
		TicketService::finish( $first['id'], $this->desk );
		TicketService::callNext( $this->desk, $this->operator, time() - 60 );

		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( $second['code'], $view['current']['code'] );
		self::assertSame( 'Desk 2', $view['current']['counter'] );
		self::assertSame( 'Enrolment', $view['current']['service'] );
		self::assertSame( 'General', $view['current']['kind'] );
		self::assertNull( $view['current']['name'], 'Names are off by default.' );
		self::assertSame( $first['code'], $view['previous']['code'] );
		self::assertSame( 1, $view['more'] );

		$key = $view['current']['key'];
		$wpdb->update( $table, array( 'recalled_at' => time() + 5 ), array( 'id' => $second['id'] ) );
		self::assertNotSame( $key, Board::view( (array) Devices::find( $this->panel ), $day )['current']['key'], 'A call again is a new call.' );

		Config::save( $this->panel, array( 'names' => 'show' ) );
		$named = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( 'João P. S.', $named['current']['name'] );
		self::assertStringNotContainsString( 'Santos', (string) wp_json_encode( $named ) );

		Config::save( $this->panel, array( 'layout' => Config::LAYOUT_CONTENT_ONLY ) );
		$content = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertNull( $content['current'] );
		self::assertNull( $content['previous'] );
		self::assertSame( array(), $content['next'] );
		self::assertSame( 0, $content['more'] );
		self::assertSame( array( 'total' => 2, 'general' => 2, 'priority' => 0, 'tiers' => array( 't1' => 0, 't2' => 0 ) ), $content['waiting'], 'A content-only panel counts who waits, for the play rules (#189).' );
	}

	public function test_the_board_lists_the_recent_calls_oldest_first(): void {
		$this->siteClockAtNoon();
		$day     = (string) wp_date( 'Y-m-d' );
		$tickets = array();
		for ( $i = 0; $i < Board::CALLS_MAX + 2; $i++ ) {
			$tickets[] = $this->issue( 'Person ' . $i );
		}
		$now = time();
		// The first is called before the window; the rest within it, the
		// last still being served.
		$at = array( $now - Board::RECENT_CALLS - 30, $now - 50, $now - 40, $now - 30, $now - 20, $now - 10, $now - 5 );
		foreach ( $tickets as $i => $ticket ) {
			TicketService::callNext( $this->desk, $this->operator, $at[ $i ] );
			if ( $i < count( $tickets ) - 1 ) {
				TicketService::finish( $ticket['id'], $this->desk );
			}
		}
		$codes = static function ( array $view ): array {
			return array_column( $view['calls'], 'code' );
		};

		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		$want = array_column( array_slice( $tickets, 2 ), 'code' );
		self::assertSame( $want, $codes( $view ), 'At most CALLS_MAX calls of the window, oldest first (#543).' );
		self::assertSame( $view['current'], end( $view['calls'] ), 'The newest is the call, in the same shape.' );

		global $wpdb;
		$wpdb->update( Schema::table( Schema::TICKETS ), array( 'recalled_at' => $now ), array( 'id' => $tickets[3]['id'] ) );
		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( $tickets[3]['code'], end( $view['calls'] )['code'], 'A call again counts at its new time.' );

		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET called_at = %d, recalled_at = NULL WHERE id <> %d', Schema::table( Schema::TICKETS ), $now - Board::RECENT_CALLS - 1, $tickets[6]['id'] ) );
		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( array( $tickets[6]['code'] ), $codes( $view ), 'A call older than the window is over.' );

		Config::save( $this->panel, array( 'layout' => Config::LAYOUT_CONTENT_ONLY ) );
		self::assertSame( array(), Board::view( (array) Devices::find( $this->panel ), $day )['calls'] );
	}

	public function test_the_call_leaves_when_nobody_is_served(): void {
		$this->siteClockAtNoon();
		$first  = $this->issue( 'Maria Silva Oliveira' );
		$second = $this->issue( 'João Pedro dos Santos' );
		$day    = (string) wp_date( 'Y-m-d' );

		TicketService::callNext( $this->desk, $this->operator, time() - 60 );
		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( $first['code'], $view['current']['code'], 'A ticket being served is the call.' );

		TicketService::finish( $first['id'], $this->desk );
		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertNull( $view['current'], 'Nobody is served: there is no call.' );
		self::assertSame( $first['code'], $view['previous']['code'], 'The last call is the previous.' );
		self::assertSame( 1, $view['waiting']['total'] );

		TicketService::callNext( $this->desk, $this->operator, time() );
		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( $second['code'], $view['current']['code'], 'The next call brings the call back.' );
		self::assertSame( $first['code'], $view['previous']['code'] );

		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
		TicketService::absent( $second['id'], $this->desk );
		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertNull( $view['current'], 'An absent ticket ends the service too.' );
		self::assertSame( $second['code'], $view['previous']['code'] );
		self::assertSame( 0, $view['waiting']['total'] );
	}

	public function test_the_board_counts_who_waits_and_names_the_kind_of_a_call(): void {
		$day = (string) wp_date( 'Y-m-d' );
		self::assertSame( array( 'total' => 0, 'general' => 0, 'priority' => 0, 'tiers' => array( 't1' => 0, 't2' => 0 ) ), Board::view( (array) Devices::find( $this->panel ), $day )['waiting'], 'Nobody waits.' );

		$this->issue( 'Ana Souza' );
		$this->issue( 'Rui Costa' );
		$priority = $this->issue( 'Maria Silva Oliveira', TicketService::TYPE_PRIORITY );
		$view     = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( array( 'total' => 3, 'general' => 2, 'priority' => 1, 'tiers' => array( 't1' => 0, 't2' => 1 ) ), $view['waiting'] );

		// The desk calls the priority ticket first; it no longer waits.
		TicketService::callNext( $this->desk, $this->operator, time() );
		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( $priority['code'], $view['current']['code'] );
		self::assertSame( 'Priority', $view['current']['kind'] );
		self::assertTrue( $view['current']['priority'], 'The call carries the priority badge (#428).' );
		self::assertSame( array( 'total' => 2, 'general' => 2, 'priority' => 0, 'tiers' => array( 't1' => 0, 't2' => 0 ) ), $view['waiting'] );
		self::assertSame( array( false, false ), array_column( $view['next'], 'priority' ) );
	}

	public function test_the_priority_badge_marks_a_priority_ticket_unless_the_panel_turns_it_off(): void {
		$day      = (string) wp_date( 'Y-m-d' );
		$priority = $this->issue( 'Maria Silva Oliveira', TicketService::TYPE_PRIORITY );
		$this->issue( 'Ana Souza', TicketService::TYPE_PRIORITY );
		$this->issue( 'Rui Costa' );

		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( array( true, true, false ), array_column( $view['next'], 'priority' ), 'On by default (#428).' );

		TicketService::callNext( $this->desk, $this->operator, time() );
		self::assertTrue( Board::view( (array) Devices::find( $this->panel ), $day )['current']['priority'] );
		TicketService::finish( $priority['id'], $this->desk );
		TicketService::callNext( $this->desk, $this->operator, time() );
		self::assertTrue( Board::view( (array) Devices::find( $this->panel ), $day )['previous']['priority'], 'The previous call carries it too.' );

		self::assertIsArray( Config::save( $this->panel, array( 'priority_badge' => false ) ) );
		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertFalse( $view['current']['priority'], 'Turned off, the call carries no badge.' );
		self::assertFalse( $view['previous']['priority'] );
		self::assertSame( 'Priority', $view['previous']['kind'], 'The word on the call stays.' );
		self::assertSame( '', $view['current']['level'], 'Turned off, the call names no level either.' );
		self::assertSame( array( false ), array_column( $view['next'], 'priority' ) );
	}

	public function test_the_next_list_is_the_order_the_tickets_will_be_called_in(): void {
		$day   = (string) wp_date( 'Y-m-d' );
		$first = $this->issue( 'Ana Souza' );
		$this->issue( 'Bruno Lima' );
		$this->issue( 'Carla Dias' );
		$priority = $this->issue( 'Maria Silva Oliveira', TicketService::TYPE_PRIORITY );

		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( $priority['code'], $view['next'][0]['code'], 'Priority always first (#508): issued last, called first.' );
		self::assertSame( array( true, false, false ), array_column( $view['next'], 'priority' ) );
		self::assertSame( 1, $view['more'], 'The rest of the queue is counted, not listed.' );

		// One priority after two general calls: the generals lead, and the
		// priority ticket takes the third place, ahead of the last general.
		$order             = CallOrder::defaults();
		$order['priority'] = CallOrder::PRIORITY_RATIO;
		$order['ratio']    = 2;
		CallOrder::saveGeneral( $order );
		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( $first['code'], $view['next'][0]['code'] );
		self::assertSame( array( false, false, true ), array_column( $view['next'], 'priority' ), 'The list plays the ratio forward.' );

		self::assertIsArray( Config::save( $this->panel, array( 'next_count' => 0 ) ) );
		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( array(), $view['next'] );
		self::assertSame( 4, $view['more'] );
	}

	public function test_a_priority_ticket_names_its_level_on_the_board_and_in_the_counts(): void {
		$day = (string) wp_date( 'Y-m-d' );
		$old = TicketService::issue( $this->service, TicketService::TYPE_PRIORITY, 'Ana Souza', TicketService::SOURCE_ISSUER, array( 'tier' => 't2' ) );
		$top = TicketService::issue( $this->service, TicketService::TYPE_PRIORITY, 'Maria Silva Oliveira', TicketService::SOURCE_ISSUER, array( 'tier' => 't1' ) );
		self::assertIsArray( $old );
		self::assertIsArray( $top );
		$this->issue( 'Rui Costa' );

		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( array( 't1' => 1, 't2' => 1 ), $view['waiting']['tiers'] );
		self::assertSame( array( 'Priority 80+', 'Priority service', '' ), array_column( $view['next'], 'level' ), 'The list is the call order (#508): the higher level first, though issued later.' );
		self::assertSame( array( 'red', 'gold', '' ), array_column( $view['next'], 'level_color' ) );
		self::assertSame( array( '80+', '', '' ), array_column( $view['next'], 'level_mark' ), 'One mark per ticket (#512): "80+" for that level, the icon (\'\') for the others.' );

		TicketService::callNext( $this->desk, $this->operator, time() );
		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( $top['ticket']['code'], $view['current']['code'] );
		self::assertSame( 'Priority 80+', $view['current']['level'] );
		self::assertSame( 'red', $view['current']['level_color'] );
		self::assertSame( '80+', $view['current']['level_mark'] );
		self::assertSame( array( 't1' => 0, 't2' => 1 ), $view['waiting']['tiers'] );

		// A level removed later: its waiting ticket counts, and is named, with the last level.
		global $wpdb;
		$wpdb->update( Schema::table( Schema::TICKETS ), array( 'tier' => 't9' ), array( 'id' => $old['ticket']['id'] ) );
		self::assertSame( 't9', Tickets::find( $old['ticket']['id'] )['tier'] ?? null );
		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( array( 't1' => 0, 't2' => 1 ), $view['waiting']['tiers'] );
		self::assertSame( 'Priority service', $view['next'][0]['level'] );
	}

	public function test_the_board_keeps_to_the_chosen_queues(): void {
		self::assertIsArray( Config::save( $this->panel, array( 'show_service' => true ) ), 'This test reads the service, which a new panel leaves out (#589).' );
		$other   = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Second' ) );
		$service = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $other, 'name' => 'Documents' ) );
		self::assertIsArray( TicketService::issue( $service, TicketService::TYPE_GENERAL, 'Ana Souza', TicketService::SOURCE_ISSUER ) );
		$this->issue();
		$day = (string) wp_date( 'Y-m-d' );

		$both = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( 2, count( $both['next'] ) + $both['more'], 'Both queues by default.' );
		Config::save( $this->panel, array( 'queues' => array( $other ) ) );
		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertCount( 1, $view['next'] );
		self::assertSame( 'Documents', $view['next'][0]['service'] );
		self::assertSame( array( $other ), Board::queues( Config::of( (array) Devices::find( $this->panel ) ), $this->location ) );

		self::assertSame( array( $this->queue, $other ), Board::queues( array( 'queues' => array( 999999 ) ) + Config::defaults(), $this->location ), 'A chosen queue that is gone means every queue.' );
	}

	public function test_the_route_answers_a_panel_and_304_while_nothing_changes(): void {
		$this->issue();
		$first = $this->poll( $this->token );
		self::assertSame( 200, $first->get_status() );
		self::assertSame( 'no-store', $first->get_headers()['Cache-Control'] );
		$etag = (string) $first->get_headers()['ETag'];
		self::assertMatchesRegularExpression( '/^"[0-9a-f]{32}"$/', $etag );
		self::assertSame( 'Reception', $first->get_data()['location'] );

		$same = $this->poll( $this->token, $etag );
		self::assertSame( 304, $same->get_status() );
		self::assertNull( $same->get_data() );
		self::assertSame( $etag, $same->get_headers()['ETag'] );

		usleep( 2000 );
		TicketService::callNext( $this->desk, $this->operator );
		$moved = $this->poll( $this->token, $etag );
		self::assertSame( 200, $moved->get_status(), 'A call changes the tag.' );
		$etag = (string) $moved->get_headers()['ETag'];

		Config::save( $this->panel, array( 'layout' => 'b' ) );
		self::assertSame( 200, $this->poll( $this->token, $etag )->get_status(), 'A new configuration changes the tag.' );
		$etag = (string) $this->poll( $this->token )->get_headers()['ETag'];
		Settings::update( array( 'panel_names' => true ) );
		self::assertSame( 200, $this->poll( $this->token, $etag )->get_status(), 'The global names setting changes the tag.' );

		$etag = (string) $this->poll( $this->token )->get_headers()['ETag'];
		self::assertTrue( Services::update( $this->service, array( 'card_color' => '#1d4ed8' ) ) );
		self::assertSame( 200, $this->poll( $this->token, $etag )->get_status(), 'A service\'s card colour changes the tag (#345).' );
		$etag = (string) $this->poll( $this->token )->get_headers()['ETag'];
		self::assertTrue( Services::update( $this->service, array( 'name' => 'Enrolments' ) ) );
		self::assertSame( 200, $this->poll( $this->token, $etag )->get_status(), 'So does its name.' );
	}

	public function test_a_card_carries_its_service_s_colour_and_the_text_colour_that_reads_on_it(): void {
		$this->siteClockAtNoon();
		self::assertIsArray( Config::save( $this->panel, array( 'show_service' => true ) ), 'This test reads the service, which a new panel leaves out (#589).' );
		$yellow = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Documents', 'card_color' => '#facc15' ) );
		self::assertTrue( Services::update( $this->service, array( 'card_color' => '#1d4ed8' ) ) );
		$first  = $this->issue( 'Maria Silva Oliveira' );
		$second = $this->issue( 'João Pedro dos Santos' );
		$issued = TicketService::issue( $yellow, TicketService::TYPE_GENERAL, 'Ana Souza', TicketService::SOURCE_ISSUER );
		self::assertIsArray( $issued );
		$plain = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Plain' ) );
		self::assertIsArray( TicketService::issue( $plain, TicketService::TYPE_GENERAL, 'Rui Costa', TicketService::SOURCE_ISSUER ) );
		$day = (string) wp_date( 'Y-m-d' );

		TicketService::callNext( $this->desk, $this->operator, time() - 60 );
		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( $first['code'], $view['current']['code'] );
		self::assertSame( '#1d4ed8', $view['current']['color'] );
		self::assertSame( '#ffffff', $view['current']['ink'] );
		self::assertSame(
			array(
				array( 'code' => $second['code'], 'service' => 'Enrolment', 'priority' => false, 'level' => '', 'level_color' => '', 'level_mark' => '' ),
				array( 'code' => $issued['ticket']['code'], 'service' => 'Documents', 'priority' => false, 'level' => '', 'level_color' => '', 'level_mark' => '' ),
				array( 'code' => $view['next'][2]['code'], 'service' => 'Plain', 'priority' => false, 'level' => '', 'level_color' => '', 'level_mark' => '' ),
			),
			$view['next'],
			'The next tickets stay neutral: only the call wears a colour (#428).'
		);

		TicketService::finish( $first['id'], $this->desk );
		TicketService::callNext( $this->desk, $this->operator );
		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( '#1d4ed8', $view['previous']['color'] ?? null, 'The previous ticket carries it too; the panel draws it muted.' );

		self::assertTrue( Services::update( $this->service, array( 'card_color' => '' ) ) );
		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( array( '', '' ), array( $view['current']['color'], $view['current']['ink'] ), 'No colour: the card keeps the panel\'s accent.' );
	}

	public function test_the_board_carries_todays_figures_and_a_mean_only_from_enough_calls(): void {
		$day  = (string) wp_date( 'Y-m-d' );
		$view = Board::view( (array) Devices::find( $this->panel ), $day );
		self::assertSame( array( 'served' => 0, 'wait' => null ), $view['figures'] );

		global $wpdb;
		for ( $i = 0; $i < 3; $i++ ) {
			$ticket = $this->issue();
			$wpdb->update( Schema::table( Schema::TICKETS ), array( 'issued_at' => time() - 600 ), array( 'id' => $ticket['id'] ) );
			self::assertIsArray( TicketService::callNext( $this->desk, $this->operator ) );
			if ( $i < 2 ) {
				self::assertNull( Board::figures( $this->location, $day )['wait'], 'Fewer than ' . Estimate::MIN_SAMPLE . ' calls tell no mean.' );
			}
			self::assertIsArray( TicketService::finish( (int) $ticket['id'], $this->desk ) );
		}
		$figures = Board::view( (array) Devices::find( $this->panel ), $day )['figures'];
		self::assertSame( 3, $figures['served'] );
		self::assertSame( 10, $figures['wait'], 'Ten minutes from issue to call.' );
		self::assertSame( $figures, Board::view( (array) Devices::find( $this->panel ), $day )['figures'] );
	}

	public function test_a_location_without_hours_is_always_issuing(): void {
		$view = Board::view( (array) Devices::find( $this->panel ), (string) wp_date( 'Y-m-d' ) );
		self::assertTrue( $view['issuing'] );
		self::assertSame( '', $view['opens'] );
	}

	public function test_a_closed_location_says_so_and_its_tag_follows_the_hours(): void {
		$this->siteClockAtNoon();
		$now     = time();
		$today   = (string) wp_date( 'Y-m-d', $now );
		$weekday = (int) wp_date( 'w', $now );
		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => $weekday, 'opens' => '00:00', 'closes' => '23:59', 'last_issue' => '23:59' ) );
		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => ( $weekday + 2 ) % 7, 'opens' => '08:30', 'closes' => '17:00', 'last_issue' => '16:00' ) );
		$open = $this->poll( $this->token );
		self::assertTrue( $open->get_data()['issuing'] );
		$etag = (string) $open->get_headers()['ETag'];

		Closures::insert( array( 'location_id' => $this->location, 'day' => $today ) );
		$closed = $this->poll( $this->token, $etag );
		self::assertSame( 200, $closed->get_status(), 'Closing changes the tag with no ticket changing.' );
		self::assertFalse( $closed->get_data()['issuing'] );
		$opens = ( new \DateTimeImmutable( $today . ' 08:30:00', wp_timezone() ) )->modify( '+2 days' )->getTimestamp();
		self::assertSame( wp_date( 'l', $opens ) . ' at ' . wp_date( (string) get_option( 'time_format' ), $opens ), $closed->get_data()['opens'] );
	}

	public function test_the_next_opening_reads_today_tomorrow_or_a_weekday(): void {
		$monday = (int) strtotime( '2026-12-07 07:00:00 UTC' );
		$time   = static fn( string $at ): string => (string) wp_date( (string) get_option( 'time_format' ), (int) strtotime( $at ) );
		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => 1, 'opens' => '08:00', 'closes' => '17:00', 'last_issue' => '16:00' ) );
		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => 2, 'opens' => '09:00', 'closes' => '17:00', 'last_issue' => '16:00' ) );

		self::assertSame( array( 'issuing' => false, 'opens' => 'at ' . $time( '2026-12-07 08:00:00 UTC' ), 'phase' => 'before' ), Board::hours( $this->location, $monday ) );
		self::assertSame( 'tomorrow at ' . $time( '2026-12-08 09:00:00 UTC' ), Board::hours( $this->location, $monday + 12 * HOUR_IN_SECONDS )['opens'] );
		self::assertTrue( Board::hours( $this->location, $monday + 2 * HOUR_IN_SECONDS )['issuing'] );

		Closures::insert( array( 'location_id' => $this->location, 'day' => '2026-12-08' ) );
		self::assertSame( 'Monday at ' . $time( '2026-12-14 08:00:00 UTC' ), Board::hours( $this->location, $monday + 12 * HOUR_IN_SECONDS )['opens'] );

		Closures::insert( array( 'location_id' => $this->location, 'day' => '2026-12-14' ) );
		Closures::insert( array( 'location_id' => $this->location, 'day' => '2026-12-15' ) );
		Closures::insert( array( 'location_id' => $this->location, 'day' => '2026-12-21' ) );
		Closures::insert( array( 'location_id' => $this->location, 'day' => '2026-12-22' ) );
		self::assertSame( array( 'issuing' => false, 'opens' => '', 'phase' => 'closed' ), Board::hours( $this->location, $monday + 12 * HOUR_IN_SECONDS + 7 * DAY_IN_SECONDS ), 'No opening in the look-ahead leaves it empty.' );
	}

	public function test_tomorrow_is_the_next_date_on_the_days_the_clocks_change(): void {
		update_option( 'timezone_string', 'America/New_York' );
		update_option( 'time_format', 'H:i' );
		// 1 November 2026 lasts 25 hours there: a day of seconds after 00:30 is still the 1st.
		$long = (int) strtotime( '2026-11-01 00:30:00 America/New_York' );
		self::assertSame( 'tomorrow at 07:00', OpeningHours::inWords( (int) strtotime( '2026-11-02 07:00:00 America/New_York' ), $long ) );
		// 8 March 2026 lasts 23 hours: a day of seconds after 23:30 is already the 10th.
		$short = (int) strtotime( '2026-03-08 23:30:00 America/New_York' );
		self::assertSame( 'tomorrow at 07:00', OpeningHours::inWords( (int) strtotime( '2026-03-09 07:00:00 America/New_York' ), $short ) );
		self::assertSame( 'Tuesday at 07:00', OpeningHours::inWords( (int) strtotime( '2026-03-10 07:00:00 America/New_York' ), $short ) );
	}

	public function test_the_phase_marks_the_hour_before_and_the_hour_after_closing(): void {
		$at = static fn( string $when ): int => ( new \DateTimeImmutable( $when, wp_timezone() ) )->getTimestamp();
		// Monday 08:00 to a last issue at 16:00; Tuesday from 09:00.
		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => 1, 'opens' => '08:00', 'closes' => '17:00', 'last_issue' => '16:00' ) );
		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => 2, 'opens' => '09:00', 'closes' => '17:00', 'last_issue' => '16:00' ) );

		self::assertSame( OpeningHours::PHASE_CLOSED, OpeningHours::phase( $this->location, $at( '2026-12-07 06:59:00' ) ) );
		self::assertSame( OpeningHours::PHASE_BEFORE, OpeningHours::phase( $this->location, $at( '2026-12-07 07:00:00' ) ), 'An hour before the opening is before.' );
		self::assertSame( OpeningHours::PHASE_OPEN, OpeningHours::phase( $this->location, $at( '2026-12-07 08:00:00' ) ) );
		self::assertSame( OpeningHours::PHASE_AFTER, OpeningHours::phase( $this->location, $at( '2026-12-07 16:00:00' ) ), 'After starts at the last issue, as the closed call card does.' );
		self::assertSame( OpeningHours::PHASE_AFTER, OpeningHours::phase( $this->location, $at( '2026-12-07 17:00:00' ) ), 'The location still serves until it closes.' );
		self::assertSame( OpeningHours::PHASE_AFTER, OpeningHours::phase( $this->location, $at( '2026-12-07 17:59:59' ) ), 'After lasts an hour past the closing, not the last issue (#338).' );
		self::assertSame( OpeningHours::PHASE_CLOSED, OpeningHours::phase( $this->location, $at( '2026-12-07 18:00:00' ) ) );
		self::assertSame( OpeningHours::PHASE_BEFORE, OpeningHours::phase( $this->location, $at( '2026-12-08 08:30:00' ) ) );

		// The reported case: last issue 16:30, closing 17:00 (#338).
		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => 5, 'opens' => '08:00', 'closes' => '17:00', 'last_issue' => '16:30' ) );
		self::assertSame( OpeningHours::PHASE_AFTER, OpeningHours::phase( $this->location, $at( '2026-12-11 17:30:00' ) ) );
		self::assertSame( OpeningHours::PHASE_CLOSED, OpeningHours::phase( $this->location, $at( '2026-12-11 18:00:00' ) ) );

		// Windows that meet: before wins.
		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => 3, 'opens' => '08:00', 'closes' => '23:00', 'last_issue' => '22:30' ) );
		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => 4, 'opens' => '00:00', 'closes' => '12:00', 'last_issue' => '11:00' ) );
		self::assertSame( OpeningHours::PHASE_BEFORE, OpeningHours::phase( $this->location, $at( '2026-12-09 23:10:00' ) ), 'Before wins when the windows meet.' );

		// A closed day has no hour after.
		Closures::insert( array( 'location_id' => $this->location, 'day' => '2026-12-14' ) );
		self::assertSame( OpeningHours::PHASE_CLOSED, OpeningHours::phase( $this->location, $at( '2026-12-14 16:30:00' ) ) );
	}

	public function test_a_content_only_panel_still_counts_who_waits(): void {
		self::assertIsArray( Config::save( $this->panel, array( 'layout' => Config::LAYOUT_CONTENT_ONLY ) ) );
		$this->issue();
		$view = Board::view( Devices::find( $this->panel ) ?? array(), (string) wp_date( 'Y-m-d' ) );
		self::assertSame( 1, $view['waiting']['total'] );
		self::assertNull( $view['current'] );
		self::assertSame( OpeningHours::PHASE_OPEN, $view['phase'] );
	}

	public function test_the_route_refuses_anything_but_a_paired_panel(): void {
		[ , $issuer ] = $this->pair( Devices::KIND_ISSUER, $this->location );
		$refused      = $this->poll( $issuer );
		self::assertSame( 403, $refused->get_status() );
		self::assertSame( 'waitcast_not_panel', $refused->get_data()['code'] );
		self::assertSame( 401, $this->poll( 'fake-token' )->get_status() );
		self::assertSame( 401, $this->poll( '' )->get_status() );
	}

	public function test_only_a_manager_configures_a_panel(): void {
		$route = '/' . DevicesController::NAMESPACE . '/devices/' . $this->panel . '/panel';
		foreach ( array( 0, $this->operator ) as $user ) {
			wp_set_current_user( $user );
			$request = new WP_REST_Request( 'POST', $route );
			$request->set_body_params( array( 'layout' => 'b' ) );
			self::assertContains( rest_get_server()->dispatch( $request )->get_status(), array( 401, 403 ) );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'layout' => 'b', 'next_count' => 4 ) ) );
		$saved = rest_get_server()->dispatch( $request );
		self::assertSame( 200, $saved->get_status() );
		self::assertSame( 'b', $saved->get_data()['layout'] );
		self::assertSame( 4, Config::of( (array) Devices::find( $this->panel ) )['next_count'] );

		$bad = new WP_REST_Request( 'POST', $route );
		$bad->set_body_params( array( 'accent' => '#0f1720' ) );
		self::assertSame( 400, rest_get_server()->dispatch( $bad )->get_status() );
	}

	public function test_a_revoked_panel_has_no_configuration_to_read_or_save(): void {
		$route = '/' . DevicesController::NAMESPACE . '/devices/' . $this->panel . '/panel';
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		self::assertSame( 200, rest_get_server()->dispatch( new WP_REST_Request( 'GET', $route ) )->get_status() );
		self::assertNotNull( Devices::active( $this->panel, Devices::KIND_PANEL ) );
		self::assertNull( Devices::active( $this->panel, Devices::KIND_ISSUER ) );
		self::assertNull( Devices::active( 999999, Devices::KIND_PANEL ) );

		self::assertTrue( Devices::update( $this->panel, array( 'revoked_at' => time() ) ) );
		self::assertNull( Devices::active( $this->panel, Devices::KIND_PANEL ) );
		$read = rest_get_server()->dispatch( new WP_REST_Request( 'GET', $route ) );
		self::assertSame( 404, $read->get_status() );
		self::assertSame( 'waitcast_not_panel', $read->get_data()['code'] );

		$before  = Devices::find( $this->panel )['settings'] ?? null;
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_body_params( array( 'layout' => 'b' ) );
		self::assertSame( 404, rest_get_server()->dispatch( $request )->get_status() );
		self::assertSame( $before, Devices::find( $this->panel )['settings'] ?? null );
	}

	public function test_the_hooks_are_registered(): void {
		PanelController::register();
		self::assertSame( 10, has_action( 'rest_api_init', array( PanelController::class, 'routes' ) ) );
	}
}
