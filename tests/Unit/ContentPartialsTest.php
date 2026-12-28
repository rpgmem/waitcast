<?php
/**
 * The content editor's kinds each have their own place (#751).
 *
 * `templates/admin/content.php` keeps the screen's frame. Everything a kind
 * prints for itself and no other kind sits under
 * `templates/admin/partials/content/<kind>/`:
 *
 *  - `draft.php`: the form that adds one;
 *  - `rules.php`: its own rules in an item's rules form;
 *  - `fields.php`: the fields its draft and its rules share, which return
 *    the closure that prints them.
 *
 * A block that several kinds take (the sound of a video and a stream, the
 * timing, the window, the panels) stays in `content.php`.
 *
 * This holds the shape, not the markup. Whether a partial is reached at all
 * is `TemplateLoaderTest`'s.
 *
 * @package WaitCast\Tests\Unit
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WaitCast\Model\ContentItems;

/**
 * @coversNothing Its subject is the layout of the content editor's templates.
 */
final class ContentPartialsTest extends TestCase {

	private const DIR = __DIR__ . '/../../templates/admin/partials/content';

	private const SCREEN = __DIR__ . '/../../templates/admin/content.php';

	/**
	 * The files a kind's folder may hold.
	 */
	private const FILES = array( 'draft.php', 'fields.php', 'rules.php' );

	/**
	 * The kinds' folders, by scandir.
	 *
	 * @return list<string>
	 */
	private static function folders(): array {
		$names = array_values( array_diff( (array) scandir( self::DIR ), array( '.', '..' ) ) );
		sort( $names );
		return $names;
	}

	public function test_the_scan_sees_every_folder(): void {
		$globbed = array_map( 'basename', (array) glob( self::DIR . '/*', GLOB_ONLYDIR ) );
		sort( $globbed );
		self::assertNotSame( array(), self::folders(), 'The scan found no folder: the guard would pass on nothing.' );
		self::assertSame( $globbed, self::folders(), 'Two traversals disagree on the folders.' );
	}

	public function test_each_folder_is_a_kind_and_holds_only_its_parts(): void {
		foreach ( self::folders() as $kind ) {
			self::assertContains( $kind, ContentItems::KINDS, "templates/admin/partials/content/$kind/ names no kind." );
			$files = array_values( array_diff( (array) scandir( self::DIR . '/' . $kind ), array( '.', '..' ) ) );
			self::assertNotSame( array(), $files, "$kind/ is empty." );
			self::assertSame( array(), array_values( array_diff( $files, self::FILES ) ), "$kind/ holds a file that is not one of " . implode( ', ', self::FILES ) . '.' );
		}
	}

	public function test_a_draft_is_its_kinds_only_and_none_is_left_in_the_screen(): void {
		$drafts = 0;
		foreach ( self::folders() as $kind ) {
			$file = self::DIR . "/$kind/draft.php";
			if ( ! is_file( $file ) ) {
				continue;
			}
			++$drafts;
			preg_match_all( '/data-wc-draft-template="([^"]*)"/', (string) file_get_contents( $file ), $found );
			self::assertSame( array( $kind ), $found[1], "$kind/draft.php holds exactly its own kind's draft." );
		}
		self::assertGreaterThan( 0, $drafts, 'No draft was read.' );
		self::assertStringNotContainsString( 'data-wc-draft-template=', (string) file_get_contents( self::SCREEN ), 'A kind\'s draft belongs in its folder.' );
	}

	public function test_rules_are_only_their_kinds(): void {
		$rules = 0;
		foreach ( self::folders() as $kind ) {
			$file = self::DIR . "/$kind/rules.php";
			if ( ! is_file( $file ) ) {
				continue;
			}
			++$rules;
			preg_match_all( '/data-wc-for="([^"]*)"/', (string) file_get_contents( $file ), $found );
			self::assertNotSame( array(), $found[1], "$kind/rules.php says whose rules it holds." );
			foreach ( $found[1] as $for ) {
				self::assertSame( $kind, $for, "$kind/rules.php holds only $kind's rules; a block several kinds take stays in content.php." );
			}
		}
		self::assertGreaterThan( 0, $rules, 'No rules were read.' );
	}
}
