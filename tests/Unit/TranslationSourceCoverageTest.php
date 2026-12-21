<?php

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Every source string has a translation in each compiled catalogue. Run
 * bin/i18n.sh after changing a string, translate it in the .po, then run it
 * again. Whether the three files of a locale agree with each other is
 * TranslationCatalogueAgreementTest's question.
 *
 * @coversNothing
 */
final class TranslationSourceCoverageTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	public function test_every_source_string_is_translated_in_every_catalogue(): void {
		$strings = $this->sourceStrings();
		self::assertNotEmpty( $strings, 'No source string was found.' );

		$catalogues = glob( self::ROOT . '/languages/*.l10n.php' ) ?: array();
		self::assertNotEmpty( $catalogues, 'No compiled catalogue was found.' );

		foreach ( $catalogues as $file ) {
			$messages = ( require $file )['messages'];
			foreach ( $strings as $string ) {
				self::assertArrayHasKey( $string, $messages, basename( $file ) . " has no translation for: {$string}" );
			}
		}
	}

	/**
	 * Literal strings passed to the translation functions in the sources:
	 * plain, with a context, and plural.
	 *
	 * @return list<string>
	 */
	private function sourceStrings(): array {
		$files = array( self::ROOT . '/waitcast.php' );
		foreach ( array( '/src', '/templates' ) as $dir ) {
			if ( ! is_dir( self::ROOT . $dir ) ) {
				continue;
			}
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::ROOT . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $file ) {
				$files[] = $file->getPathname();
			}
		}
		// WordPress translates the header's Description on the Plugins screen,
		// although it is no __() call; bin/i18n.sh adds it to the .pot.
		preg_match( '/^\s*\*\s*Description:\s*(.+)$/m', (string) file_get_contents( self::ROOT . '/waitcast.php' ), $description );
		$strings = array( trim( $description[1] ?? '' ) );
		foreach ( $files as $file ) {
			preg_match_all( "/\\b(?:__|_e|esc_html__|esc_html_e|esc_attr__|esc_attr_e)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*,\\s*'waitcast'/", (string) file_get_contents( $file ), $m );
			foreach ( $m[1] as $s ) {
				$strings[] = stripslashes( $s );
			}
			// A string with a context is keyed "context\4string" in a catalogue.
			preg_match_all( "/\\b(?:_x|_ex|esc_html_x|esc_attr_x)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*,\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*,\\s*'waitcast'/", (string) file_get_contents( $file ), $m );
			foreach ( $m[1] as $i => $s ) {
				$strings[] = stripslashes( $m[2][ $i ] ) . "\4" . stripslashes( $s );
			}
			// A plural is keyed by its singular, a noop one too (#688).
			preg_match_all( "/\\b_n(?:_noop)?\\(\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*,\\s*'(?:[^'\\\\]|\\\\.)*'\\s*,[^;]*?'waitcast'/", (string) file_get_contents( $file ), $m );
			foreach ( $m[1] as $s ) {
				$strings[] = stripslashes( $s );
			}
		}
		return array_values( array_unique( $strings ) );
	}
}
