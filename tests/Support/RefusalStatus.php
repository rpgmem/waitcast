<?php
/**
 * The HTTP status each refusal of the queue answers with.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Tests\Support;

use PHPUnit\Framework\Assert;
use WP_Error;
use WP_REST_Response;

/**
 * A refusal from `TicketService`, the console's shift or a day's close
 * reaches the console, the issuer and the follow page as a REST answer, and
 * the status is what a client reads first: 400 is a request to fix, 403 an action this desk may not take, 404 a
 * ticket that is gone, 409 a state that changed under the operator. The
 * register below is that contract, one status per code; every test that
 * reads a refusal's code reads it through here, so a refusal that loses its
 * status, or answers with another, fails where it is observed (#812).
 *
 * A code not in the register fails too: list it with its status, never
 * read it past this class.
 */
final class RefusalStatus {

	/**
	 * Error code => HTTP status.
	 */
	public const STATUS = array(
		'waitcast_invalid'            => 400,
		'waitcast_name_required'      => 400,
		'waitcast_tier_unknown'       => 400,
		'waitcast_forward_reason'     => 400,
		'waitcast_return_off'         => 403,
		'waitcast_return_desk'        => 403,
		'waitcast_not_found'          => 404,
		'waitcast_duplicate'          => 409,
		'waitcast_desk_closed'        => 409,
		'waitcast_desk_busy'          => 409,
		'waitcast_queues_closed'      => 409,
		'waitcast_contended'          => 409,
		'waitcast_recall_soon'        => 409,
		'waitcast_absent_off'         => 409,
		'waitcast_return_limit'       => 409,
		'waitcast_return_late'        => 409,
		'waitcast_return_closed'      => 409,
		'waitcast_reclassify_same'    => 409,
		'waitcast_reclassify_booking' => 409,
		'waitcast_reclassify_again'   => 409,
		'waitcast_not_served'         => 409,
		'waitcast_not_absent'         => 409,
		'waitcast_closed'             => 409,
		'waitcast_day_closed'         => 409,
		'waitcast_unavailable'        => 409,
		'waitcast_forward_closed'     => 409,
		// The console's own checks (src/rest/console-controller.php).
		'waitcast_name_invalid'       => 400,
		// The console's shift (src/console/shift.php).
		'waitcast_pause_reason'       => 400,
		'waitcast_desk_taken'         => 409,
		'waitcast_no_desk'            => 409,
		'waitcast_paused'             => 409,
		// Closing a day (src/queue/day-close.php).
		'waitcast_close_mode'         => 400,
		'waitcast_close_manager'      => 403,
		'waitcast_close_not_yours'    => 403,
		'waitcast_close_off'          => 403,
		'waitcast_close_not_served'   => 403,
		'waitcast_close_unknown'      => 404,
		'waitcast_close_desks_open'   => 409,
		'waitcast_close_done'         => 409,
		'waitcast_close_early'        => 409,
		'waitcast_close_endless'      => 409,
		'waitcast_close_late'         => 409,
		'waitcast_close_no_desk'      => 409,
		'waitcast_close_none'         => 409,
		'waitcast_close_serving'      => 409,
	);

	/**
	 * The code of a refusal, after checking it carries its status.
	 *
	 * @param mixed $result What the service returned.
	 */
	public static function code( mixed $result ): string {
		Assert::assertInstanceOf( WP_Error::class, $result );
		$code = (string) $result->get_error_code();
		$data = $result->get_error_data();
		Assert::assertIsArray( $data, "$code carries no status." );
		Assert::assertSame( self::expected( $code ), $data['status'] ?? null, "$code answers with the wrong status." );
		return $code;
	}

	/**
	 * The code of a refused REST answer, after checking its status.
	 *
	 * @param WP_REST_Response $response The answer.
	 */
	public static function responseCode( WP_REST_Response $response ): string {
		$code = (string) ( $response->get_data()['code'] ?? '' );
		if ( '' !== $code ) {
			Assert::assertSame( self::expected( $code ), $response->get_status(), "$code answers with the wrong status." );
		}
		return $code;
	}

	/**
	 * The status the register promises for a code.
	 *
	 * @param string $code The code.
	 */
	private static function expected( string $code ): int {
		Assert::assertArrayHasKey( $code, self::STATUS, "$code is not in RefusalStatus::STATUS: list it with its status." );
		return self::STATUS[ $code ];
	}
}
