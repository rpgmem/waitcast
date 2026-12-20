<?php

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * A layer asks a kind of content what it can do, never which kind it is
 * (#655). Kinds declares each kind once, and Media keeps the file types of
 * the kinds made of a file; anywhere else under src/, a comparison against a
 * content kind's name is a branch a new kind would have to find and extend.
 *
 * The panel's player is held the same way: `panel-content.js` asks its
 * `KINDS` map, never compares an entry's `kind`.
 *
 * Naming a kind as data stays allowed: a query for one kind's rows
 * (`where( array( 'kind' => ContentItems::KIND_AGENDA ) )`), the kind an
 * entry plays as, a file check against the image types.
 *
 * @coversNothing
 */
final class ContentKindDispatchTest extends TestCase {

	/**
	 * The registries, where a kind's name is the key.
	 */
	private const REGISTRIES = array( 'content/kinds.php', 'content/media.php' );

	private const KINDS = 'IMAGE|VIDEO|PAGE|MUSIC|POST|LINK|FIGURES|COUNTDOWN|TEXT|TICKER|AGENDA';

	private const NAMES = 'image|video|page|music|post|link|figures|countdown|text|ticker|agenda';

	public function test_no_layer_outside_the_registries_branches_on_a_content_kind(): void {
		$src      = (string) realpath( __DIR__ . '/../../src' );
		$found    = array();
		$scanned  = 0;
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $src, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			++$scanned;
			$relative = substr( $file->getPathname(), strlen( $src ) + 1 );
			if ( in_array( $relative, self::REGISTRIES, true ) ) {
				continue;
			}
			$self = 'model/content-items.php' === $relative;
			foreach ( explode( "\n", (string) file_get_contents( $file->getPathname() ) ) as $number => $line ) {
				if ( self::branches( $line, $self ) ) {
					$found[] = $relative . ':' . ( $number + 1 ) . ': ' . trim( $line );
				}
			}
		}

		self::assertSame( count( (array) glob( $src . '/{,*/,*/*/}*.php', GLOB_BRACE ) ), $scanned, 'The scan did not read every file under src/.' );
		self::assertGreaterThan( 0, $scanned );
		self::assertSame( array(), $found, "Ask Kinds what the kind can do instead:\n" . implode( "\n", $found ) );
	}

	public function test_the_player_asks_its_kinds_map(): void {
		$file  = (string) realpath( __DIR__ . '/../../assets/js/panel-content.js' );
		$lines = explode( "\n", (string) file_get_contents( $file ) );
		$found = array();
		foreach ( $lines as $number => $line ) {
			if ( self::branchesInScript( $line ) ) {
				$found[] = 'panel-content.js:' . ( $number + 1 ) . ': ' . trim( $line );
			}
		}

		self::assertGreaterThan( 1000, count( $lines ), 'The scan did not read the player.' );
		self::assertSame( array(), $found, "Ask kindOf() / cardOf() instead:\n" . implode( "\n", $found ) );
		self::assertStringContainsString( 'var KINDS = {', implode( "\n", $lines ), 'The player lost its kinds map.' );

		foreach ( array( "if ( 'video' === entry.kind ) {", "if ( shown && 'post' !== shown.kind ) {", "return file.entry.kind === 'music';" ) as $branch ) {
			self::assertTrue( self::branchesInScript( $branch ), $branch );
		}
		foreach ( array( "reached = { kind: entry ? entry.kind : null };", "var name = entry ? String( entry.kind || '' ) : '';", "if ( 'figures' === cardOf( shown ) ) {" ) as $data ) {
			self::assertFalse( self::branchesInScript( $data ), $data );
		}
	}

	/**
	 * Whether a line of the player compares an entry's kind with a name.
	 *
	 * @param string $line A line of source.
	 */
	private static function branchesInScript( string $line ): bool {
		$name = "'(?:" . self::NAMES . ")'";
		$kind = '[\w.]+\.kind\b';
		return 1 === preg_match( '/' . $name . '\s*[!=]==?\s*' . $kind . '|' . $kind . '\s*[!=]==?\s*' . $name . '/', $line );
	}

	/**
	 * The patterns catch each shape of a branch on a kind, and leave a kind named as data.
	 */
	public function test_the_patterns_tell_a_branch_from_a_kind_named_as_data(): void {
		$branches = array(
			"if ( ContentItems::KIND_VIDEO === \$item['kind'] ) {",
			"if ( \$item['kind'] !== ContentItems::KIND_TICKER ) {",
			"\$x = in_array( \$row['kind'], array( ContentItems::KIND_IMAGE, ContentItems::KIND_VIDEO ), true );",
			"if ( 'video' === \$item['kind'] ) {",
			"if ( \$item['kind'] == 'agenda' ) {",
			"\$a = match ( \$item['kind'] ) {",
			"switch ( \$kind ) {",
		);
		foreach ( $branches as $line ) {
			self::assertTrue( self::branches( $line, false ), $line );
		}
		self::assertTrue( self::branches( "if ( self::KIND_TEXT === \$kind ) {", true ) );
		self::assertTrue( self::branches( "if ( \$kind === self::KIND_COUNTDOWN ) {", true ) );

		$data = array(
			"foreach ( ContentItems::where( array( 'kind' => ContentItems::KIND_AGENDA ) ) as \$item ) {",
			"'kind'    => ContentItems::KIND_POST,",
			"if ( true === Media::check( \$chosen, ContentItems::KIND_IMAGE ) ) {",
			"if ( Devices::KIND_PANEL !== \$device['kind'] ) {",
			"\$kind = self::EMERGENCY === ( \$post['kind'] ?? null ) ? self::EMERGENCY : self::MESSAGE;",
			"if ( Kinds::can( \$item['kind'], 'subtitles' ) ) {",
			"return in_array( get_post_mime_type( \$id ), Media::TYPES[ ContentItems::KIND_IMAGE ], true ) ? \$id : 0;",
		);
		foreach ( $data as $line ) {
			self::assertFalse( self::branches( $line, false ), $line );
		}
		self::assertFalse( self::branches( "if ( self::KIND_TEXT === \$kind ) {", false ), 'Another class\'s self::KIND_ is its own.' );
	}

	/**
	 * Whether a line branches on a content kind.
	 *
	 * @param string $line A line of source.
	 * @param bool   $self Whether `self::` is ContentItems.
	 */
	private static function branches( string $line, bool $self ): bool {
		$owner    = $self ? '(?:ContentItems|self)' : 'ContentItems';
		$constant = $owner . '::KIND_(?:' . self::KINDS . ')\b';
		$name     = "'(?:" . self::NAMES . ")'";
		$kind     = "\\\$\\w+\\['kind'\\]";
		$patterns = array(
			'/' . $constant . '\s*[!=]==?/',
			'/[!=]==?\s*' . $constant . '/',
			'/\bin_array\s*\(.*(?<!\[ )(?<!\[)' . $constant . '/',
			'/' . $name . '\s*[!=]==?\s*' . $kind . '/',
			'/' . $kind . '\s*[!=]==?\s*' . $name . '/',
			'/\b(?:match|switch)\s*\(\s*(?:' . $kind . '|\$kind)\s*\)/',
		);
		foreach ( $patterns as $pattern ) {
			if ( 1 === preg_match( $pattern, $line ) ) {
				return true;
			}
		}
		return false;
	}
}
