<?php
/**
 * The site's posts on a panel.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Content;

use WaitCast\Model\ContentItems;
use WaitCast\Plugin;
use WaitCast\Settings;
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
 * password, is left out: a panel is a public screen. A post without a
 * featured image plays the default image (#106): the one a manager chose in
 * WaitCast → Devices → Panel defaults, else the plugin's own.
 *
 * @phpstan-import-type Item from ContentItems
 * @phpstan-import-type Entry from Schedule
 * @phpstan-import-type Window from Schedule
 * @phpstan-import-type Source from Media
 * @phpstan-type Card array{title: string, excerpt: string|null, date: string|null, category: string|null, link: string, address: string}
 */
final class Posts {

	/**
	 * The words an excerpt keeps; the card clamps what is left to its lines.
	 */
	public const EXCERPT_WORDS = 40;

	/**
	 * The plugin's default image, by width; each file is `assets/img/
	 * post-default-<width>.jpg`, in the 4:3 the card's image box is near.
	 */
	public const DEFAULT_WIDTHS = array( 800, 1600 );

	/**
	 * A posts item's entries, in order: its post, or its latest posts
	 * without the ones `$skip` names (#261).
	 *
	 * @param array<string, mixed> $item   The item.
	 * @param array<string, mixed> $window Its time window.
	 * @param int[]                $skip   Posts another item of the panel already plays.
	 * @phpstan-param Window $window
	 * @phpstan-param Item $item
	 * @return list<Entry>
	 */
	public static function entries( array $item, array $window, array $skip = array() ): array {
		$posts   = self::posts( $item, $skip );
		$entries = array();
		foreach ( $posts as $post ) {
			$entries[] = self::entry( $item, $post, $window );
		}
		return $entries;
	}

	/**
	 * The posts an item names: its one post while it can show, or the latest
	 * published posts of its categories, newest first, after the newest
	 * `post_offset` of them (#174), and only those published in the last
	 * `post_days` when it is set (#178).
	 *
	 * A latest-posts item leaves out the posts `$skip` names and takes the
	 * next ones in their place, so it still shows its count (#261). The
	 * offset counts the item's own list before anything is left out, so
	 * skipping a post never moves which posts the offset passes over. An
	 * item's one post is never skipped.
	 *
	 * @param array<string, mixed> $item The item.
	 * @param int[]                $skip Posts to leave out of a latest-posts item.
	 * @phpstan-param Item $item
	 * @return list<WP_Post>
	 */
	public static function posts( array $item, array $skip = array() ): array {
		if ( null !== $item['post_id'] ) {
			$post = get_post( $item['post_id'] );
			return $post instanceof WP_Post && ContentItems::showable( $post->ID ) ? array( $post ) : array();
		}
		$count      = max( 1, min( ContentItems::POST_COUNT_MAX, $item['post_count'] ) );
		$skip       = array_values( array_unique( array_map( 'intval', $skip ) ) );
		$args       = array(
			'post_type'           => 'post',
			'post_status'         => 'publish',
			'has_password'        => false,
			// Enough to fill the count after the skipped ones leave.
			'posts_per_page'      => $count + count( $skip ),
			'offset'              => max( 0, min( ContentItems::POST_OFFSET_MAX, $item['post_offset'] ) ),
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
		$days = max( 0, min( ContentItems::POST_DAYS_MAX, $item['post_days'] ) );
		if ( $days > 0 ) {
			// GMT, so the window does not move with the site's timezone.
			$args['date_query'] = array(
				array(
					'column'    => 'post_date_gmt',
					'after'     => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ),
					'inclusive' => true,
				),
			);
		}
		$query = new WP_Query( $args );
		$posts = array_filter( (array) $query->posts, static fn( mixed $post ): bool => $post instanceof WP_Post && ! in_array( (int) $post->ID, $skip, true ) );
		return array_slice( array_values( $posts ), 0, $count );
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
	 * @param array<string, mixed> $item  The item.
	 * @param WP_Post              $post  The post.
	 * @param array<string, mixed> $window The item's time window.
	 * @phpstan-param Window $window
	 * @phpstan-param Item $item
	 * @return Entry
	 */
	private static function entry( array $item, WP_Post $post, array $window ): array {
		$show    = $item['post_show'];
		$image   = (int) get_post_thumbnail_id( $post );
		$sources = $image > 0 ? Media::sources( $image ) : array();
		$own     = array() !== $sources;
		if ( ! $own ) {
			$sources = self::defaultSources();
		}
		$largest = end( $sources );
		$link    = self::link( $post );
		$card    = array(
			'title'    => self::plain( get_the_title( $post ) ),
			'excerpt'  => 0 !== ( $show & ContentItems::SHOW_EXCERPT ) ? self::excerpt( $post ) : null,
			'date'     => 0 !== ( $show & ContentItems::SHOW_DATE ) ? (string) wp_date( (string) get_option( 'date_format' ), (int) get_post_timestamp( $post ) ) : null,
			'category' => 0 !== ( $show & ContentItems::SHOW_CATEGORY ) ? self::category( $post ) : null,
			'link'     => $link,
			'address'  => self::address( $link ),
		);
		$entry   = array(
			'id'        => $item['id'],
			'post'      => $post->ID,
			'kind'      => ContentItems::KIND_POST,
			'url'       => false === $largest ? '' : $largest['url'],
			'title'     => $card['title'],
			'bytes'     => false === $largest ? 0 : $largest['bytes'],
			// The image's address and the post's last change, so an edited
			// post or another featured image is downloaded again.
			'version'   => substr( md5( $post->post_modified_gmt . '|' . ( false === $largest ? '' : $largest['url'] . '|' . $largest['bytes'] ) ), 0, 12 ),
			'seconds'   => Media::seconds( $item ),
			'reload'    => 0,
			'same'      => false,
			'card'      => $card,
			'from'      => $window['from'],
			'to'        => $window['to'],
			'when'      => $window['when'],
			'waiting'   => $window['waiting'],
			'frequency' => $window['frequency'],
		);
		if ( array() !== $sources ) {
			$entry['sources'] = $sources;
		}
		if ( self::over( $item, $own ) ) {
			$entry['style'] = ContentItems::STYLE_OVER;
		}
		return $entry;
	}

	/**
	 * Whether a card lays its text over its picture (#472): the item asks
	 * for it and has a picture of its own, or, without one, asks for the
	 * default image rather than the plain card.
	 *
	 * @param array<string, mixed> $item The item.
	 * @param bool                 $own  Whether the item has a picture of its own.
	 * @phpstan-param Item $item
	 */
	public static function over( array $item, bool $own ): bool {
		return ContentItems::STYLE_OVER === $item['card_style']
			&& ( $own || ContentItems::FALLBACK_DEFAULT === $item['card_fallback'] );
	}

	/**
	 * The versions of the image a post without a featured image plays: the
	 * manager's choice while it still has a version a panel can play, else
	 * the plugin's own, narrowest first.
	 *
	 * @return list<Source>
	 */
	public static function defaultSources(): array {
		$chosen = Settings::postImage();
		if ( $chosen > 0 ) {
			$sources = Media::sources( $chosen );
			if ( array() !== $sources ) {
				return $sources;
			}
		}
		$sources = array();
		foreach ( self::DEFAULT_WIDTHS as $width ) {
			$path = self::builtInPath( $width );
			$file = Plugin::dir() . $path;
			if ( is_readable( $file ) ) {
				$sources[] = array(
					'url'    => Plugin::url() . $path,
					'width'  => $width,
					'height' => intdiv( $width * 3, 4 ),
					'bytes'  => (int) filesize( $file ),
				);
			}
		}
		return $sources;
	}

	/**
	 * The address of the plugin's default image at its narrowest, which the
	 * settings screen previews.
	 */
	public static function builtInUrl(): string {
		return Plugin::url() . self::builtInPath( self::DEFAULT_WIDTHS[0] );
	}

	/**
	 * The path of one width of the plugin's default image.
	 *
	 * @param int $width The width.
	 */
	private static function builtInPath( int $width ): string {
		return 'assets/img/post-default-' . $width . '.jpg';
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
	public static function plain( string $text ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' ) );
	}
}
