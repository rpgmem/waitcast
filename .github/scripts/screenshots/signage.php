<?php
/**
 * Adds digital signage to the throwaway site seed.php filled, for the
 * pictures of the panel playing its content (#646): a second location whose
 * panels run content only, the media they play, the site's posts and a
 * forecast. Run it after seed.php, on the same site.
 *
 * Usage: php signage.php /path/to/wp-load.php /path/to/tokens.json
 *
 * It needs ffmpeg (with libx264 and libmp3lame) for the videos and the
 * music, and PHP's GD with FreeType for the pictures; every file is drawn
 * here, so nothing in the pictures comes from a real place or person. The
 * panels' tokens and ids join the file seed.php wrote, which capture.mjs
 * reads.
 *
 * The browser smoke runs seed.php alone, so it never needs ffmpeg.
 *
 * @package WaitCast
 */

// phpcs:ignoreFile -- Developer tooling that never ships (.distignore drops .github/); it writes to a throwaway site from the command line.

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
if ( empty( $argv[1] ) || ! is_file( $argv[1] ) || empty( $argv[2] ) || ! is_file( $argv[2] ) ) {
	fwrite( STDERR, "Usage: php signage.php /path/to/wp-load.php /path/to/tokens.json (after seed.php)\n" );
	exit( 1 );
}
foreach ( array( 'ffmpeg -version', 'ffprobe -version' ) as $probe ) {
	exec( $probe . ' 2>&1', $ignored, $status );
	if ( 0 !== $status ) {
		fwrite( STDERR, "signage.php needs ffmpeg and ffprobe.\n" );
		exit( 1 );
	}
}
if ( ! function_exists( 'imagettftext' ) ) {
	fwrite( STDERR, "signage.php needs PHP's GD with FreeType.\n" );
	exit( 1 );
}

require $argv[1];
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/taxonomy.php';

use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Locations;
use WaitCast\Panel\Config;
use WaitCast\Panel\Weather;
use WaitCast\Settings;

wp_set_current_user( 1 );
add_filter( 'pre_wp_mail', '__return_false' );

$tokens = json_decode( (string) file_get_contents( $argv[2] ), true );
$work   = get_temp_dir() . 'waitcast-signage-' . getmypid();
wp_mkdir_p( $work );
$font = array(
	'bold'    => '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
	'regular' => '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
);
foreach ( $font as $file ) {
	if ( ! is_readable( $file ) ) {
		fwrite( STDERR, "signage.php draws its text in DejaVu Sans ({$file}).\n" );
		exit( 1 );
	}
}

/**
 * A colour of an image from a hex string.
 */
$rgb = static function ( GdImage $image, string $hex ): int {
	return imagecolorallocate( $image, hexdec( substr( $hex, 1, 2 ) ), hexdec( substr( $hex, 3, 2 ) ), hexdec( substr( $hex, 5, 2 ) ) );
};

/**
 * A vertical gradient over a whole image.
 */
$gradient = static function ( GdImage $image, string $top, string $bottom, int $from = 0, ?int $to = null ) use ( $rgb ): void {
	$to     = $to ?? imagesy( $image );
	$width  = imagesx( $image );
	$colour = static fn( string $hex, int $at ): int => hexdec( substr( $hex, $at, 2 ) );
	for ( $y = $from; $y < $to; $y++ ) {
		$t    = ( $y - $from ) / max( 1, $to - $from - 1 );
		$line = sprintf(
			'#%02x%02x%02x',
			(int) round( $colour( $top, 1 ) + ( $colour( $bottom, 1 ) - $colour( $top, 1 ) ) * $t ),
			(int) round( $colour( $top, 3 ) + ( $colour( $bottom, 3 ) - $colour( $top, 3 ) ) * $t ),
			(int) round( $colour( $top, 5 ) + ( $colour( $bottom, 5 ) - $colour( $top, 5 ) ) * $t )
		);
		imageline( $image, 0, $y, $width, $y, $rgb( $image, $line ) );
	}
};

/**
 * A landscape: sky, sun and two hills, the pictures' common ground.
 */
$landscape = static function ( int $width, int $height, array $sky, string $near, string $far ) use ( $rgb, $gradient ): GdImage {
	$image = imagecreatetruecolor( $width, $height );
	$gradient( $image, $sky[0], $sky[1] );
	imagefilledellipse( $image, (int) ( $width * 0.78 ), (int) ( $height * 0.24 ), (int) ( $height * 0.22 ), (int) ( $height * 0.22 ), $rgb( $image, '#ffe08a' ) );
	imagefilledellipse( $image, (int) ( $width * 0.25 ), (int) ( $height * 1.05 ), (int) ( $width * 1.1 ), (int) ( $height * 0.85 ), $rgb( $image, $far ) );
	imagefilledellipse( $image, (int) ( $width * 0.85 ), (int) ( $height * 1.12 ), (int) ( $width * 1.0 ), (int) ( $height * 0.7 ), $rgb( $image, $near ) );
	return $image;
};

/**
 * A building's front: the community centre the posts and the video show.
 */
$building = static function ( GdImage $image, float $x, float $y, float $scale ) use ( $rgb ): void {
	$w = (int) ( 520 * $scale );
	$h = (int) ( 300 * $scale );
	$x = (int) $x;
	$y = (int) $y;
	imagefilledrectangle( $image, $x, $y, $x + $w, $y + $h, $rgb( $image, '#f3ede2' ) );
	imagefilledpolygon( $image, array( $x - (int) ( 30 * $scale ), $y, $x + (int) ( $w / 2 ), $y - (int) ( 120 * $scale ), $x + $w + (int) ( 30 * $scale ), $y ), $rgb( $image, '#b5523b' ) );
	for ( $i = 0; $i < 4; $i++ ) {
		$wx = $x + (int) ( ( 40 + $i * 120 ) * $scale );
		imagefilledrectangle( $image, $wx, $y + (int) ( 50 * $scale ), $wx + (int) ( 70 * $scale ), $y + (int) ( 130 * $scale ), $rgb( $image, '#5c8fb8' ) );
	}
	imagefilledrectangle( $image, $x + (int) ( $w / 2 - 45 * $scale ), $y + (int) ( 170 * $scale ), $x + (int) ( $w / 2 + 45 * $scale ), $y + $h, $rgb( $image, '#6b4a2f' ) );
};

/**
 * Text drawn on an image, left-aligned at a baseline.
 */
$write = static function ( GdImage $image, string $text, float $size, int $x, int $y, string $hex, bool $bold = true ) use ( $rgb, $font ): void {
	imagettftext( $image, $size, 0, $x, $y, $rgb( $image, $hex ), $font[ $bold ? 'bold' : 'regular' ], $text );
};

/**
 * Save an image as a JPG or PNG in the work folder and return its path.
 */
$save = static function ( GdImage $image, string $name ) use ( $work ): string {
	$path = $work . '/' . $name;
	str_ends_with( $name, '.png' ) ? imagepng( $image, $path ) : imagejpeg( $image, $path, 86 );
	return $path;
};

/**
 * Run a command and stop the seed when it fails.
 */
$run = static function ( string $command ): void {
	exec( $command . ' 2>&1', $output, $status );
	if ( 0 !== $status ) {
		fwrite( STDERR, "Failed: {$command}\n" . implode( "\n", array_slice( $output, -5 ) ) . "\n" );
		exit( 1 );
	}
};

/**
 * Put a file in the Media Library, as an upload would, and return its id.
 */
$attach = static function ( string $path, string $title, int $parent = 0 ): int {
	$copy = $path . '.upload';
	copy( $path, $copy );
	$id = media_handle_sideload(
		array(
			'name'     => basename( $path ),
			'tmp_name' => $copy,
		),
		$parent,
		$title
	);
	if ( is_wp_error( $id ) ) {
		fwrite( STDERR, 'Could not add ' . basename( $path ) . ': ' . $id->get_error_message() . "\n" );
		exit( 1 );
	}
	return (int) $id;
};

/**
 * Insert an item, stopping the seed with the reason when it is refused.
 */
$item = static function ( array $data ): int {
	$id = ContentItems::insert( $data );
	if ( is_wp_error( $id ) ) {
		fwrite( STDERR, 'Could not add a ' . $data['kind'] . ' item: ' . $id->get_error_message() . "\n" );
		exit( 1 );
	}
	return (int) $id;
};

// The logo panels and issuers show: a mark and the centre's short name.
$logo = imagecreatetruecolor( 480, 160 );
imagesavealpha( $logo, true );
imagefill( $logo, 0, 0, imagecolorallocatealpha( $logo, 0, 0, 0, 127 ) );
imagefilledellipse( $logo, 80, 80, 128, 128, $rgb( $logo, '#1f7a5a' ) );
imagefilledpolygon( $logo, array( 40, 104, 80, 44, 120, 104 ), $rgb( $logo, '#ffffff' ) );
$write( $logo, 'Riverside', 40, 160, 78, '#ffffff' );
$write( $logo, 'COMMUNITY CENTER', 17, 162, 114, '#d7efe5', false );
$logo_id = $attach( $save( $logo, 'riverside-logo.png' ), 'Riverside logo' );

// The pictures.
$open_day = $landscape( 1920, 1080, array( '#6fb7e6', '#cdeaf6' ), '#3d8b47', '#6aae5c' );
$building( $open_day, 700, 520, 1.3 );
$open_day_id = $attach( $save( $open_day, 'open-day.jpg' ), 'Open day' );

$upright = $landscape( 1080, 1920, array( '#f2a65a', '#fbe3b8' ), '#4f7a3a', '#7aa35a' );
$building( $upright, 180, 1180, 1.4 );
$upright_id = $attach( $save( $upright, 'open-day-upright.jpg' ), 'Open day, upright' );

// The posts, each with its featured image, for the post card and the
// ticker, in place of the sample WordPress installs.
foreach ( get_posts( array( 'post_type' => array( 'post', 'page' ), 'name' => '', 'post_status' => 'any', 'numberposts' => -1 ) ) as $sample ) {
	if ( in_array( $sample->post_name, array( 'hello-world', 'sample-page' ), true ) ) {
		wp_delete_post( $sample->ID, true );
	}
}
$category = wp_create_category( 'News' );
$posts    = array(
	array( 'Science fair winners announced', 'Three projects from the after-school club go on to the regional stage in March.', array( '#e98b3a', '#b8442b' ) ),
	array( 'New library hours from Monday', 'The library opens at 8 am on weekdays and stays open until 7 pm on Thursdays.', array( '#2a9d8f', '#1d3557' ) ),
	array( 'Free swimming lessons for children', 'Places for the spring term open on Monday at the reception desk.', array( '#4cc9f0', '#3a0ca3' ) ),
);
foreach ( $posts as $index => $post ) {
	$id = wp_insert_post(
		array(
			'post_title'    => $post[0],
			'post_content'  => $post[1],
			'post_excerpt'  => $post[1],
			'post_status'   => 'publish',
			'post_category' => array( $category ),
			'post_date'     => wp_date( 'Y-m-d H:i:s', time() - ( 3 - $index ) * HOUR_IN_SECONDS ),
		)
	);
	$picture = imagecreatetruecolor( 1600, 1000 );
	$gradient( $picture, $post[2][0], $post[2][1] );
	for ( $i = 0; $i < 7; $i++ ) {
		imagefilledellipse( $picture, 200 + $i * 230, 300 + ( $i % 3 ) * 180, 260, 260, imagecolorallocatealpha( $picture, 255, 255, 255, 100 ) );
	}
	set_post_thumbnail( $id, $attach( $save( $picture, 'post-' . $index . '.jpg' ), $post[0], (int) $id ) );
}

// A page the panel shows itself: a timetable on this site.
$found     = get_page_by_path( 'bus-times' );
$timetable = (string) get_permalink(
	$found ? $found->ID : wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_name'    => 'bus-times',
			'post_title'   => 'Bus times at the main gate',
			'post_content' => '<!-- wp:table --><figure class="wp-block-table"><table><thead><tr><th>Line</th><th>To</th><th>Next</th></tr></thead><tbody><tr><td>12</td><td>Central station</td><td>4 min</td></tr><tr><td>31</td><td>Hospital</td><td>9 min</td></tr><tr><td>47</td><td>University</td><td>14 min</td></tr><tr><td>12</td><td>Central station</td><td>19 min</td></tr></tbody></table></figure><!-- /wp:table -->',
		)
	)
);

// The videos: a slow move over a picture, with a silent sound track, in
// H.264 as the panel asks, and subtitles for the landscape one.
$video = static function ( string $picture, string $out, int $width, int $height, int $seconds ) use ( $run ): string {
	$frames = $seconds * 25;
	$run(
		sprintf(
			'ffmpeg -y -loop 1 -i %s -f lavfi -i anullsrc=r=44100:cl=stereo -t %d -filter_complex %s -map "[v]" -map 1:a -c:v libx264 -pix_fmt yuv420p -profile:v main -preset veryfast -crf 28 -c:a aac -b:a 64k -shortest -movflags +faststart %s',
			escapeshellarg( $picture ),
			$seconds,
			escapeshellarg( "[0:v]scale=4*{$width}:-2,zoompan=z='min(zoom+0.0012,1.25)':x='iw/2-(iw/zoom/2)':y='ih/2-(ih/zoom/2)':d={$frames}:s={$width}x{$height}:fps=25[v]" ),
			escapeshellarg( $out )
		)
	);
	return $out;
};
$hall = imagecreatetruecolor( 1920, 1080 );
$gradient( $hall, '#2b3a55', '#0d1522' );
imagefilledrectangle( $hall, 0, 760, 1920, 1080, $rgb( $hall, '#3a2f28' ) );
imagefilledrectangle( $hall, 260, 260, 900, 700, $rgb( $hall, '#e8e2d6' ) );
$write( $hall, 'RECEPTION', 54, 380, 500, '#2b3a55' );
imagefilledellipse( $hall, 1320, 560, 220, 220, $rgb( $hall, '#d9a066' ) );
imagefilledrectangle( $hall, 1200, 660, 1440, 1080, $rgb( $hall, '#2f6690' ) );
$hall_video = $video( $save( $hall, 'hall.jpg' ), $work . '/how-to-request-a-document.mp4', 1280, 720, 14 );
$hall_id    = $attach( $hall_video, 'How to request a document' );
file_put_contents(
	$work . '/how-to-request-a-document.vtt',
	"WEBVTT\n\n00:00.500 --> 00:04.500\nBring an ID and the form filled in.\n\n00:04.700 --> 00:09.000\nTake a ticket at the entrance totem.\n\n00:09.200 --> 00:14.000\nDocuments are ready in five working days.\n"
);
$subtitle_id = $attach( $work . '/how-to-request-a-document.vtt', 'How to request a document, subtitles' );

$garden       = $landscape( 1080, 1920, array( '#89c2d9', '#e0f2f7' ), '#2d6a4f', '#52b788' );
$phone_video  = $video( $save( $garden, 'garden.jpg' ), $work . '/community-garden.mp4', 720, 1280, 10 );
$phone_id     = $attach( $phone_video, 'Community garden' );

// The music: a short tune, tagged as a track would be.
$run(
	sprintf(
		'ffmpeg -y -f lavfi -i %s -t 90 -af "volume=0.25" -c:a libmp3lame -b:a 96k -metadata title=%s -metadata artist=%s -metadata album=%s %s',
		escapeshellarg( 'sine=frequency=440:sample_rate=44100,aformat=channel_layouts=stereo' ),
		escapeshellarg( 'Morning Light' ),
		escapeshellarg( 'Ana Reis' ),
		escapeshellarg( 'Riverside Sessions' ),
		escapeshellarg( $work . '/morning-light.mp3' )
	)
);
$music_id = $attach( $work . '/morning-light.mp3', 'Morning Light' );

// The logo and the site's posts on every panel.
update_option(
	Settings::OPTION,
	array_merge(
		(array) get_option( Settings::OPTION, array() ),
		array(
			'logo'        => $logo_id,
			'logo_source' => Settings::LOGO_CUSTOM,
		)
	)
);

// The location whose panels play content only, with a forecast kept as the
// weather job would have kept it, so the pictures need no network.
$location = (int) Locations::insert(
	array(
		'name'      => 'Main building',
		'latitude'  => '-23.55',
		'longitude' => '-46.63',
	)
);
$forecast = (array) get_option( Weather::OPTION, array() );
$forecast[ (string) Weather::keyOf( Locations::find( $location ) ) ] = array(
	'fetched_at'  => time(),
	'tried_at'    => time(),
	'temperature' => 27,
	'high'        => 29,
	'low'         => 19,
	'code'        => 1,
	'day'         => true,
);
update_option( Weather::OPTION, $forecast, false );

// Two panels: the lobby's TV and the lift's upright screen. Each plays its
// own items; music and the ticker play in the lobby.
$panels = array();
foreach (
	array(
		'lobby' => array( 'Lobby TV', 'landscape' ),
		'lift'  => array( 'Lift, ground floor', 'portrait' ),
	) as $key => $panel
) {
	$pairing = Pairing::create( 'panel', $location, $panel[0], 1, time() );
	$claimed = is_array( $pairing ) ? Pairing::claim( $pairing['code'], '192.0.2.' . ( 40 + count( $panels ) ), time() ) : $pairing;
	$device  = is_array( $claimed ) ? DeviceAuth::authenticate( $claimed['token'], time() ) : null;
	if ( ! is_array( $device ) ) {
		fwrite( STDERR, "Could not pair {$panel[0]}.\n" );
		exit( 1 );
	}
	$id    = (int) $device['device']['id'];
	$saved = Config::save(
		$id,
		array(
			'layout'      => Config::LAYOUT_CONTENT_ONLY,
			'orientation' => $panel[1],
			'now_playing' => true,
			'dark_closed' => false,
		)
	);
	if ( is_wp_error( $saved ) ) {
		fwrite( STDERR, 'Could not set up ' . $panel[0] . ': ' . $saved->get_error_message() . "\n" );
		exit( 1 );
	}
	$panels[ $key ]            = $id;
	$tokens[ 'sign_' . $key ]  = $claimed['token'];
	$tokens[ 'sign_' . $key . '_id' ] = $id;
}
$tokens['sign_location'] = $location;

$base = array( 'location_id' => $location );
$on   = static fn( string $key ): array => array( 'panels' => (string) $panels[ $key ] );

// The lobby: an image, a video, a post, a web page and a countdown, with
// the ticker and the music.
$item(
	$base + $on( 'lobby' ) + array(
		'kind'           => ContentItems::KIND_IMAGE,
		'attachment_id'  => $open_day_id,
		'duration'       => 6,
		'image_fit'      => ContentItems::FIT_COVER,
		'caption_title'  => 'Open day on Saturday',
		'caption_text'   => 'Visit the labs and the library, 9 am to 1 pm.',
		'caption_ground' => ContentItems::GROUND_FADE,
	)
);
$item(
	$base + $on( 'lobby' ) + array(
		'kind'           => ContentItems::KIND_VIDEO,
		'attachment_id'  => $hall_id,
		'image_fit'      => ContentItems::FIT_COVER,
		'caption_title'  => 'How to request a document',
		'caption_ground' => ContentItems::GROUND_FADE,
		'subtitle_id'    => $subtitle_id,
		'subtitle_color' => ContentItems::SUBTITLE_YELLOW,
		'subtitle_size'  => ContentItems::SUBTITLE_LARGE,
	)
);
$item(
	$base + $on( 'lobby' ) + array(
		'kind'       => ContentItems::KIND_POST,
		'post_count' => 1,
		'duration'   => 6,
	)
);
$item(
	$base + $on( 'lobby' ) + array(
		'kind'     => ContentItems::KIND_PAGE,
		'url'      => $timetable,
		'duration' => 6,
	)
);
$item(
	$base + $on( 'lobby' ) + array(
		'kind'           => ContentItems::KIND_COUNTDOWN,
		'caption_title'  => 'Enrolment closes in',
		'caption_text'   => 'Friday, 6 pm',
		'countdown_at'   => wp_date( 'Y-m-d 18:00:00', time() + 3 * DAY_IN_SECONDS ),
		'countdown_show' => ContentItems::COUNTDOWN_HOURS,
		'card_image'     => $open_day_id,
		'duration'       => 6,
	)
);
$item(
	$base + $on( 'lobby' ) + array(
		'kind'       => ContentItems::KIND_TICKER,
		'post_count' => 3,
	)
);
$item(
	$base + $on( 'lobby' ) + array(
		'kind'          => ContentItems::KIND_MUSIC,
		'attachment_id' => $music_id,
	)
);

// The lift: the same open day upright, a phone video, a text and a link card.
$item(
	$base + $on( 'lift' ) + array(
		'kind'           => ContentItems::KIND_IMAGE,
		'attachment_id'  => $upright_id,
		'duration'       => 6,
		'image_fit'      => ContentItems::FIT_COVER,
		'caption_title'  => 'Open day on Saturday',
		'caption_text'   => '9 am to 1 pm',
		'caption_ground' => ContentItems::GROUND_FADE,
	)
);
$item(
	$base + $on( 'lift' ) + array(
		'kind'           => ContentItems::KIND_VIDEO,
		'attachment_id'  => $phone_id,
		'image_fit'      => ContentItems::FIT_BLUR,
		'caption_title'  => 'Our community garden',
		'caption_ground' => ContentItems::GROUND_FADE,
	)
);
$item(
	$base + $on( 'lift' ) + array(
		'kind'          => ContentItems::KIND_TEXT,
		'caption_title' => 'This lift is serviced on Sunday',
		'caption_text'  => 'From 8 am to noon. Please use the lift by the library.',
		'duration'      => 6,
	)
);
$item(
	$base + $on( 'lift' ) + array(
		'kind'          => ContentItems::KIND_LINK,
		'url'           => 'https://wifi.example.org/',
		'caption_title' => 'Wi-Fi for visitors',
		'caption_text'  => 'Point your phone\'s camera at the code.',
		'duration'      => 6,
	)
);

file_put_contents( $argv[2], wp_json_encode( $tokens ) );
array_map( 'unlink', glob( $work . '/*' ) ?: array() );
rmdir( $work );
echo "Signage added. Tokens in {$argv[2]}.\n";
