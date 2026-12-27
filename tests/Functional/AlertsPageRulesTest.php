<?php
/**
 * The alerts screen at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\AlertsPage;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Emergency;
use WaitCast\Panel\Messages;
use WP_UnitTestCase;

/**
 * What the alerts screen (#923) answers at its edges: a refusal is a 403,
 * Recent lists only the kinds the user may send, keeps an alert once and
 * at most {@see AlertsPage::RECENT_MAX}, and forgets one only when its kind,
 * level, title and text all match; a place is read whole, and where a
 * message shows reads each location in turn.
 *
 * @covers \WaitCast\Admin\AlertsPage
 */
final class AlertsPageRulesTest extends WP_UnitTestCase {

	private int $reception;
	private int $annex;
	private int $door;
	private int $hall;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( Messages::OPTION );
		delete_option( Emergency::OPTION );
		delete_option( AlertsPage::RECENT_OPTION );
		$_GET            = array();
		$this->reception = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->annex     = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$this->hall = $this->pair( $this->reception, 'Hall' );
		$this->pair( $this->reception, 'Side' );
		$this->door = $this->pair( $this->annex, 'Door' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
	}

	public function tear_down(): void {
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * Pair a panel.
	 *
	 * @param int    $location The location.
	 * @param string $label    Its name.
	 */
	private function pair( int $location, string $label ): int {
		$pairing = Pairing::create( Devices::KIND_PANEL, $location, $label, 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		return (int) $claim['device']['id'];
	}

	/**
	 * Send a message.
	 *
	 * @param array<int, string> $where The places.
	 * @param string             $title Its title.
	 * @return array<string, string>
	 */
	private function message( array $where, string $title = 'Water' ): array {
		return AlertsPage::process(
			array(
				'kind'    => AlertsPage::MESSAGE,
				'where'   => $where,
				'title'   => $title,
				'minutes' => '15',
			),
			time()
		);
	}

	/**
	 * The screen, printed from another directory, so the template is found
	 * by the plugin's path and not the working one.
	 */
	private function render(): string {
		$cwd = (string) getcwd();
		chdir( sys_get_temp_dir() );
		ob_start();
		try {
			AlertsPage::render();
		} finally {
			$html = (string) ob_get_clean();
			chdir( $cwd );
		}
		return $html;
	}

	public function test_a_refusal_is_a_403(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$code    = null;
		$handler = static function () use ( &$code ): callable {
			return static function ( $message, $title, $args ) use ( &$code ): void {
				$code = is_array( $args ) ? ( $args['response'] ?? null ) : null;
				throw new \RuntimeException( 'fake-die' );
			};
		};
		add_filter( 'wp_die_handler', $handler );
		try {
			AlertsPage::render();
		} catch ( \RuntimeException ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the refusal stops here.
		}
		remove_filter( 'wp_die_handler', $handler );
		self::assertSame( 403, $code );
	}

	public function test_recent_lists_only_the_kinds_the_user_may_send(): void {
		update_option(
			AlertsPage::RECENT_OPTION,
			array(
				array(
					'kind'  => AlertsPage::EMERGENCY,
					'level' => Emergency::DEFAULT_LEVEL,
					'title' => 'fake-storm',
					'body'  => '',
					'sent'  => time(),
				),
				array(
					'kind'  => AlertsPage::MESSAGE,
					'level' => '',
					'title' => 'fake-water',
					'body'  => '',
					'sent'  => time(),
				),
			)
		);
		$user = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $user )->add_cap( Roles::MANAGE_CONTENT );
		wp_set_current_user( $user );
		$html = $this->render();
		self::assertStringContainsString( 'fake-water', $html );
		self::assertStringNotContainsString( 'fake-storm', $html );
	}

	public function test_recent_skips_what_it_cannot_read_and_keeps_the_newest(): void {
		$alerts = array(
			'fake-broken',
			array(
				'kind'  => AlertsPage::MESSAGE,
				'title' => 'fake-undated',
			),
		);
		for ( $i = 1; $i <= AlertsPage::RECENT_MAX + 1; $i++ ) {
			$alerts[] = array(
				'kind'  => AlertsPage::MESSAGE,
				'title' => 'Title ' . $i,
				'sent'  => time(),
			);
		}
		update_option( AlertsPage::RECENT_OPTION, $alerts );
		$recent = AlertsPage::recent( time() );
		self::assertSame( array( 'Title 1', 'Title 2', 'Title 3', 'Title 4', 'Title 5' ), array_column( $recent, 'title' ) );
	}

	public function test_an_alert_sent_again_is_kept_once_and_recent_keeps_its_most(): void {
		$this->message( array( 'all' ) );
		$this->message( array( 'all' ) );
		self::assertCount( 1, AlertsPage::recent( time() ) );
		for ( $i = 1; $i <= AlertsPage::RECENT_MAX; $i++ ) {
			$this->message( array( 'all' ), 'Title ' . $i );
		}
		self::assertCount( AlertsPage::RECENT_MAX, (array) get_option( AlertsPage::RECENT_OPTION ) );
	}

	public function test_forgetting_matches_the_kind_the_level_and_the_text(): void {
		$alert = array(
			'level' => 'red',
			'title' => 'Storm',
			'body'  => 'Stay inside',
			'sent'  => time(),
		);
		update_option( AlertsPage::RECENT_OPTION, array( array( 'kind' => AlertsPage::EMERGENCY ) + $alert ) );
		self::assertSame( array( 'wc_alert' => 'forgotten' ), AlertsPage::drop( array( 'kind' => AlertsPage::MESSAGE ) + $alert ) );
		self::assertCount( 1, AlertsPage::recent( time() ), 'A message never forgets an emergency of the same words.' );
		AlertsPage::drop( array( 'kind' => AlertsPage::EMERGENCY ) + $alert );
		self::assertSame( array(), AlertsPage::recent( time() ) );
	}

	public function test_minutes_other_without_a_number_is_refused(): void {
		$refused = array( 'wc_alert_error' => 'waitcast_message_minutes' );
		self::assertSame(
			$refused,
			AlertsPage::process(
				array(
					'where'   => array( 'all' ),
					'title'   => 'Water',
					'minutes' => 'other',
				),
				time()
			)
		);
		self::assertSame(
			$refused,
			AlertsPage::process(
				array(
					'where' => array( 'all' ),
					'title' => 'Water',
				),
				time()
			)
		);
	}

	public function test_a_place_is_read_whole_and_after_one_that_is_not_text(): void {
		$where = array( 'wc_alert_error' => 'waitcast_alert_where' );
		self::assertSame( $where, $this->message( array( 'xlocation:' . $this->annex ) ) );
		self::assertSame( $where, $this->message( array( 'location:' . $this->annex . 'x' ) ) );
		self::assertSame( array( 'wc_alert' => 'message' ), $this->message( array( array(), 'location:' . $this->annex ) ) );
		self::assertSame( 'Water', Messages::current( $this->door, time() )['title'] ?? '' );
	}

	public function test_where_a_message_shows_reads_each_location(): void {
		$this->pair( $this->annex, 'Gate' );
		$this->message( array( 'location:' . $this->annex, 'panel:' . $this->hall ) );
		self::assertSame( array( 'Annex, every panel', 'Reception · Hall' ), AlertsPage::live( time() )[0]['where'] );
	}

	public function test_a_refusal_and_a_notice_have_their_words(): void {
		self::assertSame( 'Choose where the alert shows.', AlertsPage::reasons()['waitcast_alert_where'] );
		self::assertSame( 'Message sent. The panels show it within a few seconds.', AlertsPage::feedback( array( 'wc_alert' => 'message' ) )['notice'] );
	}
}
