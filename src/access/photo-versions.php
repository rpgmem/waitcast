<?php
/**
 * A visitor's current and previous photo.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Access;

/**
 * At most two photos per visitor (#379). A new photo makes the current one
 * the previous one, which is kept for {@see KEEP_PREVIOUS} and then deleted:
 * long enough for an auditor to check a photo that did not match, and no
 * longer. The period is fixed, not a setting, as a data-minimisation decision
 * under the LGPD.
 *
 * A photo taken while a previous one is still kept replaces the current one
 * and leaves the previous one's deletion date where it was, so retakes never
 * stretch it. The previous one's date, operator, reason and deletion date
 * outlive its file. The daily job deletes a file whose time is over
 * ({@see purge()}), and every read asks {@see previous()}, so a late or
 * missed run never shows it.
 *
 * @phpstan-import-type Visitor from Records
 */
final class PhotoVersions {

	/**
	 * How long the previous photo is kept after the new one was taken.
	 */
	public const KEEP_PREVIOUS = 7 * DAY_IN_SECONDS;

	/**
	 * How old the current photo may be before a new one is asked for.
	 */
	public const RENEW_AFTER = YEAR_IN_SECONDS;

	/**
	 * The previous photo was replaced because it was a year old.
	 */
	public const RENEWED = 'renewal';

	/**
	 * The previous photo was replaced because it did not match the person.
	 */
	public const MISMATCH = 'mismatch';

	/**
	 * The rows the daily job reads at once.
	 */
	public const BATCH = 200;

	/**
	 * Whether a visitor's photo is a year old: a new one is then asked for
	 * even where the issuer leaves the photo optional.
	 *
	 * @param array<string, mixed> $visitor The visitor.
	 * @phpstan-param Visitor $visitor
	 * @param int                  $now     Unix UTC seconds.
	 */
	public static function stale( array $visitor, int $now ): bool {
		return '' !== $visitor['photo_file'] && null !== $visitor['photo_at'] && $now - $visitor['photo_at'] >= self::RENEW_AFTER;
	}

	/**
	 * Whether a visitor's photo is missing or too old, which the issuer's
	 * screen asks for.
	 *
	 * @param array<string, mixed> $visitor The visitor.
	 * @phpstan-param Visitor $visitor
	 * @param int                  $now     Unix UTC seconds.
	 */
	public static function due( array $visitor, int $now ): bool {
		return '' === $visitor['photo_file'] || null === $visitor['photo_at'] || $now - $visitor['photo_at'] >= self::RENEW_AFTER;
	}

	/**
	 * The previous photo's file while it is kept, '' once its time is over.
	 *
	 * @param array<string, mixed> $visitor The visitor.
	 * @phpstan-param Visitor $visitor
	 * @param int                  $now     Unix UTC seconds.
	 */
	public static function previous( array $visitor, int $now ): string {
		return null !== $visitor['previous_photo_until'] && $visitor['previous_photo_until'] > $now ? $visitor['previous_photo_file'] : '';
	}

	/**
	 * The columns a new photo changes, and the files it leaves behind.
	 *
	 * @param array<string, mixed> $visitor  The visitor as found.
	 * @phpstan-param Visitor $visitor
	 * @param string               $file     The new photo's file.
	 * @param int                  $operator The operator's account, 0 at an issuer.
	 * @param bool                 $mismatch Whether the current photo did not match the person.
	 * @param int                  $now      Unix UTC seconds.
	 * @return array{changes: array<string, mixed>, delete: list<string>}
	 */
	public static function replace( array $visitor, string $file, int $operator, bool $mismatch, int $now ): array {
		$changes = array(
			'photo_file' => $file,
			'photo_at'   => $now,
			'photo_by'   => $operator > 0 ? $operator : null,
		);
		$delete  = array();

		if ( '' !== self::previous( $visitor, $now ) ) {
			// A retake inside the window: the previous photo and its date stay.
			if ( '' !== $visitor['photo_file'] ) {
				$delete[] = $visitor['photo_file'];
			}
			return array(
				'changes' => $changes,
				'delete'  => $delete,
			);
		}

		// An expired previous file the daily job has not reached yet.
		if ( '' !== $visitor['previous_photo_file'] ) {
			$delete[] = $visitor['previous_photo_file'];
		}
		if ( '' !== $visitor['photo_file'] ) {
			$changes += array(
				'previous_photo_file'   => $visitor['photo_file'],
				'previous_photo_at'     => $visitor['photo_at'],
				'previous_photo_by'     => $visitor['photo_by'],
				'previous_photo_reason' => $mismatch ? self::MISMATCH : self::RENEWED,
				'previous_photo_until'  => $now + self::KEEP_PREVIOUS,
			);
		}
		return array(
			'changes' => $changes,
			'delete'  => $delete,
		);
	}

	/**
	 * Delete the previous photos whose time is over, file first.
	 *
	 * @param int $now Unix UTC seconds.
	 * @return int How many went.
	 */
	public static function purge( int $now ): int {
		$deleted = 0;
		do {
			$photos = Records::expiredPreviousPhotos( $now, self::BATCH );
			$read   = count( $photos );
			$batch  = 0;
			foreach ( $photos as $photo ) {
				PhotoStore::delete( $photo['file'] );
				if ( Records::forgetPreviousPhoto( $photo['id'], $photo['file'] ) ) {
					++$batch;
				}
			}
			$deleted += $batch;
			// A batch that forgot nothing would read the same rows again.
		} while ( self::BATCH === $read && $batch > 0 );
		return $deleted;
	}
}
