<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\Menu;
use WaitCast\Devices\Pairing;
use WaitCast\Issuer\Issuer;
use WaitCast\Issuer\Printing;
use WaitCast\Issuer\QueueChoice;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Model\SyncGroups;
use WaitCast\Panel\Config;
use WP_Error;
use WP_UnitTestCase;

/**
 * An issuer's queues and a device's move to another location (#799): an
 * issuer offers and issues only for the queues it chose, every queue while
 * it chose none; an issuer or a panel moves from its screen, keeping its key
 * and its settings, while its queue choice clears and a panel leaves its
 * sync group.
 *
 * @covers \WaitCast\Issuer\QueueChoice
 * @covers \WaitCast\Devices\Relocation
 * @covers \WaitCast\Admin\IssuerSettings
 * @covers \WaitCast\Admin\PanelSettings
 * @covers \WaitCast\Issuer\Issuer
 */
final class DeviceRelocationTest extends WP_UnitTestCase {

	private int $here;
	private int $there;
	private int $first;
	private int $second;
	private int $elsewhere;
	private int $first_service;
	private int $second_service;
	private int $issuer;
	private int $panel;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->here           = (int) Locations::insert( array( 'name' => 'Head office' ) );
		$this->there          = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$this->first          = $this->queue( $this->here, 'Records', 1 );
		$this->second         = $this->queue( $this->here, 'Payments', 2 );
		$this->elsewhere      = $this->queue( $this->there, 'Library', 1 );
		$this->first_service  = $this->service( $this->here, $this->first, 'Certificates' );
		$this->second_service = $this->service( $this->here, $this->second, 'Fees' );
		$this->service( $this->there, $this->elsewhere, 'Loans' );
		$this->issuer = $this->device( Devices::KIND_ISSUER );
		$this->panel  = $this->device( Devices::KIND_PANEL );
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
	 * Forget what an earlier process() left for the render.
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

	private function queue( int $location, string $name, int $position ): int {
		return (int) Queues::insert(
			array(
				'location_id' => $location,
				'name'        => $name,
				'position'    => $position,
			)
		);
	}

	private function service( int $location, int $queue, string $name ): int {
		return (int) Services::insert(
			array(
				'location_id' => $location,
				'queue_id'    => $queue,
				'name'        => $name,
			)
		);
	}

	private function device( string $kind ): int {
		$pairing = Pairing::create( $kind, $this->here, 'Hall', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', time() );
		self::assertIsArray( $claim );
		return (int) $claim['device']['id'];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function row( int $id ): array {
		$row = Devices::find( $id );
		self::assertIsArray( $row );
		return $row;
	}

	/**
	 * The issuer's form, as posted.
	 *
	 * @param array<string, mixed> $fields More fields.
	 * @return array<string, mixed>
	 */
	private function issuerPost( array $fields ): array {
		return array(
			'waitcast_action' => 'save_issuer',
			'device'          => (string) $this->issuer,
		) + $fields;
	}

	/**
	 * The services the issuer's screen offers, by name.
	 *
	 * @return list<string>
	 */
	private function offered(): array {
		return array_column( Issuer::state( $this->row( $this->issuer ), time() )['services'], 'name' );
	}

	private function render( array $query ): string {
		$_GET = $query + array(
			'page'    => Menu::SLUG,
			'section' => Menu::DEVICES,
		);
		ob_start();
		DevicesPage::render();
		return (string) ob_get_clean();
	}

	public function test_an_issuer_offers_every_queue_until_some_are_chosen_and_then_issues_only_for_them(): void {
		self::assertSame( array(), QueueChoice::of( $this->row( $this->issuer ) ), 'an issuer never saved has chosen none' );
		$before = Issuer::issue( $this->row( $this->issuer ), $this->second_service, 'general', 'Maria Souza', time() );
		self::assertFalse( $before instanceof WP_Error && 'waitcast_unavailable' === $before->get_error_code(), 'with none chosen, every queue is the issuer\'s' );

		self::assertIsString(
			DevicesPage::process(
				$this->issuerPost(
					array(
						'queues_posted' => '1',
						'queues'        => array( (string) $this->first ),
					)
				)
			)
		);
		self::assertSame( array( $this->first ), QueueChoice::of( $this->row( $this->issuer ) ) );
		self::assertSame( array( 'Certificates' ), $this->offered(), 'the screen offers only the chosen queue\'s services' );

		$refused = Issuer::issue( $this->row( $this->issuer ), $this->second_service, 'general', 'Maria Souza', time() );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 'waitcast_unavailable', $refused->get_error_code(), 'the site refuses a queue the issuer does not issue for' );

		self::assertIsString(
			DevicesPage::process(
				$this->issuerPost(
					array(
						'queues_posted' => '1',
						'queues'        => array(),
					)
				)
			)
		);
		self::assertSame( array( 'Certificates', 'Fees' ), $this->offered(), 'none on the right is every queue again' );
	}

	public function test_a_form_without_the_queue_list_keeps_the_choice(): void {
		self::assertTrue( QueueChoice::save( $this->issuer, array( $this->second ) ) );
		self::assertIsString( DevicesPage::process( $this->issuerPost( array( Printing::WIDTH => '58' ) ) ) );
		self::assertSame( array( $this->second ), QueueChoice::of( $this->row( $this->issuer ) ) );
	}

	public function test_a_queue_of_another_location_is_refused_and_nothing_changes(): void {
		self::assertNull(
			DevicesPage::process(
				$this->issuerPost(
					array(
						'queues_posted' => '1',
						'queues'        => array( (string) $this->elsewhere ),
					)
				)
			)
		);
		self::assertSame( array(), QueueChoice::of( $this->row( $this->issuer ) ) );
		$errors = ( new \ReflectionProperty( DevicesPage::class, 'errors' ) )->getValue();
		self::assertSame( array( 'queues' ), array_keys( (array) $errors ), 'the refusal names the queue field' );
		self::assertInstanceOf( WP_Error::class, QueueChoice::save( $this->issuer, array( $this->elsewhere ) ) );
	}

	public function test_an_issuer_moves_keeping_its_key_and_settings_and_its_queue_choice_clears(): void {
		self::assertTrue( QueueChoice::save( $this->issuer, array( $this->first ) ) );
		$before = $this->row( $this->issuer );

		self::assertIsString(
			DevicesPage::process(
				$this->issuerPost(
					array(
						'location'      => (string) $this->there,
						Printing::WIDTH => '58',
						'queues_posted' => '1',
						'queues'        => array( (string) $this->first ),
					)
				)
			)
		);
		$after = $this->row( $this->issuer );
		self::assertSame( $this->there, $after['location_id'] );
		self::assertSame( array(), QueueChoice::of( $after ), 'the old location\'s queues are dropped, not saved' );
		self::assertSame( 58, Printing::of( $after )['width'], 'every other setting stays' );
		self::assertSame( $before['token_hash'], $after['token_hash'], 'the key is not rotated' );
		self::assertSame( array( 'Loans' ), $this->offered(), 'it now offers the new location\'s services' );
	}

	public function test_a_panel_moves_leaving_its_sync_group_and_its_queues(): void {
		$group = (int) SyncGroups::insert(
			array(
				'location_id' => $this->here,
				'label'       => 'Hall',
			)
		);
		self::assertTrue( Devices::update( $this->panel, array( 'sync_group_id' => $group ) ) );
		self::assertIsArray( Config::save( $this->panel, array( 'queues' => array( $this->first ) ) + Config::of( $this->row( $this->panel ) ) ) );
		$token = $this->row( $this->panel )['token_hash'];

		$post = array(
			'waitcast_action' => 'save_panel',
			'device'          => (string) $this->panel,
			'location'        => (string) $this->there,
			'queues'          => array( (string) $this->first ),
		);
		foreach ( Config::of( $this->row( $this->panel ) ) as $key => $value ) {
			if ( 'queues' !== $key && ! is_bool( $value ) ) {
				$post[ $key ] = (string) $value;
			} elseif ( true === $value ) {
				$post[ $key ] = '1';
			}
		}
		self::assertIsString( DevicesPage::process( $post ) );
		$after = $this->row( $this->panel );
		self::assertSame( $this->there, $after['location_id'] );
		self::assertNull( $after['sync_group_id'], 'a sync group is one location\'s' );
		self::assertSame( array(), Config::of( $after )['queues'] );
		self::assertSame( $token, $after['token_hash'] );
	}

	public function test_an_unknown_location_is_refused_and_the_device_stays(): void {
		self::assertNull( DevicesPage::process( $this->issuerPost( array( 'location' => '999999' ) ) ) );
		self::assertSame( $this->here, $this->row( $this->issuer )['location_id'] );
		self::assertNull(
			DevicesPage::process(
				array(
					'waitcast_action' => 'save_panel',
					'device'          => (string) $this->panel,
					'location'        => '999999',
				)
			)
		);
		self::assertSame( $this->here, $this->row( $this->panel )['location_id'] );
	}

	public function test_the_screens_offer_the_location_and_the_issuer_its_queues(): void {
		$issuer = $this->render( array( 'issuer' => (string) $this->issuer ) );
		self::assertStringContainsString( 'id="waitcast-issuer-location" name="location"', $issuer );
		self::assertStringContainsString( 'name="queues_posted"', $issuer );
		self::assertStringContainsString( 'name="queues[]"', $issuer );
		self::assertStringContainsString( 'This issuer', $issuer );
		self::assertStringContainsString( 'Queues this issuer issues for', $issuer );

		self::assertStringContainsString( 'id="waitcast-panel-location" name="location"', $this->render( array( 'panel' => (string) $this->panel ) ) );

		// One location leaves nothing to choose.
		self::assertTrue( Locations::delete( $this->there ) );
		self::assertStringNotContainsString( 'name="location"', $this->render( array( 'issuer' => (string) $this->issuer ) ) );
	}
}
