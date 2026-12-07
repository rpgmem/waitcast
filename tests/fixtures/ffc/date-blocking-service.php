<?php
/**
 * A stand-in for Free Form Certificate's DateBlockingService, for the test
 * that runs WaitCast's holidays with FFC active. It reads FFC's option the way
 * FFC 6.x does, and nothing else.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace FreeFormCertificate\Scheduling;

/**
 * FFC's public lookup of its global holidays.
 */
final class DateBlockingService {

	/**
	 * The stored global holidays, unfiltered.
	 *
	 * @return array<mixed>
	 */
	public static function get_global_holidays(): array {
		$holidays = get_option( 'ffc_global_holidays', array() );
		return is_array( $holidays ) ? array_values( $holidays ) : array();
	}
}
