<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Content\PrivateMedia;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Emergency;
use WaitCast\Panel\Messages;
use WP_Application_Passwords;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The contract an external service relies on (#326): the stable routes of
 * docs/api.md exist as documented, an Application Password of an account
 * with the Integration role reaches every one of them, and an account
 * without the capability, or no account, is refused.
 *
 * @covers \WaitCast\Access\Roles
 * @covers \WaitCast\Rest\AlertsController
 * @covers \WaitCast\Rest\LocationsController
 * @covers \WaitCast\Rest\PanelController
 */
final class IntegrationApiTest extends WP_UnitTestCase {

	/**
	 * The stable routes, as docs/api.md lists them.
	 */
	private const STABLE = array(
		'GET /waitcast/v1/locations',
		'GET /waitcast/v1/content',
		'POST /waitcast/v1/content',
		'PUT /waitcast/v1/content/{id}',
		'DELETE /waitcast/v1/content/{id}',
		'POST /waitcast/v1/content/order',
		'POST /waitcast/v1/content/play-order',
		'POST /waitcast/v1/content/media/{id}/protect',
		'POST /waitcast/v1/content/media/{id}/release',
		'GET /waitcast/v1/devices',
		'POST /waitcast/v1/pairings',
		'GET /waitcast/v1/devices/{id}/panel',
		'POST /waitcast/v1/devices/{id}/panel',
		'POST /waitcast/v1/devices/{id}/revoke',
		'POST /waitcast/v1/devices/{id}/sound-test',
		'GET /waitcast/v1/messages',
		'POST /waitcast/v1/messages',
		'DELETE /waitcast/v1/messages/{id}',
		'GET /waitcast/v1/emergencies',
		'POST /waitcast/v1/emergencies',
		'DELETE /waitcast/v1/emergencies/{id}',
	);

	/**
	 * The stable routes only WaitCast - Integration - Emergencies reaches.
	 */
	private const EMERGENCY_ONLY = array(
		'GET /waitcast/v1/emergencies',
		'POST /waitcast/v1/emergencies',
		'DELETE /waitcast/v1/emergencies/{id}',
	);

	private int $location;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'application_password_is_api_request', '__return_true' );
		unset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] );
		// WordPress records the address a password was last used from.
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
	}

	public function tear_down(): void {
		unset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'], $_SERVER['REMOTE_ADDR'] );
		parent::tear_down();
	}

	/**
	 * Sign in as WordPress does for a REST request carrying Basic auth.
	 *
	 * @param string $login    The account's login.
	 * @param string $password The Application Password.
	 */
	private function basic( string $login, string $password ): int {
		$_SERVER['PHP_AUTH_USER'] = $login;
		$_SERVER['PHP_AUTH_PW']   = $password;
		wp_set_current_user( 0 );
		$user = wp_validate_application_password( false );
		wp_set_current_user( is_int( $user ) ? $user : 0 );
		return get_current_user_id();
	}

	/**
	 * A dedicated account of a role, signed in through a new Application
	 * Password.
	 *
	 * @param string $role The role.
	 */
	private function service( string $role ): int {
		$user = self::factory()->user->create(
			array(
				'role'       => $role,
				'user_login' => 'service-' . $role,
			)
		);
		$made = WP_Application_Passwords::create_new_application_password( $user, array( 'name' => 'Signage service' ) );
		self::assertIsArray( $made );
		self::assertSame( $user, $this->basic( 'service-' . $role, $made[0] ) );
		return $user;
	}

	/**
	 * A paired panel of the location.
	 */
	private function panel(): int {
		$pairing = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		return (int) $claim['device']['id'];
	}

	/**
	 * Dispatch one of the stable routes with what it needs, a fresh record
	 * for each so a deletion does not starve the next one.
	 *
	 * @param string $route One entry of STABLE.
	 */
	private function call( string $route ): WP_REST_Response {
		[ $method, $path ] = explode( ' ', $route, 2 );
		$params            = array( 'location_id' => $this->location );
		$id                = '0';
		if ( str_contains( $path, '/messages/{id}' ) || str_contains( $path, '/emergencies/{id}' ) ) {
			$id = $this->alert( str_contains( $path, '/messages/' ) );
		} elseif ( str_contains( $path, '/content/media/' ) ) {
			// Make public takes a panels-only file (#1041).
			if ( str_ends_with( $path, '/release' ) ) {
				PrivateMedia::divert();
			}
			$attachment = self::factory()->attachment->create_upload_object( dirname( __DIR__ ) . '/fixtures/media/h264.mp4' );
			PrivateMedia::undivert();
			wp_update_post(
				array(
					'ID'          => $attachment,
					'post_author' => get_current_user_id(),
				)
			);
			$id = (string) $attachment;
		} elseif ( str_contains( $path, '/content/{id}' ) ) {
			$id = (string) ContentItems::insert(
				array(
					'location_id' => $this->location,
					'kind'        => ContentItems::KIND_PAGE,
					'url'         => 'https://example.org/',
				)
			);
		} elseif ( str_contains( $path, '{id}' ) ) {
			$id = (string) $this->panel();
		}
		$params += match ( $route ) {
			'POST /waitcast/v1/content'                  => array(
				'kind' => ContentItems::KIND_PAGE,
				'url'  => 'https://example.org/',
			),
			'POST /waitcast/v1/content/order'            => array( 'ids' => array() ),
			'POST /waitcast/v1/content/play-order'       => array( 'play_order' => Locations::ORDER_RANDOM ),
			'POST /waitcast/v1/pairings'                 => array(
				'kind'  => Devices::KIND_PANEL,
				'label' => 'Hall',
			),
			'POST /waitcast/v1/devices/{id}/sound-test'  => array(
				'what'    => 'voice',
				'chime'   => 90,
				'content' => 70,
			),
			'POST /waitcast/v1/messages'                 => array(
				'panels'  => array( $this->panel() ),
				'title'   => 'Short break',
				'minutes' => 5,
			),
			'POST /waitcast/v1/emergencies'              => array(
				'locations' => array( $this->location ),
				'level'     => 'yellow',
				'title'     => 'Drill',
				'minutes'   => 5,
			),
			default                                      => array(),
		};
		$request = new WP_REST_Request( $method, str_replace( '{id}', $id, $path ) );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A message or a notice showing now, sent by an administrator so the
	 * account under test needs no capability for it to exist; its id.
	 *
	 * @param bool $message A message, or else an emergency notice.
	 */
	private function alert( bool $message ): string {
		$caller = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( $message ) {
			$panel = $this->panel();
			Messages::send( array( $panel ), 'Short break', '', 5, 'test', time() );
			$id = Messages::live( time() )[ $panel ]['id'];
		} else {
			$notice = Emergency::sendTo( false, array( $this->location ), array(), 'yellow', 'Drill', '', 5, time() );
			self::assertIsArray( $notice );
			$id = $notice['id'];
		}
		wp_set_current_user( $caller );
		return $id;
	}

	public function test_docs_api_lists_exactly_the_stable_routes_and_each_is_registered(): void {
		$doc = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/api.md' );
		preg_match_all( '/^\| `(GET|POST|PUT|DELETE)` \| `(\/waitcast\/v1\/[^`]+)` \|/m', $doc, $rows, PREG_SET_ORDER );
		self::assertNotEmpty( $rows, 'The scan of docs/api.md read no route.' );
		$listed = array_map( static fn( array $row ): string => $row[1] . ' ' . $row[2], $rows );
		sort( $listed );
		$stable = self::STABLE;
		sort( $stable );
		self::assertSame( $stable, $listed, 'docs/api.md and the contract test name the same stable routes.' );

		$routes = rest_get_server()->get_routes();
		foreach ( self::STABLE as $route ) {
			[ $method, $path ] = explode( ' ', $route, 2 );
			$found             = array_values( array_filter( array_keys( $routes ), static fn( string $key ): bool => preg_replace( '/\(\?P<id>[^)]*\)/', '{id}', $key ) === $path ) );
			self::assertCount( 1, $found, "{$path} is registered." );
			$pattern = $found[0];
			$methods = array();
			foreach ( $routes[ $pattern ] as $handler ) {
				$methods += $handler['methods'];
				if ( isset( $handler['methods'][ $method ] ) ) {
					self::assertIsCallable( $handler['permission_callback'], "{$route} checks a permission." );
					self::assertNotSame( '__return_true', $handler['permission_callback'], "{$route} is not public." );
				}
			}
			self::assertArrayHasKey( $method, $methods, "{$route} answers {$method}." );
		}
	}

	public function test_the_integration_roles_hold_only_what_the_routes_need(): void {
		$integration = get_role( Roles::INTEGRATION );
		$emergency   = get_role( Roles::INTEGRATION_EMERGENCY );
		self::assertNotNull( $integration );
		self::assertNotNull( $emergency );
		self::assertSame( 'WaitCast - Integration', wp_roles()->role_names[ Roles::INTEGRATION ] );
		self::assertSame( 'WaitCast - Integration - Emergencies', wp_roles()->role_names[ Roles::INTEGRATION_EMERGENCY ] );

		$caps = array_keys( array_filter( $integration->capabilities ) );
		sort( $caps );
		self::assertSame( array( 'read', 'upload_files', Roles::MANAGE_CONTENT, Roles::MANAGE_DEVICES ), $caps );
		$extra = array_keys( array_filter( $emergency->capabilities ) );
		sort( $extra );
		self::assertSame( array( 'read', 'upload_files', Roles::MANAGE_CONTENT, Roles::MANAGE_DEVICES, Roles::SEND_EMERGENCY ), $extra );

		$user = self::factory()->user->create( array( 'role' => Roles::INTEGRATION ) );
		foreach ( array( Roles::SEND_EMERGENCY, Roles::CALL, Roles::VIEW_TICKETS, Roles::VIEW_REPORTS, Roles::MANAGE_LOCATIONS, 'edit_posts', 'manage_options' ) as $cap ) {
			self::assertFalse( user_can( $user, $cap ), "The Integration role never holds {$cap}." );
		}
		self::assertTrue( user_can( self::factory()->user->create( array( 'role' => Roles::INTEGRATION_EMERGENCY ) ), Roles::SEND_EMERGENCY ) );
	}

	public function test_an_application_password_of_the_integration_reaches_every_stable_route_but_emergencies(): void {
		$this->service( Roles::INTEGRATION );
		foreach ( self::STABLE as $route ) {
			$status = $this->call( $route )->get_status();
			if ( in_array( $route, self::EMERGENCY_ONLY, true ) ) {
				self::assertSame( 403, $status, "{$route} refuses the plain Integration role." );
				continue;
			}
			self::assertContains( $status, array( 200, 201, 202, 204 ), "{$route} answers the integration ({$status})." );
		}
	}

	public function test_the_emergencies_role_reaches_every_stable_route(): void {
		$this->service( Roles::INTEGRATION_EMERGENCY );
		foreach ( self::STABLE as $route ) {
			$status = $this->call( $route )->get_status();
			self::assertContains( $status, array( 200, 201, 202, 204 ), "{$route} answers the Emergencies role ({$status})." );
		}
	}

	public function test_no_account_or_an_account_without_the_capability_is_refused(): void {
		foreach ( self::STABLE as $route ) {
			wp_set_current_user( 0 );
			self::assertSame( 401, $this->call( $route )->get_status(), "{$route} refuses a request with no account." );
		}
		$this->service( 'subscriber' );
		foreach ( self::STABLE as $route ) {
			self::assertSame( 403, $this->call( $route )->get_status(), "{$route} refuses an account without the capability." );
		}
	}

	public function test_a_wrong_or_revoked_password_signs_nobody_in(): void {
		$user = $this->service( Roles::INTEGRATION );
		self::assertSame( 0, $this->basic( 'service-' . Roles::INTEGRATION, 'not the password' ) );

		$made = WP_Application_Passwords::create_new_application_password( $user, array( 'name' => 'Retired service' ) );
		self::assertIsArray( $made );
		WP_Application_Passwords::delete_application_password( $user, $made[1]['uuid'] );
		self::assertSame( 0, $this->basic( 'service-' . Roles::INTEGRATION, $made[0] ) );
	}

	public function test_the_panel_configuration_reads_what_a_save_answers(): void {
		$this->service( Roles::INTEGRATION );
		$panel   = $this->panel();
		$request = new WP_REST_Request( 'POST', "/waitcast/v1/devices/{$panel}/panel" );
		$request->set_body_params( array( 'next_count' => 2 ) );
		$saved = rest_get_server()->dispatch( $request );
		self::assertSame( 200, $saved->get_status() );

		$read = rest_get_server()->dispatch( new WP_REST_Request( 'GET', "/waitcast/v1/devices/{$panel}/panel" ) );
		self::assertSame( 200, $read->get_status() );
		self::assertSame( $saved->get_data(), $read->get_data() );
		self::assertSame( 2, $read->get_data()['next_count'] );
		self::assertSame( 'no-store', $read->get_headers()['Cache-Control'] );
	}

	public function test_the_panel_configuration_of_an_issuer_or_nothing_is_a_404(): void {
		$this->service( Roles::INTEGRATION );
		$pairing = Pairing::create( Devices::KIND_ISSUER, $this->location, 'Totem', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		foreach ( array( (int) $claim['device']['id'], 999999 ) as $id ) {
			$read = rest_get_server()->dispatch( new WP_REST_Request( 'GET', "/waitcast/v1/devices/{$id}/panel" ) );
			self::assertSame( 404, $read->get_status() );
		}
	}

	public function test_the_locations_are_listed_by_name(): void {
		Locations::insert(
			array(
				'name'   => 'Annex',
				'active' => false,
			)
		);
		$this->service( Roles::INTEGRATION );
		$answer = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/waitcast/v1/locations' ) );
		self::assertSame( 200, $answer->get_status() );
		self::assertSame( array( 'Annex', 'Reception' ), array_column( $answer->get_data(), 'name' ) );
		self::assertSame( array( false, true ), array_column( $answer->get_data(), 'active' ) );
		self::assertSame( $this->location, $answer->get_data()[1]['id'] );
	}

	public function test_the_integration_uploads_a_file_and_makes_it_panels_only(): void {
		$this->service( Roles::INTEGRATION );
		$file = wp_tempnam( 'h264.mp4' );
		copy( dirname( __DIR__ ) . '/fixtures/media/h264.mp4', $file );
		$request = new WP_REST_Request( 'POST', '/wp/v2/media' );
		$request->set_file_params(
			array(
				'file' => array(
					'name'     => 'clip.mp4',
					'type'     => 'video/mp4',
					'size'     => filesize( $file ),
					'tmp_name' => $file,
					'error'    => 0,
				),
			)
		);
		$upload = rest_get_server()->dispatch( $request );
		self::assertSame( 201, $upload->get_status(), 'upload_files lets the integration add a file.' );
		$attachment = (int) $upload->get_data()['id'];

		$protect = rest_get_server()->dispatch( new WP_REST_Request( 'POST', "/waitcast/v1/content/media/{$attachment}/protect" ) );
		self::assertSame( 200, $protect->get_status(), 'The uploader may make its own file panels-only.' );

		$theirs = self::factory()->attachment->create_upload_object( dirname( __DIR__ ) . '/fixtures/media/h264.mp4' );
		wp_update_post(
			array(
				'ID'          => $theirs,
				'post_author' => self::factory()->user->create( array( 'role' => 'author' ) ),
			)
		);
		$refused = rest_get_server()->dispatch( new WP_REST_Request( 'POST', "/waitcast/v1/content/media/{$theirs}/protect" ) );
		self::assertSame( 403, $refused->get_status(), 'A file someone else uploaded stays theirs to move.' );
	}
}
