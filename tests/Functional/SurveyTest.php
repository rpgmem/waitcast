<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\SettingsPage;
use WaitCast\Console\Shift;
use WaitCast\Database\Schema;
use WaitCast\Follow\FollowPage;
use WaitCast\Follow\Survey;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Privacy\Encryption;
use WaitCast\Queue\DailyJob;
use WaitCast\Queue\TicketService;
use WaitCast\Rest\DevicesController;
use WaitCast\Rest\FollowController;
use WaitCast\Settings;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The satisfaction survey on the follow page (#221): when it asks, what it
 * keeps, and what it refuses.
 *
 * @covers \WaitCast\Follow\Survey
 * @covers \WaitCast\Rest\FollowController
 * @covers \WaitCast\Follow\View
 */
final class SurveyTest extends WP_UnitTestCase {

	private int $location;
	private int $service;
	private int $desk;
	private int $operator;

	public function set_up(): void {
		parent::set_up();
		// The follow page localizes its script on the shared registry: a page printed by an earlier test leaves its data there, and a second localize appends to it (#634).
		$GLOBALS['wp_scripts'] = null;
		$GLOBALS['wp_styles']  = null;
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$queue          = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $queue, 'name' => 'Enrolment' ) );
		$this->desk     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2' ) );
		$this->operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, time() ) );
		Settings::update( array( 'survey' => true ) );
	}

	/**
	 * Issue a ticket and take it through to a status.
	 *
	 * @param string $until `issued`, `finished` or `absent`.
	 * @return array{ticket: array<string, mixed>, token: string}
	 */
	private function ticket( string $until = TicketService::STATUS_FINISHED ): array {
		$issued = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Maria Silva', TicketService::SOURCE_ISSUER );
		self::assertIsArray( $issued );
		if ( TicketService::STATUS_ISSUED !== $until ) {
			$called = TicketService::callNext( $this->desk, $this->operator );
			self::assertIsArray( $called );
			if ( TicketService::STATUS_ABSENT === $until ) {
				self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
			}
			$closed = TicketService::STATUS_ABSENT === $until
				? TicketService::absent( (int) $called['id'], $this->desk )
				: TicketService::finish( (int) $called['id'], $this->desk );
			self::assertIsArray( $closed );
			$issued['ticket'] = $closed;
		}
		return $issued;
	}

	/**
	 * Ask a follow route.
	 *
	 * @param string               $method GET or POST.
	 * @param string               $route  `/follow` or `/follow/rating`.
	 * @param string|null          $token  The ticket's token.
	 * @param array<string, mixed> $params Body parameters.
	 */
	private function call( string $method, string $route, ?string $token, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . DevicesController::NAMESPACE . $route );
		if ( null !== $token ) {
			$request->set_header( FollowController::HEADER, $token );
		}
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The stored ratings.
	 *
	 * @return list<array<string, string|null>>
	 */
	private function rows(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reading back what the test wrote.
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', Schema::table( Schema::RATINGS ) ), ARRAY_A );
	}

	public function test_it_is_off_until_a_manager_turns_it_on(): void {
		delete_option( Settings::OPTION );
		self::assertFalse( Settings::survey() );
		$done = $this->ticket();
		self::assertSame( Survey::STATE_NONE, $this->call( 'GET', '/follow', $done['token'] )->get_data()['survey'] );
		$refused = $this->call( 'POST', '/follow/rating', $done['token'], array( 'score' => 5 ) );
		self::assertSame( 403, $refused->get_status() );
		self::assertSame( 'waitcast_survey_off', $refused->get_data()['code'] );
		self::assertSame( array(), $this->rows() );
	}

	public function test_a_finished_ticket_is_asked_once_and_the_row_names_no_one(): void {
		$done = $this->ticket();
		$open = $this->call( 'GET', '/follow', $done['token'] );
		self::assertSame( Survey::STATE_OPEN, $open->get_data()['survey'] );
		$etag = $open->get_headers()['ETag'];

		$sent = $this->call( 'POST', '/follow/rating', $done['token'], array( 'score' => 2, 'comment' => "  Slow, <b>very</b> slow\nat the desk  " ) );
		self::assertSame( 201, $sent->get_status() );
		self::assertSame( array( 'survey' => Survey::STATE_SENT ), $sent->get_data() );

		$after = $this->call( 'GET', '/follow', $done['token'] );
		self::assertSame( Survey::STATE_SENT, $after->get_data()['survey'] );
		self::assertNotSame( $etag, $after->get_headers()['ETag'], 'The answer changes the tag, so a page that polls sees it.' );

		$again = $this->call( 'POST', '/follow/rating', $done['token'], array( 'score' => 5 ) );
		self::assertSame( 409, $again->get_status() );
		self::assertSame( 'waitcast_survey_sent', $again->get_data()['code'] );

		$rows = $this->rows();
		self::assertCount( 1, $rows );
		$row = $rows[0];
		self::assertSame( array( (string) $done['ticket']['id'], (string) $this->location, (string) $this->service, (string) $this->desk, (string) $this->operator, '2' ), array( $row['ticket_id'], $row['location_id'], $row['service_id'], $row['desk_id'], $row['user_id'], $row['score'] ) );
		self::assertSame( $done['ticket']['day'], $row['day'] );
		self::assertStringNotContainsString( 'Slow', (string) $row['comment_encrypted'], 'The comment is stored encrypted.' );
		self::assertSame( "Slow, very slow\nat the desk", Encryption::decrypt( (string) $row['comment_encrypted'] ) );
		self::assertStringNotContainsString( 'Maria', (string) wp_json_encode( $row ) );
	}

	public function test_only_a_finished_ticket_with_a_score_from_1_to_5_is_taken(): void {
		foreach ( array( TicketService::STATUS_ABSENT, TicketService::STATUS_ISSUED ) as $status ) {
			$ticket = $this->ticket( $status );
			self::assertSame( Survey::STATE_NONE, $this->call( 'GET', '/follow', $ticket['token'] )->get_data()['survey'], $status );
			$refused = $this->call( 'POST', '/follow/rating', $ticket['token'], array( 'score' => 4 ) );
			self::assertSame( 409, $refused->get_status(), $status );
			self::assertSame( 'waitcast_survey_not_done', $refused->get_data()['code'], $status );
		}

		$waiting = $this->call( 'GET', '/follow', $ticket['token'] )->get_data();
		self::assertSame( 'waiting', $waiting['status'], 'The issued ticket is still waiting.' );
		$called = TicketService::callNext( $this->desk, $this->operator );
		self::assertIsArray( $called );
		self::assertIsArray( TicketService::finish( (int) $called['id'], $this->desk ) );
		$done = $ticket;
		foreach ( array( 0, 6 ) as $score ) {
			$refused = $this->call( 'POST', '/follow/rating', $done['token'], array( 'score' => $score ) );
			self::assertSame( 400, $refused->get_status() );
			self::assertSame( 'waitcast_survey_score', $refused->get_data()['code'] );
		}
		self::assertSame( 400, $this->call( 'POST', '/follow/rating', $done['token'], array() )->get_status(), 'The score is required.' );

		foreach ( array( null, 'not-a-token', str_repeat( 'a', 43 ) ) as $token ) {
			$gone = $this->call( 'POST', '/follow/rating', $token, array( 'score' => 5 ) );
			self::assertSame( 404, $gone->get_status() );
			self::assertSame( 'waitcast_ticket_gone', $gone->get_data()['code'] );
		}
		self::assertSame( array(), $this->rows() );
	}

	public function test_a_long_comment_is_cut_and_an_empty_one_stores_nothing(): void {
		$long = $this->ticket();
		self::assertSame( 201, $this->call( 'POST', '/follow/rating', $long['token'], array( 'score' => 4, 'comment' => str_repeat( 'é', Survey::COMMENT_MAX + 50 ) ) )->get_status() );
		$short = $this->ticket();
		self::assertSame( 201, $this->call( 'POST', '/follow/rating', $short['token'], array( 'score' => 5 ) )->get_status() );

		$rows = $this->rows();
		self::assertSame( Survey::COMMENT_MAX, mb_strlen( (string) Encryption::decrypt( (string) $rows[0]['comment_encrypted'] ) ) );
		self::assertSame( '', $rows[1]['comment_encrypted'] );
	}

	public function test_the_daily_job_clears_old_comments_and_keeps_the_scores(): void {
		$old = $this->ticket();
		$new = $this->ticket();
		self::assertTrue( Survey::rate( $old['ticket'], 1, 'Old remark', time() - ( Survey::COMMENT_DAYS + 1 ) * DAY_IN_SECONDS ) );
		self::assertTrue( Survey::rate( $new['ticket'], 3, 'New remark', time() ) );

		$result = DailyJob::run( time() );
		self::assertSame( 1, $result['comments_cleared'] );
		$rows = $this->rows();
		self::assertSame( array( '', '1' ), array( $rows[0]['comment_encrypted'], $rows[0]['score'] ) );
		self::assertSame( 'New remark', Encryption::decrypt( (string) $rows[1]['comment_encrypted'] ) );
	}

	public function test_the_page_carries_the_form_and_the_setting_its_switch(): void {
		$html = FollowPage::document();
		self::assertStringContainsString( 'data-wc-follow="survey"', $html );
		self::assertSame( 5, substr_count( $html, 'name="score"' ) );
		self::assertStringContainsString( 'Very good', $html );
		// The JSON is read back, because WordPress before 6.9 escapes the slashes and later releases do not.
		$data   = (string) wp_scripts()->get_data( 'waitcast-follow', 'data' );
		$config = json_decode( (string) preg_replace( '/^var waitcastFollow = (.*);$/s', '$1', $data ), true );
		self::assertIsArray( $config );
		self::assertSame( rest_url( 'waitcast/v1/follow/rating' ), $config['rating'] ?? null, 'The page is told where to send the answer.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );
		$_GET['section'] = SettingsPage::TAB_GENERAL;
		ob_start();
		SettingsPage::render();
		$settings = (string) ob_get_clean();
		unset( $_GET['section'] );
		self::assertStringContainsString( 'name="' . Settings::OPTION . '[survey]" value="1"  checked=\'checked\'', $settings );
	}
}
