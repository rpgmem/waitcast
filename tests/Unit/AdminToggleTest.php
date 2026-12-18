<?php

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Every on/off setting on the admin screens is a toggle (#356).
 *
 * A checkbox under `templates/admin` sits in a `<label class="wc-toggle">`,
 * Free Form Certificate's switch, unless it picks items from a list or is not
 * a setting; those are named in {@see self::NOT_A_SETTING} with the reason,
 * and each must still be found, so a list that outlived its checkbox fails.
 *
 * Reads the templates as text; no WordPress needed.
 *
 * @coversNothing
 */
final class AdminToggleTest extends TestCase {

	/**
	 * A text the checkbox's tag holds => why it stays a checkbox.
	 */
	private const NOT_A_SETTING = array(
		'[queues][]'                    => 'picks the queues a desk calls from a list',
		'[groups][]'                    => 'picks the groups of a priority level from a list',
		'name="operators[]"'            => 'picks the operators of a location from a list',
		'name="queue_operators['        => 'picks the operators who serve a queue from a list',
		'data-wc-remove'                => 'marks a row for deletion on save, not a setting',
		'name="post_categories"'        => 'picks the categories of a posts item from a list',
		'name="weekdays"'               => 'picks days from a list',
		'name="where[]"'                => 'picks where an alert goes from a tree',
		'name="queues[]"'               => 'picks the queues a panel shows from a list',
		'name="targets[]"'              => 'picks the panels a configuration is copied to',
		'name="agenda_schedules"'      => 'picks the calendars of an agenda from a list',
		'name="agenda_spaces"'         => 'picks the spaces of an agenda from a list',
		'name="agenda_audiences"'      => 'picks the audiences of an agenda from a tree',
		'name="attention"'              => 'narrows a list as a filter, sent with the Filter button',
		'id="waitcast-location-confirm"' => 'acknowledges a deletion, not a setting',
		'id="waitcast-location-inherit-confirm"' => 'acknowledges deleting a location\'s own call order, not a setting',
		'id="waitcast-issuer-access_retention_confirm"' => 'acknowledges deleting older access records, not a setting',
	);

	public function test_every_on_off_setting_is_a_toggle(): void {
		$root    = dirname( __DIR__, 2 ) . '/templates/admin';
		$files   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		$found   = 0;
		$toggles = 0;
		$used    = array();
		$bare    = array();
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$text = (string) file_get_contents( $file->getPathname() );
			preg_match_all( '/<input\b(?:<\?php.*?\?>|[^>])*?type="checkbox"(?:<\?php.*?\?>|[^>])*>/', $text, $inputs, PREG_OFFSET_CAPTURE );
			foreach ( $inputs[0] as [ $tag, $at ] ) {
				++$found;
				$exempt = null;
				foreach ( array_keys( self::NOT_A_SETTING ) as $needle ) {
					if ( str_contains( $tag, $needle ) ) {
						$exempt = $needle;
					}
				}
				$before = substr( $text, 0, $at );
				$label  = strrpos( $before, '<label' );
				$open   = false === $label ? '' : substr( $before, $label, (int) strpos( substr( $before, $label ), '>' ) + 1 );
				if ( str_contains( $open, 'wc-toggle' ) ) {
					++$toggles;
					continue;
				}
				if ( null !== $exempt ) {
					$used[ $exempt ] = true;
					continue;
				}
				$bare[] = substr( $file->getPathname(), strlen( $root ) + 1 ) . ': ' . $tag;
			}
		}

		self::assertGreaterThan( count( self::NOT_A_SETTING ), $found, 'The scan read the admin templates\' checkboxes.' );
		self::assertGreaterThan( 0, $toggles, 'The scan found the toggles.' );
		self::assertSame( array(), $bare, 'An on/off setting is a <label class="wc-toggle">; a list pick joins NOT_A_SETTING with its reason.' );
		self::assertSame( array(), array_values( array_diff( array_keys( self::NOT_A_SETTING ), array_keys( $used ) ) ), 'Every exemption still names a checkbox.' );
	}
}
