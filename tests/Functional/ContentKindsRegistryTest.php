<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Content\Kinds;
use WaitCast\Content\Media;
use WaitCast\Model\ContentItems;

/**
 * Every kind of content item is declared once, whole, in Kinds (#655):
 * the model's list of kinds and the media registry's file types are the
 * same kinds, and every descriptor carries every key with a value of its
 * shape, so a layer that asks a capability never meets a kind that lacks it.
 *
 * @covers \WaitCast\Content\Kinds
 */
final class ContentKindsRegistryTest extends \WP_UnitTestCase {

	private const BOOLEANS = array( 'title', 'single', 'card', 'card_image', 'sound', 'subtitles', 'sources', 'track', 'preview', 'frequency', 'duration', 'measured', 'headlines' );

	public function test_the_registry_holds_the_models_kinds_in_its_order(): void {
		self::assertSame( ContentItems::KINDS, Kinds::names() );
	}

	public function test_the_kinds_made_of_a_file_are_the_media_registrys(): void {
		$files = array_values( array_filter( Kinds::names(), static fn( string $kind ): bool => Kinds::from( $kind, Kinds::SOURCE_FILE ) ) );

		self::assertSame( array_keys( Media::TYPES ), $files );
	}

	public function test_every_kind_carries_every_key_with_a_value_of_its_shape(): void {
		$keys = null;
		foreach ( Kinds::names() as $kind ) {
			$one = Kinds::get( $kind );
			self::assertIsArray( $one, $kind );
			$keys ??= array_keys( $one );
			self::assertSame( $keys, array_keys( $one ), "{$kind} does not declare the same keys as the first kind." );

			self::assertContains( $one['source'], array( Kinds::SOURCE_FILE, Kinds::SOURCE_URL, Kinds::SOURCE_POSTS, Kinds::SOURCE_NONE ), $kind );
			self::assertContains( $one['list'], array( Kinds::LIST_SCREEN, Kinds::LIST_MUSIC, Kinds::LIST_TICKERS ), $kind );
			self::assertContains( $one['columns'], array( '', Kinds::COLUMNS_TICKER, Kinds::COLUMNS_AGENDA, Kinds::COLUMNS_COUNTDOWN, Kinds::COLUMNS_STREAM ), $kind );
			self::assertNotSame( array(), $one['fits'], "{$kind} has no default fit." );
			self::assertSame( array(), array_diff( $one['fits'], array( ContentItems::FIT_CONTAIN, ContentItems::FIT_COVER, ContentItems::FIT_BLUR, ContentItems::FIT_FRAME ) ), $kind );
			self::assertSame( array(), array_diff( $one['caption'], Kinds::CAPTION_PARTS ), $kind );
			self::assertGreaterThan( 0, $one['seconds'], $kind );
			self::assertContains( $one['counts'], array( Kinds::COUNTS_PLAYS, Kinds::COUNTS_POST, Kinds::COUNTS_TIME, Kinds::COUNTS_RUN ), $kind );
			foreach ( self::BOOLEANS as $key ) {
				self::assertIsBool( $one[ $key ], "{$kind}.{$key}" );
			}
		}

		$checked = array_merge( array( 'source', 'list', 'entry', 'label', 'fits', 'caption', 'panel_file', 'columns', 'seconds', 'counts' ), self::BOOLEANS );
		sort( $checked );
		$declared = (array) $keys;
		sort( $declared );
		self::assertSame( $checked, $declared, 'A key joined the kinds without a check of its shape here.' );
	}

	public function test_a_group_of_columns_belongs_to_one_kind(): void {
		foreach ( array( Kinds::COLUMNS_TICKER, Kinds::COLUMNS_AGENDA, Kinds::COLUMNS_COUNTDOWN ) as $columns ) {
			$owners = array_filter( Kinds::names(), static fn( string $kind ): bool => Kinds::owns( $kind, $columns ) );
			self::assertCount( 1, $owners, $columns );
		}
	}

	public function test_an_unknown_kind_has_nothing(): void {
		self::assertNull( Kinds::get( 'nope' ) );
		self::assertFalse( Kinds::can( 'nope', 'title' ) );
		self::assertFalse( Kinds::from( 'nope', Kinds::SOURCE_NONE ) );
		self::assertFalse( Kinds::owns( 'nope', '' ) );
		self::assertSame( 'x', Kinds::value( 'nope', 'list', 'x' ) );
	}
}
