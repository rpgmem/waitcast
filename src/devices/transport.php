<?php
/**
 * Whether a device's request travels encrypted.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Devices;

use WP_Error;

/**
 * Devices talk to the site over HTTPS only (#219).
 *
 * A device has no account: the token in {@see DeviceAuth::HEADER} is its
 * whole identity, and a panel draws whatever the site answers on a public
 * screen. Over plain HTTP, anyone on the same network could copy a token, or
 * change an answer on its way and put a forged emergency notice on a panel;
 * no check inside the plugin stops that without encryption in transit. So
 * pairing and every device route refuse a request that is not secure.
 *
 * A request is secure when `is_ssl()` says so, or when the site's own address
 * is `https`: behind a proxy that ends TLS, PHP may see plain HTTP while every
 * visitor reaches the site encrypted.
 *
 * The refusal is a 426, never a 401, because a device drops its token on a
 * 401: a site that moves to HTTPS gets its devices back without pairing them
 * again. The {@see FILTER} filter turns the requirement off; it is on unless
 * the environment type is `local`.
 */
final class Transport {

	/**
	 * The filter that says whether devices require HTTPS.
	 */
	public const FILTER = 'waitcast_devices_require_https';

	/**
	 * Whether devices require HTTPS on this site.
	 */
	public static function required(): bool {
		/**
		 * Whether pairing and the device routes refuse a request that is not
		 * secure. Turning it off lets anyone on the network read a device's
		 * token and alter what a panel shows.
		 *
		 * @param bool $required True unless the environment type is `local`.
		 */
		return (bool) apply_filters( 'waitcast_devices_require_https', 'local' !== wp_get_environment_type() );
	}

	/**
	 * Whether the current request is secure: HTTPS, or a site whose address
	 * is `https` behind a proxy that ends TLS.
	 */
	public static function secure(): bool {
		return is_ssl() || 'https' === strtolower( (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) );
	}

	/**
	 * The refusal of an insecure request, or null when it may go on.
	 */
	public static function refusal(): ?WP_Error {
		if ( ! self::required() || self::secure() ) {
			return null;
		}
		return new WP_Error(
			'waitcast_device_insecure',
			__( 'This site does not use HTTPS, so devices cannot connect safely. Ask the site\'s administrator to turn HTTPS on; this device connects again by itself afterwards.', 'waitcast' ),
			array( 'status' => 426 )
		);
	}
}
