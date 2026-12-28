<?php
/**
 * The Devices screen's rules, called directly.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use ReflectionProperty;
use RuntimeException;
use WaitCast\Access\Roles;
use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\Menu;
use WaitCast\Devices\DeviceHealth;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WP_UnitTestCase;

/**
 * What the Devices screen (#840) does at its edges: the 403 a visitor gets,
 * which form each action reaches, the issuer's page and the list's notices,
 * a device's online state and order, a label of fifty letters, and the
 * words of every warning when its report leaves a count out.
 *
 * @covers \WaitCast\Admin\DevicesPage
 */
final class DevicesPageRulesTest extends WP_UnitTestCase {

	private int $location;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( DevicesPage::NONCE );
		self::reset();
	}

	public function tear_down(): void {
		$_GET     = array();
		$_REQUEST = array();
		self::reset();
		parent::tear_down();
	}

	/**
	 * Empty the screen's state between requests.
	 */
	private static function reset(): void {
		foreach ( array( 'errors' => array(), 'old' => array(), 'code' => null ) as $name => $value ) {
			( new ReflectionProperty( DevicesPage::class, $name ) )->setValue( null, $value );
		}
	}

	/**
	 * A value of the screen's state.
	 */
	private static function state( string $name ): mixed {
		return ( new ReflectionProperty( DevicesPage::class, $name ) )->getValue();
	}

	/**
	 * The screen as a query renders it.
	 *
	 * @param array<string, string> $query The address's query.
	 */
	private function render( array $query = array() ): string {
		$_GET = $query + array(
			'page'    => Menu::SLUG,
			'section' => Menu::DEVICES,
		);
		ob_start();
		DevicesPage::render();
		return (string) ob_get_clean();
	}

	/**
	 * A paired device.
	 */
	private function device( string $kind = Devices::KIND_PANEL, string $label = 'Hall' ): int {
		$pairing = Pairing::create( $kind, $this->location, $label, 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', time() );
		self::assertIsArray( $claim );
		return (int) $claim['device']['id'];
	}

	public function test_a_visitor_gets_a_403_from_the_form_and_the_screen(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		add_filter(
			'wp_die_handler',
			static fn(): callable => static function ( $message, $title, $args ): void {
				unset( $message, $title );
				throw new RuntimeException( (string) ( $args['response'] ?? '' ) );
			}
		);
		foreach ( array( 'process' => static fn() => DevicesPage::process( array() ), 'render' => static fn() => DevicesPage::render() ) as $what => $call ) {
			try {
				$call();
				self::fail( $what );
			} catch ( RuntimeException $refused ) {
				self::assertSame( '403', $refused->getMessage(), $what );
			}
		}
	}

	public function test_each_action_reaches_its_form(): void {
		foreach ( array( 'diagnostic', 'save_panel', 'copy_panel', 'save_issuer', 'printer', 'release' ) as $action ) {
			self::reset();
			DevicesPage::process(
				array(
					'waitcast_action' => $action,
					'device'          => '999999',
				)
			);
			self::assertNotSame( array(), self::state( 'errors' ), $action );
		}
	}

	public function test_a_refused_pairing_makes_no_code_and_a_label_of_fifty_letters_is_taken(): void {
		$post = array(
			'waitcast_action' => 'pair',
			'kind'            => Devices::KIND_ISSUER,
			'location'        => (string) $this->location,
			'label'           => '',
		);
		DevicesPage::process( $post );
		self::assertNull( self::state( 'code' ), 'A refused form makes no code.' );
		self::assertSame( array( 'label' ), array_keys( self::state( 'errors' ) ), 'Nothing is tried after a refusal.' );

		self::reset();
		DevicesPage::process( array( 'label' => str_repeat( 'é', 50 ) ) + $post );
		self::assertSame( array(), self::state( 'errors' ) );
		self::assertSame( str_repeat( 'é', 50 ), self::state( 'code' )['label'] ?? null );
	}

	public function test_the_issuer_page_names_its_location_says_it_was_saved_and_is_the_only_thing_drawn(): void {
		$issuer = $this->device( Devices::KIND_ISSUER, 'Totem' );
		$html   = $this->render(
			array(
				'issuer' => (string) $issuer,
				'done'   => 'issuer',
			)
		);
		self::assertStringContainsString( 'Totem · Reception', $html );
		self::assertStringContainsString( 'The issuer&#039;s configuration was saved.', $html );
		self::assertSame( 1, substr_count( $html, 'class="wc-section wc-devices' ), 'Only the issuer\'s page.' );
	}

	public function test_the_list_says_what_was_done_and_an_unknown_filter_reads_as_every_location(): void {
		self::assertStringContainsString( 'The device was revoked. Its next request is refused.', $this->render( array( 'done' => 'revoked' ) ) );
		self::assertStringContainsString( 'The desk was released.', $this->render( array( 'done' => 'desk_released' ) ) );
		self::assertStringContainsString( 'The panel shows its diagnostics from its next request', $this->render( array( 'done' => 'diagnostic_shown' ) ) );
		self::assertStringContainsString( 'The panel hides its diagnostics at its next request.', $this->render( array( 'done' => 'diagnostic_hidden' ) ) );
		$this->device();
		self::assertStringNotContainsString( 'name="filter" value="-1"', $this->render( array( 'location' => '999999' ) ) );
		self::assertStringContainsString( 'name="filter" value="0"', $this->render( array( 'location' => '999999' ) ) );
	}

	public function test_a_device_seen_now_is_online_and_a_revoked_one_never_is(): void {
		$seen    = $this->device( Devices::KIND_PANEL, 'Seen' );
		$revoked = $this->device( Devices::KIND_PANEL, 'Revoked' );
		Devices::seen( $seen, time(), 60 );
		Devices::seen( $revoked, time(), 60 );
		Pairing::revoke( $revoked, 1, time() );

		$rows = array_column( DevicesPage::devices( 0, DevicesPage::locationNames(), time() ), null, 'label' );
		self::assertTrue( $rows['Seen']['online'] );
		self::assertIsInt( $rows['Seen']['last_seen_at'] );
		self::assertFalse( $rows['Revoked']['online'] );
	}

	public function test_the_list_reads_labels_without_case_and_ties_by_id(): void {
		$last   = $this->device( Devices::KIND_PANEL, 'Zed' );
		$first  = $this->device( Devices::KIND_PANEL, 'alpha' );
		$second = $this->device( Devices::KIND_PANEL, 'Beta' );
		$third  = $this->device( Devices::KIND_PANEL, 'Beta' );
		self::assertSame( array( $first, $second, $third, $last ), array_column( DevicesPage::devices( $this->location, DevicesPage::locationNames(), time() ), 'id' ) );
	}

	public function test_a_revoke_from_every_location_keeps_no_filter(): void {
		$redirect = (string) DevicesPage::process(
			array(
				'waitcast_action' => 'revoke',
				'device'          => (string) $this->device(),
				'filter'          => '0',
			)
		);
		self::assertStringNotContainsString( 'location=', $redirect );
	}

	public function test_a_count_the_report_left_out_reads_as_one(): void {
		self::assertStringStartsWith( '1 file does not fit the storage limit', DevicesPage::warning( DeviceHealth::WARN_MEDIA_TOO_BIG ) );
		self::assertStringStartsWith( '1 file does not match the site', DevicesPage::warning( DeviceHealth::WARN_MEDIA_MISMATCH ) );
		self::assertStringStartsWith( '1 screen item does not show', DevicesPage::warning( DeviceHealth::WARN_CONTENT_STUCK ) );
		self::assertSame( 'Media still downloading', DevicesPage::warning( DeviceHealth::WARN_PENDING_MEDIA, array( 'pending_since' => time() ) ), 'No count, no line of its own.' );
	}

	public function test_where_content_stopped_is_named_for_each_step(): void {
		$where = static fn( string $step ): string => DevicesPage::warning(
			DeviceHealth::WARN_CONTENT_STUCK,
			array(
				'stalled_items' => 1,
				'stall_step'    => $step,
			)
		);
		foreach ( array( 'decode', 'first-frame' ) as $step ) {
			self::assertStringEndsWith( '(it stopped while drawing the picture)', $where( $step ), $step );
		}
		foreach ( array( 'source', 'sourced', 'no-source' ) as $step ) {
			self::assertStringEndsWith( '(it stopped while reading the stored file)', $where( $step ), $step );
		}
		self::assertStringEndsWith( '(it stopped before it was drawn)', $where( 'show' ) );
	}

	public function test_the_clock_is_read_only_for_its_own_warning_and_to_the_second(): void {
		self::assertSame( 'Offline', DevicesPage::warning( DeviceHealth::WARN_OFFLINE, array( 'clock_offset' => 300 ) ) );
		self::assertStringStartsWith( 'The computer\'s clock is 30 seconds behind', DevicesPage::warning( DeviceHealth::WARN_CLOCK_OFF, array( 'clock_offset' => 30 ) ) );
		self::assertStringContainsString( 'ahead of the site', DevicesPage::warning( DeviceHealth::WARN_CLOCK_OFF, array( 'clock_offset' => 0 ) ) );
	}

	public function test_every_plain_warning_has_its_words(): void {
		$words = array(
			DeviceHealth::WARN_PRINTER_PAPER     => 'The printer is out of paper: tickets are issued but not printed',
			DeviceHealth::WARN_PRINTER_GONE      => 'The printer is disconnected: tickets are issued but not printed',
			DeviceHealth::WARN_BRIDGE_MISSING    => 'Bridge not found: the issuer is set to print through the local bridge, but did not find it on its computer',
			DeviceHealth::WARN_BRIDGE_NO_PRINTER => 'Bridge without a printer: choose the printer on the issuer\'s printer panel',
			DeviceHealth::WARN_OFFLINE           => 'Offline',
			DeviceHealth::WARN_NOT_FULLSCREEN    => 'Not in fullscreen',
			DeviceHealth::WARN_NO_VOICE          => 'No voice to call tickets',
			DeviceHealth::WARN_PENDING_MEDIA     => 'Media still downloading',
		);
		foreach ( $words as $warning => $text ) {
			self::assertSame( $text, DevicesPage::warning( $warning ), $warning );
		}
		self::assertSame( 'Panel', DevicesPage::kind( Devices::KIND_PANEL ) );
		self::assertSame( 'Issuer', DevicesPage::kind( Devices::KIND_ISSUER ) );
	}
}
