<?php
/**
 * The device page.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Devices;

use WaitCast\Color;
use WaitCast\Fit;
use WaitCast\Format;
use WaitCast\Content\Streams;
use WaitCast\Follow\Qr;
use WaitCast\Issuer\PrinterProfiles;
use WaitCast\Issuer\Printing;
use WaitCast\Panel\Layouts;
use WaitCast\Panel\Voice;
use WaitCast\Panel\Signal;
use WaitCast\Plugin;
use WaitCast\Rest\DevicesController;
use WaitCast\Settings;

/**
 * `/waitcast/device/`: the one address an issuer or a panel opens.
 *
 * It is a document of its own, without the theme: the page prints only its
 * own stylesheet and scripts, so a theme or another plugin cannot restyle a
 * kiosk nobody watches. Unpaired, it shows the pairing screen; paired, the
 * script opens the app of the device's kind. The token lives in the browser,
 * so the page itself is the same for every visitor, holds no data and is
 * never cached, which keeps the script and the markup of one release.
 *
 * Site PWA is optional. When it lends its device library, the page asks for
 * it, and the script keeps the screen on and enters fullscreen on the first
 * tap; without it, the page works in a browser window.
 */
final class DevicePage {

	/**
	 * The query variable the rewrite rule sets.
	 */
	public const QUERY_VAR = 'waitcast_device';

	/**
	 * The page's path under the site.
	 */
	public const PATH = 'waitcast/device';

	/**
	 * The revision of every rewrite rule the plugin adds: this page's and the
	 * follow page's ({@see \WaitCast\Follow\FollowPage}, added just before the flush
	 * below). Bump it when one changes: an update from GitHub runs no
	 * activation hook, and the stored revision falling behind is what flushes
	 * them.
	 */
	public const REWRITE_REVISION = 3;

	/**
	 * The query variable's value for the page's web app manifest.
	 */
	public const MANIFEST = 'manifest';

	/**
	 * The manifest's file name under the page's path.
	 */
	public const MANIFEST_FILE = 'manifest.webmanifest';

	/**
	 * The background and theme colour of the installed app: the brand
	 * icon's ground, which the boot screen also uses.
	 */
	public const APP_COLOR = '#0f1720';

	/**
	 * The option holding the revision of the rules last flushed.
	 */
	public const REWRITE_OPTION = 'waitcast_rewrite_revision';

	/**
	 * Site PWA's device library contract version this page speaks.
	 */
	public const SITE_PWA_API = 1;

	/**
	 * The loudness measurement's script handle (#318), which the panel's
	 * content and voice, and the Sound card's test call, depend on.
	 */
	public const LOUDNESS_HANDLE = 'waitcast-loudness';

	/**
	 * Hook the rule on `init` (rules are added there, before WordPress parses
	 * the request), the query variable, and the render on `template_redirect`
	 * at priority 1, ahead of `redirect_canonical()` at 10, so the page is
	 * never redirected to a theme URL.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'rules' ) );
		add_filter( 'query_vars', array( self::class, 'queryVars' ) );
		add_action( 'template_redirect', array( self::class, 'render' ), 1 );
	}

	/**
	 * Add the rewrite rule, and flush the rules once per revision.
	 */
	public static function rules(): void {
		add_rewrite_rule( '^' . self::PATH . '/?$', 'index.php?' . self::QUERY_VAR . '=1', 'top' );
		add_rewrite_rule( '^' . self::PATH . '/' . preg_quote( self::MANIFEST_FILE, '/' ) . '$', 'index.php?' . self::QUERY_VAR . '=' . self::MANIFEST, 'top' );
		if ( (int) get_option( self::REWRITE_OPTION, 0 ) !== self::REWRITE_REVISION ) {
			flush_rewrite_rules( false );
			update_option( self::REWRITE_OPTION, self::REWRITE_REVISION, true );
		}
	}

	/**
	 * Declare the query variable.
	 *
	 * @param array<int, string> $vars Public query variables.
	 * @return array<int, string>
	 */
	public static function queryVars( array $vars ): array {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * The page's address.
	 */
	public static function url(): string {
		return home_url( '/' . self::PATH . '/' );
	}

	/**
	 * The revision of the page a device runs (#278): the plugin's version
	 * with the time of the device script, and Site PWA's version while the
	 * page loads its device library. Every device route sends it, so a
	 * device running an older page notices and reloads at a safe moment.
	 * The file's time moves with every deploy to testes too, where the
	 * version stays the same for a whole batch.
	 */
	public static function revision(): string {
		$revision = Plugin::assetVersion( 'js/device.js' );
		if ( self::sitePwa() && defined( 'SITE_PWA_VERSION' ) && is_string( SITE_PWA_VERSION ) ) {
			$revision .= '+' . SITE_PWA_VERSION;
		}
		return $revision;
	}

	/**
	 * The address of the page's web app manifest.
	 */
	public static function manifestUrl(): string {
		return home_url( '/' . self::PATH . '/' . self::MANIFEST_FILE );
	}

	/**
	 * The web app manifest that makes the page installable (#279).
	 *
	 * Chrome lets an app installed on a desktop play sound without a tap,
	 * which a panel on a PC wired to a TV needs after every load. Site PWA's
	 * app does not cover this page, whose address is outside its scope, so
	 * the page is an app of its own, scoped to itself: it is linked from this
	 * page only, and installing it adds nothing to the rest of the site.
	 *
	 * @return array<string, mixed>
	 */
	public static function manifest(): array {
		$icons = Plugin::url() . 'assets/img/brand/';
		return array(
			'id'               => self::url(),
			'name'             => 'WaitCast',
			'short_name'       => 'WaitCast',
			'description'      => __( 'A WaitCast panel or issuer, paired to this site.', 'waitcast' ),
			'lang'             => get_bloginfo( 'language' ),
			'start_url'        => self::url(),
			'scope'            => self::url(),
			'display'          => 'fullscreen',
			'background_color' => self::APP_COLOR,
			'theme_color'      => self::APP_COLOR,
			'icons'            => array(
				array(
					'src'   => $icons . 'icon-192.png',
					'sizes' => '192x192',
					'type'  => 'image/png',
				),
				array(
					'src'   => $icons . 'icon-512.png',
					'sizes' => '512x512',
					'type'  => 'image/png',
				),
				array(
					'src'   => $icons . 'icon.svg',
					'sizes' => 'any',
					'type'  => 'image/svg+xml',
				),
			),
		);
	}

	/**
	 * Print the page, or its manifest, and stop, when the request is for it.
	 */
	public static function render(): void {
		if ( self::manifestRequested() ) {
			nocache_headers();
			header( 'Content-Type: application/manifest+json; charset=utf-8' );
			header( 'X-Robots-Tag: noindex, nofollow' );
			echo (string) wp_json_encode( self::manifest(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON, encoded by wp_json_encode().
			exit;
		}
		if ( ! self::requested() ) {
			return;
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		echo self::document(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the template escapes every value it prints.
		exit;
	}

	/**
	 * Whether the current request is for the page.
	 */
	public static function requested(): bool {
		return '1' === (string) get_query_var( self::QUERY_VAR );
	}

	/**
	 * Whether the current request is for the page's manifest.
	 */
	public static function manifestRequested(): bool {
		return self::MANIFEST === (string) get_query_var( self::QUERY_VAR );
	}

	/**
	 * The page's markup: the template with this page's assets.
	 */
	public static function document(): string {
		self::enqueue();
		ob_start();
		require Plugin::dir() . 'templates/device.php';
		return (string) ob_get_clean();
	}

	/**
	 * Whether Site PWA lends a version of its device library this page speaks.
	 */
	public static function sitePwa(): bool {
		return (int) apply_filters( 'site_pwa_device_api', 0 ) >= self::SITE_PWA_API; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Site PWA's filter, which answers its contract version.
	}

	/**
	 * Register and enqueue the page's stylesheet and script, and Site PWA's
	 * library first when it is there.
	 */
	private static function enqueue(): void {
		if ( self::sitePwa() ) {
			do_action( 'site_pwa_device' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Site PWA's action, which loads its device library.
		}
		wp_enqueue_style( 'waitcast-device', Plugin::asset( 'css/device.css' ), array(), Plugin::assetVersion( 'css/device.css' ) );
		Format::registerScript();
		Color::registerScript();
		Fit::registerScript();
		wp_enqueue_script( 'waitcast-device', Plugin::asset( 'js/device.js' ), array(), Plugin::assetVersion( 'js/device.js' ), true );
		wp_localize_script(
			'waitcast-device',
			'waitcastDevice',
			array(
				'rest'     => esc_url_raw( rest_url( DevicesController::NAMESPACE . '/' ) ),
				'version'  => Plugin::VERSION,
				'revision' => self::revision(),
				'alphabet' => Pairing::ALPHABET,
				'length'   => Pairing::CODE_LENGTH,
				'strings'  => array(
					'pairing'  => __( 'Pairing…', 'waitcast' ),
					'failed'   => __( 'The site could not be reached. Check the connection and try again.', 'waitcast' ),
					'short'    => __( 'Type the whole code.', 'waitcast' ),
					'unpaired' => __( 'This device is no longer paired. Ask a manager for a new code.', 'waitcast' ),
					'issuer'   => __( 'Ticket issuer', 'waitcast' ),
					'panel'    => __( 'Panel', 'waitcast' ),
				),
			)
		);
		self::enqueueIssuer();
		self::enqueuePanel();
	}

	/**
	 * The panel app (#28). Like the issuer's, it loads on every device page
	 * and starts only for a panel. The logo is the theme's custom logo, or
	 * the site icon, or none, when the site's name stands in.
	 */
	private static function enqueuePanel(): void {
		wp_enqueue_style( 'waitcast-panel', Plugin::asset( 'css/panel.css' ), array( 'waitcast-device' ), Plugin::assetVersion( 'css/panel.css' ) );
		// A layout's own look (#777), after the panel's, for every layout the
		// page prints: a panel switches layout without reloading.
		Layouts::enqueueStyles();
		// What the panel showed (#649), counted by the board and the content player alike.
		wp_register_script( 'waitcast-panel-plays', Plugin::asset( 'js/panel-plays.js' ), array( 'waitcast-device' ), Plugin::assetVersion( 'js/panel-plays.js' ), true );
		// The change signal both the board and the content player read (#687).
		Signal::registerScript();
		wp_enqueue_script( 'waitcast-panel', Plugin::asset( 'js/panel.js' ), array( 'waitcast-device', 'waitcast-panel-plays', Signal::SCRIPT, Color::SCRIPT, Fit::SCRIPT ), Plugin::assetVersion( 'js/panel.js' ), true );
		wp_localize_script(
			'waitcast-panel',
			'waitcastPanel',
			array(
				'locale'   => str_replace( '_', '-', get_locale() ),
				'timezone' => wp_timezone_string(),
				'logo'     => esc_url_raw( self::logo() ),
				'site'     => get_bloginfo( 'name' ),
				// The content's volume, 0–1, for the music and the videos
				// with sound (#283); read when the page loads, as the voice's.
				'volume'   => Settings::contentVolume() / 100,
				// The loading screen's mark (#307): the logo above, or
				// WaitCast's own, which the template prints.
				'loading'  => Settings::loadingLogo() && '' !== self::logo(),
				// hls.js (#652), loaded only for an HLS stream the browser
				// cannot play itself.
				'hls'      => Streams::hlsUrl(),
			)
		);
		// The content player (#34) takes the stage the panel hands over and
		// reads the site's timezone from `waitcastPanel`; a post's card (#100)
		// draws its code through the QR script.
		Qr::register();
		// The loudness measurement (#318), shared by the content and the
		// voice's chime file.
		wp_register_script( self::LOUDNESS_HANDLE, Plugin::asset( 'js/loudness.js' ), array(), Plugin::assetVersion( 'js/loudness.js' ), true );
		// An online video's player (#652), driven by the content player.
		wp_register_script( 'waitcast-panel-stream', Plugin::asset( 'js/panel-stream.js' ), array(), Plugin::assetVersion( 'js/panel-stream.js' ), true );
		wp_register_script( 'waitcast-panel-ticker', Plugin::asset( 'js/panel-ticker.js' ), array(), Plugin::assetVersion( 'js/panel-ticker.js' ), true );
		wp_register_script( 'waitcast-panel-plan', Plugin::asset( 'js/panel-plan.js' ), array(), Plugin::assetVersion( 'js/panel-plan.js' ), true );
		wp_register_script( 'waitcast-panel-music', Plugin::asset( 'js/panel-music.js' ), array(), Plugin::assetVersion( 'js/panel-music.js' ), true );
		wp_register_script( 'waitcast-panel-cards', Plugin::asset( 'js/panel-cards.js' ), array( Color::SCRIPT ), Plugin::assetVersion( 'js/panel-cards.js' ), true );
		wp_enqueue_script( 'waitcast-panel-content', Plugin::asset( 'js/panel-content.js' ), array( 'waitcast-panel', 'waitcast-panel-stream', 'waitcast-panel-ticker', 'waitcast-panel-cards', 'waitcast-panel-music', 'waitcast-panel-plan', Qr::HANDLE, self::LOUDNESS_HANDLE, Signal::SCRIPT, Format::SCRIPT ), Plugin::assetVersion( 'js/panel-content.js' ), true );
		// The diagnostic card (#292) hears the panel's `waitcast:diagnostic`.
		wp_enqueue_script( 'waitcast-panel-diagnostic', Plugin::asset( 'js/panel-diagnostic.js' ), array( 'waitcast-panel', Format::SCRIPT ), Plugin::assetVersion( 'js/panel-diagnostic.js' ), true );
		// The voice (#30) follows the panel, whose `waitcast:call` it hears,
		// and plays an emergency's alert tone (#253).
		wp_enqueue_script( 'waitcast-alert-tones', Plugin::asset( 'js/alert-tones.js' ), array(), Plugin::assetVersion( 'js/alert-tones.js' ), true );
		wp_enqueue_script( 'waitcast-panel-voice', Plugin::asset( 'js/panel-voice.js' ), array( 'waitcast-panel', 'waitcast-alert-tones', self::LOUDNESS_HANDLE ), Plugin::assetVersion( 'js/panel-voice.js' ), true );
		wp_localize_script(
			'waitcast-panel-voice',
			'waitcastVoice',
			array(
				'phrases' => Voice::phrases(),
				'chime'   => Voice::chime(),
				// The chime's volume, 0–1 (#283); the voice and the emergency
				// tones play at full scale (#320).
				'volume'  => Settings::chimeVolume() / 100,
				// The ticket a test call from Devices says (#321).
				'test'    => _x( 'A012', 'the ticket of a test call', 'waitcast' ),
			)
		);
	}

	/**
	 * The address of the logo a panel and an issuer show: the one chosen on
	 * WaitCast → Settings → General (#152), or the site's own.
	 */
	public static function logo(): string {
		$chosen = Settings::logo();
		$url    = $chosen > 0 ? wp_get_attachment_image_url( $chosen, 'medium' ) : false;
		return is_string( $url ) && '' !== $url ? $url : self::siteLogo();
	}

	/**
	 * The site's own logo: the theme's custom logo, or the site icon, or empty.
	 */
	public static function siteLogo(): string {
		$custom = (int) get_theme_mod( 'custom_logo' );
		$url    = $custom > 0 ? wp_get_attachment_image_url( $custom, 'medium' ) : false;
		return is_string( $url ) && '' !== $url ? $url : get_site_icon_url( 256 );
	}

	/**
	 * The issuer app. It loads on every device page, because which kind the
	 * device is lives in the browser, and it starts only for an issuer.
	 */
	private static function enqueueIssuer(): void {
		wp_enqueue_style( 'waitcast-issuer', Plugin::asset( 'css/issuer.css' ), array( 'waitcast-device' ), Plugin::assetVersion( 'css/issuer.css' ) );
		// The follow QR (#40) on the ticket screen, and the change signal (#520).
		Qr::register();
		Signal::registerScript();
		// The printer panel (#599) and the paper it prints, whose QR image
		// is drawn by the encoder (#610); it loads before the issuer, so it
		// hears the first state the issuer applies.
		wp_register_script( 'waitcast-escpos', Plugin::asset( 'js/escpos.js' ), array( Qr::ENCODER, Format::SCRIPT ), Plugin::assetVersion( 'js/escpos.js' ), true );
		wp_register_script( 'waitcast-printer-link', Plugin::asset( 'js/printer-link.js' ), array(), Plugin::assetVersion( 'js/printer-link.js' ), true );
		wp_register_script( 'waitcast-issuer-printer', Plugin::asset( 'js/issuer-printer.js' ), array( 'waitcast-device', 'waitcast-escpos', 'waitcast-printer-link', Format::SCRIPT ), Plugin::assetVersion( 'js/issuer-printer.js' ), true );
		wp_localize_script(
			'waitcast-issuer-printer',
			'waitcastPrinter',
			array(
				'locale'   => str_replace( '_', '-', get_locale() ),
				'timezone' => wp_timezone_string(),
				// Where the local bridge is downloaded from (#605).
				'bridge'   => Printing::bridgeDownloads(),
				'strings'  => array(
					'checking'      => __( 'Checking the code…', 'waitcast' ),
					'failed'        => __( 'The code could not be checked. Try again.', 'waitcast' ),
					'none'          => __( 'No printer connected', 'waitcast' ),
					'unavailable'   => __( 'Not available on this tablet', 'waitcast' ),
					'priority'      => _x( 'Priority', "a ticket's kind on a panel", 'waitcast' ),
					'testBanner'    => __( '*** TEST PRINT ***', 'waitcast' ),
					'testInvalid'   => __( 'Not a valid ticket', 'waitcast' ),
					// The table test's words (#610) print without accents, so they read
					// right whatever table the printer is on.
					'tablesTitle'   => __( 'CODE TABLE TEST', 'waitcast' ),
					'tablesBefore'  => __( 'Note the number of the line whose accents print right.', 'waitcast' ),
					'tablesAfter'   => __( 'Type that number in Devices > the issuer > Table number, save, and print a test.', 'waitcast' ),
					/* translators: 1: the table number the issuer prints with now, 2: its printer brand. */
					'tablesSaved'   => __( 'Saved now: table %1$s, brand %2$s. If line %1$s prints right, nothing needs changing.', 'waitcast' ),
					'tablesBrands'  => array_combine( PrinterProfiles::ids(), array_map( array( PrinterProfiles::class, 'label' ), PrinterProfiles::ids() ) ),
					'connected'     => __( 'Connected', 'waitcast' ),
					'ready'         => __( 'Printer ready', 'waitcast' ),
					'noPaper'       => __( 'The printer is out of paper', 'waitcast' ),
					'lost'          => __( 'The printer was disconnected. Connect it again.', 'waitcast' ),
					'connecting'    => __( 'Connecting…', 'waitcast' ),
					'connectFailed' => __( 'The printer could not be connected. Check that it is on and try again.', 'waitcast' ),
					'noSample'      => __( 'Nothing to print: this location has no active service.', 'waitcast' ),
					/* translators: %s: the local bridge's version, such as "1.8.0". */
					'bridgeFound'   => __( 'Bridge %s found', 'waitcast' ),
					'bridgeMissing' => __( 'Bridge not found on this computer', 'waitcast' ),
					/* translators: %s: the local bridge's version, such as "1.8.0". */
					'bridgeOld'     => __( 'Bridge %s is out of date. Download the new one below and open it to update.', 'waitcast' ),
					'searching'     => __( 'Looking for the bridge…', 'waitcast' ),
					'noPrinters'    => __( 'The bridge sees no printer. Install the printer on this computer first.', 'waitcast' ),
					'receipt'       => __( 'Receipt', 'waitcast' ),
					'showAll'       => __( 'Show all printers', 'waitcast' ),
					/* translators: %d: how many printers are hidden, one or more. */
					'showHidden'    => __( 'Show all printers (hidden: %d)', 'waitcast' ),
					'showReceipt'   => __( 'Show receipt printers only', 'waitcast' ),
					'chooseFailed'  => __( 'The bridge could not take that printer. Search again and choose it once more.', 'waitcast' ),
					'ports'         => array(
						'usb'      => __( 'USB', 'waitcast' ),
						'network'  => __( 'Network', 'waitcast' ),
						'serial'   => __( 'Serial', 'waitcast' ),
						'parallel' => __( 'Parallel', 'waitcast' ),
						'virtual'  => __( 'Virtual', 'waitcast' ),
						'other'    => __( 'Other', 'waitcast' ),
					),
				),
			)
		);
		wp_enqueue_script( 'waitcast-issuer', Plugin::asset( 'js/issuer.js' ), array( 'waitcast-device', Qr::HANDLE, 'waitcast-issuer-printer', Signal::SCRIPT, Format::SCRIPT, Color::SCRIPT ), Plugin::assetVersion( 'js/issuer.js' ), true );
		wp_localize_script(
			'waitcast-issuer',
			'waitcastIssuer',
			array(
				'locale'   => str_replace( '_', '-', get_locale() ),
				'timezone' => wp_timezone_string(),
				'logo'     => esc_url_raw( self::logo() ),
				'site'     => get_bloginfo( 'name' ),
				'strings'  => array(
					/* translators: 1: the step's number, 2: the number of steps. */
					'step'             => __( 'Step %1$d of %2$d', 'waitcast' ),
					'general'          => __( 'General', 'waitcast' ),
					'priority'         => __( 'Priority', 'waitcast' ),
					'noWait'           => __( 'No wait now', 'waitcast' ),
					/* translators: %d: minutes. */
					'waitAbout'        => __( 'Estimated wait: about %d min', 'waitcast' ),
					'aheadNone'        => __( 'Your ticket is next', 'waitcast' ),
					'aheadOne'         => __( '1 person ahead of you', 'waitcast' ),
					/* translators: %d: people ahead, two or more. */
					'aheadMany'        => __( '%d people ahead of you', 'waitcast' ),
					/* translators: %d: minutes. */
					'estimate'         => __( 'estimated wait of about %d min', 'waitcast' ),
					/* translators: %s: the day and time tickets are issued again. */
					'closedAt'         => __( 'Tickets are issued again on %s.', 'waitcast' ),
					'closedUnknown'    => __( 'Tickets are not being issued now.', 'waitcast' ),
					'noLocation'       => __( 'This issuer has no location. Ask a manager to set one.', 'waitcast' ),
					'noServices'       => __( 'No service is taking tickets now.', 'waitcast' ),
					'servicesOne'      => __( '1 service', 'waitcast' ),
					/* translators: %d: services, two or more. */
					'servicesMany'     => __( '%d services', 'waitcast' ),
					/* translators: %d: minutes. */
					'sectorWait'       => __( 'wait about %d min', 'waitcast' ),
					/* translators: %s: when it opens again, such as "at 14:00" or "tomorrow at 08:00". */
					'sectorOpens'      => __( 'Closed now · opens %s', 'waitcast' ),
					'sectorClosed'     => __( 'Closed now', 'waitcast' ),
					'nameShort'        => __( 'Type your full name, with at least a first and a last name.', 'waitcast' ),
					'issuing'          => __( 'Issuing…', 'waitcast' ),
					'rate'             => __( 'Wait a moment before issuing another ticket.', 'waitcast' ),
					'failed'           => __( 'The ticket could not be issued. Try again.', 'waitcast' ),
					/* translators: %d: seconds. */
					'returning'        => __( 'This screen returns to the start in %d s.', 'waitcast' ),
					'reading'          => __( 'Reading the booking…', 'waitcast' ),
					'readFailed'       => __( 'The booking could not be read. Try again.', 'waitcast' ),
					'scanHint'         => __( 'Point the camera at the QR code on your booking.', 'waitcast' ),
					'cameraFailed'     => __( 'The camera could not be opened. Hold the code to the reader.', 'waitcast' ),
					/* translators: %s: the booked name, shortened. */
					'bookingFor'       => __( 'Booking: %s', 'waitcast' ),
					'bookNone'         => __( 'No booking can be made here now.', 'waitcast' ),
					'freeOne'          => __( '1 place free', 'waitcast' ),
					/* translators: %d: free places, two or more. */
					'freeMany'         => __( '%d places free', 'waitcast' ),
					/* translators: 1: start time, 2: end time. */
					'timeRange'        => __( '%1$s to %2$s', 'waitcast' ),
					'loading'          => __( 'Loading…', 'waitcast' ),
					'loadFailed'       => __( 'This list could not be loaded. Try again.', 'waitcast' ),
					'noDays'           => __( 'No day has a free place now.', 'waitcast' ),
					'noSlots'          => __( 'No time has a free place on this day. Go back and choose another day.', 'waitcast' ),
					'emailInvalid'     => __( 'Type a valid e-mail address.', 'waitcast' ),
					'documentInvalid'  => __( 'Type the CPF (11 digits) or the RF (7 digits).', 'waitcast' ),
					'lookingUp'        => __( 'Looking for this CPF or RF…', 'waitcast' ),
					'consentNeeded'    => __( 'Tick the box to agree before booking.', 'waitcast' ),
					'booking'          => __( 'Booking…', 'waitcast' ),
					'bookRate'         => __( 'Too many bookings from this issuer. Try again later.', 'waitcast' ),
					'bookFailed'       => __( 'The booking could not be made. Try again.', 'waitcast' ),
					'booked'           => __( 'Booking confirmed', 'waitcast' ),
					'bookedPending'    => __( 'Booking awaiting approval', 'waitcast' ),
					'bookedWaitlist'   => __( 'On the waiting list', 'waitcast' ),
					'receiptSent'      => __( 'The booking was sent to your e-mail.', 'waitcast' ),
					'receiptPending'   => __( 'You receive the answer by e-mail.', 'waitcast' ),
					'receiptWaitlist'  => __( 'You are told by e-mail if a place opens.', 'waitcast' ),
					'entryChip'        => __( 'Entry', 'waitcast' ),
					'photoUnavailable' => __( 'The camera could not be opened. Ask at the reception.', 'waitcast' ),
					'photoFailed'      => __( 'The photo could not be taken. Try again.', 'waitcast' ),
					'photoNeeded'      => __( 'Take the photo to go on.', 'waitcast' ),
					'recording'        => __( 'Recording…', 'waitcast' ),
					'recordFailed'     => __( 'The entry could not be recorded. Try again.', 'waitcast' ),
				),
			)
		);
	}
}
