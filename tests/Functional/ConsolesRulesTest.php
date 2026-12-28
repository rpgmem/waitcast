<?php
/**
 * The consoles list at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\Consoles;
use WaitCast\Admin\DevicesPage;
use WaitCast\Console\Shift;
use WaitCast\Database\Schema;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WP_UnitTestCase;

/**
 * What the consoles list (#927) answers at its edges: a location filter
 * keeps that location's desks, and only those; each location lists only
 * its own desks; a paused row names its operator, the pause's start and
 * reason, and carries only the stamp of the desk's holder; a console heard
 * from exactly at the limit is online; and releasing reads the desk and
 * the filter only from the post.
 *
 * @covers \WaitCast\Admin\Consoles
 */
final class ConsolesRulesTest extends WP_UnitTestCase {

	private int $reception;
	private int $annex;
	private int $desk;
	private int $side;
	private int $ana;
	private int $bia;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->reception = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->annex     = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$this->desk      = (int) Desks::insert(
			array(
				'location_id' => $this->reception,
				'label'       => 'Desk 1',
			)
		);
		$this->side      = (int) Desks::insert(
			array(
				'location_id' => $this->annex,
				'label'       => 'Desk 9',
			)
		);
		$this->ana       = self::factory()->user->create(
			array(
				'role'         => Roles::OPERATOR,
				'display_name' => 'Ana Operator',
			)
		);
		$this->bia       = self::factory()->user->create(
			array(
				'role'         => Roles::OPERATOR,
				'display_name' => 'Bia Operator',
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
	}

	/**
	 * Ana holds Desk 1 and Bia holds Desk 9.
	 */
	private function both(): void {
		self::assertIsArray( Shift::choose( $this->ana, $this->desk, time() ) );
		self::assertIsArray( Shift::choose( $this->bia, $this->side, time() ) );
	}

	/**
	 * Set columns of a desk's row directly.
	 *
	 * @param int                  $desk   Desk id.
	 * @param array<string, mixed> $values Column => value.
	 */
	private function desk( int $desk, array $values ): void {
		global $wpdb;
		$wpdb->update( Schema::table( Schema::DESKS ), $values, array( 'id' => $desk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- a fixture.
		wp_cache_flush();
	}

	public function test_a_filter_keeps_that_locations_desks_and_only_those(): void {
		$this->both();
		$names = DevicesPage::locationNames();
		self::assertSame( array( 'Desk 9', 'Desk 1' ), array_column( Consoles::rows( 0, $names, time() ), 'desk' ) );
		self::assertSame( array( 'Annex', 'Reception' ), array_column( Consoles::rows( 0, $names, time() ), 'location' ) );
		self::assertSame( array( 'Desk 1' ), array_column( Consoles::rows( $this->reception, $names, time() ), 'desk' ) );
		self::assertSame( array( 'Desk 9' ), array_column( Consoles::rows( $this->annex, $names, time() ), 'desk' ) );
	}

	/**
	 * Noon today on the site's clock (#993): a desk taken two minutes
	 * earlier stays on the same day, which `time()` just after midnight
	 * does not.
	 */
	private function noon(): int {
		return ( new \DateTimeImmutable( 'today 12:00', wp_timezone() ) )->getTimestamp();
	}

	public function test_a_paused_row_names_its_operator_start_and_reason(): void {
		$now = $this->noon();
		self::assertIsArray( Shift::choose( $this->ana, $this->desk, $now - 120 ) );
		self::assertIsArray( Shift::pause( $this->ana, $now - 60, 'break' ) );
		$row = Consoles::rows( 0, DevicesPage::locationNames(), $now )[0];
		self::assertSame( Consoles::PAUSED, $row['state'] );
		self::assertSame( 'Ana Operator', $row['operator'] );
		self::assertSame( $now - 60, $row['since'] );
		self::assertIsString( $row['reason'] );
		self::assertNotSame( '', $row['reason'] );
	}

	public function test_a_held_row_counts_from_when_the_desk_was_taken(): void {
		$now = $this->noon();
		self::assertIsArray( Shift::choose( $this->ana, $this->desk, $now - 120 ) );
		self::assertSame( $now - 120, Consoles::rows( 0, DevicesPage::locationNames(), $now )[0]['since'] );
	}

	public function test_a_paused_row_carries_only_the_stamp_of_the_desks_holder(): void {
		$now = time();
		self::assertIsArray( Shift::choose( $this->ana, $this->desk, $now ) );
		self::assertIsArray( Shift::pause( $this->ana, $now, 'break' ) );
		self::assertNotNull( Consoles::rows( 0, DevicesPage::locationNames(), $now )[0]['seen_at'] );
		$this->desk( $this->desk, array( 'opened_by' => $this->bia ) );
		$row = Consoles::rows( 0, DevicesPage::locationNames(), $now )[0];
		self::assertNull( $row['seen_at'] );
		self::assertFalse( $row['online'] );
	}

	public function test_a_console_heard_from_at_the_limit_is_online(): void {
		$now = time();
		self::assertIsArray( Shift::choose( $this->ana, $this->desk, $now ) );
		$this->desk( $this->desk, array( 'seen_at' => $now - Desks::ONLINE_WITHIN ) );
		self::assertTrue( Consoles::rows( 0, DevicesPage::locationNames(), $now )[0]['online'] );
		$this->desk( $this->desk, array( 'seen_at' => $now - Desks::ONLINE_WITHIN - 1 ) );
		self::assertFalse( Consoles::rows( 0, DevicesPage::locationNames(), $now )[0]['online'] );
	}

	public function test_releasing_reads_the_desk_and_the_filter_only_from_the_post(): void {
		global $wpdb;
		$table = Schema::table( Schema::DESKS );
		$wpdb->delete( $table, array( 'id' => 1 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- a fixture.
		$wpdb->update( $table, array( 'id' => 1 ), array( 'id' => $this->desk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- a fixture.
		wp_cache_flush();
		self::assertIsArray( Shift::choose( $this->ana, 1, time() ) );

		$errors = array();
		self::assertNull( Consoles::release( array(), $errors ) );
		self::assertSame( array( 'form' => 'Nobody holds this desk now.' ), $errors );

		$errors = array();
		$url    = Consoles::release( array( 'desk' => '1' ), $errors );
		self::assertIsString( $url );
		self::assertSame( array(), $errors );
		self::assertStringNotContainsString( 'location=', $url );
	}
}
