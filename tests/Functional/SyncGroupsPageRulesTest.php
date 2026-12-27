<?php
/**
 * The sync groups screen's rules, called directly.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use ReflectionProperty;
use RuntimeException;
use WaitCast\Access\Roles;
use WaitCast\Admin\Menu;
use WaitCast\Admin\SyncGroupsPage;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\SyncGroups;
use WP_UnitTestCase;

/**
 * What the sync groups screen (#846) does at its edges: the 403 a visitor
 * gets, the "no longer exists" notice only for a group that is gone, every
 * group and every active panel listed, the form shown again or empty, the
 * first refusal named, and a save that leaves other groups alone.
 *
 * @covers \WaitCast\Admin\SyncGroupsPage
 */
final class SyncGroupsPageRulesTest extends WP_UnitTestCase {

	private int $location;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SyncGroupsPage::NONCE );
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
		foreach ( array( 'errors', 'old' ) as $name ) {
			( new ReflectionProperty( SyncGroupsPage::class, $name ) )->setValue( null, array() );
		}
	}

	/**
	 * The errors the last form left.
	 *
	 * @return array<string, string>
	 */
	private static function errors(): array {
		return ( new ReflectionProperty( SyncGroupsPage::class, 'errors' ) )->getValue();
	}

	/**
	 * A paired device.
	 */
	private function pair( string $label, string $kind = Devices::KIND_PANEL, int $location = 0 ): int {
		$pairing = Pairing::create( $kind, $location > 0 ? $location : $this->location, $label, 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		return (int) $claim['device']['id'];
	}

	/**
	 * A group holding panels.
	 *
	 * @param list<int> $panels The panels.
	 */
	private function group( string $label, array $panels ): int {
		$id = (int) SyncGroups::insert(
			array(
				'label'       => $label,
				'location_id' => $this->location,
				'mode'        => SyncGroups::MODE_SYNC,
			)
		);
		foreach ( $panels as $panel ) {
			Devices::update( $panel, array( 'sync_group_id' => $id ) );
		}
		return $id;
	}

	/**
	 * The screen as a query renders it.
	 *
	 * @param array<string, string> $query The address's query.
	 */
	private function render( array $query = array() ): string {
		$_GET = $query + array(
			'page'    => Menu::SLUG,
			'section' => Menu::SYNC_GROUPS,
		);
		ob_start();
		SyncGroupsPage::render();
		return (string) ob_get_clean();
	}

	/**
	 * A save form, with fields changed.
	 *
	 * @param array<string, mixed> $fields Fields to change.
	 * @return array<string, mixed>
	 */
	private function savePost( array $fields = array() ): array {
		return $fields + array(
			'waitcast_action' => 'save',
			'group'           => '0',
			'label'           => 'Hall',
			'location'        => (string) $this->location,
			'mode'            => SyncGroups::MODE_SYNC,
			'panels'          => array(),
		);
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
		foreach ( array( 'process' => static fn() => SyncGroupsPage::process( array() ), 'render' => static fn() => SyncGroupsPage::render() ) as $what => $call ) {
			try {
				$call();
				self::fail( $what );
			} catch ( RuntimeException $refused ) {
				self::assertSame( '403', $refused->getMessage(), $what );
			}
		}
	}

	public function test_only_a_group_that_is_gone_is_said_to_be_gone(): void {
		$gone = 'This group no longer exists.';
		self::assertStringNotContainsString( $gone, $this->render() );
		self::assertStringNotContainsString( $gone, $this->render( array( 'group' => '0' ) ) );
		self::assertStringContainsString( $gone, $this->render( array( 'group' => '999999' ) ) );

		( new ReflectionProperty( SyncGroupsPage::class, 'errors' ) )->setValue( null, array( 'form' => 'fake-own-error' ) );
		$html = $this->render( array( 'group' => '999999' ) );
		self::assertStringContainsString( 'fake-own-error', $html );
		self::assertStringNotContainsString( $gone, $html );
	}

	public function test_every_group_and_every_active_panel_is_listed(): void {
		$first  = $this->group( 'First', array() );
		$second = $this->group( 'Second', array() );
		self::assertSame( array( $first, $second ), array_column( SyncGroupsPage::groups( array( $this->location => 'Reception' ) ), 'id' ) );
		self::assertSame( 'Reception', SyncGroupsPage::groups( array( $this->location => 'Reception' ) )[0]['location'] );

		$revoked = $this->pair( 'A revoked' );
		$this->pair( 'B issuer', Devices::KIND_ISSUER );
		$kept = $this->pair( 'C panel' );
		Pairing::revoke( $revoked, 1, time() );
		self::assertSame( array( $kept ), array_column( SyncGroupsPage::panels(), 'id' ) );
	}

	public function test_the_form_shown_again_keeps_what_was_typed(): void {
		$old = array(
			'waitcast_action' => 'save',
			'group'           => '5',
			'label'           => 'Typed',
			'location'        => '7',
			'mode'            => SyncGroups::MODE_SPREAD,
			'panels'          => array( '0', '3', '3' ),
		);
		self::assertSame(
			array(
				'id'       => 5,
				'label'    => 'Typed',
				'location' => 7,
				'mode'     => SyncGroups::MODE_SPREAD,
				'panels'   => array( 3 ),
			),
			SyncGroupsPage::values( null, $old, array() )
		);
	}

	public function test_a_group_shows_its_own_panels_and_a_new_one_starts_empty(): void {
		$mine  = $this->pair( 'Mine' );
		$other = $this->pair( 'Other' );
		$id    = $this->group( 'Hall', array( $mine ) );
		$this->group( 'Side', array( $other ) );
		self::assertSame( array( $mine ), SyncGroupsPage::values( SyncGroups::find( $id ), array(), array() )['panels'] );
		self::assertSame( 0, SyncGroupsPage::values( null, array(), array() )['location'] );
	}

	public function test_a_save_for_a_group_that_is_gone_tries_nothing_more(): void {
		self::assertNull(
			SyncGroupsPage::process(
				$this->savePost(
					array(
						'group' => '999999',
						'label' => '',
					)
				)
			)
		);
		self::assertSame( array( 'form' ), array_keys( self::errors() ) );
	}

	public function test_a_name_of_fifty_letters_is_taken(): void {
		self::assertNotNull( SyncGroupsPage::process( $this->savePost( array( 'label' => str_repeat( 'é', 50 ) ) ) ) );
	}

	public function test_the_first_refused_panel_is_the_one_named(): void {
		$annex   = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$away    = $this->pair( 'Away', Devices::KIND_PANEL, $annex );
		$taken   = $this->pair( 'Taken' );
		$another = $this->pair( 'Another' );
		$this->group( 'One', array( $taken ) );
		$this->group( 'Two', array( $another ) );

		SyncGroupsPage::process( $this->savePost( array( 'panels' => array( (string) $away, (string) $taken ) ) ) );
		self::assertSame( 'Choose only active panels of the group\'s location.', self::errors()['panels'] ?? null );

		self::reset();
		SyncGroupsPage::process( $this->savePost( array( 'panels' => array( (string) $taken, (string) $another ) ) ) );
		self::assertStringStartsWith( 'Taken is already in another group', self::errors()['panels'] ?? '' );
	}

	public function test_a_save_leaves_the_panels_of_other_groups_alone(): void {
		$kept  = $this->pair( 'Kept' );
		$moved = $this->pair( 'Moved' );
		$other = $this->group( 'Other', array( $kept ) );
		self::assertNotNull( SyncGroupsPage::process( $this->savePost( array( 'panels' => array( (string) $moved ) ) ) ) );
		self::assertSame( $other, (int) Devices::find( $kept )['sync_group_id'] );
	}
}
