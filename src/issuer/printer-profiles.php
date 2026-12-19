<?php
/**
 * Printer brands: what each needs of the issuer's paper.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Issuer;

/**
 * The brands an issuer's printing may name (#610). A brand fills the paper's
 * three adjustable fields (the QR, the characters per line, the code page's
 * number), which stay editable: the saved fields are what prints, and a
 * brand whose fields were edited reads as adjusted, never as another brand.
 * A brand may also carry commands of its own, which only its printers take:
 * Bematech's switch into ESC/POS for one print, which `assets/js/escpos.js`
 * sends by the brand's id.
 *
 * Every value comes from the maker's manual, and none is guessed:
 * - Epson, TM-T20IV Technical Reference Guide: QR by `GS ( k`, table 3 is
 *   PC860, 48 characters on 80 mm.
 * - Elgin i9 programming manual, rev. 2.0 (2014): `ESC t` 2 is PC850 and 3
 *   PC860 (pp. 29-30), QR by `GS ( k` model 2 (pp. 52-55), 48 characters
 *   on 80 mm.
 * - Bematech MP-4200 TH programmer's manual, rev. 1.0 (2010): no QR command
 *   (`GS ( k` draws PDF417 only, p. 70), `GS v 0` in both modes, table 3 is
 *   PC860 in ESC/POS mode but 4 in its own ESC/Bema mode, and `GS F9h SP 1`
 *   selects ESC/POS until `GS F9h 1Fh 1` returns to the mode before (p. 88).
 *   The printer leaves the factory in ESC/Bema, whose bold, size and cut
 *   commands differ from ours, so the brand switches modes for each print.
 * Daruma is left out until its command manual is found: the DR800's user
 * manual names three command tables chosen at the front panel and does not
 * say which is ESC/POS.
 *
 * Every brand leaves the code page's number empty, because each one listed
 * numbers PC860 and PC850 as Epson does, which is the default.
 *
 * The suggestion reads what the issuer reports of its printer: the USB
 * vendor id, or the name the bridge lists. The vendor ids come from driver
 * listings and usb.ids rather than the manuals; that is enough for a
 * suggestion, which never changes a field until a manager saves it.
 *
 * @phpstan-type Fields array{qr: string, columns: int, codepage_number: int|null}
 */
final class PrinterProfiles {

	/**
	 * No brand: the fields as a manager set them.
	 */
	public const CUSTOM = 'custom';

	/**
	 * The fields of each brand, in the order the screen lists them. The
	 * first is the default.
	 *
	 * @var array<string, Fields>
	 */
	public const PROFILES = array(
		'generic'  => array(
			'qr'              => 'image',
			'columns'         => 0,
			'codepage_number' => null,
		),
		'epson'    => array(
			'qr'              => 'printer',
			'columns'         => 0,
			'codepage_number' => null,
		),
		'elgin'    => array(
			'qr'              => 'printer',
			'columns'         => 0,
			'codepage_number' => null,
		),
		'bematech' => array(
			'qr'              => 'image',
			'columns'         => 0,
			'codepage_number' => null,
		),
	);

	/**
	 * The USB vendor ids each brand's printers report.
	 *
	 * @var array<int, string>
	 */
	public const VENDORS = array(
		0x04B8 => 'epson',
		0x20D1 => 'elgin',
		0x0B1B => 'bematech',
	);

	/**
	 * What the name a computer gives each brand's printer holds.
	 *
	 * @var array<string, string>
	 */
	public const NAMES = array(
		'epson'    => '/\bepson\b|\btm-t\d/i',
		'elgin'    => '/\belgin\b/i',
		'bematech' => '/\bbematech\b|\bmp-\d{3,4}\b/i',
	);

	/**
	 * Every value an issuer's brand may take: the brands, then no brand.
	 *
	 * @return list<string>
	 */
	public static function ids(): array {
		return array_merge( array_keys( self::PROFILES ), array( self::CUSTOM ) );
	}

	/**
	 * A brand's name as the screen shows it.
	 *
	 * @param string $id One of {@see self::ids()}.
	 */
	public static function label( string $id ): string {
		return match ( $id ) {
			'generic'  => __( 'Generic', 'waitcast' ),
			'epson'    => 'Epson',
			'elgin'    => 'Elgin',
			'bematech' => 'Bematech',
			default    => __( 'Custom', 'waitcast' ),
		};
	}

	/**
	 * Whether an issuer's fields differ from its brand's. No brand is never
	 * adjusted: its fields are all there is.
	 *
	 * @param string $profile The issuer's brand.
	 * @param array  $fields  The issuer's fields.
	 * @phpstan-param Fields $fields
	 */
	public static function adjusted( string $profile, array $fields ): bool {
		$brand = self::PROFILES[ $profile ] ?? null;
		if ( null === $brand ) {
			return false;
		}
		return $brand['qr'] !== $fields['qr'] || $brand['columns'] !== $fields['columns'] || $brand['codepage_number'] !== $fields['codepage_number'];
	}

	/**
	 * The brand a printer looks like, from what the issuer reported of it:
	 * the USB vendor id first, then the name. Null when nothing matches.
	 *
	 * @param int|null    $vendor The USB vendor id, or null.
	 * @param string|null $name   The printer's name, or null.
	 */
	public static function suggest( ?int $vendor, ?string $name ): ?string {
		if ( null !== $vendor && isset( self::VENDORS[ $vendor ] ) ) {
			return self::VENDORS[ $vendor ];
		}
		if ( null === $name ) {
			return null;
		}
		foreach ( self::NAMES as $id => $pattern ) {
			if ( 1 === preg_match( $pattern, $name ) ) {
				return $id;
			}
		}
		return null;
	}

	/**
	 * Every brand's fields as the admin's form fills them: the number as the
	 * field's text, empty for the default.
	 *
	 * @return array<string, array{qr: string, columns: int, number: string}>
	 */
	public static function forScript(): array {
		$out = array();
		foreach ( self::PROFILES as $id => $fields ) {
			$out[ $id ] = array(
				'qr'      => $fields['qr'],
				'columns' => $fields['columns'],
				'number'  => self::text( $fields['codepage_number'] ),
			);
		}
		return $out;
	}

	/**
	 * A table number as the field shows it: empty for the default.
	 *
	 * @param int|null $number The number, or null for the default.
	 */
	private static function text( ?int $number ): string {
		return null === $number ? '' : (string) $number;
	}
}
