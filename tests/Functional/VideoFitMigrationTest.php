<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Database\Migrator;
use WaitCast\Database\Schema;
use WaitCast\Database\VideoFitMigration;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Locations;
use WP_UnitTestCase;

/**
 * The one-shot move of the saved videos onto the blurred background (#494).
 *
 * @covers \WaitCast\Database\VideoFitMigration
 * @covers \WaitCast\Database\Migrator
 */
final class VideoFitMigrationTest extends WP_UnitTestCase {

	private int $whole;
	private int $cropped;
	private int $image;

	public function set_up(): void {
		parent::set_up();
		$location      = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$video         = self::factory()->attachment->create_upload_object( dirname( __DIR__ ) . '/fixtures/media/h264.mp4' );
		$picture       = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$this->whole   = (int) ContentItems::insert( array( 'location_id' => $location, 'kind' => 'video', 'attachment_id' => $video, 'image_fit' => 'contain' ) );
		$this->cropped = (int) ContentItems::insert( array( 'location_id' => $location, 'kind' => 'video', 'attachment_id' => $video, 'image_fit' => 'cover' ) );
		$this->image   = (int) ContentItems::insert( array( 'location_id' => $location, 'kind' => 'image', 'attachment_id' => $picture ) );
	}

	/**
	 * Each item's fit, by id.
	 *
	 * @return array<int, string>
	 */
	private function fits(): array {
		$fits = array();
		foreach ( array( $this->whole, $this->cropped, $this->image ) as $id ) {
			$fits[ $id ] = (string) ( ContentItems::find( $id )['image_fit'] ?? '' );
		}
		return $fits;
	}

	public function test_an_install_from_before_the_revision_moves_its_whole_videos_only(): void {
		// Read first, so the model holds the rows in its cache.
		self::assertSame( 'contain', $this->fits()[ $this->whole ] );
		self::assertSame( 1, VideoFitMigration::run( VideoFitMigration::REVISION - 1 ) );
		self::assertSame(
			array(
				$this->whole   => 'blur',
				$this->cropped => 'cover',
				$this->image   => 'contain',
			),
			$this->fits(),
			'Through the model\'s cache too: the step retires it.'
		);
	}

	public function test_a_fresh_or_current_install_moves_nothing(): void {
		self::assertSame( 0, VideoFitMigration::run( 0 ) );
		self::assertSame( 0, VideoFitMigration::run( VideoFitMigration::REVISION ) );
		self::assertSame( 'contain', $this->fits()[ $this->whole ], 'A video set back to whole after the update stays whole.' );
	}

	public function test_the_migrator_runs_it_from_the_revision_it_found(): void {
		self::assertSame( Schema::REVISION, VideoFitMigration::REVISION, 'The step belongs to the current revision.' );
		update_option( Migrator::REVISION_OPTION, VideoFitMigration::REVISION - 1 );
		Migrator::maybeMigrate();
		self::assertSame( 'blur', $this->fits()[ $this->whole ] );
		self::assertSame( Schema::REVISION, (int) get_option( Migrator::REVISION_OPTION ) );

		ContentItems::update( $this->whole, array( 'image_fit' => 'contain' ) );
		Migrator::install();
		self::assertSame( 'contain', $this->fits()[ $this->whole ], 'Run again at the current revision, it moves nothing.' );
	}
}
