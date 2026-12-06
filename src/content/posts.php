<?php
/**
 * The site's posts on a panel.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Content;

use WaitCast\Model\ContentItems;
use WP_Post;
use WP_Query;

/**
 * A posts item as the panel plays it (#100): one card per post, with the
 * featured image's versions (#98), the title, what the item shows of the
 * excerpt, the date and the category, and the post's short address for the
 * QR code.
 *
 * The short address is `wp_get_shortlink()`, so a plugin that shortens posts
 * (Free Form Certificate's short URLs do, through `pre_get_shortlink`) is
 * used without WaitCast naming it; WordPress's own `?p=` address, then the
 * permalink, are the fallbacks. A post that is no longer published, or has a
 * password, is left out: a panel is a public screen.
 *
 * @phpstan-import-type Item from ContentItems
 * @phpstan-import-type Entry from Schedule
 * @phpstan-type Card array{title: string, excerpt: string|null, date: string|null, category: string|null, link: string, address: string, index: int, count: int}
 */
final class Posts {

	/**
	 * The words an excerpt keeps; the card clamps what is left to its lines.
	 */
	public const EXCERPT_WORDS = 40;

	/**
	 * A posts item's entries, in order: its post, or its latest posts.
	 *
	 * @param array<string, mixed>                      $item   The item.
	 * @param array{from: string|null, to: string|null} $window Its time window.
	 * @phpstan-param Item $item
	 * @return list<Entry>
	 */
	public static function entries( array $item, array $window ): array {
		$posts   = self::posts( $item );
		$count   = count( $posts );
		$entries = array();
		foreach ( $posts as $index => $post ) {
			$entries[] = self::entry( $item, $post, $index, $count, $window );
		}
		return $entries;
	}

	/**
	 * The posts an item names: its one post while it can show, or the latest
	 * published posts of its categories, newest first.
	 *
	 * @param array<string, mixed> $item The item.
	 * @phpstan-param Item $item
	 * @return list<WP_Post>
	 */
	public static function posts( array $item ): array {
		if ( null !== $item['post_id'] ) {
			$post = get_post( $item['post_id'] );
			return $post instanceof WP_Post && ContentItems::showable( $post->ID ) ? array( $post ) : array();
		}
		$args       = array(
			'post_type'           => 'post',
			'post_status'         => 'publish',
			'has_password'        => false,
			'posts_per_page'      => max( 1, min( ContentItems::POST_COUNT_MAX, $item['post_count'] ) ),
			'orderby'             => 'date',
			'order'               => 'DESC',
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
			'suppress_filters'    => false,
		);
		$categories = ContentItems::categoryIds( $item );
		if ( array() !== $categories ) {
			$args['category__in'] = $categories;
		}
		$query = new WP_Query( $args );
		return array_values( array_filter( (array) $query->posts, static fn( mixed $post ): bool => $post instanceof WP_Post ) );
	}

	/**
	 * The short address of a post: the shortlink, else the permalink.
	 *
	 * @param WP_Post $post The post.
	 */
	public static function link( WP_Post $post ): string {
		$link = wp_get_shortlink( $post->ID, 'post' );
		if ( '' === $link ) {
			$link = (string) get_permalink( $post );
		}
		return $link;
	}

	/**
	 * An address as the card writes it: no scheme, no `www.`, no trailing
	 * slash.
	 *
	 * @param string $link The address.
	 */
	public static function address( string $link ): string {
		return untrailingslashit( (string) preg_replace( '#^https?://(www\.)?#i', '', $link ) );
	}

	/**
	 * One post as the device takes it.
	 *
	 * @param array<string, mixed>                      $item  The item.
	 * @param WP_Post                                   $post  The post.
	 * @param int                                       $index Its place among the item's posts.
	 * @param int                                       $count How many posts the item plays.
	 * @param array{from: string|null, to: string|null} $window The item's time window.
	 * @phpstan-param Item $item
	 * @return Entry
	 */
	private static function entry( array $item, WP_Post $post, int $index, int $count, array $window ): array {
		$show    = $item['post_show'];
		$image   = (int) get_post_thumbnail_id( $post );
		$sources = $image > 0 ? Media::sources( $image ) : array();
		$largest = end( $sources );
		$link    = self::link( $post );
		$card    = array(
			'title'    => self::plain( get_the_title( $post ) ),
			'excerpt'  => 0 !== ( $show & ContentItems::SHOW_EXCERPT ) ? self::excerpt( $post ) : null,
			'date'     => 0 !== ( $show & ContentItems::SHOW_DATE ) ? (string) wp_date( (string) get_option( 'date_format' ), (int) get_post_timestamp( $post ) ) : null,
			'category' => 0 !== ( $show & ContentItems::SHOW_CATEGORY ) ? self::category( $post ) : null,
			'link'     => $link,
			'address'  => self::address( $link ),
			'index'    => $index,
			'count'    => $count,
		);
		$entry   = array(
			'id'      => $item['id'],
			'post'    => $post->ID,
			'kind'    => ContentItems::KIND_POST,
			'url'     => false === $largest ? '' : $largest['url'],
			'title'   => $card['title'],
			'bytes'   => false === $largest ? 0 : $largest['bytes'],
			// The image's address and the post's last change, so an edited
			// post or another featured image is downloaded again.
			'version' => substr( md5( $post->post_modified_gmt . '|' . ( false === $largest ? '' : $largest['url'] . '|' . $largest['bytes'] ) ), 0, 12 ),
			'seconds' => Media::seconds( $item ),
			'reload'  => 0,
			'same'    => false,
			'card'    => $card,
			'from'    => $window['from'],
			'to'      => $window['to'],
		);
		if ( array() !== $sources ) {
			$entry['sources'] = $sources;
		}
		return $entry;
	}

	/**
	 * The post's excerpt as plain text, at most EXCERPT_WORDS words; null
	 * when it has none.
	 *
	 * @param WP_Post $post The post.
	 */
	private static function excerpt( WP_Post $post ): ?string {
		$text = self::plain( wp_trim_words( get_the_excerpt( $post ), self::EXCERPT_WORDS ) );
		return '' === $text ? null : $text;
	}

	/**
	 * The name of a post's first category, null when it has none.
	 *
	 * @param WP_Post $post The post.
	 */
	private static function category( WP_Post $post ): ?string {
		$terms = get_the_category( $post->ID );
		return array() === $terms ? null : self::plain( $terms[0]->name );
	}

	/**
	 * Text with no markup and its entities read, as the panel sets it with
	 * `textContent`.
	 *
	 * @param string $text The text.
	 */
	private static function plain( string $text ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' ) );
	}
}
