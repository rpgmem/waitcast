<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\Menu;
use WaitCast\Admin\PanelSettings;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Panel\Config;
use WP_UnitTestCase;

/**
 * Apply a panel's configuration to other panels (#287).
 *
 * @covers \WaitCast\Admin\PanelSettings
 * @covers \WaitCast\Admin\DevicesPage
 */
final class PanelCopyTest extends WP_UnitTestCase {

	private int $here;

	private int $there;

	private int $queue;

	private int $other_queue;

	private int $source;

	private int $sibling;

	private int $far;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->here        = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->there       = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$this->queue       = (int) Queues::insert(
			array(
				'location_id' => $this->here,
				'name'        => 'Main',
			)
		);
		$this->other_queue = (int) Queues::insert(
			array(
				'location_id' => $this->there,
				'name'        => 'Side',
			)
		);
		$this->source      = $this->device( Devices::KIND_PANEL, $this->here, 'Hall' );
		$this->sibling     = $this->device( Devices::KIND_PANEL, $this->here, 'Corridor' );
		$this->far         = $this->device( Devices::KIND_PANEL, $this->there, 'Lobby' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( DevicesPage::NONCE );
		$this->resetState();

		self::assertIsArray(
			Config::save(
				$this->source,
				array(
					'layout'     => 'c',
					'accent'     => '#ffffff',
					'background' => '#1d4f9c',
					'next_count' => 5,
					'clock'      => false,
					'idle_title' => 'Take a ticket at the door',
					'queues'     => array( $this->queue ),
				)
			)
		);
		self::assertIsArray( Config::save( $this->far, array( 'queues' => array( $this->other_queue ) ) ) );
	}

	public function tear_down(): void {
		$_GET     = array();
		$_REQUEST = array();
		$this->resetState();
		parent::tear_down();
	}

	/**
	 * No test sees another's refused form.
	 */
	private function resetState(): void {
		foreach ( array(
			'errors' => array(),
			'old'    => array(),
			'code'   => null,
		) as $name => $value ) {
			$property = new \ReflectionProperty( DevicesPage::class, $name );
			$property->setValue( null, $value );
		}
	}

	/**
	 * A paired device.
	 *
	 * @param string $kind     The kind.
	 * @param int    $location Its location.
	 * @param string $label    Its name.
	 */
	private function device( string $kind, int $location, string $label ): int {
		$pairing = Pairing::create( $kind, $location, $label, 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', time() );
		self::assertIsArray( $claim );
		return (int) $claim['device']['id'];
	}

	/**
	 * A device's stored configuration.
	 *
	 * @param int $id The device.
	 * @return array<string, mixed>
	 */
	private function stored( int $id ): array {
		$device = Devices::find( $id );
		self::assertNotNull( $device );
		return Config::of( $device );
	}

	/**
	 * Print the screen for a query.
	 *
	 * @param array<string, string> $query The GET arguments.
	 */
	private function render( array $query ): string {
		$_GET = $query + array( 'page' => Menu::SLUG, 'section' => Menu::DEVICES );
		ob_start();
		DevicesPage::render();
		return (string) ob_get_clean();
	}

	/**
	 * A post of the copy form.
	 *
	 * @param list<int> $targets The ticked panels.
	 * @return array<string, mixed>
	 */
	private function post( array $targets ): array {
		return array(
			'waitcast_action' => 'copy_panel',
			'device'          => (string) $this->source,
			'targets'         => array_map( 'strval', $targets ),
		);
	}

	public function test_the_configuration_reaches_the_ticked_panels_and_queues_stay_within_the_location(): void {
		$redirect = (string) DevicesPage::process( $this->post( array( $this->sibling, $this->far ) ) );
		self::assertStringContainsString( 'panel=' . $this->source, $redirect );
		self::assertStringContainsString( 'done=copied', $redirect );

		$source  = $this->stored( $this->source );
		$sibling = $this->stored( $this->sibling );
		$far     = $this->stored( $this->far );
		self::assertSame( $source, $sibling, 'A panel of the same location takes everything, queues included.' );
		self::assertSame( array( $this->other_queue ), $far['queues'], 'A panel of another location keeps its queues.' );
		unset( $source['queues'], $far['queues'] );
		self::assertSame( $source, $far, 'Everything else reaches it.' );
		self::assertSame( 'Take a ticket at the door', $far['idle_title'], 'The texts when nobody waits travel (#560).' );

		$device = Devices::find( $this->far );
		self::assertNotNull( $device );
		self::assertSame( 'Lobby', $device['label'], 'The name never travels.' );
		self::assertSame( $this->there, (int) $device['location_id'], 'The location never travels.' );
	}

	public function test_the_summary_names_the_updated_and_the_refused_panels(): void {
		Pairing::revoke( $this->far, 1, time() );
		$redirect = (string) DevicesPage::process( $this->post( array( $this->sibling, $this->far, 999999 ) ) );
		self::assertSame( Config::defaults()['layout'], $this->stored( $this->far )['layout'], 'A revoked panel is left as it was.' );
		$query = array();
		wp_parse_str( (string) wp_parse_url( $redirect, PHP_URL_QUERY ), $query );
		self::assertSame( (string) $this->sibling, $query['copied'] );
		self::assertSame( $this->far . ',999999', $query['refused'] );

		$html = $this->render(
			array(
				'panel'   => (string) $this->source,
				'done'    => 'copied',
				'copied'  => (string) $query['copied'],
				'refused' => (string) $query['refused'],
			)
		);
		self::assertStringContainsString( 'Configuration copied to: Corridor.', $html );
		self::assertStringContainsString( 'Left as they were', $html );
		self::assertStringContainsString( 'Lobby, #999999', $html );
	}

	public function test_nothing_ticked_or_only_the_panel_itself_is_refused_on_the_field(): void {
		foreach ( array( array(), array( $this->source ) ) as $targets ) {
			$this->resetState();
			self::assertNull( DevicesPage::process( $this->post( $targets ) ) );
			$html = $this->render( array( 'panel' => (string) $this->source ) );
			self::assertStringContainsString( 'Tick at least one panel', $html );
			self::assertStringContainsString( 'aria-describedby="waitcast-panel-targets-error"', $html );
		}
		self::assertSame( Config::defaults()['layout'], $this->stored( $this->sibling )['layout'] );
	}

	public function test_an_inactive_source_is_refused(): void {
		Pairing::revoke( $this->source, 1, time() );
		$errors = array();
		self::assertNull( PanelSettings::copy( $this->post( array( $this->sibling ) ), $errors ) );
		self::assertArrayHasKey( 'form', $errors );
		self::assertSame( Config::defaults()['layout'], $this->stored( $this->sibling )['layout'] );
	}

	public function test_only_a_manager_of_devices_copies_with_the_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		try {
			DevicesPage::process( $this->post( array( $this->sibling ) ) );
			self::fail( 'process ran for an operator' );
		} catch ( \WPDieException $e ) {
			self::assertStringContainsString( 'permission', $e->getMessage() );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST = array();
		try {
			DevicesPage::process( $this->post( array( $this->sibling ) ) );
			self::fail( 'process ran without a nonce' );
		} catch ( \WPDieException $e ) {
			self::assertSame( Config::defaults()['layout'], $this->stored( $this->sibling )['layout'] );
		}
	}

	public function test_the_card_lists_other_active_panels_by_location_with_its_own_first(): void {
		$issuer = $this->device( Devices::KIND_ISSUER, $this->here, 'Totem' );
		$gone   = $this->device( Devices::KIND_PANEL, $this->there, 'Gone' );
		Pairing::revoke( $gone, 1, time() );
		$source = Devices::find( $this->source );
		self::assertNotNull( $source );
		$groups = PanelSettings::others( $source, DevicesPage::locationNames() );
		self::assertSame(
			array(
				array(
					'location' => 'Reception',
					'same'     => true,
					'panels'   => array( $this->sibling => 'Corridor' ),
				),
				array(
					'location' => 'Annex',
					'same'     => false,
					'panels'   => array( $this->far => 'Lobby' ),
				),
			),
			$groups,
			'Not the panel itself, an issuer (#' . $issuer . ') or a revoked panel.'
		);

		$html = $this->render( array( 'panel' => (string) $this->source ) );
		self::assertStringContainsString( 'waitcast-panel-copy-title', $html );
		self::assertStringContainsString( 'Reception (this panel&#039;s location, queues included)', $html );
		self::assertStringContainsString( 'name="targets[]" value="' . $this->far . '" form="waitcast-panel-copy"', $html );
		self::assertStringContainsString( '<form id="waitcast-panel-copy"', $html );
		self::assertStringContainsString( 'value="copy_panel"', $html );
	}

	public function test_a_lone_panel_says_there_is_nothing_to_copy_to(): void {
		Pairing::revoke( $this->sibling, 1, time() );
		Pairing::revoke( $this->far, 1, time() );
		$html = $this->render( array( 'panel' => (string) $this->source ) );
		self::assertStringContainsString( 'There is no other active panel yet.', $html );
		self::assertStringNotContainsString( 'name="targets[]"', $html );
	}
}
