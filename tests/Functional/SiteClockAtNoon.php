<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

/**
 * Move the site's clock to about noon from a test (#624).
 */
trait SiteClockAtNoon {

	/**
	 * Set the site's offset so that now reads between 12:00 and 13:00.
	 *
	 * Code that reads `time()` itself (a REST route, `Board::view()`, an admin
	 * handler) cannot be handed a moment. A test whose fixture sits a few
	 * minutes either side of now, or whose hours end at 23:59, would then
	 * fail when the suite runs near midnight; moving the offset instead keeps
	 * now as far from either midnight as a day allows, whatever the real hour.
	 */
	private function siteClockAtNoon(): void {
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', 12 - (int) gmdate( 'G' ) );
	}
}
