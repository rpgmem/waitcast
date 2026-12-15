<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Admin\DocMarkup;
use WP_UnitTestCase;

/**
 * The parts a documentation topic is printed with (#483): text is escaped
 * before its two marks become markup, and every part prints what it was given.
 *
 * @covers \WaitCast\Admin\DocMarkup
 */
final class DocMarkupTest extends WP_UnitTestCase {

	public function test_text_escapes_before_it_marks_labels_and_code(): void {
		self::assertSame(
			'Press <span class="wc-doc-ui">Save</span> on <code>[waitcast_console]</code> &amp; &lt;b&gt;',
			DocMarkup::text( 'Press **Save** on `[waitcast_console]` & <b>' )
		);
		self::assertSame( '<span class="wc-doc-ui">&lt;script&gt;</span>', DocMarkup::text( '**<script>**' ), 'a mark never lets markup through' );
		self::assertSame( 'a * b', DocMarkup::text( 'a * b' ), 'a lone asterisk is text' );
	}

	public function test_each_part_prints_its_markup(): void {
		self::assertStringContainsString( '<p class="wc-doc-lead">', self::out( static fn() => DocMarkup::lead( 'Lead' ) ) );

		$toc = self::out( static fn() => DocMarkup::toc( 'content', array( 'add' => 'Adding <content>' ) ) );
		self::assertStringContainsString( 'href="#wc-doc-content-add">Adding &lt;content&gt;</a>', $toc );

		$heading = self::out( static fn() => DocMarkup::heading( 'content', 'add', 'plus', 'Adding' ) );
		self::assertStringContainsString( '<h3 class="wc-doc-heading" id="wc-doc-content-add">', $heading );
		self::assertStringContainsString( '<svg', $heading );

		self::assertSame( '<ol class="wc-doc-steps"><li>One</li><li><span class="wc-doc-ui">Two</span></li></ol>', self::out( static fn() => DocMarkup::steps( array( 'One', '**Two**' ) ) ) );
		self::assertSame( '<ul class="wc-doc-list"><li>A</li></ul>', self::out( static fn() => DocMarkup::items( array( 'A' ) ) ) );
		self::assertSame( '<dl class="wc-doc-options"><dt>Fit &amp; fill</dt><dd><span class="wc-doc-ui">Whole</span> image</dd></dl>', self::out( static fn() => DocMarkup::options( array( 'Fit & fill' => '**Whole** image' ) ) ) );

		$table = self::out( static fn() => DocMarkup::table( array( 'Choice', 'Plays' ), array( array( '**Always**', 'Any time' ) ) ) );
		self::assertStringContainsString( '<th scope="col">Choice</th>', $table );
		self::assertStringContainsString( '<td><span class="wc-doc-ui">Always</span></td><td>Any time</td>', $table );

		self::assertStringContainsString( 'class="wc-doc-note is-tip"', self::out( static fn() => DocMarkup::note( 'Tip', 'tip' ) ) );
		self::assertStringContainsString( 'class="wc-doc-note is-caution"', self::out( static fn() => DocMarkup::note( 'Careful' ) ) );
		self::assertSame( '<p class="wc-doc-subheading">Sub</p>', self::out( static fn() => DocMarkup::subheading( 'Sub' ) ) );
		self::assertSame( '<p>Para</p>', self::out( static fn() => DocMarkup::para( 'Para' ) ) );
	}

	public function test_a_section_id_is_never_read_as_a_topic_by_the_search(): void {
		self::assertStringStartsNotWith( 'waitcast-doc-', DocMarkup::anchor( 'content', 'add' ) );
		self::assertSame( 'wc-doc-content-add', DocMarkup::anchor( 'Content', 'a"dd' ) );
	}

	/**
	 * What a part prints.
	 *
	 * @param callable(): void $part The part.
	 * @return string The output.
	 */
	private static function out( callable $part ): string {
		ob_start();
		$part();
		return (string) ob_get_clean();
	}
}
