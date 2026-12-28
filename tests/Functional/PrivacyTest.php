<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Privacy\Encryption;
use WaitCast\Privacy\TicketPersonalData;
use WaitCast\Privacy\Policy;
use WaitCast\Queue\DailyJob;
use WaitCast\Queue\TicketSearch;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_UnitTestCase;

/**
 * The privacy policy text and the personal data exporter and eraser (#104).
 *
 * @covers \WaitCast\Privacy\Policy
 * @covers \WaitCast\Privacy\TicketPersonalData
 * @covers \WaitCast\Queue\Tickets
 * @covers \WaitCast\Queue\TicketSearch
 */
final class PrivacyTest extends WP_UnitTestCase {

	/**
	 * Monday 2026-12-07, 10:00 UTC, the site's timezone in the tests.
	 */
	private const NOW = 1796637600;

	private int $service;
	private int $user;
	private string $email = 'fake-visitor@example.org';

	public function set_up(): void {
		parent::set_up();
		$location      = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$queue         = (int) Queues::insert( array( 'location_id' => $location, 'name' => 'Main' ) );
		$this->service = (int) Services::insert( array( 'location_id' => $location, 'queue_id' => $queue, 'name' => 'Enrolment' ) );
		$this->user    = self::factory()->user->create( array( 'user_email' => $this->email ) );
	}

	/**
	 * Issue a ticket, tied to an account or not.
	 *
	 * @param string $name The name.
	 * @param int    $user The account, 0 for a walk-in.
	 * @param string $type The kind.
	 * @return array<string, mixed>
	 */
	private function issued( string $name, int $user, string $type = TicketService::TYPE_GENERAL ): array {
		$extra  = $user > 0 ? array( 'user_id' => $user ) : array();
		$result = TicketService::issue( $this->service, $type, $name, TicketService::SOURCE_BOOKING, $extra, self::NOW );
		self::assertIsArray( $result, $result instanceof WP_Error ? $result->get_error_message() : '' );
		return $result['ticket'];
	}

	/**
	 * The export's values of one item, by label.
	 *
	 * @param array{data: list<array{name: string, value: string}>} $item The item.
	 * @return array<string, string>
	 */
	private static function values( array $item ): array {
		return array_column( $item['data'], 'value', 'name' );
	}

	public function test_the_policy_text_names_what_is_kept_and_for_how_long(): void {
		$text = Policy::text();

		self::assertStringContainsString( 'privacy-policy-tutorial', $text );
		self::assertStringContainsString( (string) DailyJob::RETENTION_DAYS . ' days', $text );
		self::assertStringContainsString( 'encrypted', $text );
		self::assertStringContainsString( 'priority', $text );
		self::assertStringNotContainsString( '<script', $text );
	}

	public function test_the_policy_is_suggested_on_admin_init(): void {
		Policy::register();

		self::assertSame( 10, has_action( 'admin_init', array( Policy::class, 'add' ) ) );
	}

	public function test_the_policy_reaches_the_policy_guide(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		set_current_screen( 'dashboard' );
		$GLOBALS['wp_actions']['admin_init'] = 1;
		$content                             = new \ReflectionProperty( \WP_Privacy_Policy_Content::class, 'policy_content' );
		$content->setValue( null, array() );

		Policy::add();

		$added = $content->getValue();
		$content->setValue( null, array() );
		set_current_screen( 'front' );
		self::assertSame(
			array(
				array(
					'plugin_name' => 'WaitCast',
					'policy_text' => Policy::text(),
				),
			),
			$added
		);
	}

	public function test_the_exporter_and_the_eraser_join_wordpress_lists(): void {
		TicketPersonalData::register();

		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() );

		self::assertSame( array( TicketPersonalData::class, 'export' ), $exporters[ TicketPersonalData::KEY ]['callback'] );
		self::assertSame( array( TicketPersonalData::class, 'erase' ), $erasers[ TicketPersonalData::KEY ]['callback'] );
	}

	public function test_the_export_lists_the_tickets_of_the_account_only(): void {
		$mine = $this->issued( 'Maria Silva', $this->user, TicketService::TYPE_PRIORITY );
		$this->issued( 'Other Person', 0 );

		$export = TicketPersonalData::export( $this->email, 1 );

		self::assertTrue( $export['done'] );
		self::assertCount( 1, $export['data'] );
		self::assertSame( 'waitcast-ticket-' . $mine['id'], $export['data'][0]['item_id'] );
		$values = self::values( $export['data'][0] );
		self::assertSame( 'Maria Silva', $values['Name'] );
		self::assertSame( 'Enrolment', $values['Service'] );
		self::assertSame( 'Priority service', $values['Kind'] );
		self::assertSame( $mine['code'], $values['Ticket'] );
		self::assertArrayHasKey( 'Issued', $values );
		self::assertArrayNotHasKey( 'Called', $values, 'A time that did not happen is left out.' );
	}

	public function test_the_export_pages_through_the_tickets(): void {
		for ( $i = 0; $i < TicketPersonalData::PAGE + 1; $i++ ) {
			$this->issued( 'Maria Silva ' . chr( 65 + ( $i % 26 ) ) . 'x' . str_repeat( 'a', intdiv( $i, 26 ) + 1 ), $this->user );
		}

		$first  = TicketPersonalData::export( $this->email, 1 );
		$second = TicketPersonalData::export( $this->email, 2 );

		self::assertFalse( $first['done'] );
		self::assertCount( TicketPersonalData::PAGE, $first['data'] );
		self::assertTrue( $second['done'] );
		self::assertCount( 1, $second['data'] );
	}

	public function test_an_unknown_address_or_an_account_without_tickets_exports_nothing(): void {
		self::factory()->user->create( array( 'user_email' => 'fake-nobody@example.org' ) );

		self::assertSame( array( 'data' => array(), 'done' => true ), TicketPersonalData::export( 'fake-unknown@example.org', 1 ) );
		self::assertSame( array( 'data' => array(), 'done' => true ), TicketPersonalData::export( 'fake-nobody@example.org', 1 ) );
	}

	public function test_the_eraser_removes_the_name_and_the_link_and_keeps_the_ticket(): void {
		$mine  = $this->issued( 'Maria Silva', $this->user );
		$other = $this->issued( 'Other Person', 0 );
		$was   = (int) Tickets::find( (int) $mine['id'] )['changed_at'];
		usleep( 2000 );

		$result = TicketPersonalData::erase( $this->email, 1 );

		self::assertTrue( $result['items_removed'] );
		self::assertTrue( $result['items_retained'] );
		self::assertTrue( $result['done'] );
		self::assertStringContainsString( (string) DailyJob::RETENTION_DAYS, $result['messages'][0] );
		$row = Tickets::find( (int) $mine['id'] );
		self::assertNotNull( $row, 'The ticket stays for the totals.' );
		self::assertNull( $row['user_id'] );
		self::assertSame( '', $row['name_hash'] );
		self::assertSame( '', Encryption::decrypt( $row['name_encrypted'] ) );
		self::assertGreaterThan( $was, $row['changed_at'], 'Panels drop a shown name at their next poll.' );
		self::assertSame( 'Other Person', Encryption::decrypt( Tickets::find( (int) $other['id'] )['name_encrypted'] ) );
		self::assertSame( array(), TicketPersonalData::export( $this->email, 1 )['data'] );
	}

	public function test_the_eraser_goes_on_while_a_full_page_was_forgotten(): void {
		for ( $i = 0; $i < TicketPersonalData::PAGE + 1; $i++ ) {
			$this->issued( 'Maria Silva ' . chr( 65 + ( $i % 26 ) ) . 'x' . str_repeat( 'a', intdiv( $i, 26 ) + 1 ), $this->user );
		}

		$first  = TicketPersonalData::erase( $this->email, 1 );
		$second = TicketPersonalData::erase( $this->email, 2 );

		self::assertFalse( $first['done'] );
		self::assertTrue( $second['done'] );
		self::assertTrue( $second['items_removed'] );
		self::assertSame( array(), TicketSearch::forUser( $this->user, 100, 0 ) );
	}

	public function test_an_unknown_address_or_an_account_without_tickets_erases_nothing(): void {
		self::factory()->user->create( array( 'user_email' => 'fake-nobody@example.org' ) );
		$expected = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);

		self::assertSame( $expected, TicketPersonalData::erase( 'fake-unknown@example.org', 1 ) );
		self::assertSame( $expected, TicketPersonalData::erase( 'fake-nobody@example.org', 1 ) );
	}
}
