<?php
/**
 * A push notice to whoever reads reports when a ticket is rated low.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Push;

use WaitCast\Access\Roles;
use WaitCast\Admin\Menu;
use WaitCast\Follow\Survey;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Services;
use WaitCast\Reports\Report;

/**
 * Tells the accounts that may view reports, through the Site PWA app, that a
 * ticket was rated {@see self::LOW_MAX} or less on the follow page (#222),
 * one notice per answer. It names the location, the service, the desk and
 * the score, and never the comment, which is free text a person may have put
 * a name in, and a notice shows on a locked screen.
 *
 * Without Site PWA, or with push off, nothing is sent and the score still
 * counts on the Overview and in the reports. The kind is declared only to an
 * account that may view reports and to a request with no account, which is
 * what the follow page sends; so it shows on Preferences to managers alone
 * while its switch still holds when the notice is sent, as
 * {@see DeviceAlert}'s does.
 */
final class LowScore {

	/**
	 * The highest score that raises a notice.
	 */
	public const LOW_MAX = 2;

	/**
	 * The kind of notice, which each reader can turn off.
	 */
	public const KIND = 'waitcast_low_score';

	/**
	 * Declare the kind. Default priority: the filter only collects kinds.
	 */
	public static function register(): void {
		add_filter( 'site_pwa_push_types', array( self::class, 'types' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Site PWA's filter, which collects the kinds of notice.
	}

	/**
	 * Declare the kind to a reader of reports, or to a request with no account.
	 *
	 * @param mixed $types The kinds declared so far.
	 * @return array<string, mixed>
	 */
	public static function types( $types ): array {
		$types = is_array( $types ) ? $types : array();
		if ( is_user_logged_in() && ! current_user_can( Roles::VIEW_REPORTS ) ) {
			return $types;
		}
		$types[ self::KIND ] = array(
			'label'       => __( 'A low satisfaction score', 'waitcast' ),
			/* translators: %d: the highest score that raises a notice. */
			'description' => sprintf( __( 'When someone rates their service %d or less on the follow page.', 'waitcast' ), self::LOW_MAX ),
			'default'     => true,
		);
		return $types;
	}

	/**
	 * Whether a score raises a notice.
	 *
	 * @param int $score 1 to 5.
	 */
	public static function low( int $score ): bool {
		return $score <= self::LOW_MAX;
	}

	/**
	 * The accounts that may view reports: the role's holders and the site's
	 * administrators, who hold every WaitCast capability by
	 * {@see Roles::grant()} rather than by a stored one.
	 *
	 * @return list<int>
	 */
	public static function readers(): array {
		$ids = get_users(
			array(
				'capability__in' => array( Roles::VIEW_REPORTS, 'manage_options' ),
				'fields'         => 'ID',
			)
		);
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Queue one notice about one answer. The tag is the answer's, so two low
	 * scores are two notices.
	 *
	 * @param int    $rating   The answer's id.
	 * @param int    $location The location's id.
	 * @param int    $service  The service's id.
	 * @param int    $desk     The desk's id, 0 for none.
	 * @param int    $score    The score.
	 * @param string $day      The ticket's day, `Y-m-d`.
	 */
	public static function send( int $rating, int $location, int $service, int $desk, int $score, string $day ): void {
		$readers = self::readers();
		if ( ! $readers ) {
			return;
		}
		$place = Locations::find( $location );
		$what  = Services::find( $service );
		$where = $desk > 0 ? Desks::find( $desk ) : null;
		$name  = null === $place ? '' : (string) $place['name'];
		/* translators: 1: the score, 2: the highest score. */
		$scored = sprintf( __( 'Score %1$d of %2$d', 'waitcast' ), $score, Survey::SCORE_MAX );
		$parts  = array_filter( array( null === $what ? '' : (string) $what['name'], null === $where ? '' : (string) $where['label'], $scored ) );
		do_action(
			'site_pwa_push', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Site PWA's action, which sends a push notice.
			$readers,
			array(
				/* translators: %s: the location's name. */
				'title' => sprintf( __( 'Low score at %s', 'waitcast' ), $name ),
				'body'  => implode( ' · ', $parts ),
				'url'   => Menu::url(
					Menu::REPORTS,
					array(
						'from'     => $day,
						'to'       => $day,
						'location' => $location,
						'group'    => Report::GROUP_COMMENTS,
					)
				),
				'tag'   => 'waitcast-rating-' . $rating,
			),
			self::KIND
		);
	}
}
