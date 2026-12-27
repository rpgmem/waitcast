<?php
/**
 * The documentation markup, whole.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Admin\DocMarkup;
use WaitCast\Icons;
use WP_UnitTestCase;

/**
 * Each part of the documentation markup (#927) printed whole and in order:
 * a fragment that contains the right pieces can still have them in the
 * wrong order, lose a closing tag, or lose its icon.
 *
 * @covers \WaitCast\Admin\DocMarkup
 */
final class DocMarkupRulesTest extends WP_UnitTestCase {

	/**
	 * What a call prints.
	 *
	 * @param callable $call The call.
	 */
	private function printed( callable $call ): string {
		ob_start();
		$call();
		return (string) ob_get_clean();
	}

	public function test_the_lead_is_its_text_inside_its_paragraph(): void {
		self::assertSame(
			'<p class="wc-doc-lead">Press <span class="wc-doc-ui">Save</span>.</p>',
			$this->printed( static fn() => DocMarkup::lead( 'Press **Save**.' ) )
		);
	}

	public function test_the_contents_link_every_section_in_order(): void {
		self::assertSame(
			'<ul class="wc-doc-toc"><li><a href="#wc-doc-desks-open">Open</a></li><li><a href="#wc-doc-desks-close">Close</a></li></ul>',
			$this->printed(
				static fn() => DocMarkup::toc(
					'desks',
					array(
						'open'  => 'Open',
						'close' => 'Close',
					)
				)
			)
		);
	}

	public function test_a_heading_carries_its_icon_before_its_title(): void {
		self::assertNotSame( '', Icons::svg( 'bulb' ) );
		self::assertSame(
			'<h3 class="wc-doc-heading" id="wc-doc-desks-open">' . Icons::svg( 'bulb' ) . '<span>Open</span></h3>',
			$this->printed( static fn() => DocMarkup::heading( 'desks', 'open', 'bulb', 'Open' ) )
		);
	}

	public function test_a_table_closes_after_its_rows(): void {
		self::assertSame(
			'<div class="wc-doc-table-wrap"><table class="wc-doc-table"><thead><tr><th scope="col">Mode</th></tr></thead><tbody><tr><td><code>auto</code></td></tr></tbody></table></div>',
			$this->printed( static fn() => DocMarkup::table( array( 'Mode' ), array( array( '`auto`' ) ) ) )
		);
	}

	public function test_a_note_carries_the_icon_of_its_kind_before_its_text(): void {
		self::assertNotSame( Icons::svg( 'bulb' ), Icons::svg( 'warning' ) );
		self::assertSame(
			'<div class="wc-doc-note is-tip">' . Icons::svg( 'bulb' ) . '<p>Tip.</p></div>',
			$this->printed( static fn() => DocMarkup::note( 'Tip.', 'tip' ) )
		);
		self::assertSame(
			'<div class="wc-doc-note is-caution">' . Icons::svg( 'warning' ) . '<p>Careful.</p></div>',
			$this->printed( static fn() => DocMarkup::note( 'Careful.' ) )
		);
	}
}
