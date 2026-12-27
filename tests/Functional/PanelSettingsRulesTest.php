<?php
/**
 * A panel's settings form, called directly.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\PanelSettings;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Panel\Config;
use WP_Error;
use WP_UnitTestCase;

/**
 * What a panel's settings (#842) rely on at their edges: a move to a place
 * that does not exist, a copy to the id 0, the order of the other panels,
 * a summary of nothing, the posted queues, the form shown again after a
 * refusal, the layouts' names, a location's own queues and every reason.
 *
 * @covers \WaitCast\Admin\PanelSettings
 */
final class PanelSettingsRulesTest extends WP_UnitTestCase {

	private int $location;

	private int $panel;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->panel    = $this->device( $this->location, 'Hall' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
	}

	/**
	 * A paired panel.
	 */
	private function device( int $location, string $label ): int {
		$pairing = Pairing::create( Devices::KIND_PANEL, $location, $label, 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', time() );
		self::assertIsArray( $claim );
		return (int) $claim['device']['id'];
	}

	/**
	 * The panel's stored row.
	 *
	 * @return array<string, mixed>
	 */
	private function row( int $id ): array {
		return (array) Devices::find( $id );
	}

	public function test_a_move_to_a_place_that_does_not_exist_saves_nothing(): void {
		$before = Config::of( $this->row( $this->panel ) );
		$errors = array();
		self::assertNull(
			PanelSettings::process(
				array(
					'device'   => (string) $this->panel,
					'location' => '999999',
					'layout'   => 'b' === $before['layout'] ? 'c' : 'b',
				),
				$errors
			)
		);
		self::assertSame( array( 'location' ), array_keys( $errors ) );
		self::assertSame( $before, Config::of( $this->row( $this->panel ) ) );
	}

	public function test_a_copy_skips_the_id_0(): void {
		$other  = $this->device( $this->location, 'Side' );
		$errors = array();
		$url    = (string) PanelSettings::copy(
			array(
				'device'  => (string) $this->panel,
				'targets' => array( '0', (string) $other ),
			),
			$errors
		);
		self::assertStringContainsString( 'copied=' . $other, $url );
		self::assertStringContainsString( 'refused&', $url . '&', 'Nothing refused: 0 is no panel.' );
	}

	public function test_the_other_panels_come_from_the_same_place_first_then_by_place_without_case(): void {
		$zulu  = (int) Locations::insert( array( 'name' => 'Zulu' ) );
		$alpha = (int) Locations::insert( array( 'name' => 'alpha' ) );
		$beta  = (int) Locations::insert( array( 'name' => 'Beta' ) );
		// Listed by label, so the places arrive as Zulu, Beta, alpha.
		$this->device( $zulu, 'A' );
		$this->device( $beta, 'B' );
		$this->device( $alpha, 'Y' );
		$this->device( $this->location, 'Here' );

		$groups = PanelSettings::others( $this->row( $this->panel ), DevicesPage::locationNames() );
		self::assertSame( array( 'Reception', 'alpha', 'Beta', 'Zulu' ), array_column( $groups, 'location' ) );
		self::assertSame( array( true, false, false, false ), array_column( $groups, 'same' ) );
		self::assertSame( array( 0, 1, 2, 3 ), array_keys( $groups ) );
	}

	public function test_the_other_places_read_without_case_whichever_arrives_first(): void {
		$alpha = (int) Locations::insert( array( 'name' => 'alpha' ) );
		$zulu  = (int) Locations::insert( array( 'name' => 'Zulu' ) );
		$this->device( $alpha, 'A' );
		$this->device( $zulu, 'B' );
		self::assertSame( array( 'alpha', 'Zulu' ), array_column( PanelSettings::others( $this->row( $this->panel ), DevicesPage::locationNames() ), 'location' ) );
	}

	public function test_a_summary_of_nothing_is_empty(): void {
		self::assertSame( '', PanelSettings::summary( '', '' ) );
	}

	public function test_the_posted_queues_are_trimmed_listed_and_a_single_value_reads_as_none(): void {
		self::assertSame( array( '3', '4' ), PanelSettings::input( array( 'queues' => array( 'x' => ' 3 ', 'y' => '4' ) ) )['queues'] );
		self::assertSame( array( '' ), PanelSettings::input( array( 'queues' => '3' ) )['queues'] );
	}

	public function test_the_form_shown_again_is_the_posted_one_only_for_this_panel(): void {
		$device = $this->row( $this->panel );
		$stored = PanelSettings::values( $device, array() );
		$old    = array(
			'waitcast_action' => 'save_panel',
			'device'          => (string) $this->panel,
			'layout'          => 'b' === $stored['layout'] ? 'c' : 'b',
			'queues'          => array( '5' ),
		);

		$shown = PanelSettings::values( $device, $old );
		self::assertSame( $old['layout'], $shown['layout'] );
		self::assertSame( array( 5 ), $shown['queues'] );
		foreach ( PanelSettings::SWITCHES as $key ) {
			self::assertFalse( $shown[ $key ], $key . ': a switch not posted is off.' );
		}

		self::assertSame( $stored, PanelSettings::values( $device, array( 'waitcast_action' => 'save_issuer' ) + $old ), 'Another form.' );
		self::assertSame( $stored, PanelSettings::values( $device, array( 'device' => '999999' ) + $old ), 'Another panel.' );
	}

	public function test_the_layouts_keep_their_names(): void {
		$layouts = PanelSettings::layouts();
		self::assertSame( 'A: the tickets in a strip beside the content', $layouts['a'] );
		self::assertSame( 'D: content only, no tickets', $layouts['d'] );
	}

	public function test_a_location_offers_its_own_queues_only(): void {
		$other = (int) Locations::insert( array( 'name' => 'Other' ) );
		$mine  = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Mine',
			)
		);
		Queues::insert(
			array(
				'location_id' => $other,
				'name'        => 'Theirs',
			)
		);
		self::assertSame( array( $mine => 'Mine' ), PanelSettings::queues( $this->location ) );
	}

	public function test_every_field_has_its_reason(): void {
		$error  = new WP_Error( 'waitcast_invalid', 'fake-raw' );
		$colour = 'Use a colour in the #rrggbb form.';
		$reasons = array(
			'accent'      => $colour,
			'background'  => $colour,
			'next_count'  => sprintf( 'Use a whole number from 0 to %d.', Config::NEXT_MAX ),
			'repeat'      => sprintf( 'Use a whole number from 0 to %d.', Config::REPEAT_MAX ),
			'highlight'   => sprintf( 'Use a whole number of seconds from %1$d to %2$d.', Config::HIGHLIGHT_MIN, Config::HIGHLIGHT_MAX ),
			'wake_idle'   => sprintf( 'Use whole minutes from %1$d to %2$d, in steps of %3$d.', Config::WAKE_IDLE_MIN, Config::WAKE_IDLE_MAX, Config::WAKE_IDLE_STEP ),
			'idle_title'  => sprintf( 'Use at most %d characters.', Config::TEXTS['idle_title'] ),
			'idle_text'   => sprintf( 'Use at most %d characters.', Config::TEXTS['idle_text'] ),
			'queues'      => 'Tick only queues of this panel\'s location.',
			'unknown'     => 'fake-raw',
		);
		foreach ( array( 'layout', 'theme', 'orientation', 'names', 'logo', 'clock', 'weather', 'track_title', 'track_artist', 'track_album', 'now_playing', 'dots_media', 'dots_posts', 'dark_closed', 'priority_badge', 'show_service', 'show_place', 'wake', 'wake_first' ) as $key ) {
			$reasons[ $key ] = 'Choose one of the options.';
		}
		foreach ( $reasons as $key => $reason ) {
			self::assertSame( $reason, PanelSettings::reason( $key, $error ), $key );
		}
		self::assertSame( 'fake-contrast', PanelSettings::reason( 'accent', new WP_Error( 'waitcast_contrast', 'fake-contrast' ) ) );
	}
}
