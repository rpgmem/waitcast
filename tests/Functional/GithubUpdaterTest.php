<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Plugin;
use WaitCast\Update\GithubUpdater;
use WP_UnitTestCase;

/**
 * The updater inside a real WordPress, with GitHub answered by
 * `pre_http_request`, so no test reaches the network.
 *
 * @covers \WaitCast\Update\GithubUpdater
 */
final class GithubUpdaterTest extends WP_UnitTestCase {

	private const ZIP = 'https://github.com/rpgmem/waitcast/releases/download/v9.0.0/waitcast-9.0.0.zip';

	/** @var list<string> URLs requested. */
	private array $requested = array();

	/** @var array<string, array{code: int, body: string, etag?: string}|null> Response per URL fragment; null = WP_Error. */
	private array $responses = array();

	protected function setUp(): void {
		parent::setUp();
		delete_site_transient( GithubUpdater::CACHE_KEY );
		$this->requested = array();
		$this->responses = array(
			'api.github.com'            => array(
				'code' => 200,
				'body' => (string) wp_json_encode( $this->release() ),
				'etag' => '"abc"',
			),
			'raw.githubusercontent.com' => array(
				'code' => 200,
				'body' => "=== WaitCast ===\nRequires at least: 6.8\nTested up to: 6.9\nRequires PHP: 8.3\n\n== Upgrade Notice ==\n\n= 9.0.0 =\nA <b>big</b> release.\n\nMore prose.\n",
			),
		);
		add_filter( 'pre_http_request', array( $this, 'fakeHttp' ), 10, 3 );
	}

	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'fakeHttp' ), 10 );
		delete_site_transient( GithubUpdater::CACHE_KEY );
		parent::tearDown();
	}

	/**
	 * @param mixed                $pre  Short-circuit value.
	 * @param array<string, mixed> $args Request args.
	 * @param string               $url  Requested URL.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function fakeHttp( $pre, $args, $url ) {
		$this->requested[] = $url;
		foreach ( $this->responses as $fragment => $response ) {
			if ( false !== strpos( $url, $fragment ) ) {
				if ( null === $response ) {
					return new \WP_Error( 'http', 'down' );
				}
				// download_url() streams to a temporary file; write the body
				// there, as the transport would.
				if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
					file_put_contents( (string) $args['filename'], $response['body'] );
				}
				return array(
					'headers'  => array( 'etag' => $response['etag'] ?? '' ),
					'body'     => $response['body'],
					'response' => array( 'code' => $response['code'], 'message' => '' ),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		}
		return new \WP_Error( 'http', 'unexpected ' . $url );
	}

	public function test_a_newer_release_is_offered_with_its_own_compatibility(): void {
		$result = GithubUpdater::checkForUpdate( $this->transient( Plugin::VERSION ) );
		$entry  = $result->response[ plugin_basename( Plugin::file() ) ];

		self::assertSame( '9.0.0', $entry->new_version );
		self::assertSame( self::ZIP, $entry->package );
		self::assertSame( '6.9', $entry->tested );
		self::assertSame( '8.3', $entry->requires_php );
		self::assertSame( 'A big release.', $entry->upgrade_notice );
	}

	public function test_a_current_install_goes_to_no_update(): void {
		$result = GithubUpdater::checkForUpdate( $this->transient( '9.0.0' ) );
		self::assertArrayNotHasKey( plugin_basename( Plugin::file() ), $result->response );
		self::assertSame( '9.0.0', $result->no_update[ plugin_basename( Plugin::file() ) ]->new_version );
	}

	public function test_the_zip_is_chosen_never_the_standalone_html(): void {
		$parsed = GithubUpdater::parseRelease( $this->release() );
		self::assertSame( self::ZIP, $parsed['package'] );
		self::assertSame( str_repeat( 'a', 64 ), $parsed['sha256'] );
	}

	public function test_the_bridge_programs_beside_the_zip_are_never_chosen(): void {
		// A release since #605 also carries the local bridge, listed first.
		$release = $this->release();
		$bridge  = array();
		foreach ( array( 'windows-amd64.exe', 'linux-amd64' ) as $suffix ) {
			$bridge[] = array(
				'name'                 => 'waitcast-bridge-9.0.0-' . $suffix,
				'browser_download_url' => 'https://github.com/rpgmem/waitcast/releases/download/v9.0.0/waitcast-bridge-9.0.0-' . $suffix,
				'digest'               => 'sha256:' . str_repeat( 'c', 64 ),
			);
		}
		$release['assets'] = array_merge( $bridge, $release['assets'] );
		$parsed            = GithubUpdater::parseRelease( $release );
		self::assertSame( self::ZIP, $parsed['package'] );
		self::assertSame( str_repeat( 'a', 64 ), $parsed['sha256'] );

		$release['assets'] = $bridge;
		self::assertNull( GithubUpdater::parseRelease( $release ), 'A release with only the bridge offers no plugin update.' );
	}

	public function test_a_release_without_the_zip_offers_nothing(): void {
		$release           = $this->release();
		$release['assets'] = array_slice( $release['assets'], 0, 1 );
		self::assertNull( GithubUpdater::parseRelease( $release ) );
	}

	public function test_a_scan_that_is_not_a_real_one_is_left_alone(): void {
		$transient = new \stdClass();
		self::assertSame( $transient, GithubUpdater::checkForUpdate( $transient ) );
		self::assertSame( array(), $this->requested );
	}

	public function test_the_release_is_cached(): void {
		GithubUpdater::checkForUpdate( $this->transient( Plugin::VERSION ) );
		$count = count( $this->requested );
		GithubUpdater::checkForUpdate( $this->transient( Plugin::VERSION ) );
		self::assertCount( $count, $this->requested, 'A second scan within the TTL fetched again.' );
	}

	public function test_github_down_breaks_nothing(): void {
		$this->responses['api.github.com'] = null;
		$transient                         = $this->transient( Plugin::VERSION );
		$result                            = GithubUpdater::checkForUpdate( $transient );
		self::assertObjectNotHasProperty( "response", $result, "Nothing was offered while GitHub was down." );
	}

	public function test_the_update_and_the_details_modal_carry_the_installed_icon(): void {
		$base     = plugin_dir_url( Plugin::file() ) . 'assets/img/brand/';
		$expected = array(
			'1x'  => $base . 'icon-128.png',
			'2x'  => $base . 'icon-256.png',
			'svg' => $base . 'icon.svg',
		);

		$info = GithubUpdater::pluginInfo( false, 'plugin_information', (object) array( 'slug' => GithubUpdater::SLUG ) );
		self::assertSame( $expected, $info->icons );

		$older = GithubUpdater::checkForUpdate( $this->transient( '0.0.1' ) );
		self::assertSame( $expected, current( $older->response )->icons );
	}

	public function test_the_details_modal(): void {
		$info = GithubUpdater::pluginInfo( false, 'plugin_information', (object) array( 'slug' => GithubUpdater::SLUG ) );
		self::assertSame( 'WaitCast', $info->name );
		self::assertSame( '9.0.0', $info->version );
		self::assertSame( self::ZIP, $info->download_link );

		self::assertFalse( GithubUpdater::pluginInfo( false, 'plugin_information', (object) array( 'slug' => 'other' ) ) );
	}

	public function test_the_details_modal_has_the_banner_and_the_readme_tabs_in_order(): void {
		$this->responses['raw.githubusercontent.com']['body'] = "=== WaitCast ===\nRequires PHP: 8.3\n\n== Description ==\n\nInstalls **one** app.\n\n== Frequently Asked Questions ==\n\n= Is it free? =\n\nYes.\n\n== Installation ==\n\nActivate it.\n\n== Privacy ==\n\nNothing leaves.\n\n== Changelog ==\n\nSee CHANGELOG.md.\n";
		$release         = $this->release();
		$release['body'] = "### Changed\n\n- **The domain** moved (#73).";
		$this->responses['api.github.com']['body'] = (string) wp_json_encode( $release );

		$info = GithubUpdater::pluginInfo( false, 'plugin_information', (object) array( 'slug' => GithubUpdater::SLUG ) );

		$base = plugin_dir_url( Plugin::file() ) . 'assets/img/brand/';
		self::assertSame(
			array(
				'low'  => $base . 'banner-772x250.png',
				'high' => $base . 'banner-1544x500.png',
			),
			$info->banners
		);
		self::assertSame( array( 'description', 'installation', 'faq', 'changelog', 'other_notes' ), array_keys( $info->sections ) );
		self::assertSame( '<p>Installs <strong>one</strong> app.</p>', $info->sections['description'] );
		self::assertSame( '<h4>Is it free?</h4><p>Yes.</p>', $info->sections['faq'] );
		self::assertSame( '<h3>Privacy</h3><p>Nothing leaves.</p>', $info->sections['other_notes'] );
		self::assertStringContainsString( '<h4>Changed</h4><ul><li><strong>The domain</strong> moved (<a href="https://github.com/rpgmem/waitcast/issues/73">#73</a>).</li></ul>', $info->sections['changelog'] );
	}

	public function test_a_release_readme_that_cannot_be_fetched_falls_back_to_the_installed_one(): void {
		$this->responses['raw.githubusercontent.com'] = null;

		$info = GithubUpdater::pluginInfo( false, 'plugin_information', (object) array( 'slug' => GithubUpdater::SLUG ) );

		self::assertArrayHasKey( 'description', $info->sections );
		self::assertArrayHasKey( 'installation', $info->sections );
	}

	public function test_a_portuguese_viewer_reads_the_translated_readme_and_banner(): void {
		add_filter( 'locale', array( $this, 'portuguese' ) );
		$this->responses = array(
			'api.github.com'             => $this->responses['api.github.com'],
			'languages/readme-pt_BR.txt' => array(
				'code' => 200,
				'body' => "=== WaitCast ===\n\n== Description ==\n\nInstala o app.\n",
			),
			'raw.githubusercontent.com'  => array(
				'code' => 200,
				'body' => "=== WaitCast ===\n\n== Description ==\n\nInstalls the app.\n",
			),
		);

		$info = GithubUpdater::pluginInfo( false, 'plugin_information', (object) array( 'slug' => GithubUpdater::SLUG ) );
		remove_filter( 'locale', array( $this, 'portuguese' ) );

		self::assertSame( '<p>Instala o app.</p>', $info->sections['description'] );
		self::assertStringContainsString( 'https://raw.githubusercontent.com/rpgmem/waitcast/v9.0.0/languages/readme-pt_BR.txt', implode( ' ', $this->requested ) );
		$base = plugin_dir_url( Plugin::file() ) . 'assets/img/brand/';
		self::assertSame(
			array(
				'low'  => $base . 'banner-772x250-pt_BR.png',
				'high' => $base . 'banner-1544x500-pt_BR.png',
			),
			$info->banners
		);
	}

	public function test_a_missing_release_translation_falls_back_to_the_installed_one(): void {
		add_filter( 'locale', array( $this, 'portuguese' ) );
		$this->responses = array( 'languages/readme-pt_BR.txt' => array( 'code' => 404, 'body' => '' ) ) + $this->responses;

		$info = GithubUpdater::pluginInfo( false, 'plugin_information', (object) array( 'slug' => GithubUpdater::SLUG ) );
		remove_filter( 'locale', array( $this, 'portuguese' ) );

		self::assertStringContainsString( 'telas que ninguém vigia', $info->sections['description'], 'The installed languages/readme-pt_BR.txt is the fallback.' );
	}

	public function test_a_locale_with_no_translation_reads_english(): void {
		$this->responses['raw.githubusercontent.com']['body'] = "=== WaitCast ===\n\n== Description ==\n\nInstalls the app.\n";

		$info = GithubUpdater::pluginInfo( false, 'plugin_information', (object) array( 'slug' => GithubUpdater::SLUG ) );

		self::assertSame( '<p>Installs the app.</p>', $info->sections['description'] );
		self::assertStringEndsWith( 'banner-1544x500.png', $info->banners['high'] );
	}

	/**
	 * `locale` filter: the viewer reads Portuguese.
	 */
	public function portuguese(): string {
		return 'pt_BR';
	}

	public function test_a_foreign_package_is_not_intercepted(): void {
		self::assertFalse( GithubUpdater::verifyDownload( false, 'https://example.org/other.zip' ) );
	}

	public function test_network_readme_values_that_are_not_versions_are_dropped(): void {
		$meta = GithubUpdater::readmeMetadata( "Requires at least: 6.8; DROP\nTested up to: 6.9\nRequires PHP: <script>\n" );
		self::assertSame( '', $meta['requires'] );
		self::assertSame( '6.9', $meta['tested'] );
		self::assertSame( '', $meta['requires_php'] );
	}

	public function test_the_hooks_are_registered(): void {
		self::assertNotFalse( has_filter( 'pre_set_site_transient_update_plugins', array( GithubUpdater::class, 'checkForUpdate' ) ) );
		self::assertNotFalse( has_filter( 'upgrader_pre_download', array( GithubUpdater::class, 'verifyDownload' ) ) );
	}

	public function test_a_package_matching_its_digest_is_installed_from_the_verified_file(): void {
		$zip                                     = 'PK fake package';
		$this->responses['releases/download']    = array(
			'code' => 200,
			'body' => $zip,
		);
		$release                                 = $this->release();
		$release['assets'][1]['digest']          = 'sha256:' . strtoupper( hash( 'sha256', $zip ) );
		$this->responses['api.github.com']['body'] = (string) wp_json_encode( $release );

		$file = GithubUpdater::verifyDownload( false, self::ZIP );

		self::assertIsString( $file, 'A matching package short-circuits the download with the verified file.' );
		self::assertSame( $zip, file_get_contents( $file ) );
		wp_delete_file( $file );
	}

	public function test_a_package_that_does_not_match_its_digest_is_refused_and_deleted(): void {
		$this->responses['releases/download'] = array(
			'code' => 200,
			'body' => 'PK tampered package',
		);
		$deleted                              = array();
		$track                                = static function ( string $file ) use ( &$deleted ): string {
			$deleted[] = $file;
			return $file;
		};
		add_filter( 'wp_delete_file', $track );

		$result = GithubUpdater::verifyDownload( false, self::ZIP );
		remove_filter( 'wp_delete_file', $track );

		self::assertWPError( $result );
		self::assertSame( 'waitcast_updater_checksum', $result->get_error_code() );
		self::assertCount( 1, $deleted, 'The tampered download is deleted.' );
		self::assertFileDoesNotExist( $deleted[0] );
	}

	public function test_a_package_that_cannot_be_downloaded_returns_the_error(): void {
		$this->responses['releases/download'] = null;
		self::assertWPError( GithubUpdater::verifyDownload( false, self::ZIP ) );
	}

	public function test_a_release_without_a_digest_is_not_intercepted(): void {
		$release = $this->release();
		unset( $release['assets'][1]['digest'] );
		$this->responses['api.github.com']['body'] = (string) wp_json_encode( $release );

		self::assertFalse( GithubUpdater::verifyDownload( false, self::ZIP ) );
	}

	public function test_a_finished_update_drops_the_cache(): void {
		GithubUpdater::checkForUpdate( $this->transient( Plugin::VERSION ) );
		self::assertNotFalse( get_site_transient( GithubUpdater::CACHE_KEY ) );

		GithubUpdater::flushCache();

		self::assertFalse( get_site_transient( GithubUpdater::CACHE_KEY ) );
	}

	public function test_check_again_asks_github_instead_of_the_cache(): void {
		GithubUpdater::checkForUpdate( $this->transient( Plugin::VERSION ) );
		$count = count( $this->requested );

		$_GET['force-check'] = '1';
		GithubUpdater::checkForUpdate( $this->transient( Plugin::VERSION ) );
		unset( $_GET['force-check'] );

		self::assertGreaterThan( $count, count( $this->requested ) );
	}

	public function test_an_expired_cache_answered_304_keeps_the_payload_and_renews_the_ttl(): void {
		GithubUpdater::checkForUpdate( $this->transient( Plugin::VERSION ) );
		$cache               = get_site_transient( GithubUpdater::CACHE_KEY );
		$cache['fetched_at'] = 1;
		set_site_transient( GithubUpdater::CACHE_KEY, $cache );
		$this->responses['api.github.com'] = array(
			'code' => 304,
			'body' => '',
		);

		$result = GithubUpdater::checkForUpdate( $this->transient( Plugin::VERSION ) );

		self::assertSame( '9.0.0', current( $result->response )->new_version );
		self::assertGreaterThan( 1, get_site_transient( GithubUpdater::CACHE_KEY )['fetched_at'] );
	}

	/**
	 * @return array<string, array{0: array{code: int, body: string}}>
	 */
	public function unusable_responses(): array {
		return array(
			'server error'  => array(
				array(
					'code' => 500,
					'body' => '',
				),
			),
			'not JSON'      => array(
				array(
					'code' => 200,
					'body' => 'oops',
				),
			),
			'no tag'        => array(
				array(
					'code' => 200,
					'body' => '{"assets":[]}',
				),
			),
			'no zip asset'  => array(
				array(
					'code' => 200,
					'body' => '{"tag_name":"v9.0.0","assets":["not an asset"]}',
				),
			),
		);
	}

	/**
	 * @dataProvider unusable_responses
	 *
	 * @param array{code: int, body: string} $response What GitHub answers.
	 */
	public function test_an_unusable_answer_offers_nothing( array $response ): void {
		$this->responses['api.github.com'] = $response;
		$result                            = GithubUpdater::checkForUpdate( $this->transient( Plugin::VERSION ) );
		self::assertObjectNotHasProperty( 'response', $result );
	}

	public function test_a_readme_without_an_upgrade_notice_entry_offers_no_notice(): void {
		$this->responses['raw.githubusercontent.com']['body'] = "=== WaitCast ===\n\n== Upgrade Notice ==\n\nNo entry heading.\n";
		$result = GithubUpdater::checkForUpdate( $this->transient( Plugin::VERSION ) );
		self::assertSame( '', current( $result->response )->upgrade_notice );
	}

	public function test_registering_wires_the_four_hooks(): void {
		remove_all_filters( 'upgrader_process_complete' );
		GithubUpdater::register();

		self::assertSame( 10, has_filter( 'plugins_api', array( GithubUpdater::class, 'pluginInfo' ) ) );
		self::assertSame( 10, has_action( 'upgrader_process_complete', array( GithubUpdater::class, 'flushCache' ) ) );
	}

	private function transient( string $installed ): \stdClass {
		$t          = new \stdClass();
		$t->checked = array( plugin_basename( Plugin::file() ) => $installed );
		return $t;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function release(): array {
		return array(
			'tag_name'     => 'v9.0.0',
			'html_url'     => 'https://github.com/rpgmem/waitcast/releases/tag/v9.0.0',
			'body'         => 'Notes.',
			'published_at' => '2026-10-10T00:00:00Z',
			'assets'       => array(
				array(
					'name'                 => 'waitcast-9.0.0.html',
					'browser_download_url' => 'https://github.com/rpgmem/waitcast/releases/download/v9.0.0/waitcast-9.0.0.html',
					'digest'               => 'sha256:' . str_repeat( 'b', 64 ),
				),
				array(
					'name'                 => 'waitcast-9.0.0.zip',
					'browser_download_url' => self::ZIP,
					'digest'               => 'sha256:' . str_repeat( 'a', 64 ),
				),
			),
		);
	}
}
