<?php
/**
 * The weather a panel shows beside its clock.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Panel;

use WaitCast\Model\Locations;
use WaitCast\Settings;

/**
 * Open-Meteo's forecast for a location's coordinates (#225), free and with no
 * key. The panel's poll never waits on it: the forecast is kept in the
 * non-autoloaded {@see self::OPTION} per pair of coordinates rounded to
 * {@see self::PRECISION} decimals (about a kilometre), and a read that finds
 * it older than {@see Settings::weatherMinutes()} (10–180, 30 by default)
 * schedules one WP-Cron event that fetches
 * every location's again. A failed fetch keeps what was there, and a pair is
 * not tried again before {@see self::RETRY}, so a service that is down is not
 * asked at every poll. A forecast older than {@see self::stale()} is not
 * shown.
 *
 * Open-Meteo receives the coordinates and nothing else: no name, no address,
 * no ticket.
 *
 * @phpstan-type Entry array{fetched_at: int, tried_at: int, temperature: int, high: int, low: int, code: int, day: bool}
 * @phpstan-type View array{icon: string, temperature: int, high: int, low: int, fetched_at: int}
 * @phpstan-type Place array{label: string, latitude: string, longitude: string}
 */
final class Weather {

	/**
	 * The kept forecasts, by coordinates.
	 */
	public const OPTION = 'waitcast_weather';

	/**
	 * The event that fetches them.
	 */
	public const HOOK = 'waitcast_weather_refresh';

	/**
	 * Seconds before a pair is asked again after an attempt.
	 */
	public const RETRY = 10 * MINUTE_IN_SECONDS;

	/**
	 * Seconds after which a forecast is no longer shown, at least; twice the
	 * kept time when that is longer.
	 */
	public const STALE = 3 * HOUR_IN_SECONDS;

	/**
	 * Decimals the coordinates are rounded to for the cache key.
	 */
	public const PRECISION = 2;

	/**
	 * The forecast service.
	 */
	public const FORECAST = 'https://api.open-meteo.com/v1/forecast';

	/**
	 * The place search.
	 */
	public const GEOCODING = 'https://geocoding-api.open-meteo.com/v1/search';

	/**
	 * Places a search returns at most.
	 */
	public const PLACES = 8;

	/**
	 * Seconds a remote call may take.
	 */
	public const TIMEOUT = 10;

	/**
	 * The icon of each group of WMO weather codes: by day, by night.
	 */
	private const ICONS = array(
		'clear'   => array( 'clear-sky', 'clear-night' ),
		'partly'  => array( 'partly-cloudy', 'cloudy-night' ),
		'cloud'   => array( 'cloud', 'cloud' ),
		'fog'     => array( 'fog', 'fog' ),
		'drizzle' => array( 'drizzle', 'drizzle' ),
		'rain'    => array( 'rain', 'rain' ),
		'snow'    => array( 'snow', 'snow' ),
		'storm'   => array( 'storm', 'storm' ),
	);

	/**
	 * Every icon the panel may be asked to draw.
	 */
	public const ICON_NAMES = array( 'clear-sky', 'clear-night', 'partly-cloudy', 'cloudy-night', 'cloud', 'fog', 'drizzle', 'rain', 'snow', 'storm' );

	/**
	 * Listen for the refresh. Default priority: nothing else runs on it.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'refresh' ) );
	}

	/**
	 * Take the event off, on deactivation.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * The weather of a location as a panel shows it, or null when it has no
	 * coordinates or no forecast recent enough. Schedules a refresh when the
	 * kept one is no longer fresh.
	 *
	 * @param int $location The location's id.
	 * @param int $now      Unix UTC seconds.
	 * @return View|null
	 */
	public static function forLocation( int $location, int $now ): ?array {
		$coordinates = Locations::coordinates( Locations::find( $location ) );
		if ( null === $coordinates ) {
			return null;
		}
		$key   = self::key( $coordinates['latitude'], $coordinates['longitude'] );
		$entry = self::entries()[ $key ] ?? null;
		if ( ( null === $entry || $entry['fetched_at'] < $now - self::fresh() ) && ( null === $entry || $entry['tried_at'] < $now - self::RETRY ) ) {
			self::schedule();
		}
		if ( null === $entry || $entry['fetched_at'] < $now - self::stale() ) {
			return null;
		}
		return array(
			'icon'        => self::icon( $entry['code'], $entry['day'] ),
			'temperature' => $entry['temperature'],
			'high'        => $entry['high'],
			'low'         => $entry['low'],
			'fetched_at'  => $entry['fetched_at'],
		);
	}

	/**
	 * Fetch the forecast of every location with coordinates, once per
	 * pair, and drop the pairs no location uses any more. Runs from WP-Cron.
	 */
	public static function refresh(): void {
		self::refreshAt( time() );
	}

	/**
	 * The job, at a moment the caller reads once (#981): a test that builds
	 * a boundary from its own clock probes the same second the job compares
	 * against, instead of racing the clock between two `time()` calls.
	 *
	 * @param int $now Unix UTC timestamp (seconds since epoch).
	 */
	public static function refreshAt( int $now ): void {
		$entries = self::entries();
		$kept    = array();
		foreach ( Locations::where() as $location ) {
			$coordinates = Locations::coordinates( $location );
			if ( null === $coordinates ) {
				continue;
			}
			$key = self::key( $coordinates['latitude'], $coordinates['longitude'] );
			if ( isset( $kept[ $key ] ) ) {
				continue;
			}
			$entry = $entries[ $key ] ?? null;
			if ( null !== $entry && ( $entry['fetched_at'] >= $now - self::fresh() || $entry['tried_at'] >= $now - self::RETRY ) ) {
				$kept[ $key ] = $entry;
				continue;
			}
			$fetched = self::fetch( $coordinates['latitude'], $coordinates['longitude'] );
			if ( null !== $fetched ) {
				$kept[ $key ] = $fetched + array(
					'fetched_at' => $now,
					'tried_at'   => $now,
				);
			} elseif ( null !== $entry ) {
				$kept[ $key ] = array_merge( $entry, array( 'tried_at' => $now ) );
			} else {
				$kept[ $key ] = array(
					'fetched_at'  => 0,
					'tried_at'    => $now,
					'temperature' => 0,
					'high'        => 0,
					'low'         => 0,
					'code'        => 0,
					'day'         => true,
				);
			}
		}
		update_option( self::OPTION, $kept, false );
	}

	/**
	 * Today's forecast at a pair of coordinates, or null when the service did
	 * not answer with one.
	 *
	 * @param float $latitude  Decimal degrees.
	 * @param float $longitude Decimal degrees.
	 * @return array{temperature: int, high: int, low: int, code: int, day: bool}|null
	 */
	public static function fetch( float $latitude, float $longitude ): ?array {
		$url      = add_query_arg(
			array(
				'latitude'      => self::round( $latitude ),
				'longitude'     => self::round( $longitude ),
				'current'       => 'temperature_2m,weather_code,is_day',
				'daily'         => 'temperature_2m_max,temperature_2m_min',
				'timezone'      => 'auto',
				'forecast_days' => 1,
			),
			self::FORECAST
		);
		$response = wp_remote_get( $url, array( 'timeout' => self::TIMEOUT ) );
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || ! is_array( $data['current'] ?? null ) || ! is_array( $data['daily'] ?? null ) ) {
			return null;
		}
		$current = $data['current'];
		$high    = $data['daily']['temperature_2m_max'][0] ?? null;
		$low     = $data['daily']['temperature_2m_min'][0] ?? null;
		if ( ! is_numeric( $current['temperature_2m'] ?? null ) || ! is_numeric( $current['weather_code'] ?? null ) || ! is_numeric( $high ) || ! is_numeric( $low ) ) {
			return null;
		}
		return array(
			'temperature' => (int) round( (float) $current['temperature_2m'] ),
			'high'        => (int) round( (float) $high ),
			'low'         => (int) round( (float) $low ),
			'code'        => (int) $current['weather_code'],
			'day'         => 0 !== (int) ( $current['is_day'] ?? 1 ),
		);
	}

	/**
	 * Places whose name matches, for the location's Weather card.
	 *
	 * @param string $name     What the manager typed.
	 * @param string $language Two letters, the screen's language.
	 * @return list<Place>|null Null when the service did not answer.
	 */
	public static function places( string $name, string $language ): ?array {
		$url      = add_query_arg(
			array(
				'name'     => rawurlencode( $name ),
				'count'    => self::PLACES,
				'language' => $language,
				'format'   => 'json',
			),
			self::GEOCODING
		);
		$response = wp_remote_get( $url, array( 'timeout' => self::TIMEOUT ) );
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return null;
		}
		$places = array();
		foreach ( is_array( $data['results'] ?? null ) ? $data['results'] : array() as $result ) {
			if ( ! is_array( $result ) || ! is_numeric( $result['latitude'] ?? null ) || ! is_numeric( $result['longitude'] ?? null ) || ! is_string( $result['name'] ?? null ) ) {
				continue;
			}
			$parts = array();
			foreach ( array( 'name', 'admin2', 'admin1', 'country' ) as $field ) {
				$part = is_string( $result[ $field ] ?? null ) ? sanitize_text_field( $result[ $field ] ) : '';
				if ( '' !== $part && ! in_array( $part, $parts, true ) ) {
					$parts[] = $part;
				}
			}
			$places[] = array(
				'label'     => mb_substr( implode( ', ', $parts ), 0, 150 ),
				'latitude'  => self::decimal( (float) $result['latitude'] ),
				'longitude' => self::decimal( (float) $result['longitude'] ),
			);
		}
		return $places;
	}

	/**
	 * The icon of a WMO weather code.
	 *
	 * @param int  $code The code.
	 * @param bool $day  Whether it is day at the place.
	 */
	public static function icon( int $code, bool $day ): string {
		$group = match ( true ) {
			in_array( $code, array( 0, 1 ), true )                 => 'clear',
			2 === $code                                            => 'partly',
			in_array( $code, array( 45, 48 ), true )               => 'fog',
			$code >= 51 && $code <= 57                             => 'drizzle',
			( $code >= 61 && $code <= 67 ) || ( $code >= 80 && $code <= 82 ) => 'rain',
			( $code >= 71 && $code <= 77 ) || 85 === $code || 86 === $code => 'snow',
			$code >= 95 && $code <= 99                             => 'storm',
			default                                                => 'cloud',
		};
		return self::ICONS[ $group ][ $day ? 0 : 1 ];
	}

	/**
	 * Seconds a forecast is kept before it is asked again.
	 */
	public static function fresh(): int {
		return Settings::weatherMinutes() * MINUTE_IN_SECONDS;
	}

	/**
	 * Seconds after which a forecast is no longer shown.
	 */
	public static function stale(): int {
		return max( self::STALE, 2 * self::fresh() );
	}

	/**
	 * Put a refresh on the queue unless one waits there already.
	 */
	private static function schedule(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
	}

	/**
	 * The kept forecasts, each checked.
	 *
	 * @return array<string, Entry>
	 */
	private static function entries(): array {
		$stored  = get_option( self::OPTION, array() );
		$entries = array();
		foreach ( is_array( $stored ) ? $stored : array() as $key => $entry ) {
			if ( ! is_string( $key ) || ! is_array( $entry ) ) {
				continue;
			}
			$entries[ $key ] = array(
				'fetched_at'  => (int) ( $entry['fetched_at'] ?? 0 ),
				'tried_at'    => (int) ( $entry['tried_at'] ?? 0 ),
				'temperature' => (int) ( $entry['temperature'] ?? 0 ),
				'high'        => (int) ( $entry['high'] ?? 0 ),
				'low'         => (int) ( $entry['low'] ?? 0 ),
				'code'        => (int) ( $entry['code'] ?? 0 ),
				'day'         => ! empty( $entry['day'] ),
			);
		}
		return $entries;
	}

	/**
	 * The cache key of a location's forecast, or null without coordinates.
	 *
	 * @param array<string, mixed>|null $location A location's row.
	 */
	public static function keyOf( ?array $location ): ?string {
		$coordinates = Locations::coordinates( $location );
		return null === $coordinates ? null : self::key( $coordinates['latitude'], $coordinates['longitude'] );
	}

	/**
	 * The cache key of a pair of coordinates.
	 *
	 * @param float $latitude  Decimal degrees.
	 * @param float $longitude Decimal degrees.
	 */
	private static function key( float $latitude, float $longitude ): string {
		return self::round( $latitude ) . ',' . self::round( $longitude );
	}

	/**
	 * A coordinate rounded for the key and the request.
	 *
	 * @param float $value Decimal degrees.
	 */
	private static function round( float $value ): string {
		return number_format( $value, self::PRECISION, '.', '' );
	}

	/**
	 * A coordinate as the location stores it: four decimals, no trailing zeros.
	 *
	 * @param float $value Decimal degrees.
	 */
	private static function decimal( float $value ): string {
		$text = rtrim( rtrim( number_format( $value, 4, '.', '' ), '0' ), '.' );
		return '-0' === $text ? '0' : $text;
	}
}
