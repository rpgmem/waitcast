<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Content\Schedule;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Model\SyncGroups;
use WaitCast\Panel\Board;
use WaitCast\Panel\Config;
use WaitCast\Panel\Signal;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_UnitTestCase;

/**
 * Sync groups on the server (#651): who is a member, what the members share
 * in their manifest, and the status their content rules read.
 *
 * @covers \WaitCast\Model\SyncGroups
 * @covers \WaitCast\Content\Schedule
 * @covers \WaitCast\Panel\Board
 * @covers \WaitCast\Model\Devices
 * @covers \WaitCast\Model\Locations
 * @covers \WaitCast\Panel\Signal
 */
final class SyncGroupsTest extends WP_UnitTestCase {

	use SiteClockAtNoon;

	private int $location;
	private int $first;
	private int $second;
	private int $group;
	private int $image;

	public function set_up(): void {
		parent::set_up();
		$this->clearSignals();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->first    = $this->pair( Devices::KIND_PANEL, $this->location );
		$this->second   = $this->pair( Devices::KIND_PANEL, $this->location );
		$this->group    = $this->group( $this->location, SyncGroups::MODE_SYNC );
		$this->join( $this->first, $this->group );
		$this->join( $this->second, $this->group );
		$this->image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
	}

	/**
	 * Empty the signal folder and what this request marked.
	 */
	private function clearSignals(): void {
		Signal::flush();
		$files = glob( Signal::path() . '/*' );
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			unlink( $file );
		}
	}

	/**
	 * Pair a device and return its id.
	 */
	private function pair( string $kind, int $location ): int {
		$pairing = Pairing::create( $kind, $location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		return (int) $claim['device']['id'];
	}

	/**
	 * Add a group.
	 */
	private function group( int $location, string $mode ): int {
		$id = SyncGroups::insert(
			array(
				'location_id' => $location,
				'label'       => 'Corridor',
				'mode'        => $mode,
			)
		);
		self::assertIsInt( $id );
		return $id;
	}

	/**
	 * Put a device in a group.
	 */
	private function join( int $device, ?int $group ): void {
		self::assertTrue( Devices::update( $device, array( 'sync_group_id' => $group ) ) );
	}

	/**
	 * A device's row.
	 *
	 * @return array<string, mixed>
	 */
	private function row( int $device ): array {
		return (array) Devices::find( $device );
	}

	/**
	 * Add an item.
	 *
	 * @param array<string, mixed> $data Columns.
	 */
	private function item( array $data ): int {
		$id = ContentItems::insert( array_merge( array( 'location_id' => $this->location ), $data ) );
		self::assertIsInt( $id, $id instanceof WP_Error ? $id->get_error_message() : '' );
		return $id;
	}

	/**
	 * Today on the site's clock.
	 */
	private function day(): string {
		return (string) wp_date( 'Y-m-d' );
	}

	public function test_a_member_knows_its_place_and_its_group_s_size(): void {
		$sync = SyncGroups::of( $this->row( $this->second ) );
		self::assertNotNull( $sync );
		self::assertSame( $this->group, $sync['group'] );
		self::assertSame( SyncGroups::MODE_SYNC, $sync['mode'] );
		self::assertSame( 1, $sync['index'], 'Members count by id.' );
		self::assertSame( 2, $sync['count'] );
		self::assertSame( array( $this->first, $this->second ), $sync['members'] );
		self::assertSame( 0, SyncGroups::of( $this->row( $this->first ) )['index'] ?? null );
	}

	public function test_only_active_panels_at_the_group_s_location_are_members(): void {
		$issuer  = $this->pair( Devices::KIND_ISSUER, $this->location );
		$revoked = $this->pair( Devices::KIND_PANEL, $this->location );
		$moved   = $this->pair( Devices::KIND_PANEL, $this->location );
		foreach ( array( $issuer, $revoked, $moved ) as $device ) {
			$this->join( $device, $this->group );
		}
		Devices::update( $revoked, array( 'revoked_at' => time() ) );
		Devices::update( $moved, array( 'location_id' => (int) Locations::insert( array( 'name' => 'Annex' ) ) ) );

		$ids = array_map( static fn( array $row ): int => (int) $row['id'], SyncGroups::members( (array) SyncGroups::find( $this->group ) ) );
		self::assertSame( array( $this->first, $this->second ), $ids );
		self::assertNull( SyncGroups::of( $this->row( $moved ) ), 'A panel moved away plays alone.' );
		self::assertNull( SyncGroups::of( $this->row( $issuer ) ), 'An issuer is never a member.' );
	}

	public function test_a_panel_alone_in_its_group_or_in_none_plays_alone(): void {
		$this->join( $this->second, null );
		self::assertNull( SyncGroups::of( $this->row( $this->first ) ), 'One member is no group.' );
		self::assertNull( SyncGroups::of( $this->row( $this->second ) ) );
		self::assertNull( SyncGroups::of( array( 'id' => $this->first, 'sync_group_id' => 999999 ) ), 'A group that is gone.' );
		self::assertSame( 'sync_group_id', $this->refused( Devices::update( $this->first, array( 'sync_group_id' => 999999 ) ) ), 'Only a group that exists.' );
		self::assertSame( 'mode', $this->refused( SyncGroups::insert( array( 'location_id' => $this->location, 'label' => 'Hall', 'mode' => 'shuffle' ) ) ) );
	}

	/**
	 * The code of a refusal.
	 */
	private function refused( mixed $result ): string {
		self::assertInstanceOf( WP_Error::class, $result );
		return (string) ( $result->get_error_data()['column'] ?? '' );
	}

	public function test_the_members_share_the_screen_items_every_one_of_them_plays(): void {
		$third  = $this->pair( Devices::KIND_PANEL, $this->location );
		$every  = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image, 'position' => 1 ) );
		$both   = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image, 'position' => 2, 'panels' => $this->first . ',' . $this->second . ',' . $third ) );
		$one    = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image, 'position' => 3, 'panels' => (string) $this->first ) );
		$ticker = $this->item( array( 'kind' => ContentItems::KIND_TICKER, 'post_count' => 3, 'panels' => (string) $this->first ) );

		$items = static fn( array $manifest ): array => array_column( $manifest['items'], 'id' );
		$first = Schedule::manifest( $this->row( $this->first ), $this->day() );
		self::assertSame( array( $every, $both ), $items( $first ), 'An item one member plays alone leaves the shared list.' );
		self::assertSame( $items( $first ), $items( Schedule::manifest( $this->row( $this->second ), $this->day() ) ) );
		$common = array_column( Schedule::common( ContentItems::forLocation( $this->location ), array( $this->first, $this->second ) ), 'id' );
		self::assertContains( $ticker, $common, 'A ticker stays its panel\'s own.' );
		self::assertNotContains( $one, $common );
		self::assertSame( array( 'group' => $this->group, 'mode' => SyncGroups::MODE_SYNC, 'index' => 0, 'count' => 2, 'sound' => true ), $first['sync'] );
		self::assertFalse( Schedule::manifest( $this->row( $this->second ), $this->day() )['sync']['sound'], 'In sync one member plays the sound.' );

		$this->join( $this->second, null );
		$alone = Schedule::manifest( $this->row( $this->first ), $this->day() );
		self::assertNull( $alone['sync'] );
		self::assertSame( array( $every, $both, $one ), $items( $alone ) );
		unset( $third );
	}

	public function test_spread_panels_each_play_their_sound(): void {
		SyncGroups::update( $this->group, array( 'mode' => SyncGroups::MODE_SPREAD ) );
		$sync = Schedule::manifest( $this->row( $this->second ), $this->day() )['sync'];
		self::assertSame( SyncGroups::MODE_SPREAD, $sync['mode'] );
		self::assertTrue( $sync['sound'] );
	}

	public function test_the_members_read_the_status_of_all_their_queues(): void {
		$main    = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$records = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Records' ) );
		foreach ( array( $main => 2, $records => 3 ) as $queue => $count ) {
			$service = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $queue, 'name' => 'Service ' . $queue ) );
			for ( $i = 0; $i < $count; $i++ ) {
				self::assertIsArray( TicketService::issue( $service, TicketService::TYPE_GENERAL, 'Person ' . $queue . ' ' . $i, TicketService::SOURCE_ISSUER ) );
			}
		}
		self::assertIsArray( Config::save( $this->first, array( 'queues' => array( $main ), 'dark_closed' => false ) ) );
		self::assertIsArray( Config::save( $this->second, array( 'queues' => array( $records ) ) ) );
		$day = (string) wp_date( 'Y-m-d' );

		$view = Board::view( $this->row( $this->second ), $day );
		self::assertSame( 3, $view['waiting']['total'], 'The panel\'s own count stays its queues\'.' );
		self::assertSame( 5, $view['sync']['waiting'], 'The group counts every member\'s queues.' );
		self::assertFalse( $view['sync']['dark'], 'The first member decides the dark screen.' );
		self::assertSame( $view['sync'], Board::groupStatus( $this->row( $this->first ), $day ) );
		self::assertSame( Board::hours( $this->location, time(), array( $main, $records ) )['phase'], $view['sync']['phase'] );

		$this->join( $this->first, null );
		self::assertNull( Board::view( $this->row( $this->second ), $day )['sync'] );
	}

	public function test_a_deleted_group_or_location_leaves_no_member_behind(): void {
		self::assertTrue( SyncGroups::delete( $this->group ) );
		self::assertNull( $this->row( $this->first )['sync_group_id'] );
		self::assertNull( $this->row( $this->second )['sync_group_id'] );

		$other = $this->group( $this->location, SyncGroups::MODE_SPREAD );
		Locations::delete( $this->location );
		self::assertNull( SyncGroups::find( $other ) );
	}

	public function test_joining_or_leaving_a_group_signals_the_members_content(): void {
		$this->clearSignals();
		$file = Signal::path() . '/' . Signal::name( $this->location, Signal::CONTENT ) . '.txt';
		Devices::update( $this->first, array( 'label' => 'Hall' ) );
		Signal::flush();
		self::assertFileDoesNotExist( $file, 'A label is not the content.' );

		$this->join( $this->first, null );
		Signal::flush();
		self::assertFileExists( $file );

		$this->clearSignals();
		SyncGroups::update( $this->group, array( 'mode' => SyncGroups::MODE_SPREAD ) );
		Signal::flush();
		self::assertFileExists( $file, 'A group\'s mode is every member\'s content.' );

		$annex = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$this->clearSignals();
		Devices::update( $this->second, array( 'location_id' => $annex ) );
		Signal::flush();
		self::assertFileExists( $file, 'The members it left play without it.' );
		self::assertFileExists( Signal::path() . '/' . Signal::name( $annex, Signal::CONTENT ) . '.txt', 'It plays alone where it went.' );
	}
}
