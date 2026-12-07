<?php
/**
 * The text WaitCast suggests for the site's privacy policy.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Privacy;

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
					__( 'Your name is stored encrypted. The operator who calls you sees it abbreviated (first name and initials), and a screen in the waiting room shows it, abbreviated, only where we turned that on; otherwise the screen shows the ticket and the desk alone. Tickets are deleted %d days after their day. We keep only daily totals per service, such as how many people were served and the average wait, which contain no names.', 'waitcast' ),
					DailyJob::RETENTION_DAYS
				)
			) . '</p>',
			'<p>' . esc_html__( 'The QR code on your ticket opens a page that follows your place in the queue. Its address carries a random code that identifies only the ticket, and the page never shows your name.', 'waitcast' ) . '</p>',
			'<p>' . esc_html__( 'When a ticket is linked to your account on this site, you may receive a notification when you are called or are next in line. A notification shows the ticket and the desk, never your name. You can ask for a copy of these tickets or for your name to be removed from them through the site\'s privacy request.', 'waitcast' ) . '</p>',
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
					__( 'Only the staff we authorise to look up tickets see the full name, on a screen of the site\'s administration, to confirm whether and when someone was served; that list cannot be downloaded and lasts the same %d days as the tickets.', 'waitcast' ),
					DailyJob::RETENTION_DAYS
				)
			) . '</p>',
		);
		return implode( "\n", $paragraphs );
	}
}
