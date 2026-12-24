<?php
/**
 * What each content kind accepts, pinned before the kinds registry (#655).
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Content\Schedule;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WP_Error;

/**
 * Every kind's smallest valid item, and each column one kind owns set on
 * every kind: the answer is the column refused, or `ok`. The table is the
 * rules as they stand, so moving them into one registry (#655) changes no
 * answer; a rule changed on purpose changes its cell here with it.
 *
 * @covers \WaitCast\Model\ContentItems
 * @covers \WaitCast\Content\Schedule
 */
final class ContentKindMatrixTest extends \WP_UnitTestCase {

	private int $location;
	private int $image;
	private int $video;
	private int $music;
	private int $post;

	public function set_up(): void {
		parent::set_up();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->image    = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$this->video    = self::factory()->attachment->create_upload_object( dirname( __DIR__ ) . '/fixtures/media/h264.mp4' );
		$this->music    = self::factory()->attachment->create( array( 'post_mime_type' => 'audio/mpeg' ) );
		wp_update_attachment_metadata( $this->music, array( 'filesize' => 1000 ) );
		$this->post = self::factory()->post->create();
	}

	/**
	 * Each kind's smallest valid item.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function bases(): array {
		return array(
			'image'     => array( 'attachment_id' => $this->image ),
			'video'     => array( 'attachment_id' => $this->video ),
			'music'     => array( 'attachment_id' => $this->music ),
			'page'      => array( 'url' => 'https://example.org/news' ),
			'stream'    => array( 'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' ),
			'post'      => array( 'post_count' => 3 ),
			'link'      => array(
				'url'           => 'https://example.org/news',
				'caption_title' => 'News',
			),
			'figures'   => array(),
			'countdown' => array(
				'caption_title' => 'Holidays',
				'countdown_at'  => '2027-01-10 08:00:00',
			),
			'text'      => array( 'caption_title' => 'Notice' ),
			'ticker'    => array( 'post_count' => 3 ),
			'agenda'    => array(
				'caption_title'    => 'Coming up',
				'agenda_schedules' => '1',
				'agenda_days'      => 3,
				'agenda_count'     => 3,
			),
		);
	}

	/**
	 * One column set to what only some kinds take.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function probes(): array {
		return array(
			'none'           => array(),
			'url'            => array( 'url' => 'https://example.org/other' ),
			'attachment'     => array( 'attachment_id' => $this->image ),
			'post_id'        => array( 'post_id' => $this->post ),
			'post_count'     => array( 'post_count' => 2 ),
			'duration'       => array( 'duration' => 10 ),
			'reload'         => array( 'reload' => 300 ),
			'countdown_at'   => array( 'countdown_at' => '2027-02-01 08:00:00' ),
			'countdown_show' => array( 'countdown_show' => ContentItems::COUNTDOWN_CLOCK ),
			'card_image'     => array( 'card_image' => $this->image ),
			'fit_cover'      => array( 'image_fit' => ContentItems::FIT_COVER ),
			'fit_blur'       => array( 'image_fit' => ContentItems::FIT_BLUR ),
			'place_top'      => array( 'caption_place' => 'top' ),
			'ground_fade'    => array( 'caption_ground' => ContentItems::GROUND_FADE ),
			'title'          => array( 'caption_title' => 'A title' ),
			'no_title'       => array( 'caption_title' => '' ),
			'text'           => array( 'caption_text' => 'Some text' ),
			'show_whole'     => array( 'caption_show' => ContentItems::SHOW_WHOLE ),
			'subtitle_color' => array( 'subtitle_color' => ContentItems::SUBTITLE_YELLOW ),
			'style_over'     => array( 'card_style' => ContentItems::STYLE_OVER ),
			'video_sound'    => array( 'video_sound' => 1 ),
			'frequency'      => array(
				'frequency'       => ContentItems::FREQUENCY_MORE,
				'frequency_every' => 3,
			),
			'ticker_source'  => array(
				'ticker_source' => ContentItems::TICKER_BOTH,
				'ticker_feeds'  => wp_json_encode( array( array( 'url' => 'https://example.org/feed' ) ) ),
				'ticker_every'  => 60,
			),
			'agenda_days'    => array( 'agenda_days' => 5 ),
			'stream_end'     => array( 'stream_end' => ContentItems::STREAM_END_TIME ),
			'stream_turn'    => array( 'stream_turn' => ContentItems::STREAM_TURN_ONE ),
			'ticker_order'   => array( 'ticker_order' => ContentItems::TICKER_ALTERNATE ),
			'ticker_under'   => array(
				'ticker_under' => ContentItems::UNDER_KINDS,
				'ticker_kinds' => 'image,video',
			),
			'ticker_cycle'   => array(
				'ticker_on'  => 2,
				'ticker_off' => 1,
			),
		);
	}

	/**
	 * What each probe answers on each kind.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function answers(): array {
		$answers = array();
		foreach ( $this->bases() as $kind => $base ) {
			foreach ( $this->probes() as $probe => $columns ) {
				$data   = array_merge( array( 'location_id' => $this->location, 'kind' => $kind ), $base, $columns );
				$result = ContentItems::insert( $data );
				$answers[ $kind ][ $probe ] = $result instanceof WP_Error ? (string) ( $result->get_error_data()['column'] ?? $result->get_error_code() ) : 'ok';
			}
		}
		return $answers;
	}

	public function test_each_kind_takes_what_it_owns_and_refuses_the_rest(): void {
		$answers = $this->answers();
		if ( '1' === getenv( 'WAITCAST_PRINT_KIND_MATRIX' ) ) {
			fwrite( STDERR, var_export( $answers, true ) );
		}
		self::assertSame( self::EXPECTED, $answers );
	}

	/**
	 * An agenda needs Free Form Certificate, so without it no entry: the
	 * table says so by its absence.
	 */
	public function test_each_kind_reaches_its_list_of_the_manifest_with_its_fields(): void {
		$pairing = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$rich = array(
			'image'     => array(
				'caption_title' => 'Title',
				'caption_text'  => 'Text',
			),
			'video'     => array(
				'caption_title' => 'Title',
				'video_sound'   => 1,
			),
			'page'      => array( 'reload' => 300 ),
			'link'      => array( 'caption_text' => 'Text' ),
			'figures'   => array( 'caption_title' => 'Today' ),
			'countdown' => array( 'caption_text' => 'Text' ),
			'text'      => array( 'caption_text' => 'Text' ),
		);
		$kinds = array();
		foreach ( $this->bases() as $kind => $base ) {
			$id = ContentItems::insert( array_merge( array( 'location_id' => $this->location, 'kind' => $kind ), $base, $rich[ $kind ] ?? array() ) );
			self::assertIsInt( $id, $kind );
			$kinds[ $id ] = $kind;
		}
		$manifest = Schedule::manifest( (array) Devices::find( (int) $claim['device']['id'] ), '2026-12-21' );
		$shapes   = array();
		foreach ( array( 'items', 'music', 'tickers' ) as $list ) {
			foreach ( $manifest[ $list ] as $entry ) {
				$keys = array_keys( $entry );
				sort( $keys );
				$shapes[ $kinds[ (int) $entry['id'] ] ] = $list . ' ' . $entry['kind'] . ': ' . implode( ',', $keys );
			}
		}
		ksort( $shapes );
		if ( '1' === getenv( 'WAITCAST_PRINT_KIND_MATRIX' ) ) {
			fwrite( STDERR, var_export( $shapes, true ) );
		}
		self::assertSame( self::SHAPES, $shapes );
	}

	private const SHAPES = array(
		'countdown' => 'items countdown: bytes,countdown,frequency,from,id,kind,reload,same,seconds,title,to,url,version,waiting,when',
		'figures'   => 'items figures: bytes,frequency,from,id,kind,reload,same,seconds,title,to,url,version,waiting,when',
		'image'     => 'items image: bytes,caption,fit,frequency,from,id,kind,reload,same,seconds,sources,title,to,url,version,waiting,when',
		'link'      => 'items post: bytes,card,frequency,from,id,kind,listed,post,reload,same,seconds,title,to,url,version,waiting,when',
		'music'     => 'music music: album,artist,bytes,frequency,from,id,kind,reload,same,seconds,title,to,url,version,waiting,when',
		'page'      => 'items page: bytes,frequency,from,id,kind,reload,same,seconds,title,to,url,version,waiting,when',
		'post'      => 'items post: bytes,card,frequency,from,id,kind,post,reload,same,seconds,sources,title,to,url,version,waiting,when',
		'stream'    => 'items stream: bytes,frequency,from,id,kind,reload,same,seconds,sound,stream,title,to,url,version,waiting,when',
		'text'      => 'items text: bytes,frequency,from,id,kind,reload,same,seconds,text,title,to,url,version,waiting,when',
		'ticker'    => 'tickers ticker: cycle,frequency,from,headlines,id,kind,to,under,version,waiting,when',
		'video'     => 'items video: bytes,caption,fit,frequency,from,id,kind,reload,same,seconds,sound,title,to,url,version,waiting,when',
	);

	private const EXPECTED = array(
		'image' => array(
			'none'           => 'ok',
			'url'            => 'attachment_id',
			'attachment'     => 'ok',
			'post_id'        => 'post_id',
			'post_count'     => 'post_id',
			'duration'       => 'ok',
			'reload'         => 'ok',
			'countdown_at'   => 'countdown_at',
			'countdown_show' => 'countdown_at',
			'card_image'     => 'card_image',
			'fit_cover'      => 'ok',
			'fit_blur'       => 'image_fit',
			'place_top'      => 'ok',
			'ground_fade'    => 'ok',
			'title'          => 'ok',
			'no_title'       => 'ok',
			'text'           => 'ok',
			'show_whole'     => 'caption_show',
			'subtitle_color' => 'subtitle_color',
			'style_over'     => 'card_style',
			'video_sound'    => 'video_sound',
			'frequency'      => 'ok',
			'ticker_source'  => 'ticker_source',
			'agenda_days'    => 'agenda_days',
			'stream_end'     => 'stream_end',
			'stream_turn'    => 'stream_turn',
			'ticker_order'   => 'ticker_order',
			'ticker_under'   => 'ticker_under',
			'ticker_cycle'   => 'ticker_on',
		),
		'video' => array(
			'none'           => 'ok',
			'url'            => 'attachment_id',
			'attachment'     => 'waitcast_media_type',
			'post_id'        => 'post_id',
			'post_count'     => 'post_id',
			'duration'       => 'ok',
			'reload'         => 'ok',
			'countdown_at'   => 'countdown_at',
			'countdown_show' => 'countdown_at',
			'card_image'     => 'card_image',
			'fit_cover'      => 'ok',
			'fit_blur'       => 'ok',
			'place_top'      => 'image_fit',
			'ground_fade'    => 'ok',
			'title'          => 'ok',
			'no_title'       => 'ok',
			'text'           => 'ok',
			'show_whole'     => 'ok',
			'subtitle_color' => 'ok',
			'style_over'     => 'card_style',
			'video_sound'    => 'ok',
			'frequency'      => 'ok',
			'ticker_source'  => 'ticker_source',
			'agenda_days'    => 'agenda_days',
			'stream_end'     => 'stream_end',
			'stream_turn'    => 'stream_turn',
			'ticker_order'   => 'ticker_order',
			'ticker_under'   => 'ticker_under',
			'ticker_cycle'   => 'ticker_on',
		),
		'music' => array(
			'none'           => 'ok',
			'url'            => 'attachment_id',
			'attachment'     => 'waitcast_media_type',
			'post_id'        => 'post_id',
			'post_count'     => 'post_id',
			'duration'       => 'ok',
			'reload'         => 'ok',
			'countdown_at'   => 'countdown_at',
			'countdown_show' => 'countdown_at',
			'card_image'     => 'card_image',
			'fit_cover'      => 'image_fit',
			'fit_blur'       => 'image_fit',
			'place_top'      => 'image_fit',
			'ground_fade'    => 'image_fit',
			'title'          => 'image_fit',
			'no_title'       => 'ok',
			'text'           => 'image_fit',
			'show_whole'     => 'caption_show',
			'subtitle_color' => 'subtitle_color',
			'style_over'     => 'card_style',
			'video_sound'    => 'video_sound',
			'frequency'      => 'frequency',
			'ticker_source'  => 'ticker_source',
			'agenda_days'    => 'agenda_days',
			'stream_end'     => 'stream_end',
			'stream_turn'    => 'stream_turn',
			'ticker_order'   => 'ticker_order',
			'ticker_under'   => 'ticker_under',
			'ticker_cycle'   => 'ticker_on',
		),
		'page' => array(
			'none'           => 'ok',
			'url'            => 'ok',
			'attachment'     => 'url',
			'post_id'        => 'post_id',
			'post_count'     => 'post_id',
			'duration'       => 'ok',
			'reload'         => 'ok',
			'countdown_at'   => 'countdown_at',
			'countdown_show' => 'countdown_at',
			'card_image'     => 'ok',
			'fit_cover'      => 'image_fit',
			'fit_blur'       => 'image_fit',
			'place_top'      => 'image_fit',
			'ground_fade'    => 'image_fit',
			'title'          => 'image_fit',
			'no_title'       => 'ok',
			'text'           => 'image_fit',
			'show_whole'     => 'caption_show',
			'subtitle_color' => 'subtitle_color',
			'style_over'     => 'ok',
			'video_sound'    => 'video_sound',
			'frequency'      => 'ok',
			'ticker_source'  => 'ticker_source',
			'agenda_days'    => 'agenda_days',
			'stream_end'     => 'stream_end',
			'stream_turn'    => 'stream_turn',
			'ticker_order'   => 'ticker_order',
			'ticker_under'   => 'ticker_under',
			'ticker_cycle'   => 'ticker_on',
		),
		'stream' => array(
			'none'           => 'ok',
			'url'            => 'url',
			'attachment'     => 'url',
			'post_id'        => 'post_id',
			'post_count'     => 'post_id',
			'duration'       => 'ok',
			'reload'         => 'ok',
			'countdown_at'   => 'countdown_at',
			'countdown_show' => 'countdown_at',
			'card_image'     => 'card_image',
			'fit_cover'      => 'image_fit',
			'fit_blur'       => 'image_fit',
			'place_top'      => 'image_fit',
			'ground_fade'    => 'image_fit',
			'title'          => 'image_fit',
			'no_title'       => 'ok',
			'text'           => 'image_fit',
			'show_whole'     => 'caption_show',
			'subtitle_color' => 'subtitle_color',
			'style_over'     => 'card_style',
			'video_sound'    => 'ok',
			'frequency'      => 'ok',
			'ticker_source'  => 'ticker_source',
			'agenda_days'    => 'agenda_days',
			'stream_end'     => 'ok',
			'stream_turn'    => 'stream_turn',
			'ticker_order'   => 'ticker_order',
			'ticker_under'   => 'ticker_under',
			'ticker_cycle'   => 'ticker_on',
		),
		'post' => array(
			'none'           => 'ok',
			'url'            => 'attachment_id',
			'attachment'     => 'attachment_id',
			'post_id'        => 'post_id',
			'post_count'     => 'ok',
			'duration'       => 'ok',
			'reload'         => 'ok',
			'countdown_at'   => 'countdown_at',
			'countdown_show' => 'countdown_at',
			'card_image'     => 'card_image',
			'fit_cover'      => 'image_fit',
			'fit_blur'       => 'image_fit',
			'place_top'      => 'image_fit',
			'ground_fade'    => 'image_fit',
			'title'          => 'image_fit',
			'no_title'       => 'ok',
			'text'           => 'image_fit',
			'show_whole'     => 'caption_show',
			'subtitle_color' => 'subtitle_color',
			'style_over'     => 'ok',
			'video_sound'    => 'video_sound',
			'frequency'      => 'ok',
			'ticker_source'  => 'ticker_source',
			'agenda_days'    => 'agenda_days',
			'stream_end'     => 'stream_end',
			'stream_turn'    => 'stream_turn',
			'ticker_order'   => 'ticker_order',
			'ticker_under'   => 'ticker_under',
			'ticker_cycle'   => 'ticker_on',
		),
		'link' => array(
			'none'           => 'ok',
			'url'            => 'ok',
			'attachment'     => 'url',
			'post_id'        => 'post_id',
			'post_count'     => 'post_id',
			'duration'       => 'ok',
			'reload'         => 'ok',
			'countdown_at'   => 'countdown_at',
			'countdown_show' => 'countdown_at',
			'card_image'     => 'ok',
			'fit_cover'      => 'image_fit',
			'fit_blur'       => 'image_fit',
			'place_top'      => 'image_fit',
			'ground_fade'    => 'image_fit',
			'title'          => 'ok',
			'no_title'       => 'caption_title',
			'text'           => 'ok',
			'show_whole'     => 'caption_show',
			'subtitle_color' => 'subtitle_color',
			'style_over'     => 'ok',
			'video_sound'    => 'video_sound',
			'frequency'      => 'ok',
			'ticker_source'  => 'ticker_source',
			'agenda_days'    => 'agenda_days',
			'stream_end'     => 'stream_end',
			'stream_turn'    => 'stream_turn',
			'ticker_order'   => 'ticker_order',
			'ticker_under'   => 'ticker_under',
			'ticker_cycle'   => 'ticker_on',
		),
		'figures' => array(
			'none'           => 'ok',
			'url'            => 'attachment_id',
			'attachment'     => 'attachment_id',
			'post_id'        => 'post_id',
			'post_count'     => 'post_id',
			'duration'       => 'ok',
			'reload'         => 'ok',
			'countdown_at'   => 'countdown_at',
			'countdown_show' => 'countdown_at',
			'card_image'     => 'card_image',
			'fit_cover'      => 'image_fit',
			'fit_blur'       => 'image_fit',
			'place_top'      => 'image_fit',
			'ground_fade'    => 'image_fit',
			'title'          => 'ok',
			'no_title'       => 'ok',
			'text'           => 'image_fit',
			'show_whole'     => 'caption_show',
			'subtitle_color' => 'subtitle_color',
			'style_over'     => 'card_style',
			'video_sound'    => 'video_sound',
			'frequency'      => 'ok',
			'ticker_source'  => 'ticker_source',
			'agenda_days'    => 'agenda_days',
			'stream_end'     => 'stream_end',
			'stream_turn'    => 'stream_turn',
			'ticker_order'   => 'ticker_order',
			'ticker_under'   => 'ticker_under',
			'ticker_cycle'   => 'ticker_on',
		),
		'countdown' => array(
			'none'           => 'ok',
			'url'            => 'attachment_id',
			'attachment'     => 'attachment_id',
			'post_id'        => 'post_id',
			'post_count'     => 'post_id',
			'duration'       => 'ok',
			'reload'         => 'ok',
			'countdown_at'   => 'ok',
			'countdown_show' => 'ok',
			'card_image'     => 'ok',
			'fit_cover'      => 'image_fit',
			'fit_blur'       => 'image_fit',
			'place_top'      => 'image_fit',
			'ground_fade'    => 'image_fit',
			'title'          => 'ok',
			'no_title'       => 'caption_title',
			'text'           => 'ok',
			'show_whole'     => 'caption_show',
			'subtitle_color' => 'subtitle_color',
			'style_over'     => 'card_style',
			'video_sound'    => 'video_sound',
			'frequency'      => 'ok',
			'ticker_source'  => 'ticker_source',
			'agenda_days'    => 'agenda_days',
			'stream_end'     => 'stream_end',
			'stream_turn'    => 'stream_turn',
			'ticker_order'   => 'ticker_order',
			'ticker_under'   => 'ticker_under',
			'ticker_cycle'   => 'ticker_on',
		),
		'text' => array(
			'none'           => 'ok',
			'url'            => 'attachment_id',
			'attachment'     => 'attachment_id',
			'post_id'        => 'post_id',
			'post_count'     => 'post_id',
			'duration'       => 'ok',
			'reload'         => 'ok',
			'countdown_at'   => 'countdown_at',
			'countdown_show' => 'countdown_at',
			'card_image'     => 'card_image',
			'fit_cover'      => 'image_fit',
			'fit_blur'       => 'image_fit',
			'place_top'      => 'image_fit',
			'ground_fade'    => 'image_fit',
			'title'          => 'ok',
			'no_title'       => 'caption_title',
			'text'           => 'ok',
			'show_whole'     => 'caption_show',
			'subtitle_color' => 'subtitle_color',
			'style_over'     => 'card_style',
			'video_sound'    => 'video_sound',
			'frequency'      => 'ok',
			'ticker_source'  => 'ticker_source',
			'agenda_days'    => 'agenda_days',
			'stream_end'     => 'stream_end',
			'stream_turn'    => 'stream_turn',
			'ticker_order'   => 'ticker_order',
			'ticker_under'   => 'ticker_under',
			'ticker_cycle'   => 'ticker_on',
		),
		'ticker' => array(
			'none'           => 'ok',
			'url'            => 'attachment_id',
			'attachment'     => 'attachment_id',
			'post_id'        => 'post_id',
			'post_count'     => 'ok',
			'duration'       => 'duration',
			'reload'         => 'ok',
			'countdown_at'   => 'countdown_at',
			'countdown_show' => 'countdown_at',
			'card_image'     => 'card_image',
			'fit_cover'      => 'image_fit',
			'fit_blur'       => 'image_fit',
			'place_top'      => 'image_fit',
			'ground_fade'    => 'image_fit',
			'title'          => 'image_fit',
			'no_title'       => 'ok',
			'text'           => 'image_fit',
			'show_whole'     => 'caption_show',
			'subtitle_color' => 'subtitle_color',
			'style_over'     => 'card_style',
			'video_sound'    => 'video_sound',
			'frequency'      => 'frequency',
			'ticker_source'  => 'ok',
			'agenda_days'    => 'agenda_days',
			'stream_end'     => 'stream_end',
			'stream_turn'    => 'stream_turn',
			'ticker_order'   => 'ok',
			'ticker_under'   => 'ok',
			'ticker_cycle'   => 'ok',
		),
		'agenda' => array(
			'none'           => 'ok',
			'url'            => 'attachment_id',
			'attachment'     => 'attachment_id',
			'post_id'        => 'post_id',
			'post_count'     => 'post_id',
			'duration'       => 'ok',
			'reload'         => 'ok',
			'countdown_at'   => 'countdown_at',
			'countdown_show' => 'countdown_at',
			'card_image'     => 'card_image',
			'fit_cover'      => 'image_fit',
			'fit_blur'       => 'image_fit',
			'place_top'      => 'image_fit',
			'ground_fade'    => 'image_fit',
			'title'          => 'ok',
			'no_title'       => 'caption_title',
			'text'           => 'image_fit',
			'show_whole'     => 'caption_show',
			'subtitle_color' => 'subtitle_color',
			'style_over'     => 'card_style',
			'video_sound'    => 'video_sound',
			'frequency'      => 'ok',
			'ticker_source'  => 'ticker_source',
			'agenda_days'    => 'ok',
			'stream_end'     => 'stream_end',
			'stream_turn'    => 'stream_turn',
			'ticker_order'   => 'ticker_order',
			'ticker_under'   => 'ticker_under',
			'ticker_cycle'   => 'ticker_on',
		),
	);
}
