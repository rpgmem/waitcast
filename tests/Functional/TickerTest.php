<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Content\Schedule;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Rest\DevicesController;
use WaitCast\Settings;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * The headlines ticker (#476): its rules, the manifest's `tickers`, which
 * stay out of the screen list, and the title the content screen lists it by.
 *
 * @covers \WaitCast\Content\Schedule
 * @covers \WaitCast\Model\ContentItems
 * @covers \WaitCast\Rest\ContentController
 */
final class TickerTest extends WP_UnitTestCase {

	private const MONDAY = '2026-12-07';

	private int $location;
	private int $panel;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( Settings::OPTION );
		wp_set_current_user( 0 );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$pairing        = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$this->panel = (int) $claim['device']['id'];
	}

	/**
	 * A published post, a day older per step back.
	 *
	 * @param array<string, mixed> $data Post fields.
	 */
	private function post( int $days_ago, array $data = array() ): int {
		return self::factory()->post->create(
			array_merge(
				array(
					'post_title' => 'Post ' . $days_ago,
					'post_date'  => gmdate( 'Y-m-d H:i:s', time() - $days_ago * DAY_IN_SECONDS ),
				),
				$data
			)
		);
	}

	/**
	 * Add a ticker.
	 *
	 * @param array<string, mixed> $data Columns.
	 * @return int|WP_Error
	 */
	private function ticker( array $data = array() ): int|WP_Error {
		return ContentItems::insert(
			array_merge(
				array(
					'location_id' => $this->location,
					'kind'        => ContentItems::KIND_TICKER,
					'post_count'  => 3,
				),
				$data
			)
		);
	}

	/**
	 * Today's manifest for the panel.
	 *
	 * @return array<string, mixed>
	 */
	private function manifest(): array {
		return Schedule::manifest( (array) Devices::find( $this->panel ), self::MONDAY );
	}

	public function test_a_ticker_takes_the_latest_posts_rules_and_nothing_else(): void {
		$news = self::factory()->category->create();
		self::assertIsInt( $this->ticker() );
		self::assertIsInt( $this->ticker( array( 'post_offset' => 1, 'post_days' => 7, 'post_categories' => (string) $news ) ) );

		$post     = $this->post( 1 );
		$refusals = array(
			'post_id'         => array( array( 'post_id' => $post, 'post_count' => 0 ) ),
			'duration'        => array( array( 'duration' => 30 ) ),
			'post_count'      => array( array( 'post_count' => 0 ), array( 'post_count' => ContentItems::POST_COUNT_MAX + 1 ) ),
			'post_categories' => array( array( 'post_categories' => '999999' ) ),
			'attachment_id'   => array( array( 'url' => 'https://example.org/' ) ),
			'frequency'       => array( array( 'frequency' => ContentItems::FREQUENCY_MORE, 'frequency_every' => 3 ) ),
		);
		foreach ( $refusals as $column => $cases ) {
			foreach ( $cases as $case ) {
				$error = $this->ticker( $case );
				self::assertWPError( $error, $column . ' ' . wp_json_encode( $case ) );
				self::assertSame( $column, $error->get_error_data()['column'] ?? '', (string) wp_json_encode( $case ) );
			}
		}
	}

	public function test_the_manifest_carries_the_headlines_apart_from_the_screen_list(): void {
		$this->post( 3, array( 'post_title' => 'Oldest' ) );
		$this->post( 2, array( 'post_title' => 'Vaccines &amp; <b>flu</b>' ) );
		$this->post( 1, array( 'post_title' => 'Newest' ) );
		$this->post( 0, array( 'post_title' => 'Secret', 'post_password' => 'fake-secret' ) );
		$ticker = $this->ticker( array( 'post_count' => 2, 'time_from' => '08:00', 'time_to' => '12:00', 'play_when' => ContentItems::PLAY_OPEN ) );

		$manifest = $this->manifest();
		self::assertSame( array(), $manifest['items'], 'A ticker never joins the screen list.' );
		self::assertCount( 1, $manifest['tickers'] );
		$entry = $manifest['tickers'][0];
		self::assertSame( $ticker, $entry['id'] );
		self::assertSame( 'ticker', $entry['kind'] );
		self::assertSame( array( 'Newest', 'Vaccines & flu' ), array_column( $entry['headlines'], 'text' ), 'The latest posts, newest first, as plain text, none with a password.' );
		self::assertSame( array( '', '' ), array_column( $entry['headlines'], 'source' ), 'No source unless the ticker shows it (#648).' );
		self::assertSame( array( null, null ), array_column( $entry['headlines'], 'at' ), 'No date unless the ticker shows it (#648).' );
		self::assertSame( '08:00', $entry['from'] );
		self::assertSame( '12:00', $entry['to'] );
		self::assertSame( ContentItems::PLAY_OPEN, $entry['when'] );

		$this->post( 0, array( 'post_title' => 'Breaking' ) );
		$again = $this->manifest()['tickers'][0];
		self::assertSame( array( 'Breaking', 'Newest' ), array_column( $again['headlines'], 'text' ) );
		self::assertNotSame( $entry['version'], $again['version'], 'New headlines are drawn anew.' );
		self::assertSame( $again['version'], $this->manifest()['tickers'][0]['version'], 'The same headlines keep their version.' );
	}

	public function test_a_ticker_with_no_post_to_show_is_left_out(): void {
		$this->ticker( array( 'post_days' => 1 ) );
		$this->post( 10 );
		self::assertSame( array(), $this->manifest()['tickers'] );
	}

	public function test_a_manager_adds_a_ticker_through_the_route(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/content' );
		$request->set_body_params(
			array(
				'location_id' => $this->location,
				'kind'        => 'ticker',
				'post_count'  => 4,
			)
		);
		$answer = rest_get_server()->dispatch( $request );
		self::assertSame( 201, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
		self::assertSame( 'The latest 4 posts', $answer->get_data()['title'], 'The list names it by what it reads.' );
	}
}
