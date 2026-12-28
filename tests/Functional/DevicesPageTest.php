<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\Menu;
use WaitCast\Admin\DevicesPage;
use WaitCast\Database\Schema;
use WaitCast\Devices\DeviceHealth;
use WaitCast\Devices\DevicePage;
use WaitCast\Devices\Pairing;
use WaitCast\Model\DevicePairings;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Plugin;
use WaitCast\Queue\DailyJob;
use WP_UnitTestCase;

/**
 * WaitCast → Devices (#48): the list with its health, a pairing code shown
 * once, revoke, and who reaches any of it.
 *
 * @covers \WaitCast\Admin\DevicesPage
 */
final class DevicesPageTest extends WP_UnitTestCase {

	private int $location;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( DevicesPage::NONCE );
		$this->resetState();
	}

	public function tear_down(): void {
		$_GET     = array();
		$_REQUEST = array();
		$this->resetState();
		parent::tear_down();
	}

	/**
	 * The page keeps a refused form and a new code for the render of the same
	 * request; no test should see another's.
	 */
	private function resetState(): void {
		foreach ( array( 'errors' => array(), 'old' => array(), 'code' => null ) as $name => $value ) {
			$property = new \ReflectionProperty( DevicesPage::class, $name );
			$property->setValue( null, $value );
		}
	}

	/**
	 * Print the screen for a query.
	 *
	 * @param array<string, string> $query The GET arguments.
	 */
	private function render( array $query = array() ): string {
		$_GET = $query + array( 'page' => Menu::SLUG, 'section' => Menu::DEVICES );
		ob_start();
		DevicesPage::render();
		return (string) ob_get_clean();
	}

	/**
	 * A paired device.
	 *
	 * @param string $kind     The kind.
	 * @param string $label    Its name.
	 * @param int    $location Its location, the test's by default.
	 */
	private function device( string $kind = Devices::KIND_PANEL, string $label = 'Hall', int $location = 0 ): int {
		$pairing = Pairing::create( $kind, $location > 0 ? $location : $this->location, $label, 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', time() );
		self::assertIsArray( $claim );
		return (int) $claim['device']['id'];
	}

	/**
	 * A post that makes a pairing.
	 *
	 * @param array<string, string> $fields Fields to change.
	 * @return array<string, mixed>
	 */
	private function pairPost( array $fields = array() ): array {
		return $fields + array(
			'waitcast_action' => 'pair',
			'kind'            => Devices::KIND_ISSUER,
			'location'        => (string) $this->location,
			'label'           => 'Totem',
		);
	}

	public function test_only_a_manager_of_devices_reaches_the_screen_and_its_forms(): void {
		foreach ( array( 'subscriber', Roles::OPERATOR ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			try {
				DevicesPage::process( $this->pairPost() );
				self::fail( "process ran for {$role}" );
			} catch ( \WPDieException $e ) {
				self::assertStringContainsString( 'permission', $e->getMessage() );
			}
			try {
				$this->render();
				self::fail( "render ran for {$role}" );
			} catch ( \WPDieException $e ) {
				ob_end_clean();
				self::assertStringContainsString( 'permission', $e->getMessage() );
			}
		}
		self::assertSame( array(), DevicePairings::where( array() ) );
	}

	public function test_a_form_without_its_nonce_writes_nothing(): void {
		$id       = $this->device();
		$_REQUEST = array();
		foreach ( array( $this->pairPost(), array( 'waitcast_action' => 'revoke', 'device' => (string) $id ) ) as $post ) {
			try {
				DevicesPage::process( $post );
				self::fail( 'process ran without a nonce' );
			} catch ( \WPDieException $e ) {
				self::assertStringContainsString( 'link', $e->getMessage() );
			}
		}
		self::assertCount( 1, DevicePairings::where( array() ) );
		$row = Devices::find( $id );
		self::assertNotNull( $row );
		self::assertNull( $row['revoked_at'] );
	}

	public function test_a_pairing_code_is_shown_once_on_the_answer_and_never_in_an_address(): void {
		self::assertNull( DevicesPage::process( $this->pairPost() ) );
		$pairings = DevicePairings::where( array() );
		self::assertCount( 1, $pairings );
		self::assertSame( Devices::KIND_ISSUER, $pairings[0]['kind'] );
		self::assertSame( 'Totem', $pairings[0]['label'] );

		$html = $this->render();
		self::assertSame( 1, preg_match( '/<code>([' . Pairing::ALPHABET . ']{' . Pairing::CODE_LENGTH . '})<\/code>/', $html, $match ) );
		$code = $match[1];
		self::assertStringNotContainsString( $code, (string) $pairings[0]['code_hash'] );
		$address = add_query_arg( 'code', $code, DevicePage::url() );
		self::assertStringContainsString( 'data-wc-pair-url="' . esc_attr( $address ) . '"', $html );
		self::assertStringContainsString( 'Pairing code for Totem', $html );

		// The code claims a device, which is the whole point of it.
		self::assertIsArray( Pairing::claim( $code, '203.0.113.9', time() ) );

		// The next render of the screen has no code to show.
		$this->resetState();
		self::assertStringNotContainsString( $code, $this->render() );
		self::assertStringNotContainsString( 'data-wc-pair-url', $this->render() );
	}

	public function test_a_refused_pairing_names_each_field_and_keeps_what_was_typed(): void {
		$cases = array(
			'kind'     => array( 'kind' => 'printer' ),
			'location' => array( 'location' => '999999' ),
			'label'    => array( 'label' => '   ' ),
		);
		foreach ( $cases as $field => $post ) {
			$this->resetState();
			self::assertNull( DevicesPage::process( $this->pairPost( $post ) ), $field );
			$html = $this->render();
			self::assertStringContainsString( 'id="waitcast-pair-' . $field . '-error"', $html, $field );
			self::assertStringNotContainsString( 'data-wc-pair-url', $html, $field );
		}
		$this->resetState();
		DevicesPage::process( $this->pairPost( array( 'label' => str_repeat( 'x', 51 ) ) ) );
		self::assertStringContainsString( 'id="waitcast-pair-label-error"', $this->render() );

		$this->resetState();
		DevicesPage::process( $this->pairPost( array( 'kind' => 'printer', 'label' => 'Kept <b>here</b>' ) ) );
		self::assertStringContainsString( 'value="Kept &lt;b&gt;here&lt;/b&gt;"', $this->render() );
		self::assertSame( array(), DevicePairings::where( array() ) );
	}

	public function test_revoking_redirects_keeps_the_filter_and_lists_the_device_as_revoked(): void {
		$id       = $this->device( Devices::KIND_PANEL, 'Hall screen' );
		$redirect = (string) DevicesPage::process(
			array(
				'waitcast_action' => 'revoke',
				'device'          => (string) $id,
				'filter'          => (string) $this->location,
			)
		);
		self::assertStringContainsString( 'done=revoked', $redirect );
		self::assertStringContainsString( 'location=' . $this->location, $redirect );
		self::assertNotNull( Devices::find( $id )['revoked_at'] ?? null );
		self::assertSame( get_current_user_id(), (int) Devices::find( $id )['revoked_by'] );

		$html = $this->render( array( 'done' => 'revoked' ) );
		self::assertStringContainsString( 'The device was revoked.', $html );
		self::assertStringContainsString( 'is-revoked', $html );
		self::assertStringNotContainsString( 'name="waitcast_action" value="revoke"', $html, 'a revoked device has nothing left to revoke' );
		self::assertStringContainsString( 'name="waitcast_action" value="repair"', $html, 'it can be paired again' );
	}

	public function test_a_revoked_device_says_when_it_leaves_the_list(): void {
		$id = $this->device( Devices::KIND_PANEL, 'Old screen' );
		DevicesPage::process(
			array(
				'waitcast_action' => 'revoke',
				'device'          => (string) $id,
			)
		);
		$until = DailyJob::revokedUntil( (int) ( Devices::find( $id )['revoked_at'] ?? 0 ) );
		$html  = $this->render();
		self::assertStringContainsString( 'Leaves this list on ' . wp_date( (string) get_option( 'date_format' ), $until ), $html );
		self::assertStringContainsString( 'A revoked device is deleted 30 days after it was revoked', $html );
		self::assertStringContainsString( 'A device not seen for 7 days is revoked automatically', $html );
		self::assertStringNotContainsString( 'Revoked automatically', $html, 'A manager\'s revocation names no automation.' );
	}

	public function test_a_device_the_daily_job_revoked_says_so(): void {
		global $wpdb;
		$id = $this->device( Devices::KIND_ISSUER, 'Lost totem' );
		$wpdb->update( Schema::table( Schema::DEVICES ), array( 'paired_at' => time() - 40 * DAY_IN_SECONDS, 'last_seen_at' => null ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- ageing the fixture.
		DailyJob::run( time() );
		$row = (array) Devices::find( $id );
		self::assertNotNull( $row['revoked_at'] ?? null );
		self::assertNull( $row['revoked_by'] ?? null );
		self::assertStringContainsString( 'Revoked automatically', $this->render() );
	}

	public function test_an_unknown_device_is_refused(): void {
		self::assertNull(
			DevicesPage::process(
				array(
					'waitcast_action' => 'revoke',
					'device'          => '999999',
				)
			)
		);
		self::assertStringContainsString( 'This device no longer exists.', $this->render() );
	}

	public function test_the_list_shows_state_and_warnings_in_words_and_escapes_names(): void {
		$online  = $this->device( Devices::KIND_PANEL, 'Hall "A" & B' );
		$offline = $this->device( Devices::KIND_ISSUER, 'Annex totem' );
		Devices::seen( $online, time(), 60 );
		Devices::report(
			$online,
			(string) wp_json_encode(
				array(
					'version'       => '0.0.1',
					'fullscreen'    => false,
					'voice'         => false,
					'pending_items' => 2,
				)
			),
			time()
		);
		self::assertNull( Devices::find( $offline )['last_seen_at'] ?? null );

		$html = $this->render();
		self::assertStringContainsString( 'Hall &quot;A&quot; &amp; B', $html );
		self::assertStringNotContainsString( 'Hall "A" & B', $html );
		self::assertStringContainsString( 'is-online', $html );
		self::assertStringContainsString( '0.0.1', $html );
		foreach ( array( DeviceHealth::WARN_OUTDATED, DeviceHealth::WARN_NOT_FULLSCREEN, DeviceHealth::WARN_NO_VOICE, DeviceHealth::WARN_PENDING_MEDIA, DeviceHealth::WARN_OFFLINE ) as $warning ) {
			self::assertStringContainsString( esc_html( DevicesPage::warning( $warning, array( 'version' => '0.0.1' ) ) ), $html, $warning );
		}
		self::assertStringContainsString( 'Never seen', $html );
		self::assertStringContainsString( 'Issuer', $html );
		self::assertStringContainsString( 'Panel', $html );
	}

	public function test_a_panel_shows_its_storage_and_the_detail_of_each_media_and_connection_warning(): void {
		$panel = $this->device( Devices::KIND_PANEL, 'Hall' );
		$now   = time();
		DeviceHealth::report(
			(array) Devices::find( $panel ),
			array(
				'version'        => Plugin::VERSION,
				'cache_bytes'    => 182 * MB_IN_BYTES,
				'cache_limit'    => 500 * MB_IN_BYTES,
				'pending_items'  => 2,
				'excluded_items' => 1,
				'short_bytes'    => 38 * MB_IN_BYTES,
				'rejected_items' => 3,
				'stalled_items'  => 1,
				'stall_step'     => 'source',
				'failures'       => 7,
				'failure_ago'    => 120,
			),
			$now
		);
		$rows = DevicesPage::devices( 0, DevicesPage::locationNames(), $now + 1 );
		self::assertSame( '182 MB of 500 MB', $rows[0]['storage'] );
		$time = wp_date( (string) get_option( 'time_format' ), $now );
		self::assertSame(
			array(
				'Downloading 2 files since ' . $time,
				'1 file does not fit the storage limit, 38 MB short: remove or shorten media on the Content screen',
				'3 files do not match the site: check the media on the Content screen',
				'1 screen item does not show and is skipped: check it on the Content screen (it stopped while reading the stored file)',
				'Unstable connection: 7 failures in the last hour, the last at ' . wp_date( (string) get_option( 'time_format' ), intdiv( $now - 120, 60 ) * 60 ),
			),
			$rows[0]['notes']
		);
		$html = $this->render();
		self::assertStringContainsString( '182 MB of 500 MB', $html );
		self::assertStringContainsString( esc_html( $rows[0]['notes'][1] ), $html );

		// Each step in words, and none when the step is unknown (#256).
		$stuck = static fn( ?string $step ): string => DevicesPage::warning( DeviceHealth::WARN_CONTENT_STUCK, array( 'stalled_items' => 2, 'stall_step' => $step ) );
		self::assertSame( '2 screen items do not show and are skipped: check them on the Content screen (it stopped while drawing the picture)', $stuck( 'first-frame' ) );
		self::assertStringEndsWith( '(it stopped before it was drawn)', $stuck( 'show' ) );
		self::assertSame( '2 screen items do not show and are skipped: check them on the Content screen', $stuck( null ) );

		// The site's errors, told apart from the connection (#281).
		self::assertSame( 'The site answered with an error 3 times in the last hour, the last at ' . wp_date( (string) get_option( 'time_format' ), $now ) . ': an update or a site outage, not the device', DevicesPage::warning( DeviceHealth::WARN_SITE_ERRORS, array( 'site_errors' => 3, 'site_error_at' => $now ) ) );

		// The calls the voice did not say (#602).
		self::assertSame( 'The voice did not say 3 calls in the last hour, the last at ' . wp_date( (string) get_option( 'time_format' ), $now ) . ': only the chime played. Restart the browser on the panel', DevicesPage::warning( DeviceHealth::WARN_VOICE_FAILED, array( 'voice_failures' => 3, 'voice_failure_at' => $now ) ) );

		// An online video that would not play (#652).
		self::assertSame( 'An online video did not play 2 times in the last hour, the last at ' . wp_date( (string) get_option( 'time_format' ), $now ) . ': the panel showed the next item. Check the video\'s address, and that the video or stream is still on', DevicesPage::warning( DeviceHealth::WARN_STREAM_FAILED, array( 'stream_failures' => 2, 'stream_failure_at' => $now ) ) );
		self::assertStringStartsWith( 'An online video did not play 1 time in', DevicesPage::warning( DeviceHealth::WARN_STREAM_FAILED, array( 'stream_failure_at' => $now ) ) );

		// How far, and which way, a panel's clock is off (#266).
		self::assertSame( 'The computer\'s clock is 5 minutes behind the site: the panel follows the site, but correct the computer\'s date and time', DevicesPage::warning( DeviceHealth::WARN_CLOCK_OFF, array( 'clock_offset' => 300 ) ) );
		self::assertSame( 'The computer\'s clock is 3 days ahead of the site: the panel follows the site, but correct the computer\'s date and time', DevicesPage::warning( DeviceHealth::WARN_CLOCK_OFF, array( 'clock_offset' => -3 * DAY_IN_SECONDS ) ) );

		// No limit, and an issuer that never said.
		self::assertSame( '3 MB', DevicesPage::storage( array( 'cache_bytes' => 3 * MB_IN_BYTES, 'cache_limit' => 0 ) ) );
		self::assertSame( '', DevicesPage::storage( array() ) );
	}

	public function test_the_outdated_warning_names_both_versions_and_what_holds_the_device(): void {
		$text = static fn( ?array $holds ): string => DevicesPage::warning( DeviceHealth::WARN_OUTDATED, array( 'version' => '1.4.0', 'update_hold' => $holds ) );
		$head = 'Runs version 1.4.0; the site has ' . Plugin::VERSION . '. ';

		// A page older than the reasons sends none.
		self::assertSame( $head . 'It updates by itself at a quiet moment, if its sound plays without a tap; otherwise reload it by hand.', $text( null ) );
		self::assertSame( $head . 'It updates by itself at its next check.', $text( array() ) );
		self::assertSame( $head . 'It updates by itself once nothing holds it; now people are waiting, a call is on screen.', $text( array( 'waiting', 'calling' ) ) );
		self::assertSame( $head . 'It updates by itself once nothing holds it; now a message or emergency notice is on screen.', $text( array( 'alert' ) ) );
		self::assertSame( $head . 'It updates by itself once nothing holds it; now it waits for the next item on screen or the closing.', $text( array( 'stage' ) ) );
		self::assertSame( $head . 'It updates by itself once nothing holds it; now someone is taking a ticket.', $text( array( 'busy' ) ) );

		// What stops it for good wins over what only delays it.
		self::assertStringContainsString( 'its sound needed a tap at the last start', $text( array( 'waiting', 'sound' ) ) );
		self::assertStringContainsString( 'a cache is likely serving it', $text( array( 'sound', 'repeat' ) ) );
		self::assertStringContainsString( 'the browser keeps no storage', $text( array( 'waiting', 'repeat', 'storage' ) ) );
		self::assertStringStartsWith( 'Runs version ?;', DevicesPage::warning( DeviceHealth::WARN_OUTDATED ) );
	}

	public function test_revoked_devices_come_last_and_the_filter_narrows_by_location(): void {
		$annex = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$a     = $this->device( Devices::KIND_PANEL, 'A screen' );
		$b     = $this->device( Devices::KIND_PANEL, 'B screen' );
		$c     = $this->device( Devices::KIND_ISSUER, 'C totem', $annex );
		Pairing::revoke( $a, 1, time() );

		$rows = DevicesPage::devices( 0, DevicesPage::locationNames(), time() );
		self::assertSame( array( $b, $c, $a ), array_column( $rows, 'id' ) );
		self::assertSame( array(), $rows[2]['warnings'] );
		self::assertFalse( $rows[2]['online'] );
		self::assertSame( 'Annex', $rows[1]['location'] );

		$html = $this->render( array( 'location' => (string) $annex ) );
		self::assertStringContainsString( 'C totem', $html );
		self::assertStringNotContainsString( 'B screen', $html );
		self::assertStringContainsString( 'name="filter" value="' . $annex . '"', $html );

		// An unknown location shows every device rather than none.
		self::assertStringContainsString( 'B screen', $this->render( array( 'location' => '999999' ) ) );
	}

	public function test_the_attention_filter_keeps_the_active_devices_that_need_a_look(): void {
		$fine   = $this->device( Devices::KIND_PANEL, 'Fine screen' );
		$silent = $this->device( Devices::KIND_ISSUER, 'Silent totem' );
		$gone   = $this->device( Devices::KIND_PANEL, 'Gone screen' );
		Devices::seen( $fine, time(), 60 );
		Devices::report(
			$fine,
			(string) wp_json_encode(
				array(
					'version'    => Plugin::VERSION,
					'fullscreen' => true,
					'voice'      => true,
				)
			),
			time()
		);
		Pairing::revoke( $gone, 1, time() );

		self::assertSame( array( $silent ), array_column( DevicesPage::devices( 0, DevicesPage::locationNames(), time(), true ), 'id' ), 'A device never seen needs a look; a fine one and a revoked one do not.' );

		$html = $this->render( array( 'attention' => '1' ) );
		self::assertStringContainsString( 'Silent totem', $html );
		self::assertStringNotContainsString( 'Fine screen', $html );
		self::assertStringNotContainsString( 'Gone screen', $html );
		self::assertMatchesRegularExpression( '/name="attention" value="1"\s+checked/', $html );
		self::assertStringContainsString( '<input type="hidden" name="attention" value="1">', $html, 'A revoke keeps the filter.' );

		$redirect = (string) DevicesPage::process(
			array(
				'waitcast_action' => 'revoke',
				'device'          => (string) $silent,
				'attention'       => '1',
			)
		);
		self::assertStringContainsString( 'attention=1', $redirect );
		self::assertStringContainsString( 'No device needs a look.', $this->render( array( 'attention' => '1' ) ) );
		self::assertStringNotContainsString( 'name="attention" value="1" checked', $this->render(), 'Unticked without the argument.' );
	}

	public function test_without_a_location_the_screen_asks_for_one_first(): void {
		Locations::delete( $this->location );
		$html = $this->render();
		self::assertStringContainsString( 'Add a location first', $html );
		self::assertStringNotContainsString( 'name="label"', $html );
	}

	public function test_pair_again_shows_a_code_for_that_device_and_keeps_it(): void {
		$id = $this->device( Devices::KIND_PANEL, 'Hall panel' );
		Pairing::revoke( $id, 1, time() );
		$html = $this->render();
		self::assertMatchesRegularExpression( '/name="waitcast_action" value="repair">\s*<input type="hidden" name="device" value="' . $id . '">/', $html, 'a revoked device offers it too' );

		self::assertNull( DevicesPage::process( array( 'waitcast_action' => 'repair', 'device' => (string) $id ) ) );
		$html = $this->render();
		self::assertStringContainsString( 'Code to pair Hall panel again', $html );
		self::assertStringContainsString( 'keeps its name, location and settings', $html );
		self::assertSame( 1, preg_match( '/<code>([' . Pairing::ALPHABET . ']{' . Pairing::CODE_LENGTH . '})<\/code>/', $html, $match ) );

		$claim = Pairing::claim( $match[1], '203.0.113.9', time() );
		self::assertIsArray( $claim );
		self::assertSame( $id, $claim['device']['id'] );
		self::assertNull( $claim['device']['revoked_at'] );
		self::assertCount( 1, Devices::where() );
	}

	public function test_pair_again_refuses_an_unknown_device_and_needs_the_nonce(): void {
		self::assertNull( DevicesPage::process( array( 'waitcast_action' => 'repair', 'device' => '999999' ) ) );
		self::assertStringContainsString( 'This device no longer exists.', $this->render() );
		self::assertSame( array(), DevicePairings::where( array() ) );

		$id       = $this->device();
		$_REQUEST = array();
		try {
			DevicesPage::process( array( 'waitcast_action' => 'repair', 'device' => (string) $id ) );
			self::fail( 'process ran without a nonce' );
		} catch ( \WPDieException $e ) {
			self::assertStringContainsString( 'link', $e->getMessage() );
		}
		self::assertCount( 1, DevicePairings::where( array() ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( DevicesPage::NONCE );
		try {
			DevicesPage::process( array( 'waitcast_action' => 'repair', 'device' => (string) $id ) );
			self::fail( 'process ran for an operator' );
		} catch ( \WPDieException $e ) {
			self::assertStringContainsString( 'permission', $e->getMessage() );
		}
		self::assertCount( 1, DevicePairings::where( array() ) );
	}
}
