<?php
/**
 * The status a REST refusal carries.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Rest;

use WP_Error;

/**
 * Every `WP_Error` the plugin builds carries its own status (#691), because
 * WordPress answers one without a status with a 500, and a screen that shows
 * the site's message only below 500 (the issuer) then hides the reason.
 * `ErrorStatusTest` holds the source to that. This is the net under it, for
 * an error the plugin did not build (a booking source's, core's): a
 * controller names the status its refusals mean when the error has none.
 */
final class Errors {

	/**
	 * The error with the status it carries, or the default given.
	 *
	 * @param WP_Error $error   The error.
	 * @param int      $fallback The status when it carries none.
	 * @phpstan-param int<400, 599> $fallback
	 */
	public static function withStatus( WP_Error $error, int $fallback ): WP_Error {
		$data = $error->get_error_data();
		if ( ! is_array( $data ) || ! isset( $data['status'] ) ) {
			$error->add_data( array_merge( is_array( $data ) ? $data : array(), array( 'status' => $fallback ) ) );
		}
		return $error;
	}
}
