<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\ContentPage;
use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\Menu;
use WaitCast\Admin\SyncGroupsPage;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\SyncGroups;
use WP_UnitTestCase;

/**
 * Devices → Sync groups (#651): create, edit and delete a group with its
 * panels, who reaches it, a panel's place on the Devices list and the groups
 * the Content screen warns about.
 *
 * @covers \WaitCast\Admin\SyncGroupsPage
 * @covers \WaitCast\Admin\ContentPage
 */
final class SyncGroupsPageTest extends WP_UnitTestCase {

	private int $location;

	private int $left;

	private int $right;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->left     = $this->pair( Devices::KIND_PANEL, 'Left', $this->location );
		$this->right    = $this->pair( Devices::KIND_PANEL, 'Right', $this->location );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SyncGroupsPage::NONCE );
		$this->resetState();
	}

	public function tear_down(): void {
		$_GET     = array();
		$_REQUEST = array();
		$this->resetState();
		parent::tear_down();
	}

	/**
	 * The page keeps a refused form for the render of the same request; no
	 * test should see another's.
	 */
	private function resetState(): void {
		foreach ( array( 'errors', 'old' ) as $name ) {
			$property = new \ReflectionProperty( SyncGroupsPage::class, $name );
			$property->setValue( null, array() );
		}
	}

	/**
	 * Pair a device and return its id.
	 */
	private function pair( string $kind, string $label, int $location ): int {
		$pairing = Pairing::create( $kind, $location, $label, 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		return (int) $claim['device']['id'];
	}

	/**
	 * Print the tab for a query.
	 *
	 * @param array<string, string> $query The GET arguments.
	 */
	private function render( array $query = array() ): string {
		$_GET = $query + array( 'page' => Menu::SLUG, 'section' => Menu::SYNC_GROUPS );
		ob_start();
		SyncGroupsPage::render();
		return (string) ob_get_clean();
	}

	/**
	 * A post that saves a group.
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
			'panels'          => array( (string) $this->right, (string) $this->left ),
		);
	}

	/**
	 * A panel's group.
	 */
	private function groupOf( int $device ): ?int {
		$row = Devices::find( $device );
		self::assertNotNull( $row );
		return null === $row['sync_group_id'] ? null : (int) $row['sync_group_id'];
	}

	/**
	 * The only group's id.
	 */
	private function only(): int {
		$groups = SyncGroups::where();
		self::assertCount( 1, $groups );
		return (int) $groups[0]['id'];
	}

	public function test_the_tab_sits_under_devices_and_only_a_manager_of_devices_reaches_it(): void {
		self::assertSame( Menu::DEVICES, Menu::sections()[ Menu::SYNC_GROUPS ]['under'] );
		self::assertArrayHasKey( Menu::SYNC_GROUPS, Menu::tabs( Menu::DEVICES ) );
		foreach ( array( 'subscriber', Roles::OPERATOR ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			try {
				SyncGroupsPage::process( $this->savePost() );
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
		self::assertSame( array(), SyncGroups::where() );
	}

	public function test_a_form_without_its_nonce_writes_nothing(): void {
		$_REQUEST = array();
		try {
			SyncGroupsPage::process( $this->savePost() );
			self::fail( 'process ran without a nonce' );
		} catch ( \WPDieException $e ) {
			self::assertStringContainsString( 'link', $e->getMessage() );
		}
		self::assertSame( array(), SyncGroups::where() );
		self::assertNull( $this->groupOf( $this->left ) );
	}

	public function test_saving_a_group_puts_its_panels_in_it_and_lists_them_in_paired_order(): void {
		$redirect = SyncGroupsPage::process( $this->savePost() );
		self::assertSame( SyncGroupsPage::url( array( 'done' => 'saved' ) ), $redirect );
		$id = $this->only();
		self::assertSame( $id, $this->groupOf( $this->left ) );
		self::assertSame( $id, $this->groupOf( $this->right ) );

		$html = $this->render( array( 'done' => 'saved' ) );
		self::assertStringContainsString( 'The group was saved.', $html );
		self::assertMatchesRegularExpression( '#<ol class="wc-sync-members">\s*<li>\s*Left\s*<small>\(sound\)</small>\s*</li>\s*<li>\s*Right\s*</li>#', $html, 'The first paired plays the sound.' );
		self::assertStringContainsString( '>Same item<', $html );
		self::assertStringNotContainsString( 'does not sync', $html );

		SyncGroupsPage::process(
			$this->savePost(
				array(
					'group' => (string) $id,
					'mode'  => SyncGroups::MODE_SPREAD,
				)
			)
		);
		$html = $this->render();
		self::assertStringContainsString( '>Spread<', $html );
		self::assertStringNotContainsString( '(sound)', $html, 'In spread every panel plays its own sound.' );
	}

	public function test_editing_moves_panels_out_and_spread_names_no_sound(): void {
		SyncGroupsPage::process( $this->savePost() );
		$id = $this->only();

		$redirect = SyncGroupsPage::process(
			$this->savePost(
				array(
					'group'  => (string) $id,
					'label'  => 'Hall two',
					'mode'   => SyncGroups::MODE_SPREAD,
					'panels' => array( (string) $this->left ),
				)
			)
		);
		self::assertNotNull( $redirect );
		self::assertSame( $id, $this->only(), 'An edit keeps the group.' );
		self::assertSame( $id, $this->groupOf( $this->left ) );
		self::assertNull( $this->groupOf( $this->right ), 'A panel left out leaves the group.' );
		$group = SyncGroups::find( $id );
		self::assertNotNull( $group );
		self::assertSame( 'Hall two', $group['label'] );
		self::assertSame( SyncGroups::MODE_SPREAD, $group['mode'] );

		$html = $this->render();
		self::assertStringNotContainsString( '(sound)', $html );
		self::assertStringContainsString( 'With fewer than two panels the group does not sync', $html );
	}

	public function test_the_edit_form_shows_the_group_and_disables_a_panel_of_another_group(): void {
		SyncGroupsPage::process( $this->savePost( array( 'panels' => array( (string) $this->left ) ) ) );
		$id    = $this->only();
		$third = $this->pair( Devices::KIND_PANEL, 'Third', $this->location );

		$html = $this->render();
		self::assertStringContainsString( 'New group', $html );
		self::assertMatchesRegularExpression( '#value="' . $this->left . '"\s+disabled#', $html, 'A panel in a group is not offered to a new one.' );
		self::assertStringContainsString( '— in group Hall', $html );

		$html = $this->render( array( 'group' => (string) $id ) );
		self::assertStringContainsString( 'Edit group', $html );
		self::assertMatchesRegularExpression( '#value="' . $this->left . '"\s+checked=\'checked\'\s*>#', $html, 'Its own panel is ticked and free.' );
		self::assertMatchesRegularExpression( '#value="' . $third . '"\s*>#', $html );

		Pairing::revoke( $third, 1, time() );
		self::assertStringNotContainsString( 'value="' . $third . '"', $this->render(), 'A revoked panel is not offered.' );

		$html = $this->render( array( 'group' => '999' ) );
		self::assertStringContainsString( 'This group no longer exists.', $html );
	}

	public function test_a_refused_form_names_each_field_keeps_what_was_typed_and_writes_nothing(): void {
		self::assertNull(
			SyncGroupsPage::process(
				$this->savePost(
					array(
						'label'    => '  ',
						'location' => '999',
						'mode'     => 'shuffle',
					)
				)
			)
		);
		$html = $this->render();
		self::assertStringContainsString( 'Give it a name, up to 50 characters.', $html );
		self::assertStringContainsString( 'Choose one of the locations.', $html );
		self::assertStringContainsString( 'Choose how the panels play.', $html );
		self::assertSame( array(), SyncGroups::where() );
		self::assertNull( $this->groupOf( $this->left ) );

		$this->resetState();
		self::assertNull( SyncGroupsPage::process( $this->savePost( array( 'label' => str_repeat( 'a', 51 ) ) ) ) );
		self::assertStringContainsString( 'Give it a name, up to 50 characters.', $this->render() );
	}

	public function test_a_panel_of_another_location_another_group_or_another_kind_is_refused(): void {
		$annex  = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$far    = $this->pair( Devices::KIND_PANEL, 'Far', $annex );
		$issuer = $this->pair( Devices::KIND_ISSUER, 'Totem', $this->location );
		foreach ( array( $far, $issuer, 999 ) as $panel ) {
			$this->resetState();
			self::assertNull( SyncGroupsPage::process( $this->savePost( array( 'panels' => array( (string) $this->left, (string) $panel ) ) ) ) );
			self::assertSame( 'Choose only active panels of the group\'s location.', ( new \ReflectionProperty( SyncGroupsPage::class, 'errors' ) )->getValue()['panels'] ?? '' );
		}
		self::assertSame( array(), SyncGroups::where() );
		self::assertNull( $this->groupOf( $this->left ), 'Nothing is written until the whole form is valid.' );

		Pairing::revoke( $this->right, 1, time() );
		self::assertNull( SyncGroupsPage::process( $this->savePost() ), 'A revoked panel is refused.' );

		$this->resetState();
		SyncGroupsPage::process( $this->savePost( array( 'panels' => array( (string) $this->left ) ) ) );
		$this->resetState();
		self::assertNull( SyncGroupsPage::process( $this->savePost( array( 'label' => 'Second', 'panels' => array( (string) $this->left ) ) ) ) );
		self::assertSame( 'Left is already in another group: a panel is in one group only.', ( new \ReflectionProperty( SyncGroupsPage::class, 'errors' ) )->getValue()['panels'] ?? '' );
		self::assertCount( 1, SyncGroups::where() );
	}

	public function test_an_unknown_group_is_refused_on_save_and_on_delete(): void {
		self::assertNull( SyncGroupsPage::process( $this->savePost( array( 'group' => '999' ) ) ) );
		self::assertStringContainsString( 'This group no longer exists.', $this->render() );
		$this->resetState();
		self::assertNull(
			SyncGroupsPage::process(
				array(
					'waitcast_action' => 'delete',
					'group'           => '999',
				)
			)
		);
		self::assertSame( array(), SyncGroups::where() );
		$html = $this->render();
		self::assertStringContainsString( 'New group', $html, 'A refused delete leaves the form a new group.' );
		self::assertStringNotContainsString( 'Edit group', $html );
		self::assertNull( SyncGroupsPage::process( array( 'waitcast_action' => 'nothing' ) ), 'An unknown action does nothing.' );
	}

	public function test_deleting_a_group_lets_its_panels_play_alone(): void {
		SyncGroupsPage::process( $this->savePost() );
		$id       = $this->only();
		$redirect = SyncGroupsPage::process(
			array(
				'waitcast_action' => 'delete',
				'group'           => (string) $id,
			)
		);
		self::assertSame( SyncGroupsPage::url( array( 'done' => 'deleted' ) ), $redirect );
		self::assertSame( array(), SyncGroups::where() );
		self::assertNull( $this->groupOf( $this->left ) );
		self::assertNull( $this->groupOf( $this->right ) );
		$html = $this->render( array( 'done' => 'deleted' ) );
		self::assertStringContainsString( 'The group was deleted.', $html );
		self::assertStringContainsString( 'No sync group yet.', $html );
	}

	public function test_a_refused_save_keeps_the_ticked_panels_and_a_new_group_starts_at_the_first_location(): void {
		$values = SyncGroupsPage::values( null, array(), array( 7 => 'A', 9 => 'B' ) );
		self::assertSame( 7, $values['location'] );
		self::assertSame( SyncGroups::MODE_SYNC, $values['mode'] );

		$values = SyncGroupsPage::values( null, $this->savePost( array( 'panels' => array( '5', '5', 'x', '0' ) ) ), array() );
		self::assertSame( array( 5 ), $values['panels'], 'Each panel once, and only ids.' );
		self::assertSame( array(), SyncGroupsPage::values( null, $this->savePost( array( 'panels' => 'all' ) ), array() )['panels'] );
	}

	public function test_the_devices_list_says_where_a_panel_sits_in_its_group(): void {
		SyncGroupsPage::process( $this->savePost() );
		$rows = DevicesPage::devices( 0, DevicesPage::locationNames(), time() );
		$by   = array_column( $rows, 'group', 'label' );
		self::assertSame( 'Group Hall · panel 1 of 2', $by['Left'] );
		self::assertSame( 'Group Hall · panel 2 of 2', $by['Right'] );
		$_GET = array(
			'page'    => Menu::SLUG,
			'section' => Menu::DEVICES,
		);
		ob_start();
		DevicesPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'class="wc-sync-pill" href="' . esc_url( Menu::url( Menu::SYNC_GROUPS ) ) . '">Group Hall · panel 1 of 2</a>', $html );

		$annex = (int) Locations::insert( array( 'name' => 'Annex' ) );
		Devices::update( $this->right, array( 'location_id' => $annex ) );
		self::assertSame( '', SyncGroupsPage::place( (array) Devices::find( $this->right ) ), 'A panel moved away is no member.' );
		self::assertSame( 'Group Hall · panel 1 of 1', SyncGroupsPage::place( (array) Devices::find( $this->left ) ) );
		self::assertSame( '', SyncGroupsPage::place( array( 'id' => 1 ) ) );
	}

	public function test_the_content_screen_knows_the_groups_that_play_together(): void {
		self::assertSame( array(), ContentPage::groups( $this->location ) );
		SyncGroupsPage::process( $this->savePost( array( 'panels' => array( (string) $this->left ) ) ) );
		self::assertSame( array(), ContentPage::groups( $this->location ), 'A group of one plays alone.' );
		$this->resetState();
		SyncGroupsPage::process( $this->savePost( array( 'group' => (string) $this->only() ) ) );
		self::assertSame(
			array(
				array(
					'label'   => 'Hall',
					'members' => array( $this->left, $this->right ),
				),
			),
			ContentPage::groups( $this->location )
		);
		$data = ContentPage::data();
		self::assertSame( ContentPage::groups( $this->location ), $data['locations'][0]['groups'] );
	}
}
