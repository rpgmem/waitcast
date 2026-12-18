<?php
/**
 * The text WaitCast suggests for the site's privacy policy.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Privacy;

use WaitCast\Access\Identity;
use WaitCast\Access\PhotoVersions;
use WaitCast\Access\Retention;
use WaitCast\Follow\Survey;
use WaitCast\Queue\DailyJob;

/**
 * Suggests the paragraphs of the privacy policy that describe what WaitCast
 * keeps (#104), in Settings → Privacy → Policy Guide. Every figure comes from
 * the constant that decides it, so the text cannot drift from the code.
 */
final class Policy {

	/**
	 * Hook on `admin_init`, where WordPress collects the suggestions for its
	 * Policy Guide (`wp_add_privacy_policy_content()` must run there or
	 * later); default priority.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'add' ) );
	}

	/**
	 * Hand the text to WordPress.
	 */
	public static function add(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( __( 'WaitCast', 'waitcast' ), self::text() );
		}
	}

	/**
	 * The suggested text, as HTML.
	 */
	public static function text(): string {
		$paragraphs = array(
			'<p class="privacy-policy-tutorial">' . esc_html__( 'WaitCast keeps the names of the people who take a service ticket. The paragraphs below describe what it keeps and for how long; adapt them to how your reception uses it, and say who is responsible for the data.', 'waitcast' ) . '</p>',
			'<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'waitcast' ) . '</strong> ' . esc_html__( 'When you take a service ticket at our reception, we record the name you give, the service you chose, whether you asked for general or priority service, and the times your ticket was issued, called and finished. Choosing priority service may say something about you, such as your age, a pregnancy or a disability; we use it only to call you in the right order.', 'waitcast' ) . '</p>',
			'<p>' . esc_html(
				sprintf(
					/* translators: %d: how many days a ticket is kept. */
					__( 'Your name is stored encrypted. The operator who calls you sees it whole while serving you, so they can confirm it is you, and abbreviated (first name and initials) in the list of those waiting; a screen in the waiting room shows it, abbreviated, only where we turned that on; otherwise the screen shows the ticket and the desk alone. Tickets are deleted %d days after their day. We keep only daily totals per service, such as how many people were served and the average wait, which contain no names.', 'waitcast' ),
					DailyJob::RETENTION_DAYS
				)
			) . '</p>',
			'<p>' . esc_html__( 'The QR code on your ticket opens a page that follows your place in the queue. Its address carries a random code that identifies only the ticket, and the page never shows your name.', 'waitcast' ) . '</p>',
			'<p>' . esc_html__( 'When a ticket is linked to your account on this site, you may receive a notification when you are next in line, when you are called, and when a ticket marked absent goes back to the queue. A notification shows the ticket and the desk, never your name. You can ask for a copy of these tickets or for your name to be removed from them through the site\'s privacy request.', 'waitcast' ) . '</p>',
			'<p>' . esc_html(
				sprintf(
					/* translators: %d: how many days a survey comment is kept. */
					__( 'Where we ask how your service went, the page that follows your ticket asks for a score from 1 to 5 and an optional comment, once per ticket. The answer carries no name; it is tied to the service, the desk and the staff member who served you. The comment is stored encrypted and deleted after %d days; the score is kept to measure our service. Please do not write names or personal details in the comment.', 'waitcast' ),
					Survey::COMMENT_DAYS
				)
			) . '</p>',
			'<p>' . esc_html__( 'The screens and ticket machines at our reception have no account. They store no address or details of the people who use them; a device keeps only its own access code.', 'waitcast' ) . '</p>',
			'<p>' . esc_html__( 'The screens in our waiting room may show the weather. The site asks Open-Meteo for it with the coordinates of our reception and nothing else; no data about you is sent.', 'waitcast' ) . '</p>',
			'<p>' . esc_html__( 'For our staff: the account that called each ticket and the desk it served at are recorded with the ticket, and deleted with it.', 'waitcast' ) . '</p>',
			'<p>' . esc_html(
				sprintf(
					/* translators: %d: how many days a ticket is kept. */
					__( 'Only the staff we authorise to look up tickets see the full name, on a screen of the site\'s administration, to confirm whether and when someone was served. Only the staff allowed to audit may download a day of that list, and every download is recorded; the list lasts the same %d days as the tickets.', 'waitcast' ),
					DailyJob::RETENTION_DAYS
				)
			) . '</p>',
		);
		if ( Identity::available() ) {
			$paragraphs = array_merge( $paragraphs, self::access() );
		}
		return implode( "\n", $paragraphs );
	}

	/**
	 * The paragraphs about access control (#380), suggested only while it is
	 * offered, since a site that records no entry has nothing to say.
	 *
	 * @return list<string>
	 */
	private static function access(): array {
		return array(
			'<p class="privacy-policy-tutorial">' . esc_html__( 'The paragraphs below describe access control, where a reception records who enters the building. Say how long your issuers keep the records (between the shortest and the longest period WaitCast allows) and who audits them.', 'waitcast' ) . '</p>',
			'<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'waitcast' ) . '</strong> ' . esc_html__( 'When you enter the building, we record your full name and, where our reception asks for them, your CPF or RF, your e-mail address and a photo taken at the entrance, together with the date, the place and the purpose notice you read. Recording an entry declares that you are 18 or over. We use these records for the building\'s security.', 'waitcast' ) . '</p>',
			'<p>' . esc_html(
				sprintf(
					/* translators: 1: the fewest days a record is kept; 2: the most; 3: how many days a replaced photo is kept. */
					__( 'Every value is stored encrypted, and the photo in a folder the site never serves. We keep one record per CPF or RF, so you do not retype your data on a later visit: the entrance screen then shows only your first name and photo, for staff to confirm it is you, and every such lookup is recorded. Entries are deleted after the period our reception set, between %1$d and %2$d days, and your record goes with your last entry. A record keeps at most two photos: when a new one is taken, the previous one is kept %3$d days and then deleted.', 'waitcast' ),
					Retention::MIN,
					Retention::MAX,
					(int) ( PhotoVersions::KEEP_PREVIOUS / DAY_IN_SECONDS )
				)
			) . '</p>',
			'<p>' . esc_html__( 'Only staff allowed to audit see the full records, one at a time, and each time it is written to the site\'s activity log. When your CPF, RF or e-mail matches an account on this site, the record is linked to it. You can ask for a copy of your records or for their deletion through the site\'s privacy request, with your e-mail address, even without an account here; deleting them also deletes the photos.', 'waitcast' ) . '</p>',
		);
	}
}
