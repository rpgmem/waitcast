<?php
/**
 * The location copy at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Content\LocationCopy;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Locations;
use WP_Error;
use WP_UnitTestCase;

/**
 * What copying a location's content (#910) answers at its edges: ids sent
 * as text are ids, a location named twice is copied once, a copy past the
 * last position stays at the last, and only a page asks its address.
 *
 * @covers \WaitCast\Content\LocationCopy
 */
final class LocationCopyRulesTest extends WP_UnitTestCase {

	private int $source;
	private int $target;
	private int $requests = 0;

	public function set_up(): void {
		parent::set_up();
		$this->source = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->target = (int) Locations::insert( array( 'name' => 'Annex' ) );
		foreach (
			array(
				array(
					'kind'          => ContentItems::KIND_TEXT,
					'caption_title' => 'Welcome',
					'caption_text'  => 'Hello',
				),
				array(
					'kind'          => ContentItems::KIND_LINK,
					'url'           => 'https://news.example/',
					'caption_title' => 'Survey',
				),
			) as $item
		) {
			self::assertIsInt( ContentItems::insert( $item + array( 'location_id' => $this->source ) ) );
		}
		$this->requests = 0;
		add_filter(
			'pre_http_request',
			function (): WP_Error {
				++$this->requests;
				return new WP_Error( 'fake-offline', 'Offline.' );
			}
		);
	}

	public function test_ids_sent_as_text_are_ids_and_a_location_named_twice_is_copied_once(): void {
		self::assertInstanceOf( WP_Error::class, LocationCopy::copy( $this->source, array( (string) $this->source ), LocationCopy::MODE_ADD, false ) );

		$target = (string) $this->target;
		self::assertSame( array( $this->target => 2 ), LocationCopy::copy( $this->source, array( $target, $target ), LocationCopy::MODE_ADD, false ) );
		self::assertCount( 2, ContentItems::forLocation( $this->target ) );
		self::assertSame( 0, $this->requests, 'Neither a text nor a link asks its address.' );
	}

	public function test_a_copy_past_the_last_position_stays_at_the_last(): void {
		self::assertIsInt(
			ContentItems::insert(
				array(
					'location_id'   => $this->target,
					'kind'          => ContentItems::KIND_TEXT,
					'caption_title' => 'Last',
					'caption_text'  => 'Ours',
					'position'      => 65535,
				)
			)
		);
		self::assertSame( array( $this->target => 2 ), LocationCopy::copy( $this->source, array( $this->target ), LocationCopy::MODE_ADD, false ) );
		self::assertSame( array( 65535, 65535, 65535 ), array_column( ContentItems::forLocation( $this->target ), 'position' ) );
	}
}
