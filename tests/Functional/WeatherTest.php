<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\Menu;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Board;
use WaitCast\Panel\Config;
use WaitCast\Panel\Weather;
use WaitCast\Rest\DevicesController;
use WaitCast\Rest\PanelController;
use WaitCast\Rest\WeatherController;
use WaitCast\Settings;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The weather beside a panel's clock (#225): a location's coordinates, the
 * kept forecast and when it is fetched again, the place search, and what a
 * panel is told.
 *
 * @covers \WaitCast\Panel\Weather
 * @covers \WaitCast\Rest\WeatherController
 * @covers \WaitCast\Model\Locations
 * @covers \WaitCast\Admin\LocationsPage
 * @covers \WaitCast\Panel\Board
 * @covers \WaitCast\Rest\PanelController
 * @covers \WaitCast\Panel\Config
 * @covers \WaitCast\Settings
 */
final class WeatherTest extends WP_UnitTestCase {

	private const FORECAST = array(
		'current' => array(
			'temperature_2m' => 26.6,
			'weather_code'   => 2,
			'is_day'         => 1,
		),
		'daily'   => array(
			'temperature_2m_max' => array( 29.4 ),
			'temperature_2m_min' => array( 18.5 ),
		),
	);

	private int $location;

	/**
	 * The URLs asked, in order.
	 *
	 * @var list<string>
	 */
	private array $asked = array();

	/**
	 * What the mocked service answers: a body and a status, or null for a
	 * transport error.
	 *
	 * @var array{0: mixed, 1: int}|null
	 */
	private ?array $answer = null;

	/**
	 * The arguments of each request, in order.
	 *
	 * @var list<mixed>
	 */
	private array $args = array();

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( Weather::OPTION );
		delete_option( Settings::OPTION );
		wp_clear_scheduled_hook( Weather::HOOK );
		$this->asked    = array();
		$this->args     = array();
		$this->answer   = array( self::FORECAST, 200 );
		$this->location = (int) Locations::insert(
			array(
				'name'      => 'Reception',
				'latitude'  => '-23.5505',
				'longitude' => '-46.6333',
				'place'     => 'São Paulo, Brazil',
			)
		);
		add_filter( 'pre_http_request', array( $this, 'http' ), 10, 3 );
		do_action( 'rest_api_init', rest_get_server() );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'http' ), 10 );
		wp_clear_scheduled_hook( Weather::HOOK );
		$_GET     = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * The mocked Open-Meteo.
	 *
	 * @param mixed  $pre  What the filter had.
	 * @param mixed  $args The request's arguments.
	 * @param string $url  The address.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function http( mixed $pre, mixed $args, string $url ): array|\WP_Error {
		unset( $pre );
		$this->asked[] = $url;
		$this->args[]  = $args;
		if ( null === $this->answer ) {
			return new \WP_Error( 'http_request_failed', 'down' );
		}
		return array(
			'headers'  => array(),
			'body'     => is_string( $this->answer[0] ) ? $this->answer[0] : (string) wp_json_encode( $this->answer[0] ),
			'response' => array(
				'code'    => $this->answer[1],
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	public function test_coordinates_go_together_within_their_ranges(): void {
		$location = Locations::find( $this->location );
		self::assertSame(
			array(
				'latitude'  => -23.5505,
				'longitude' => -46.6333,
			),
			Locations::coordinates( $location )
		);
		self::assertNull( Locations::coordinates( null ) );

		foreach ( array(
			array( '-23.5', '' ),
			array( '', '-46.6' ),
			array( '91', '10' ),
			array( '10', '-181' ),
			array( '10,5', '10' ),
			array( 'north', '10' ),
		) as $pair ) {
			$saved = Locations::update(
				$this->location,
				array(
					'latitude'  => $pair[0],
					'longitude' => $pair[1],
				)
			);
			self::assertWPError( $saved, implode( ' / ', $pair ) );
		}
		self::assertTrue( Locations::update( $this->location, array( 'latitude' => '', 'longitude' => '' ) ) );
		self::assertNull( Locations::coordinates( Locations::find( $this->location ) ) );
	}

	public function test_a_read_schedules_the_fetch_and_never_waits_on_it(): void {
		self::assertNull( Weather::forLocation( $this->location, time() ), 'Nothing is kept yet.' );
		self::assertSame( array(), $this->asked, 'The read itself asks nobody.' );
		self::assertNotFalse( wp_next_scheduled( Weather::HOOK ) );

		Weather::refresh();
		self::assertCount( 1, $this->asked );
		self::assertStringStartsWith( Weather::FORECAST, $this->asked[0] );
		self::assertStringContainsString( 'latitude=-23.55', $this->asked[0] );
		self::assertStringContainsString( 'longitude=-46.63', $this->asked[0] );

		$view = Weather::forLocation( $this->location, time() );
		self::assertNotNull( $view );
		self::assertSame( 'partly-cloudy', $view['icon'] );
		self::assertSame( 27, $view['temperature'] );
		self::assertSame( 29, $view['high'] );
		self::assertSame( 19, $view['low'] );
	}

	public function test_one_fetch_per_pair_of_coordinates_and_none_while_fresh(): void {
		Locations::insert(
			array(
				'name'      => 'Annex',
				'latitude'  => '-23.551',
				'longitude' => '-46.6331',
			)
		);
		Locations::insert( array( 'name' => 'No weather' ) );
		Weather::refresh();
		self::assertCount( 1, $this->asked, 'Two locations a few metres apart share a forecast.' );

		Weather::refresh();
		self::assertCount( 1, $this->asked, 'A fresh forecast is not asked again.' );

		wp_clear_scheduled_hook( Weather::HOOK );
		self::assertNotNull( Weather::forLocation( $this->location, time() ) );
		self::assertFalse( wp_next_scheduled( Weather::HOOK ), 'A fresh read schedules nothing.' );
	}

	public function test_an_old_forecast_is_fetched_again_and_one_too_old_is_hidden(): void {
		update_option( Settings::OPTION, array( 'weather_minutes' => 60 ) );
		Weather::refresh();
		wp_clear_scheduled_hook( Weather::HOOK );
		$now = time();

		self::assertNotNull( Weather::forLocation( $this->location, $now + 59 * MINUTE_IN_SECONDS ) );
		self::assertFalse( wp_next_scheduled( Weather::HOOK ) );

		self::assertNotNull( Weather::forLocation( $this->location, $now + 61 * MINUTE_IN_SECONDS ), 'Older than kept, still shown.' );
		self::assertNotFalse( wp_next_scheduled( Weather::HOOK ), 'And asked again.' );

		self::assertSame( 3 * HOUR_IN_SECONDS, Weather::stale() );
		self::assertNull( Weather::forLocation( $this->location, $now + 3 * HOUR_IN_SECONDS + 1 ) );

		update_option( Settings::OPTION, array( 'weather_minutes' => 180 ) );
		self::assertSame( 6 * HOUR_IN_SECONDS, Weather::stale(), 'Twice the kept time when that is longer.' );
	}

	public function test_a_failed_fetch_keeps_what_was_there_and_waits_before_trying_again(): void {
		$this->answer = null;
		Weather::refresh();
		self::assertCount( 1, $this->asked );
		wp_clear_scheduled_hook( Weather::HOOK );
		self::assertNull( Weather::forLocation( $this->location, time() ) );
		self::assertFalse( wp_next_scheduled( Weather::HOOK ), 'A pair just tried is not scheduled again.' );
		self::assertNull( Weather::forLocation( $this->location, time() + Weather::RETRY + 1 ), 'Still nothing to show.' );
		self::assertNotFalse( wp_next_scheduled( Weather::HOOK ) );

		$this->answer = array( self::FORECAST, 200 );
		$stored       = get_option( Weather::OPTION );
		self::assertIsArray( $stored );
		foreach ( $stored as $key => $entry ) {
			$stored[ $key ]['tried_at'] = 0;
		}
		update_option( Weather::OPTION, $stored, false );
		Weather::refresh();
		$view = Weather::forLocation( $this->location, time() );
		self::assertNotNull( $view );

		foreach ( array( array( 'not json', 200 ), array( array( 'current' => array() ), 200 ), array( self::FORECAST, 500 ) ) as $answer ) {
			$this->answer = $answer;
			self::assertNull( Weather::fetch( 1.0, 2.0 ) );
		}
		$kept = get_option( Weather::OPTION );
		self::assertIsArray( $kept );
		self::assertSame( 27, array_values( $kept )[0]['temperature'], 'A failure never replaces a forecast.' );
	}

	public function test_codes_map_to_the_registrys_drawings(): void {
		$cases = array(
			array( 0, true, 'clear-sky' ),
			array( 1, false, 'clear-night' ),
			array( 2, true, 'partly-cloudy' ),
			array( 2, false, 'cloudy-night' ),
			array( 3, true, 'cloud' ),
			array( 45, true, 'fog' ),
			array( 53, true, 'drizzle' ),
			array( 63, true, 'rain' ),
			array( 81, false, 'rain' ),
			array( 73, true, 'snow' ),
			array( 86, true, 'snow' ),
			array( 95, true, 'storm' ),
			array( 42, true, 'cloud' ),
		);
		foreach ( $cases as $case ) {
			self::assertSame( $case[2], Weather::icon( $case[0], $case[1] ), (string) $case[0] );
		}
		foreach ( Weather::ICON_NAMES as $name ) {
			self::assertTrue( \WaitCast\Icons::has( $name ), $name );
		}
	}

	public function test_each_code_range_takes_its_drawing_at_both_ends(): void {
		$cases = array(
			'fog'     => array( 45, 48 ),
			'drizzle' => array( 51, 57 ),
			'rain'    => array( 61, 67, 80, 82 ),
			'snow'    => array( 71, 77, 85, 86 ),
			'storm'   => array( 95, 99 ),
			'cloud'   => array( 3, 44, 47, 49, 50, 58, 60, 68, 70, 78, 79, 83, 84, 87, 94, 100 ),
		);
		foreach ( $cases as $icon => $codes ) {
			foreach ( $codes as $code ) {
				self::assertSame( $icon, Weather::icon( $code, true ), (string) $code );
			}
		}
	}

	public function test_a_forecast_is_asked_again_only_once_it_is_older_than_the_kept_time(): void {
		update_option( Settings::OPTION, array( 'weather_minutes' => 60 ) );
		Weather::refresh();
		$key    = (string) Weather::keyOf( Locations::find( $this->location ) );
		$now    = time();
		$keep   = static function ( int $fetched, int $tried ) use ( $key ): void {
			$stored                     = (array) get_option( Weather::OPTION );
			$stored[ $key ]['fetched_at'] = $fetched;
			$stored[ $key ]['tried_at']   = $tried;
			update_option( Weather::OPTION, $stored, false );
			wp_clear_scheduled_hook( Weather::HOOK );
		};
		$fresh  = $now - Weather::fresh();
		$retry  = $now - Weather::RETRY;

		$keep( $fresh, 0 );
		self::assertNotNull( Weather::forLocation( $this->location, $now ) );
		self::assertFalse( wp_next_scheduled( Weather::HOOK ), 'Exactly the kept time old is still fresh.' );
		$keep( $fresh - 1, $retry );
		Weather::forLocation( $this->location, $now );
		self::assertFalse( wp_next_scheduled( Weather::HOOK ), 'Tried exactly the retry time ago waits.' );
		$keep( $fresh - 1, $retry - 1 );
		Weather::forLocation( $this->location, $now );
		self::assertNotFalse( wp_next_scheduled( Weather::HOOK ) );

		$keep( $now - Weather::stale(), $now );
		self::assertNotNull( Weather::forLocation( $this->location, $now ), 'Exactly the stale time old is still shown.' );

		$asked = count( $this->asked );
		$keep( $now - Weather::fresh(), 0 );
		Weather::refreshAt( $now );
		self::assertCount( $asked, $this->asked, 'The job leaves a forecast exactly the kept time old.' );
		$keep( 0, $now - Weather::RETRY );
		Weather::refreshAt( $now );
		self::assertCount( $asked, $this->asked, 'The job waits on a pair tried exactly the retry time ago.' );
		$keep( 0, 0 );
		Weather::refreshAt( $now );
		self::assertCount( $asked + 1, $this->asked );
	}

	public function test_the_job_walks_every_location_and_keeps_a_failed_pair_out_of_the_autoload(): void {
		Locations::insert( array( 'name' => 'No weather' ) );
		Locations::insert( array( 'name' => 'Next door', 'latitude' => '-23.551', 'longitude' => '-46.6331' ) );
		Locations::insert( array( 'name' => 'Far away', 'latitude' => '10', 'longitude' => '20' ) );
		$this->answer = null;
		Weather::refresh();
		self::assertCount( 2, $this->asked, 'A location without coordinates or sharing a pair does not stop the others.' );
		self::assertSame( array( 'timeout' => Weather::TIMEOUT ), array_intersect_key( (array) $this->args[0], array( 'timeout' => 0 ) ) );
		self::assertStringContainsString( 'forecast_days=1', $this->asked[0] );

		$stored = get_option( Weather::OPTION );
		self::assertIsArray( $stored );
		self::assertCount( 2, $stored );
		$entry = $stored['10.00,20.00'];
		self::assertSame( array( 0, 0, 0, 0, 0, true ), array( $entry['fetched_at'], $entry['temperature'], $entry['high'], $entry['low'], $entry['code'], $entry['day'] ), 'A pair never fetched is kept empty, tried now.' );
		self::assertArrayNotHasKey( Weather::OPTION, wp_load_alloptions(), 'The forecasts are not loaded on every request.' );
	}

	public function test_a_forecast_is_read_with_its_numbers_rounded_and_every_field_required(): void {
		$this->answer = array(
			array(
				'current' => array( 'temperature_2m' => 26.4, 'weather_code' => '61', 'is_day' => '0' ),
				'daily'   => array( 'temperature_2m_max' => array( 29.6 ), 'temperature_2m_min' => array( 18.4 ) ),
			),
			200,
		);
		self::assertSame( array( 'temperature' => 26, 'high' => 30, 'low' => 18, 'code' => 61, 'day' => false ), Weather::fetch( 1.0, 2.0 ) );
		$this->answer[0]['current'] = array( 'temperature_2m' => 26.4, 'weather_code' => 61 );
		self::assertTrue( Weather::fetch( 1.0, 2.0 )['day'] ?? null, 'No day flag reads as day.' );

		foreach ( array( 'temperature_2m', 'weather_code' ) as $field ) {
			$answer = self::FORECAST;
			unset( $answer['current'][ $field ] );
			$this->answer = array( $answer, 200 );
			self::assertNull( Weather::fetch( 1.0, 2.0 ), $field );
		}
		foreach ( array( 'temperature_2m_max', 'temperature_2m_min' ) as $field ) {
			$answer = self::FORECAST;
			unset( $answer['daily'][ $field ] );
			$this->answer = array( $answer, 200 );
			self::assertNull( Weather::fetch( 1.0, 2.0 ), $field );
		}
	}

	public function test_a_kept_entry_missing_a_value_reads_it_as_zero(): void {
		$key = (string) Weather::keyOf( Locations::find( $this->location ) );
		$now = time();
		update_option( Weather::OPTION, array( $key => array( 'fetched_at' => (string) $now, 'tried_at' => $now, 'day' => 1 ) ), false );
		$view = Weather::forLocation( $this->location, $now );
		self::assertNotNull( $view );
		self::assertSame( $now, $view['fetched_at'], 'A time kept as text reads as a number.' );
		self::assertSame( array( 'clear-sky', 0, 0, 0 ), array( $view['icon'], $view['temperature'], $view['high'], $view['low'] ) );
		update_option( Weather::OPTION, array( $key => array( 'fetched_at' => time(), 'tried_at' => time(), 'temperature' => '21', 'high' => '25', 'low' => '15', 'code' => '2' ) ), false );
		$view = Weather::forLocation( $this->location, time() );
		self::assertNotNull( $view );
		self::assertSame( array( 'cloudy-night', 21, 25, 15 ), array( $view['icon'], $view['temperature'], $view['high'], $view['low'] ) );
	}

	public function test_the_place_search_skips_what_it_cannot_place_and_trims_the_label(): void {
		$this->answer = array(
			array(
				'results' => array(
					array( 'name' => 'No longitude', 'latitude' => 1 ),
					array( 'latitude' => 1, 'longitude' => 2 ),
					array( 'name' => str_repeat( 'é', 200 ), 'latitude' => 10, 'longitude' => -23.5 ),
				),
			),
			200,
		);
		$places = Weather::places( 'x', 'en' );
		self::assertIsArray( $places );
		self::assertCount( 1, $places );
		self::assertSame( array( str_repeat( 'é', 150 ), '10', '-23.5' ), array( $places[0]['label'], $places[0]['latitude'], $places[0]['longitude'] ) );
		self::assertSame( array( 'timeout' => Weather::TIMEOUT ), array_intersect_key( (array) end( $this->args ), array( 'timeout' => 0 ) ) );

		$this->answer[1] = 500;
		self::assertNull( Weather::places( 'x', 'en' ) );
	}

	public function test_the_place_search_answers_a_location_manager_only(): void {
		$this->answer = array(
			array(
				'results' => array(
					array(
						'name'      => 'Pinheiros',
						'latitude'  => -23.56722,
						'longitude' => -46.70194,
						'admin2'    => 'São Paulo',
						'admin1'    => 'São Paulo',
						'country'   => 'Brasil',
					),
					array( 'name' => 'Broken' ),
				),
			),
			200,
		);
		$request = new WP_REST_Request( 'GET', '/' . WeatherController::NAMESPACE . WeatherController::ROUTE );
		$request->set_param( 'name', 'Pinheiros' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		self::assertSame( 403, rest_get_server()->dispatch( $request )->get_status() );
		self::assertSame( array(), $this->asked );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$response = rest_get_server()->dispatch( $request );
		self::assertSame( 200, $response->get_status() );
		self::assertSame(
			array(
				'places' => array(
					array(
						'label'     => 'Pinheiros, São Paulo, Brasil',
						'latitude'  => '-23.5672',
						'longitude' => '-46.7019',
					),
				),
			),
			$response->get_data()
		);
		self::assertStringStartsWith( Weather::GEOCODING, $this->asked[0] );
		self::assertStringContainsString( 'name=Pinheiros', $this->asked[0] );

		$this->answer = null;
		self::assertSame( 502, rest_get_server()->dispatch( $request )->get_status() );

		$empty = new WP_REST_Request( 'GET', '/' . WeatherController::NAMESPACE . WeatherController::ROUTE );
		$empty->set_param( 'name', '   ' );
		self::assertSame( 400, rest_get_server()->dispatch( $empty )->get_status() );
	}

	public function test_a_panel_is_told_the_weather_and_its_tag_follows_the_forecast(): void {
		$pairing = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$device = Devices::find( (int) $claim['device']['id'] );
		self::assertNotNull( $device );

		$day    = wp_date( 'Y-m-d' );
		$before = PanelController::etag( $device, (string) $day );
		self::assertNull( Board::view( $device, (string) $day )['weather'] );

		Weather::refresh();
		$view = Board::view( $device, (string) $day );
		self::assertNotNull( $view['weather'] );
		self::assertSame( 27, $view['weather']['temperature'] );
		self::assertTrue( $view['config']['weather'], 'On by default.' );
		self::assertNotSame( $before, PanelController::etag( $device, (string) $day ) );

		$request = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/panel' );
		$request->set_header( DeviceAuth::HEADER, $claim['token'] );
		$response = rest_get_server()->dispatch( $request );
		self::assertInstanceOf( WP_REST_Response::class, $response );
		self::assertSame( 'partly-cloudy', $response->get_data()['weather']['icon'] );

		$saved = Config::save( (int) $device['id'], array( 'weather' => false ) );
		self::assertIsArray( $saved );
		self::assertFalse( $saved['weather'] );
	}

	public function test_the_general_tab_saves_the_place_and_refuses_a_lone_coordinate(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		$post                 = array(
			'waitcast_action' => 'save_general',
			'location'        => (string) $this->location,
			'name'            => 'Reception',
			'active'          => '1',
			'place'           => 'Pinheiros, São Paulo',
			'latitude'        => '-23,5672',
			'longitude'       => '-46.7019',
		);
		self::assertIsString( LocationsPage::process( $post ) );
		$row = Locations::find( $this->location );
		self::assertNotNull( $row );
		self::assertSame( '-23.5672', $row['latitude'], 'A comma reads as the decimal point.' );
		self::assertSame( 'Pinheiros, São Paulo', $row['place'] );

		self::assertNull( LocationsPage::process( array( 'longitude' => '' ) + $post ) );
		self::assertNull( LocationsPage::process( array( 'latitude' => '99' ) + $post ) );
		$_GET = array(
			'page'     => Menu::SLUG,
			'section'  => Menu::LOCATIONS,
			'location' => (string) $this->location,
		);
		ob_start();
		LocationsPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'waitcast-location-latitude-error', $html );
		self::assertStringContainsString( 'value="99"', $html, 'A refused value stays as typed.' );
		self::assertStringContainsString( 'data-wc-weather-nonce=', $html );
		self::assertSame( '-23.5672', Locations::find( $this->location )['latitude'] ?? null );
	}

	public function test_the_kept_time_is_bounded_and_the_event_leaves_on_deactivation(): void {
		self::assertSame( 30, Settings::weatherMinutes() );
		self::assertSame( 10, Settings::sanitize( array( 'weather_minutes' => '2' ) )['weather_minutes'] );
		self::assertSame( 180, Settings::sanitize( array( 'weather_minutes' => '999' ) )['weather_minutes'] );
		self::assertSame( 45, Settings::sanitize( array( 'weather_minutes' => '45' ) )['weather_minutes'] );
		self::assertSame( 60 * MINUTE_IN_SECONDS, Settings::sanitize( array( 'weather_minutes' => '60' ) )['weather_minutes'] * MINUTE_IN_SECONDS );

		self::assertSame( 10, has_action( Weather::HOOK, array( Weather::class, 'refresh' ) ) );
		wp_schedule_single_event( time(), Weather::HOOK );
		Weather::unschedule();
		self::assertFalse( wp_next_scheduled( Weather::HOOK ) );
	}
}
