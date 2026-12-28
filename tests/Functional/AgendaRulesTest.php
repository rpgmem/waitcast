<?php
/**
 * The agenda at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Content\Agenda;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Locations;
use WP_UnitTestCase;

/**
 * What the agenda (#904) answers at its edges: a contract version that is
 * not a whole number is no version, a row without an id or a parent reads
 * as 0, the option that marks a change is never autoloaded, an agenda never
 * asks its panel to reload, and its cache knows the calendars it reads.
 *
 * @covers \WaitCast\Content\Agenda
 */
final class AgendaRulesTest extends WP_UnitTestCase {

	private const MONDAY = '2026-12-07';

	private int $reads = 0;

	public function set_up(): void {
		parent::set_up();
		delete_option( Agenda::CHANGED );
		$this->reads = 0;
		add_filter(
			'ffc_audience_catalogue',
			static fn(): array => array(
				'schedules' => array(
					array(
						'id'     => 3,
						'name'   => 'Auditorium',
						'spaces' => array( array( 'name' => 'Hall' ) ),
					),
				),
				'audiences' => array( array( 'id' => 7, 'name' => 'Teachers' ) ),
			)
		);
		add_filter(
			'ffc_audience_events',
			function (): array {
				++$this->reads;
				return array(
					array(
						'id'        => 11,
						'title'     => 'Meeting',
						'all_day'   => false,
						'days'      => array( self::MONDAY ),
						'times'     => array( self::MONDAY => array( 'start' => '09:00', 'end' => '10:00' ) ),
						'space'     => array( 'id' => 31, 'name' => 'Hall' ),
						'audiences' => array(),
					),
				);
			}
		);
	}

	public function test_a_version_that_is_not_a_whole_number_is_none(): void {
		$float = static fn(): float => 1.0;
		add_filter( 'ffc_audience_api', $float );
		self::assertFalse( Agenda::available() );
		remove_filter( 'ffc_audience_api', $float );

		add_filter( 'ffc_audience_api', static fn(): string => '1' );
		self::assertTrue( Agenda::available() );
	}

	public function test_a_row_without_an_id_or_a_parent_reads_as_zero(): void {
		add_filter( 'ffc_audience_api', static fn(): int => 1 );
		$catalogue = Agenda::catalogue();
		self::assertSame( 0, $catalogue['schedules'][0]['spaces'][0]['id'] );
		self::assertSame( 0, $catalogue['audiences'][0]['parent_id'] );
	}

	public function test_a_change_stays_out_of_autoload(): void {
		global $wpdb;
		update_option( Agenda::CHANGED, 1.0, true );
		Agenda::changed();
		self::assertContains( $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Agenda::CHANGED ) ), array( 'no', 'off' ) );
	}

	public function test_an_agenda_never_reloads_and_its_cache_knows_its_calendars(): void {
		add_filter( 'ffc_audience_api', static fn(): int => 1 );
		$id = ContentItems::insert(
			array(
				'location_id'      => (int) Locations::insert( array( 'name' => 'Reception' ) ),
				'kind'             => ContentItems::KIND_AGENDA,
				'caption_title'    => 'This week',
				'agenda_schedules' => '3',
				'agenda_days'      => 1,
				'agenda_count'     => 5,
			)
		);
		self::assertIsInt( $id );
		$entry = Agenda::entry( (array) ContentItems::find( $id ), self::MONDAY, array() );
		self::assertIsArray( $entry );
		self::assertSame( 0, $entry['reload'] );
		self::assertSame( 1, $this->reads );

		self::assertTrue( ContentItems::update( $id, array( 'agenda_schedules' => '4' ) ) );
		Agenda::entry( (array) ContentItems::find( $id ), self::MONDAY, array() );
		self::assertSame( 2, $this->reads, 'Other calendars are read, not the ones kept.' );
	}
}
