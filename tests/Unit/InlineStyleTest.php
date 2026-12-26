<?php
/**
 * Ratchet on CSS written outside a stylesheet.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use WaitCast\Tests\Support\InlineStyles;
use PHPUnit\Framework\TestCase;

/**
 * Free Form Certificate's `InlineStyleTest`, under this plugin's prefix.
 *
 * CSS lives in `assets/css` (CLAUDE.md "Code"). What stays inline is frozen
 * here, per file, with the reason, and the register holds both ways: a new
 * occurrence fails (move it to the screen's sheet, or argue it in here), and
 * one that vanished fails too, so the win is locked in.
 *
 * It sees presence, never truth: a wrong reason passes.
 *
 * @coversNothing
 */
final class InlineStyleTest extends TestCase {

	/**
	 * File => why it writes CSS inline, and every occurrence it is allowed.
	 *
	 * @var array<string, array{reason: string, found: array<string, int>}>
	 */
	private const ALLOWED = array(
		'assets/js/admin-card-color.js' => array(
			'reason' => 'the Services tab previews the card colour being chosen, a value the administrator picks at run time',
			'found'  => array(
				".style.setProperty: .style.setProperty( '--wc-card-bg', color" => 1,
				".style.setProperty: .style.setProperty( '--wc-card-ink', Colors.ink( color" => 1,
			),
		),
		'assets/js/admin-content.js'    => array(
			'reason' => 'the storage meter\'s width, the share of the limit in use',
			'found'  => array(
				'.style.x =: .style.width = Math.min( 100, limit ? ( data.bytes / limit ) * 10' => 1,
			),
		),
		'assets/js/fit.js'              => array(
			'reason' => 'a ticket code\'s scale to fit its box, the box\'s width over the code\'s, known only once both are laid out (#759)',
			'found'  => array(
				'.style.setProperty: .style.setProperty( VAR, String( scale' => 1,
			),
		),
		'assets/js/follow.js'           => array(
			'reason' => 'the follow page\'s head takes the service\'s colour and its ink from the ticket\'s answer, or the follow accent from the settings, each checked as #rrggbb before it is set (#518)',
			'found'  => array(
				'.style.setProperty: .style.setProperty( name, color' => 1,
			),
		),
		'assets/js/issuer.js'           => array(
			'reason' => 'the accent the location configured, read from the issuer\'s board',
			'found'  => array(
				".style.setProperty: .style.setProperty( '--wc-accent', color" => 1,
				".style.setProperty: .style.setProperty( '--wc-accent-ink', ink" => 1,
			),
		),
		'assets/js/panel-content.js'    => array(
			'reason' => 'a post card clears the header and the band, whose heights are measured at run time, and a video shown whole keeps its text on its picture, whose size is known only once the video is read (#494)',
			'found'  => array(
				".style.setProperty: .style.setProperty( '--wc-post-bottom', ( band ? band.offsetHeight : 0" => 1,
				".style.setProperty: .style.setProperty( '--wc-post-top', ( head ? head.offsetHeight : 0" => 1,
				".style.setProperty: .style.setProperty( '--wc-video-x', ( area ? area.x : 0" => 1,
				".style.setProperty: .style.setProperty( '--wc-video-y', ( area ? area.y : 0" => 1,
			),
		),
		'assets/js/panel-cards.js'      => array(
			'reason' => 'an agenda\'s audience dot takes the colour Free Form Certificate gives the audience (#477, #748)',
			'found'  => array(
				".style.setProperty: .style.setProperty( '--wc-agenda-dot', dot" => 1,
			),
		),
		'assets/js/panel-ticker.js'     => array(
			'reason' => 'the headlines ticker clears the band, whose height is measured at run time, and its speed follows the length of its headlines (#476, #748)',
			'found'  => array(
				".style.setProperty: .style.setProperty( '--wc-ticker-bottom', ( band ? band.offsetHeight :" => 1,
				".style.setProperty: .style.setProperty( '--wc-ticker-seconds', seconds + 's'" => 1,
			),
		),
		'assets/js/panel.js'            => array(
			'reason' => 'the panel\'s configured colours, its theme\'s tokens (#777), the burn-in shift and the progress of what plays, all known at run time',
			'found'  => array(
				".style.setProperty: .style.setProperty( '--wc-p-accent', color" => 1,
				".style.setProperty: .style.setProperty( '--wc-p-accent', options.accent" => 1,
				".style.setProperty: .style.setProperty( '--wc-p-accent-ink', ink" => 1,
				".style.setProperty: .style.setProperty( '--wc-p-accent-ink', options.accent_ink" => 1,
				".style.setProperty: .style.setProperty( '--wc-p-bg', options.background" => 1,
				".style.setProperty: .style.setProperty( '--wc-p-bg-ink', options.background_ink" => 1,
				".style.setProperty: .style.setProperty( '--wc-p-dark-x', spot.x + '%'" => 1,
				".style.setProperty: .style.setProperty( '--wc-p-dark-y', spot.y + '%'" => 1,
				".style.setProperty: .style.setProperty( '--wc-p-hold', ( CALL_HOLD / 1000" => 1,
				".style.setProperty: .style.setProperty( '--wc-p-orbit-x', orbitPixels( at.x, short" => 1,
				".style.setProperty: .style.setProperty( '--wc-p-orbit-y', orbitPixels( at.y, short" => 1,
				".style.setProperty: .style.setProperty( '--wc-p-progress', String( Math.round( media.progr" => 1,
				'.style.setProperty: .style.setProperty( name, String( options.theme_tokens[ name ]' => 1,
			),
		),
	);

	public function test_no_new_inline_style(): void {
		$extra = array();
		foreach ( InlineStyles::found() as $file => $occurrences ) {
			foreach ( $occurrences as $key => $count ) {
				$allowed = self::ALLOWED[ $file ]['found'][ $key ] ?? 0;
				if ( $count > $allowed ) {
					$extra[] = "{$file}: {$key} ({$count}, allowed {$allowed})";
				}
			}
		}

		self::assertSame( array(), $extra, 'Move the CSS to the screen\'s stylesheet, or add it to ALLOWED with its reason.' );
	}

	public function test_the_register_only_shrinks(): void {
		$found = InlineStyles::found();
		$gone  = array();
		foreach ( self::ALLOWED as $file => $entry ) {
			foreach ( $entry['found'] as $key => $count ) {
				if ( ( $found[ $file ][ $key ] ?? 0 ) < $count ) {
					$gone[] = "{$file}: {$key}";
				}
			}
		}

		self::assertSame( array(), $gone, 'An allowed occurrence left: lower its count, or drop it from ALLOWED.' );
	}

	public function test_every_reason_says_something(): void {
		foreach ( self::ALLOWED as $file => $entry ) {
			self::assertGreaterThan( 20, strlen( $entry['reason'] ), "{$file} needs a reason." );
		}
	}

	public function test_the_patterns_on_synthetic_source(): void {
		$php = InlineStyles::phpCode( "<?php\n// style=\"a: b\" in a comment\n/** <style> in a docblock */\nconst STYLE = 'x';\necho '<p style=\"margin: 0\">';\nwp_add_inline_style( 'h', \$rule );\necho '<i data-wc-style=\"x\">';\n" );
		self::assertSame(
			array(
				'style=: style="margin: 0' => 1,
				'wp_add_inline_style: wp_add_inline_style( \'h\'' => 1,
			),
			InlineStyles::inCode( $php, true )
		);

		$js = InlineStyles::jsCode( "// el.style.color = 'red';\n/* <style> */\nel.style.display = 'none';\nel.style.color = c;\nel.style.setProperty( '--x', v );\nvar s = '<b style=\"x: y\">// not a comment</b>';\n" );
		self::assertSame(
			array(
				'.style.setProperty: .style.setProperty( \'--x\', v' => 1,
				'.style.x =: .style.color = c' => 1,
				'style=: style="x: y' => 1,
			),
			InlineStyles::inCode( $js, false )
		);
	}

	/**
	 * The scan's self-check: the files it reads are recounted by another
	 * route, and it finds the occurrences the register expects somewhere, so
	 * a scan that reads nothing fails rather than reports a clean tree.
	 */
	public function test_the_scan_cannot_collapse_in_silence(): void {
		$php = (int) shell_exec( 'find ' . escapeshellarg( InlineStyles::root() ) . '/src ' . escapeshellarg( InlineStyles::root() ) . '/bin ' . escapeshellarg( InlineStyles::root() ) . '/templates -name "*.php" | wc -l' ) + 2;
		$js  = count( array_filter( (array) glob( InlineStyles::root() . '/assets/js/*.js' ), static fn( $path ): bool => ! str_ends_with( (string) $path, '.min.js' ) ) );

		self::assertCount( $php, InlineStyles::phpFiles(), 'The PHP walk lost files.' );
		self::assertCount( $js, InlineStyles::jsFiles(), 'The script listing lost files.' );
		self::assertGreaterThan( 0, $js );
		self::assertNotEmpty( InlineStyles::found(), 'The scan found nothing at all.' );
	}
}
