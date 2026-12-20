<?php
/**
 * Self-hosted updater fed by this plugin's GitHub Releases.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Update;

/**
 * Teaches WordPress's native plugin-update check to see GitHub Releases.
 *
 * It injects the latest release into the `update_plugins` transient, pointing
 * at the built `waitcast-X.Y.Z.zip` release asset (never the source
 * zipball, whose folder name would not match the installed plugin). It also
 * serves the "View details" modal and verifies the package's SHA-256 before
 * WordPress installs it.
 *
 * Posture: notify, and let the admin opt in natively. It never forces
 * `auto_update_plugin`. Because the plugin is placed in `no_update` when it is
 * current, WordPress shows its own per-plugin auto-update toggle, and that
 * toggle is the opt-in.
 *
 * The repository is public, so no token is needed. A 12h site transient plus
 * ETag conditional requests keep the check well inside the unauthenticated
 * 60/h rate limit.
 *
 * Ported from Site PWA's `GithubUpdater` (rpgmem/site-pwa), itself from Total Mail Queue and Free Form Certificate.
 */
final class GithubUpdater {

	/**
	 * `owner/repo` this plugin ships from.
	 */
	public const REPO = 'rpgmem/waitcast';

	/**
	 * Plugin slug, which is also the details-modal slug and the asset prefix.
	 */
	public const SLUG = 'waitcast';

	/**
	 * Site-transient key caching the parsed latest release and its ETag.
	 */
	public const CACHE_KEY = 'waitcast_github_update';

	/**
	 * Cache TTL in seconds (12h).
	 */
	private const CACHE_TTL = 43200;

	/**
	 * The screenshots the readme's `== Screenshots ==` captions describe, in
	 * caption order, under `docs/screenshots/` in the repository.
	 *
	 * They are served from GitHub at the release tag rather than shipped in
	 * the zip. `PluginDetailsAssetsTest` holds this list to the folder and to
	 * the number of captions.
	 */
	public const SCREENSHOTS = array(
		'1-signage.png',
		'2-portrait.png',
		'3-alerts.png',
		'4-tickets.png',
		'5-issuer.png',
		'6-console.png',
		'7-content.png',
		'8-rules.png',
		'9-devices.png',
		'10-reports.png',
	);

	/**
	 * Register the update hooks.
	 *
	 * Wired unconditionally, not behind `is_admin()`: the update scan also
	 * runs from cron.
	 */
	public static function register(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( self::class, 'checkForUpdate' ) );
		add_filter( 'plugins_api', array( self::class, 'pluginInfo' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( self::class, 'verifyDownload' ), 10, 3 );
		add_action( 'upgrader_process_complete', array( self::class, 'flushCache' ), 10, 0 );
	}

	/**
	 * Inject the GitHub release into the plugin-update transient.
	 *
	 * An available update lands in `->response`. When the plugin is current,
	 * it lands in `->no_update`, which WordPress requires before it shows the
	 * auto-update toggle for a self-hosted plugin.
	 *
	 * @param mixed $transient The `update_plugins` transient object.
	 * @return mixed
	 */
	public static function checkForUpdate( $transient ) {
		$obj = ( $transient instanceof \stdClass ) ? $transient : null;
		if ( null === $obj || ! apply_filters( 'waitcast_github_updater_enabled', true ) ) {
			return $transient;
		}

		// WordPress fills ->checked during a real scan. Bail otherwise, so an
		// unrelated write of the transient never gets a fabricated entry.
		$plugin_file = self::pluginFile();
		$checked     = isset( $obj->checked ) && is_array( $obj->checked ) ? $obj->checked : array();
		if ( empty( $checked[ $plugin_file ] ) ) {
			return $transient;
		}

		// Dashboard → Updates → "Check again" drops the 12h cache so the scan
		// asks GitHub instead of serving a stale release.
		if ( self::isForcedCheck() ) {
			delete_site_transient( self::CACHE_KEY );
		}

		$release = self::latestRelease();
		if ( null === $release ) {
			return $transient;
		}

		$installed = (string) $checked[ $plugin_file ];

		if ( ! isset( $obj->response ) || ! is_array( $obj->response ) ) {
			$obj->response = array();
		}
		if ( ! isset( $obj->no_update ) || ! is_array( $obj->no_update ) ) {
			$obj->no_update = array();
		}

		if ( version_compare( $installed, $release['version'], '<' ) ) {
			$obj->response[ $plugin_file ] = self::updateObject( $release, $release['version'] );
			unset( $obj->no_update[ $plugin_file ] );
		} else {
			$obj->no_update[ $plugin_file ] = self::updateObject( $release, $installed );
			unset( $obj->response[ $plugin_file ] );
		}

		return $transient;
	}

	/**
	 * Serve the "View details" modal (`plugins_api`) for this plugin.
	 *
	 * @param mixed  $res    Default result (false) or another plugin's object.
	 * @param string $action The plugins_api action.
	 * @param mixed  $args   Query args (expects ->slug).
	 * @return mixed
	 */
	public static function pluginInfo( $res, $action = '', $args = null ) {
		if ( 'plugin_information' !== $action || ! ( $args instanceof \stdClass ) ) {
			return $res;
		}
		if ( empty( $args->slug ) || self::SLUG !== $args->slug ) {
			return $res;
		}

		$release = self::latestRelease();
		if ( null === $release ) {
			return $res;
		}

		$compat              = self::compat( $release );
		$info                = new \stdClass();
		$info->name          = 'WaitCast';
		$info->slug          = self::SLUG;
		$info->version       = $release['version'];
		$info->author        = '<a href="https://github.com/rpgmem">Alex Meusburger</a>';
		$info->homepage      = $release['url'];
		$info->requires      = $compat['requires'];
		$info->tested        = $compat['tested'];
		$info->requires_php  = $compat['requires_php'];
		$info->last_updated  = $release['published_at'];
		$info->download_link = $release['package'];
		$info->icons         = self::icons();
		$info->banners       = self::banners();
		$info->sections      = self::sections( $release );

		return $info;
	}

	/**
	 * The modal's tabs: the offered release's readme, plus its notes as the
	 * changelog.
	 *
	 * The readme is the one fetched with the release, so the tabs describe the
	 * version being offered, in the viewer's language when the plugin ships a
	 * translation of it ({@see GithubUpdater::readme()}). The release notes are
	 * Markdown, rendered rather than printed raw, and stay in English: they are
	 * the CHANGELOG, which is not translated.
	 *
	 * @param array<string, string> $release Parsed release payload.
	 * @return array<string, string>
	 */
	private static function sections( array $release ): array {
		$repo   = (string) apply_filters( 'waitcast_github_updater_repo', self::REPO );
		$readme = self::readme( $release, self::locale() );
		$tag    = 'v' . $release['version'];

		$shots = array_map(
			static fn( string $file ): string => sprintf( 'https://raw.githubusercontent.com/%s/%s/docs/screenshots/%s', $repo, rawurlencode( $tag ), $file ),
			self::SCREENSHOTS
		);

		$tabs = ReadmeSections::fromReadme( $readme, $repo, $shots );
		if ( '' !== trim( $release['changelog'] ) ) {
			$tabs['changelog'] = ReadmeSections::toHtml( $release['changelog'], $repo );
		}

		$ordered = array();
		foreach ( array( 'description', 'installation', 'faq', 'changelog', 'screenshots', 'other_notes' ) as $key ) {
			if ( isset( $tabs[ $key ] ) ) {
				$ordered[ $key ] = wp_kses_post( $tabs[ $key ] );
			}
		}
		return $ordered;
	}

	/**
	 * The readme text the tabs are built from, in the first of these that
	 * exists: the offered release's translation into `$locale`, the installed
	 * translation, the offered release's English readme, the installed one.
	 *
	 * A translation outranks a newer English text on purpose: an operator who
	 * reads Portuguese is better served by last release's description in
	 * Portuguese than by this release's in English, and the two differ only
	 * when the release's own translation could not be fetched.
	 *
	 * @param array<string, string> $release Parsed release payload.
	 * @param string                $locale  Viewer's locale, e.g. `pt_BR`; empty for English.
	 */
	private static function readme( array $release, string $locale ): string {
		if ( '' !== $locale ) {
			if ( '' !== ( $release[ 'readme_' . $locale ] ?? '' ) ) {
				return $release[ 'readme_' . $locale ];
			}
			$translated = self::installedFile( 'languages/readme-' . $locale . '.txt' );
			if ( '' !== $translated ) {
				return $translated;
			}
		}
		return '' !== $release['readme'] ? $release['readme'] : self::installedFile( 'readme.txt' );
	}

	/**
	 * The viewer's locale when the plugin ships a readme or banner for it, or
	 * an empty string for English.
	 *
	 * Checked against the shipped translations rather than passed through,
	 * because it becomes part of a file path and of a payload key.
	 */
	private static function locale(): string {
		$locale = get_user_locale();
		return in_array( $locale, self::readmeLocales(), true ) ? $locale : '';
	}

	/**
	 * Locales the installed copy ships a translated readme for, read from
	 * `languages/readme-<locale>.txt`.
	 *
	 * @return list<string>
	 */
	public static function readmeLocales(): array {
		$locales = array();
		foreach ( glob( dirname( self::mainFile() ) . '/languages/readme-*.txt' ) ?: array() as $file ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- glob() returns false only on an error, which means no translation.
			if ( 1 === preg_match( '/^readme-([a-z]{2,3}(?:_[A-Z]{2})?)\.txt$/', basename( $file ), $m ) ) {
				$locales[] = $m[1];
			}
		}
		return $locales;
	}

	/**
	 * A file of the installed copy, or an empty string.
	 *
	 * @param string $relative Path under the plugin folder.
	 */
	private static function installedFile( string $relative ): string {
		$file = dirname( self::mainFile() ) . '/' . $relative;
		return is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a file this plugin ships, not a remote resource.
	}

	/**
	 * The banner at the top of the "View details" modal, from the installed
	 * copy for the same reason as the icon, in the viewer's language when one
	 * ships (`banner-772x250-pt_BR.png`).
	 *
	 * @return array{low: string, high: string}
	 */
	private static function banners(): array {
		$dir    = dirname( self::mainFile() ) . '/assets/img/brand/';
		$base   = plugin_dir_url( self::mainFile() ) . 'assets/img/brand/';
		$locale = self::locale();
		$suffix = '' !== $locale && is_readable( $dir . 'banner-772x250-' . $locale . '.png' ) ? '-' . $locale : '';
		return array(
			'low'  => $base . 'banner-772x250' . $suffix . '.png',
			'high' => $base . 'banner-1544x500' . $suffix . '.png',
		);
	}

	/**
	 * Verify the SHA-256 of our release asset before WordPress installs it.
	 *
	 * Returning a file path short-circuits WordPress's own download with the
	 * verified file. Returning a WP_Error aborts the install on a mismatch.
	 * A package that is not ours, or a release with no published digest,
	 * passes through untouched.
	 *
	 * @param mixed  $reply    Short-circuit value (false = let WordPress download).
	 * @param string $package  The package URL WordPress is about to download.
	 * @param mixed  $upgrader The WP_Upgrader instance (unused).
	 * @return mixed
	 */
	public static function verifyDownload( $reply, $package = '', $upgrader = null ) {
		unset( $upgrader );

		$release = self::latestRelease();
		if ( null === $release || '' === $release['sha256'] || $package !== $release['package'] ) {
			return $reply;
		}

		if ( ! function_exists( 'download_url' ) ) {
			return $reply;
		}

		$tmp = download_url( $package );
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}

		$actual = (string) hash_file( 'sha256', (string) $tmp );
		if ( ! hash_equals( strtolower( $release['sha256'] ), strtolower( $actual ) ) ) {
			wp_delete_file( (string) $tmp );
			return new \WP_Error(
				'waitcast_updater_checksum',
				__( 'Update package integrity check (SHA-256) failed. Installation aborted.', 'waitcast' )
			);
		}

		return $tmp;
	}

	/**
	 * Drop the cached release after any plugin update completes.
	 */
	public static function flushCache(): void {
		delete_site_transient( self::CACHE_KEY );
	}

	/**
	 * Plugin basename (folder/main-file) as WordPress keys it.
	 *
	 * Derived rather than hard-coded, so an install whose folder was renamed
	 * still matches its own entry in `->checked`.
	 */
	private static function pluginFile(): string {
		return plugin_basename( self::mainFile() );
	}

	/**
	 * Absolute path of the plugin's main file.
	 */
	private static function mainFile(): string {
		return \WaitCast\Plugin::file();
	}

	/**
	 * Build the object WordPress expects in response / no_update.
	 *
	 * @param array<string, string> $release     Parsed release payload.
	 * @param string                $new_version Version to advertise.
	 */
	private static function updateObject( array $release, string $new_version ): \stdClass {
		$compat              = self::compat( $release );
		$obj                 = new \stdClass();
		$obj->id             = 'github.com/' . self::REPO;
		$obj->slug           = self::SLUG;
		$obj->plugin         = self::pluginFile();
		$obj->new_version    = $new_version;
		$obj->url            = $release['url'];
		$obj->package        = $release['package'];
		$obj->requires       = $compat['requires'];
		$obj->tested         = $compat['tested'];
		$obj->requires_php   = $compat['requires_php'];
		$obj->upgrade_notice = $release['upgrade_notice'];
		$obj->icons          = self::icons();
		return $obj;
	}

	/**
	 * The plugin icon WordPress draws on Dashboard → Updates, in the plugin
	 * list and in the "View details" modal; without it, core shows its grey
	 * plug placeholder.
	 *
	 * The URLs point at the INSTALLED copy rather than at GitHub, so the
	 * admin's browser fetches nothing from outside the site. That is safe
	 * because the code building this object is itself the installed copy: an
	 * install old enough to lack the files also lacks this method.
	 *
	 * @return array{'1x': string, '2x': string, svg: string}
	 */
	private static function icons(): array {
		$base = plugin_dir_url( self::mainFile() ) . 'assets/img/brand/';
		return array(
			'1x'  => $base . 'icon-128.png',
			'2x'  => $base . 'icon-256.png',
			'svg' => $base . 'icon.svg',
		);
	}

	/**
	 * Compatibility fields for the release being offered.
	 *
	 * They come from the offered release's own `readme.txt`, because the
	 * installed copy describes the version already running, which is exactly
	 * what an operator deciding on the update does not need. The installed
	 * files are the per-field fallback for a readme that could not be fetched
	 * or did not carry that header.
	 *
	 * Two installed files, not one: `Tested up to` exists only in
	 * `readme.txt`, and the plugin header is what WordPress itself reads.
	 *
	 * @param array<string, string> $release Release payload being offered.
	 * @return array{requires: string, tested: string, requires_php: string}
	 */
	private static function compat( array $release ): array {
		$plugin = get_file_data(
			self::mainFile(),
			array(
				'requires'     => 'Requires at least',
				'requires_php' => 'Requires PHP',
			)
		);
		$readme = get_file_data(
			dirname( self::mainFile() ) . '/readme.txt',
			array( 'tested' => 'Tested up to' )
		);

		$out = array(
			'requires'     => trim( (string) ( $plugin['requires'] ?? '' ) ),
			'tested'       => trim( (string) ( $readme['tested'] ?? '' ) ),
			'requires_php' => trim( (string) ( $plugin['requires_php'] ?? '' ) ),
		);

		foreach ( array_keys( $out ) as $field ) {
			if ( '' !== ( $release[ $field ] ?? '' ) ) {
				$out[ $field ] = $release[ $field ];
			}
		}

		return $out;
	}

	/**
	 * Is this scan an admin-initiated "Check again" (force-check)?
	 *
	 * A read-only presence check. WordPress core puts `force-check` on its own
	 * nonce-protected link, and nothing is mutated here beyond our own cache.
	 */
	private static function isForcedCheck(): bool {
		return isset( $_GET['force-check'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence check only; core's "Check again" link carries its own nonce.
	}

	/**
	 * The parsed latest release, from cache or a fresh fetch.
	 *
	 * @return array<string, string>|null
	 */
	private static function latestRelease(): ?array {
		$cache      = get_site_transient( self::CACHE_KEY );
		$cache      = is_array( $cache ) ? $cache : array();
		$fetched_at = isset( $cache['fetched_at'] ) ? (int) $cache['fetched_at'] : 0;
		$cached     = self::toPayload( $cache['payload'] ?? null );

		if ( $fetched_at > 0 && ( time() - $fetched_at ) < self::CACHE_TTL && null !== $cached ) {
			return $cached;
		}

		$etag    = isset( $cache['etag'] ) ? (string) $cache['etag'] : '';
		$fetched = self::fetchRelease( $etag );

		// A failed fetch reuses a stale payload when there is one: the update
		// scan must never break over GitHub being unreachable.
		if ( null === $fetched ) {
			return $cached;
		}

		// 304 Not Modified: refresh the TTL, keep the payload and the ETag.
		if ( 'not_modified' === $fetched['status'] ) {
			$cache['fetched_at'] = time();
			set_site_transient( self::CACHE_KEY, $cache, self::CACHE_TTL );
			return $cached;
		}

		$payload = self::toPayload( $fetched['payload'] ?? null );
		set_site_transient(
			self::CACHE_KEY,
			array(
				'payload'    => $payload,
				'etag'       => $fetched['etag'] ?? '',
				'fetched_at' => time(),
			),
			self::CACHE_TTL
		);

		return $payload;
	}

	/**
	 * Normalise a raw payload into a typed shape, or null without a package URL.
	 *
	 * @param mixed $raw Raw payload (from the cache or a fetch).
	 * @return array<string, string>|null
	 */
	private static function toPayload( $raw ): ?array {
		if ( ! is_array( $raw ) || empty( $raw['package'] ) ) {
			return null;
		}

		$out = array( 'package' => (string) $raw['package'] );
		foreach ( array( 'version', 'sha256', 'url', 'changelog', 'published_at', 'requires', 'tested', 'requires_php', 'upgrade_notice', 'readme' ) as $key ) {
			$out[ $key ] = (string) ( $raw[ $key ] ?? '' );
		}
		foreach ( self::readmeLocales() as $locale ) {
			$out[ 'readme_' . $locale ] = (string) ( $raw[ 'readme_' . $locale ] ?? '' );
		}
		return $out;
	}

	/**
	 * Fetch `releases/latest` with an ETag conditional request.
	 *
	 * @param string $etag Prior ETag, sent as If-None-Match (a 304 costs no rate limit).
	 * @return array{status: string, payload?: array<string, string>, etag?: string}|null
	 */
	private static function fetchRelease( string $etag ): ?array {
		$repo    = (string) apply_filters( 'waitcast_github_updater_repo', self::REPO );
		$headers = array(
			'Accept'     => 'application/vnd.github+json',
			'User-Agent' => 'waitcast-updater',
		);
		if ( '' !== $etag ) {
			$headers['If-None-Match'] = $etag;
		}

		$response = wp_remote_get(
			sprintf( 'https://api.github.com/repos/%s/releases/latest', $repo ),
			array(
				'timeout' => 10,
				'headers' => $headers,
			)
		);
		if ( is_wp_error( $response ) ) {
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 304 === $code ) {
			return array( 'status' => 'not_modified' );
		}
		if ( 200 !== $code ) {
			return null;
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['tag_name'] ) ) {
			return null;
		}

		$payload = self::parseRelease( $data );
		if ( null === $payload ) {
			return null;
		}

		$payload  = array_merge( $payload, self::fetchReleaseReadme( $repo, (string) $data['tag_name'] ) );
		$new_etag = wp_remote_retrieve_header( $response, 'etag' );

		return array(
			'status'  => 'ok',
			'payload' => $payload,
			'etag'    => is_string( $new_etag ) ? $new_etag : '',
		);
	}

	/**
	 * Reduce a `releases/latest` response to what the updater needs.
	 *
	 * Selects the built `waitcast-*.zip` asset and its SHA-256 digest.
	 * Returns null when no such asset is attached.
	 *
	 * @param array<string, mixed> $data Decoded GitHub release.
	 * @return array<string, string>|null
	 */
	public static function parseRelease( array $data ): ?array {
		$package = '';
		$sha256  = '';

		$assets = isset( $data['assets'] ) && is_array( $data['assets'] ) ? $data['assets'] : array();
		foreach ( $assets as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}
			$name = (string) ( $asset['name'] ?? '' );
			if ( 1 === preg_match( '/^' . preg_quote( self::SLUG, '/' ) . '-.*\.zip$/', $name ) ) {
				$package = (string) ( $asset['browser_download_url'] ?? '' );
				$digest  = (string) ( $asset['digest'] ?? '' );
				if ( 0 === strpos( $digest, 'sha256:' ) ) {
					$sha256 = substr( $digest, 7 );
				}
				break;
			}
		}

		if ( '' === $package ) {
			return null;
		}

		return array(
			'version'      => ltrim( (string) ( $data['tag_name'] ?? '' ), 'v' ),
			'package'      => $package,
			'sha256'       => $sha256,
			'url'          => (string) ( $data['html_url'] ?? '' ),
			'changelog'    => (string) ( $data['body'] ?? '' ),
			'published_at' => (string) ( $data['published_at'] ?? '' ),
		);
	}

	/**
	 * Read the offered release's compatibility headers, Upgrade Notice and
	 * full text from its own `readme.txt`, at the release tag, plus each
	 * translation of it the installed copy ships. The texts feed the
	 * "View details" tabs.
	 *
	 * One extra request per new release, and one per translation: they run
	 * only on a full (200) fetch, never on a 304 or a cache hit. `raw.githubusercontent.com` is not the
	 * API, so it does not spend the rate limit. Every failure returns empty
	 * fields, which then fall back to the installed copy.
	 *
	 * @param string $repo `owner/repo`.
	 * @param string $tag  Release tag, e.g. `v1.0.0`.
	 * @return array<string, string> The metadata fields, `readme`, and `readme_<locale>` per translation.
	 */
	private static function fetchReleaseReadme( string $repo, string $tag ): array {
		$body = self::fetchRaw( $repo, $tag, 'readme.txt' );
		$out  = self::readmeMetadata( $body ) + array( 'readme' => $body );
		foreach ( self::readmeLocales() as $locale ) {
			$out[ 'readme_' . $locale ] = self::fetchRaw( $repo, $tag, 'languages/readme-' . $locale . '.txt' );
		}
		return $out;
	}

	/**
	 * One file of the repository at a tag, or an empty string on any failure.
	 *
	 * @param string $repo `owner/repo`.
	 * @param string $tag  Release tag.
	 * @param string $path Path in the repository.
	 */
	private static function fetchRaw( string $repo, string $tag, string $path ): string {
		$response = wp_remote_get(
			sprintf( 'https://raw.githubusercontent.com/%s/%s/%s', $repo, rawurlencode( $tag ), $path ),
			array(
				'timeout' => 10,
				'headers' => array( 'User-Agent' => 'waitcast-updater' ),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return '';
		}
		return (string) wp_remote_retrieve_body( $response );
	}

	/**
	 * Parse the compatibility headers and the Upgrade Notice from a readme.
	 *
	 * Headers are read the way `get_file_data()` reads them: the first 8 KB,
	 * case-insensitive, rest of the line. This text came over the network and
	 * WordPress feeds these fields to `version_compare()`, so a value that is
	 * not a bare version number is dropped, and the notice is reduced to
	 * plain text.
	 *
	 * @param string $contents Full `readme.txt` text.
	 * @return array{requires: string, tested: string, requires_php: string, upgrade_notice: string}
	 */
	public static function readmeMetadata( string $contents ): array {
		$head   = substr( $contents, 0, 8192 );
		$fields = array(
			'requires'     => 'Requires at least',
			'tested'       => 'Tested up to',
			'requires_php' => 'Requires PHP',
		);

		$out = array();
		foreach ( $fields as $key => $label ) {
			$value = '';
			if ( 1 === preg_match( '/^[ \t\/*#@]*' . preg_quote( $label, '/' ) . ':(.*)$/mi', $head, $m ) ) {
				$value = trim( $m[1] );
			}
			$out[ $key ] = 1 === preg_match( '/^\d+(\.\d+)*$/', $value ) ? $value : '';
		}

		$out['upgrade_notice'] = wp_strip_all_tags( self::noticeFrom( $contents ) );

		return $out;
	}

	/**
	 * Extract the Upgrade Notice entry from a `readme.txt` body.
	 *
	 * Reads the first entry under `== Upgrade Notice ==` and stops at the
	 * first blank line: a notice is one paragraph, and whatever follows it in
	 * the section is prose about the notice rather than part of it.
	 *
	 * @param string $contents Full `readme.txt` text.
	 * @return string Empty when the section is absent or malformed.
	 */
	private static function noticeFrom( string $contents ): string {
		if ( ! preg_match( '/^==\s*Upgrade Notice\s*==\s*$(.*?)(?=^==\s|\z)/ms', $contents, $section ) ) {
			return '';
		}
		if ( ! preg_match( '/^=\s*\S+\s*=\s*$\R+(.+?)(?=\R\s*\R|\z)/ms', $section[1], $entry ) ) {
			return '';
		}
		return trim( $entry[1] );
	}
}
