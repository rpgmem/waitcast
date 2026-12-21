<?php
/**
 * Fills a throwaway WordPress with invented people and data for the
 * screenshots in docs/screenshots/. Never run it on a site that matters: it
 * renames user 1, empties WaitCast's tables, moves the site's time zone,
 * writes the plugin's settings and adds a must-use plugin that registers an
 * invented booking source.
 *
 * Usage: php seed.php /path/to/wp-load.php /path/to/tokens.json
 *
 * The second file receives the paired panel's and issuer's tokens, which
 * capture.mjs reads; it holds nothing else and is not kept in the repository.
 * With WAITCAST_SMOKE=1 it also pairs an issuer that prints through the local
 * bridge, which only the browser smoke reads.
 *
 * Every name is invented, and every e-mail is on a domain reserved for
 * examples (RFC 2606), so no screenshot shows a real person. The site's
 * time zone is moved so that the seed runs at mid-morning there, whatever
 * the hour on the machine, because a panel and an issuer show the time.
 *
 * @package WaitCast
 */

// phpcs:ignoreFile -- Developer tooling that never ships (.distignore drops .github/); it writes to a throwaway site from the command line.

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
if ( empty( $argv[1] ) || ! is_file( $argv[1] ) || empty( $argv[2] ) ) {
	fwrite( STDERR, "Usage: php seed.php /path/to/wp-load.php /path/to/tokens.json\n" );
	exit( 1 );
}

// Mid-morning on the site's clock: the offset that puts the current UTC
// hour at 10:00, written before WordPress loads anything that reads it.
$utc_hour = (int) gmdate( 'G' );
$offset   = ( ( 10 - $utc_hour + 36 ) % 24 ) - 12;

require $argv[1];
require_once ABSPATH . 'wp-admin/includes/user.php';

use WaitCast\Console\Shift;
use WaitCast\Database\Schema;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Issuer\Printing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Model\SyncGroups;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Queue\TicketService;
use WaitCast\Reports\Consolidation;

mt_srand( 2026 );
add_filter( 'pre_wp_mail', '__return_false' );

update_option( 'timezone_string', '' );
update_option( 'gmt_offset', $offset );
update_option( 'blogname', 'Riverside Community Center' );
update_option( 'blogdescription', 'Services for families and residents' );
update_option( 'date_format', 'D, M j' );
update_option( 'time_format', 'h:i A' );
update_option( 'permalink_structure', '/%postname%/' );

// Start from empty tables, so a second run gives the same screens.
global $wpdb;
foreach ( Schema::ALL as $table ) {
	$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', Schema::table( $table ) ) );
}

// The administrator the screenshots are taken as, and two operators.
wp_update_user(
	array(
		'ID'           => 1,
		'display_name' => 'Maria Souza',
		'first_name'   => 'Maria',
		'last_name'    => 'Souza',
		'user_email'   => 'maria.souza@example.org',
	)
);
$operators = array( 1 );
foreach ( array( array( 'joao.prado', 'João Prado' ), array( 'lia.ramos', 'Lia Ramos' ) ) as $person ) {
	$user = get_user_by( 'login', $person[0] );
	$id   = $user ? $user->ID : wp_insert_user(
		array(
			'user_login'   => $person[0],
			'user_pass'    => wp_generate_password( 24 ),
			'user_email'   => $person[0] . '@example.org',
			'display_name' => $person[1],
			'role'         => 'waitcast_operator',
		)
	);
	$operators[] = (int) $id;
}

// One reception: a queue, three services and three desks.
$location = (int) Locations::insert( array( 'name' => 'Main reception' ) );
$queue    = (int) Queues::insert( array( 'location_id' => $location, 'name' => 'Front desk' ) );
$services = array();
foreach ( array( 'A' => 'Enrolment', 'B' => 'Documents', 'C' => 'Transfers' ) as $letter => $name ) {
	$services[ $letter ] = (int) Services::insert(
		array(
			'location_id'    => $location,
			'queue_id'       => $queue,
			'name'           => $name,
			'prefix_general' => $letter,
		)
	);
}
$desks = array();
foreach ( array( 'Desk 1', 'Desk 2', 'Desk 3' ) as $label ) {
	$desks[] = (int) Desks::insert( array( 'location_id' => $location, 'label' => $label ) );
}

$first = array( 'Ana', 'Bruno', 'Carla', 'Diego', 'Elisa', 'Fábio', 'Gabriela', 'Helena', 'Igor', 'Julia', 'Lucas', 'Marta', 'Nina', 'Otávio', 'Patrícia', 'Rafael', 'Sofia', 'Tiago', 'Vera', 'Wagner' );
$last  = array( 'Almeida', 'Barros', 'Campos', 'Dias', 'Esteves', 'Farias', 'Gomes', 'Lopes', 'Moura', 'Nunes', 'Pires', 'Queiroz', 'Rocha', 'Teixeira', 'Vieira' );
// A name that differs from the last few, because the issuer refuses the
// same name twice within five minutes.
$name = static function () use ( $first, $last ): string {
	static $n = 0;
	++$n;
	return $first[ ( $n * 7 ) % count( $first ) ] . ' ' . $last[ ( $n * 4 + intdiv( $n, 15 ) ) % count( $last ) ];
};
$tiers = PriorityTiers::all();

/**
 * Issue a ticket at a moment, as a person would at the issuer.
 */
$issue = static function ( string $letter, int $at, string $tier = '' ) use ( $services, $name ): array {
	$type   = '' === $tier ? TicketService::TYPE_GENERAL : TicketService::TYPE_PRIORITY;
	$extra  = '' === $tier ? array() : array( 'tier' => $tier );
	$ticket = TicketService::issue( $services[ $letter ], $type, $name(), TicketService::SOURCE_ISSUER, $extra, $at );
	if ( ! is_array( $ticket ) ) {
		fwrite( STDERR, 'Could not issue: ' . $ticket->get_error_message() . "\n" );
		exit( 1 );
	}
	return $ticket['ticket'];
};

/**
 * Serve the next ticket at a desk: call it, then finish or mark it absent.
 */
$serve = static function ( int $desk, int $user, int $at, int $minutes, bool $absent = false ): ?array {
	$called = TicketService::callNext( $desk, $user, $at );
	if ( ! is_array( $called ) ) {
		return null;
	}
	$id = (int) $called['id'];
	return $absent
		? TicketService::absent( $id, $desk, $at + 60 * $minutes )
		: TicketService::finish( $id, $desk, $at + 60 * $minutes );
};

$now   = time();
$today = LocationDay::day( $location, $now );
$start = $now - 2 * HOUR_IN_SECONDS;

// The last two weeks of working days, for the reports.
for ( $back = 14; $back >= 1; $back-- ) {
	$open = $start - $back * DAY_IN_SECONDS;
	if ( (int) wp_date( 'N', $open ) >= 6 ) {
		continue;
	}
	foreach ( $desks as $index => $desk ) {
		Shift::choose( $operators[ $index ], $desk, $open );
	}
	$count = mt_rand( 24, 40 );
	for ( $i = 0; $i < $count; $i++ ) {
		$at   = $open + $i * mt_rand( 240, 420 );
		$tier = 0 === $i % 7 ? (string) $tiers[ $i % 2 ]['id'] : '';
		$issue( array_rand( $services ), $at, $tier );
	}
	$clock = $open + 10 * MINUTE_IN_SECONDS;
	for ( $i = 0; $i < $count; $i++ ) {
		$desk = $i % 3;
		$serve( $desks[ $desk ], $operators[ $desk ], $clock, mt_rand( 3, 9 ), 0 === $i % 11 );
		$clock += mt_rand( 180, 360 );
	}
	foreach ( $desks as $index => $desk ) {
		Desks::release( $desk, $operators[ $index ] );
		delete_user_meta( $operators[ $index ], Shift::META );
	}
}
Consolidation::run( $today, LocationDay::start( $location, $today ) );

// This morning: a few served, one being served at each desk, and a queue
// longer than a page, so the console shows its pager (#536).
foreach ( $desks as $index => $desk ) {
	Shift::choose( $operators[ $index ], $desk, $start );
}
$morning = array( 'A', 'B', 'A', 'C', 'B', 'C', 'A', 'B', 'A', 'B', 'C', 'A', 'B', 'A', 'C', 'A', 'B', 'C', 'A' );
foreach ( $morning as $i => $letter ) {
	$issue( $letter, $start + $i * 6 * MINUTE_IN_SECONDS );
}
$clock = $start + 15 * MINUTE_IN_SECONDS;
for ( $i = 0; $i < 4; $i++ ) {
	$serve( $desks[ $i % 3 ], $operators[ $i % 3 ], $clock, 5 );
	$clock += 12 * MINUTE_IN_SECONDS;
}
// Desk 3 called a ticket a few minutes ago; Desk 1 (Maria) calls the next one now.
TicketService::callNext( $desks[2], $operators[2], $now - 3 * MINUTE_IN_SECONDS );
TicketService::callNext( $desks[0], $operators[0], $now - MINUTE_IN_SECONDS );
// Two priority tickets issued since, one of each level, wait first in line.
$issue( 'B', $now - 40, (string) $tiers[0]['id'] );
$issue( 'A', $now - 20, (string) end( $tiers )['id'] );

// What the panels play between calls.
ContentItems::insert(
	array(
		'location_id'   => $location,
		'kind'          => ContentItems::KIND_TEXT,
		'duration'      => 20,
		'caption_title' => 'Enrolment for 2027 is now open',
		'caption_text'  => 'Bring an ID and proof of address. Take a ticket at the entrance totem and follow your turn on your phone.',
	)
);
ContentItems::insert(
	array(
		'location_id'   => $location,
		'kind'          => ContentItems::KIND_FIGURES,
		'duration'      => 15,
		'caption_title' => 'Today at the reception',
	)
);
ContentItems::insert(
	array(
		'location_id'   => $location,
		'kind'          => ContentItems::KIND_TEXT,
		'duration'      => 20,
		'caption_title' => 'Open Monday to Friday',
		'caption_text'  => 'From 8 am to 5 pm. Documents are ready five working days after the request.',
	)
);

// A paired panel and a paired issuer; their tokens go to capture.mjs.
$tokens = array();
foreach ( array( 'panel' => 'Entrance TV', 'issuer' => 'Entrance totem' ) as $kind => $label ) {
	$pairing = Pairing::create( $kind, $location, $label, 1, $now );
	$claimed = is_array( $pairing ) ? Pairing::claim( $pairing['code'], '192.0.2.' . ( count( $tokens ) + 10 ), $now ) : $pairing;
	if ( ! is_array( $claimed ) ) {
		fwrite( STDERR, 'Could not pair: ' . $claimed->get_error_message() . "\n" );
		exit( 1 );
	}
	$tokens[ $kind ] = $claimed['token'];
}

// For the browser smoke only (WAITCAST_SMOKE=1), an issuer on a computer
// that prints through the local bridge (#605), which the smoke answers in
// place of the real program. The screenshots never show it.
if ( '1' === getenv( 'WAITCAST_SMOKE' ) ) {
	$pairing = Pairing::create( 'issuer', $location, 'Desk computer', 1, $now );
	$claimed = is_array( $pairing ) ? Pairing::claim( $pairing['code'], '192.0.2.30', $now ) : $pairing;
	$device  = is_array( $claimed ) ? DeviceAuth::authenticate( $claimed['token'], $now ) : null;
	if ( ! is_array( $device ) || true !== Printing::save( (int) $device['device']['id'], true, 'bridge', 80, 'cp860' ) ) {
		fwrite( STDERR, "Could not pair the bridge issuer.\n" );
		exit( 1 );
	}
	$tokens['bridge']    = $claimed['token'];
	$tokens['bridge_id'] = (int) $device['device']['id'];

	// Two panels in one sync group (#651), which the smoke opens apart and
	// expects on the same slot.
	$group = SyncGroups::insert(
		array(
			'location_id' => $location,
			'label'       => 'Hall',
			'mode'        => SyncGroups::MODE_SYNC,
		)
	);
	foreach ( array( 'sync_a' => 'Hall TV left', 'sync_b' => 'Hall TV right' ) as $key => $label ) {
		$pairing = Pairing::create( 'panel', $location, $label, 1, $now );
		$claimed = is_array( $pairing ) ? Pairing::claim( $pairing['code'], '192.0.2.' . ( 'sync_a' === $key ? 40 : 41 ), $now ) : $pairing;
		$device  = is_array( $claimed ) ? DeviceAuth::authenticate( $claimed['token'], $now ) : null;
		if ( is_wp_error( $group ) || ! is_array( $device ) || is_wp_error( Devices::update( (int) $device['device']['id'], array( 'sync_group_id' => $group ) ) ) ) {
			fwrite( STDERR, "Could not pair the sync group's panels.\n" );
			exit( 1 );
		}
		$tokens[ $key ] = $claimed['token'];
	}

	// A panel of a room of its own whose one item is an online video (#652):
	// the HLS stream the workflow makes under the site's root, so the smoke
	// plays a real playlist without reaching the network.
	$room   = (int) Locations::insert( array( 'name' => 'Stream room' ) );
	$stream = ContentItems::insert(
		array(
			'location_id' => $room,
			'kind'        => ContentItems::KIND_STREAM,
			'url'         => home_url( '/smoke-hls/index.m3u8' ),
		)
	);
	$pairing = Pairing::create( 'panel', $room, 'Stream room TV', 1, $now );
	$claimed = is_array( $pairing ) ? Pairing::claim( $pairing['code'], '192.0.2.50', $now ) : $pairing;
	if ( ! is_int( $stream ) || ! is_array( $claimed ) ) {
		fwrite( STDERR, "Could not add the online video's panel.\n" );
		exit( 1 );
	}
	$tokens['stream'] = $claimed['token'];
}

// The operators' page.
$page = get_page_by_path( 'console' );
if ( null === $page ) {
	wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_name'    => 'console',
			'post_title'   => 'Console',
			'post_content' => '[waitcast_console]',
		)
	);
}

// A booking source, so the issuer shows its "Have a booking?" card. It is an
// invented one that knows no booking: the pictures need the card, not a scan.
$mu = WP_CONTENT_DIR . '/mu-plugins';
wp_mkdir_p( $mu );
file_put_contents(
	$mu . '/waitcast-screenshots-source.php',
	<<<'PHP'
<?php
// Written by WaitCast's screenshot seed for a throwaway site: a booking source with no bookings.
add_action(
	'waitcast_register_booking_sources',
	static function ( $registry ): void {
		$registry->add(
			'riverside',
			array(
				'label'     => 'Riverside bookings',
				'calendars' => static fn(): array => array(),
				'resolve'   => static fn(): ?array => null,
				'attended'  => static function (): void {},
			)
		);
	}
);

PHP
);

flush_rewrite_rules();
file_put_contents( $argv[2], wp_json_encode( $tokens ) );
echo "Seeded. Tokens in {$argv[2]}.\n";
