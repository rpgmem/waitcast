<?php
/**
 * The plugin's tables.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Database;

/**
 * Declares every table and applies them through `dbDelta()`.
 *
 * Times are of two kinds and never mixed: a moment (`issued_at`) is a Unix
 * UTC timestamp in a `bigint`, and a commitment on the wall clock (opening
 * hours, the day a ticket belongs to) is a `TIME` or a `DATE` read as written,
 * in the site's timezone.
 *
 * The `CREATE TABLE` text follows what `dbDelta()` compares against: display
 * widths written out (`bigint(20) unsigned`), two spaces after `PRIMARY KEY`,
 * no space inside a key's column list. Written otherwise, every run would
 * find a difference and alter the table again.
 */
final class Schema {

	/**
	 * Revision of the tables below. Bump it in the PR that changes one: an
	 * install updated from GitHub runs no activation hook, so the migrator
	 * applies the schema when the stored revision is behind this one.
	 */
	public const REVISION = 63;

	public const LOCATIONS      = 'waitcast_locations';
	public const HOURS          = 'waitcast_location_hours';
	public const CLOSURES       = 'waitcast_closures';
	public const QUEUES         = 'waitcast_queues';
	public const SERVICES       = 'waitcast_services';
	public const DESKS          = 'waitcast_desks';
	public const DESK_QUEUES    = 'waitcast_desk_queues';
	public const DESK_SERVICES  = 'waitcast_desk_services';
	public const SEQUENCES      = 'waitcast_sequences';
	public const TICKETS        = 'waitcast_tickets';
	public const DAILY_STATS    = 'waitcast_daily_stats';
	public const DEVICES        = 'waitcast_devices';
	public const PAIRINGS       = 'waitcast_device_pairings';
	public const CONTENT        = 'waitcast_content_items';
	public const PAUSES         = 'waitcast_pauses';
	public const HOURLY_STATS   = 'waitcast_hourly_stats';
	public const OPERATOR_STATS = 'waitcast_operator_stats';
	public const PAUSE_STATS    = 'waitcast_pause_stats';
	public const FORWARD_STATS  = 'waitcast_forward_stats';
	public const RATINGS        = 'waitcast_ratings';
	public const ALERTS         = 'waitcast_follow_alerts';
	public const VISITORS       = 'waitcast_access_visitors';
	public const ENTRIES        = 'waitcast_access_entries';
	public const PLAYS          = 'waitcast_plays';
	public const SYNC_GROUPS    = 'waitcast_sync_groups';
	public const RATE_WINDOWS   = 'waitcast_rate_windows';
	public const ALL            = array( self::LOCATIONS, self::HOURS, self::CLOSURES, self::QUEUES, self::SERVICES, self::DESKS, self::DESK_QUEUES, self::DESK_SERVICES, self::SEQUENCES, self::TICKETS, self::DAILY_STATS, self::DEVICES, self::PAIRINGS, self::CONTENT, self::PAUSES, self::HOURLY_STATS, self::OPERATOR_STATS, self::PAUSE_STATS, self::FORWARD_STATS, self::RATINGS, self::ALERTS, self::VISITORS, self::ENTRIES, self::PLAYS, self::SYNC_GROUPS, self::RATE_WINDOWS );

	/**
	 * A table's name with the site's prefix.
	 *
	 * @param string $table One of the constants above.
	 */
	public static function table( string $table ): string {
		global $wpdb;
		return $wpdb->prefix . $table;
	}

	/**
	 * Create or update every table. Safe to run again: `dbDelta()` only adds
	 * what is missing.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( self::sql( $wpdb->get_charset_collate() ) );
	}

	/**
	 * The `CREATE TABLE` statements.
	 *
	 * @param string $collate The charset and collation clause.
	 * @return list<string>
	 */
	public static function sql( string $collate ): array {
		$t = array_combine( self::ALL, array_map( array( self::class, 'table' ), self::ALL ) );

		return array(
			"CREATE TABLE {$t[self::LOCATIONS]} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
name varchar(100) NOT NULL DEFAULT '',
active tinyint(1) NOT NULL DEFAULT 1,
play_order varchar(10) NOT NULL DEFAULT 'sequential',
music_order varchar(10) NOT NULL DEFAULT 'sequential',
latitude varchar(12) NOT NULL DEFAULT '',
longitude varchar(12) NOT NULL DEFAULT '',
place varchar(150) NOT NULL DEFAULT '',
paper_header varchar(100) NOT NULL DEFAULT '',
paper_follow_note varchar(100) NOT NULL DEFAULT '',
paper_panel_note varchar(100) NOT NULL DEFAULT '',
absent_marking tinyint(1) NOT NULL DEFAULT 1,
absent_full_names tinyint(1) NOT NULL DEFAULT 0,
call_order longtext,
day_turnover time NOT NULL DEFAULT '00:00:00',
close_by_operators tinyint(1) NOT NULL DEFAULT 0,
close_desk_rule varchar(10) NOT NULL DEFAULT 'last',
numbering varchar(10) NOT NULL DEFAULT 'single',
code_mode varchar(10) NOT NULL DEFAULT 'service',
queue_term varchar(12) NOT NULL DEFAULT 'queue',
follow_alert_ahead tinyint(3) unsigned NOT NULL DEFAULT 3,
closed_day date DEFAULT NULL,
closing_at bigint(20) unsigned DEFAULT NULL,
closing_mode varchar(10) NOT NULL DEFAULT '',
closing_by bigint(20) unsigned DEFAULT NULL,
PRIMARY KEY  (id)
) $collate;",
			"CREATE TABLE {$t[self::HOURS]} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
location_id bigint(20) unsigned NOT NULL,
queue_id bigint(20) unsigned NOT NULL DEFAULT 0,
weekday tinyint(1) unsigned NOT NULL,
opens time NOT NULL,
closes time NOT NULL,
last_issue time NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY location_queue_weekday (location_id,queue_id,weekday)
) $collate;",
			"CREATE TABLE {$t[self::CLOSURES]} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
location_id bigint(20) unsigned NOT NULL,
day date NOT NULL,
label varchar(100) NOT NULL DEFAULT '',
PRIMARY KEY  (id),
UNIQUE KEY location_day (location_id,day)
) $collate;",
			"CREATE TABLE {$t[self::QUEUES]} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
location_id bigint(20) unsigned NOT NULL,
name varchar(100) NOT NULL DEFAULT '',
code varchar(4) NOT NULL DEFAULT '',
place varchar(40) NOT NULL DEFAULT '',
position smallint(5) unsigned NOT NULL DEFAULT 0,
own_hours tinyint(1) NOT NULL DEFAULT 0,
leftover varchar(10) NOT NULL DEFAULT '',
accept_forwarded_late tinyint(1) NOT NULL DEFAULT 0,
closed_day date DEFAULT NULL,
closing_at bigint(20) unsigned DEFAULT NULL,
closing_mode varchar(10) NOT NULL DEFAULT '',
closing_by bigint(20) unsigned DEFAULT NULL,
PRIMARY KEY  (id),
KEY location_id (location_id)
) $collate;",
			"CREATE TABLE {$t[self::SERVICES]} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
location_id bigint(20) unsigned NOT NULL,
queue_id bigint(20) unsigned NOT NULL,
name varchar(100) NOT NULL DEFAULT '',
prefix_general varchar(3) NOT NULL DEFAULT 'A',
position smallint(5) unsigned NOT NULL DEFAULT 0,
active tinyint(1) NOT NULL DEFAULT 1,
booking_calendar varchar(61) NOT NULL DEFAULT '',
wait_target smallint(5) unsigned NOT NULL DEFAULT 0,
card_color varchar(7) NOT NULL DEFAULT '',
PRIMARY KEY  (id),
KEY location_id (location_id),
KEY queue_id (queue_id)
) $collate;",
			"CREATE TABLE {$t[self::DESKS]} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
location_id bigint(20) unsigned NOT NULL,
label varchar(50) NOT NULL DEFAULT '',
service_id bigint(20) unsigned DEFAULT NULL,
is_open tinyint(1) NOT NULL DEFAULT 0,
opened_by bigint(20) unsigned DEFAULT NULL,
opened_at bigint(20) unsigned DEFAULT NULL,
seen_at bigint(20) unsigned DEFAULT NULL,
position smallint(5) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (id),
KEY location_id (location_id)
) $collate;",
			"CREATE TABLE {$t[self::DESK_QUEUES]} (
desk_id bigint(20) unsigned NOT NULL,
queue_id bigint(20) unsigned NOT NULL,
PRIMARY KEY  (desk_id,queue_id),
KEY queue_id (queue_id)
) $collate;",
			"CREATE TABLE {$t[self::DESK_SERVICES]} (
desk_id bigint(20) unsigned NOT NULL,
service_id bigint(20) unsigned NOT NULL,
mode varchar(10) NOT NULL DEFAULT '',
PRIMARY KEY  (desk_id,service_id),
KEY service_id (service_id)
) $collate;",
			"CREATE TABLE {$t[self::SEQUENCES]} (
location_id bigint(20) unsigned NOT NULL,
day date NOT NULL,
kind varchar(10) NOT NULL DEFAULT '',
last int(10) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (location_id,day,kind)
) $collate;",
			"CREATE TABLE {$t[self::TICKETS]} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
location_id bigint(20) unsigned NOT NULL,
queue_id bigint(20) unsigned NOT NULL,
service_id bigint(20) unsigned NOT NULL,
day date NOT NULL,
number int(10) unsigned NOT NULL,
code varchar(10) NOT NULL DEFAULT '',
sector varchar(4) NOT NULL DEFAULT '',
type varchar(10) NOT NULL DEFAULT 'general',
tier varchar(10) NOT NULL DEFAULT '',
status varchar(12) NOT NULL DEFAULT 'issued',
name_encrypted text NOT NULL,
name_hash char(64) NOT NULL DEFAULT '',
user_id bigint(20) unsigned DEFAULT NULL,
source varchar(10) NOT NULL DEFAULT 'issuer',
source_ref varchar(64) NOT NULL DEFAULT '',
device_id bigint(20) unsigned DEFAULT NULL,
token_hash char(64) NOT NULL,
desk_id bigint(20) unsigned DEFAULT NULL,
called_by bigint(20) unsigned DEFAULT NULL,
issued_at bigint(20) unsigned NOT NULL,
called_at bigint(20) unsigned DEFAULT NULL,
finished_at bigint(20) unsigned DEFAULT NULL,
recalled_at bigint(20) unsigned DEFAULT NULL,
forwarded_from bigint(20) unsigned DEFAULT NULL,
forwarded tinyint(1) NOT NULL DEFAULT 0,
forward_reason varchar(20) NOT NULL DEFAULT '',
forward_reason_label varchar(40) NOT NULL DEFAULT '',
near_sent tinyint(1) NOT NULL DEFAULT 0,
changed_at bigint(20) unsigned NOT NULL DEFAULT 0,
absences tinyint(3) unsigned NOT NULL DEFAULT 0,
returns tinyint(3) unsigned NOT NULL DEFAULT 0,
absent_at bigint(20) unsigned DEFAULT NULL,
absent_desk bigint(20) unsigned DEFAULT NULL,
returned_at bigint(20) unsigned DEFAULT NULL,
return_behind text,
carried_from date DEFAULT NULL,
carried_at bigint(20) unsigned DEFAULT NULL,
noshow_sent tinyint(1) NOT NULL DEFAULT 0,
reclassified tinyint(1) NOT NULL DEFAULT 0,
PRIMARY KEY  (id),
UNIQUE KEY token_hash (token_hash),
UNIQUE KEY location_day_code (location_id,day,code),
KEY waiting (queue_id,status,forwarded,type,issued_at),
KEY service_name (service_id,name_hash),
KEY day (day),
KEY board (location_id,day,changed_at)
) $collate;",
			"CREATE TABLE {$t[self::DAILY_STATS]} (
day date NOT NULL,
location_id bigint(20) unsigned NOT NULL,
service_id bigint(20) unsigned NOT NULL,
issued int(10) unsigned NOT NULL DEFAULT 0,
served int(10) unsigned NOT NULL DEFAULT 0,
absent int(10) unsigned NOT NULL DEFAULT 0,
unattended int(10) unsigned NOT NULL DEFAULT 0,
wait_seconds bigint(20) unsigned NOT NULL DEFAULT 0,
wait_count int(10) unsigned NOT NULL DEFAULT 0,
service_seconds bigint(20) unsigned NOT NULL DEFAULT 0,
service_count int(10) unsigned NOT NULL DEFAULT 0,
within_target int(10) unsigned NOT NULL DEFAULT 0,
returned int(10) unsigned NOT NULL DEFAULT 0,
carried int(10) unsigned NOT NULL DEFAULT 0,
reclassified int(10) unsigned NOT NULL DEFAULT 0,
wait_hist tinyint(3) unsigned NOT NULL DEFAULT 0,
wait_h0 int(10) unsigned NOT NULL DEFAULT 0,
wait_h1 int(10) unsigned NOT NULL DEFAULT 0,
wait_h2 int(10) unsigned NOT NULL DEFAULT 0,
wait_h3 int(10) unsigned NOT NULL DEFAULT 0,
wait_h4 int(10) unsigned NOT NULL DEFAULT 0,
wait_h5 int(10) unsigned NOT NULL DEFAULT 0,
wait_h6 int(10) unsigned NOT NULL DEFAULT 0,
wait_h7 int(10) unsigned NOT NULL DEFAULT 0,
wait_h8 int(10) unsigned NOT NULL DEFAULT 0,
wait_h9 int(10) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (day,location_id,service_id)
) $collate;",
			"CREATE TABLE {$t[self::HOURLY_STATS]} (
day date NOT NULL,
location_id bigint(20) unsigned NOT NULL,
service_id bigint(20) unsigned NOT NULL,
hour tinyint(3) unsigned NOT NULL,
issued int(10) unsigned NOT NULL DEFAULT 0,
served int(10) unsigned NOT NULL DEFAULT 0,
absent int(10) unsigned NOT NULL DEFAULT 0,
wait_seconds bigint(20) unsigned NOT NULL DEFAULT 0,
wait_count int(10) unsigned NOT NULL DEFAULT 0,
within_target int(10) unsigned NOT NULL DEFAULT 0,
returned int(10) unsigned NOT NULL DEFAULT 0,
carried int(10) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (day,location_id,service_id,hour)
) $collate;",
			"CREATE TABLE {$t[self::OPERATOR_STATS]} (
day date NOT NULL,
location_id bigint(20) unsigned NOT NULL,
user_id bigint(20) unsigned NOT NULL,
desk_id bigint(20) unsigned NOT NULL,
service_id bigint(20) unsigned NOT NULL,
called int(10) unsigned NOT NULL DEFAULT 0,
served int(10) unsigned NOT NULL DEFAULT 0,
absent int(10) unsigned NOT NULL DEFAULT 0,
service_seconds bigint(20) unsigned NOT NULL DEFAULT 0,
service_count int(10) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (day,location_id,user_id,desk_id,service_id),
KEY user_id (user_id)
) $collate;",
			"CREATE TABLE {$t[self::PAUSE_STATS]} (
day date NOT NULL,
location_id bigint(20) unsigned NOT NULL,
user_id bigint(20) unsigned NOT NULL,
desk_id bigint(20) unsigned NOT NULL,
reason varchar(20) NOT NULL DEFAULT '',
reason_label varchar(40) NOT NULL DEFAULT '',
pauses int(10) unsigned NOT NULL DEFAULT 0,
seconds bigint(20) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (day,location_id,user_id,desk_id,reason),
KEY user_id (user_id)
) $collate;",
			"CREATE TABLE {$t[self::FORWARD_STATS]} (
day date NOT NULL,
location_id bigint(20) unsigned NOT NULL,
from_service_id bigint(20) unsigned NOT NULL,
service_id bigint(20) unsigned NOT NULL,
reason varchar(20) NOT NULL DEFAULT '',
reason_label varchar(40) NOT NULL DEFAULT '',
forwards int(10) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (day,location_id,from_service_id,service_id,reason)
) $collate;",
			"CREATE TABLE {$t[self::DEVICES]} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
location_id bigint(20) unsigned NOT NULL,
kind varchar(10) NOT NULL DEFAULT 'panel',
label varchar(50) NOT NULL DEFAULT '',
token_hash char(64) NOT NULL,
next_token_hash char(64) DEFAULT NULL,
previous_token_hash char(64) DEFAULT NULL,
rotated_at bigint(20) unsigned NOT NULL,
paired_by bigint(20) unsigned DEFAULT NULL,
paired_at bigint(20) unsigned NOT NULL,
revoked_at bigint(20) unsigned DEFAULT NULL,
revoked_by bigint(20) unsigned DEFAULT NULL,
last_seen_at bigint(20) unsigned DEFAULT NULL,
health text DEFAULT NULL,
settings text DEFAULT NULL,
sync_group_id bigint(20) unsigned DEFAULT NULL,
PRIMARY KEY  (id),
UNIQUE KEY token_hash (token_hash),
KEY next_token_hash (next_token_hash),
KEY previous_token_hash (previous_token_hash),
KEY location_id (location_id),
KEY sync_group_id (sync_group_id)
) $collate;",
			"CREATE TABLE {$t[self::PAIRINGS]} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
location_id bigint(20) unsigned NOT NULL,
kind varchar(10) NOT NULL DEFAULT 'panel',
label varchar(50) NOT NULL DEFAULT '',
code_hash char(64) NOT NULL,
created_by bigint(20) unsigned DEFAULT NULL,
created_at bigint(20) unsigned NOT NULL,
expires_at bigint(20) unsigned NOT NULL,
used_at bigint(20) unsigned DEFAULT NULL,
device_id bigint(20) unsigned DEFAULT NULL,
PRIMARY KEY  (id),
UNIQUE KEY code_hash (code_hash),
KEY location_id (location_id)
) $collate;",
			"CREATE TABLE {$t[self::CONTENT]} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
location_id bigint(20) unsigned NOT NULL,
kind varchar(10) NOT NULL DEFAULT 'image',
attachment_id bigint(20) unsigned DEFAULT NULL,
url varchar(500) NOT NULL DEFAULT '',
position smallint(5) unsigned NOT NULL DEFAULT 0,
duration smallint(5) unsigned DEFAULT NULL,
reload int(10) unsigned NOT NULL DEFAULT 0,
starts_on date DEFAULT NULL,
ends_on date DEFAULT NULL,
weekdays tinyint(3) unsigned NOT NULL DEFAULT 127,
time_from time DEFAULT NULL,
time_to time DEFAULT NULL,
panels varchar(255) NOT NULL DEFAULT '',
post_id bigint(20) unsigned DEFAULT NULL,
post_count tinyint(3) unsigned NOT NULL DEFAULT 0,
post_offset tinyint(3) unsigned NOT NULL DEFAULT 0,
post_days smallint(5) unsigned NOT NULL DEFAULT 0,
post_categories varchar(255) NOT NULL DEFAULT '',
post_show tinyint(3) unsigned NOT NULL DEFAULT 1,
card_image bigint(20) unsigned DEFAULT NULL,
image_fit varchar(7) NOT NULL DEFAULT 'contain',
caption_title varchar(80) NOT NULL DEFAULT '',
caption_text varchar(240) NOT NULL DEFAULT '',
caption_place varchar(6) NOT NULL DEFAULT 'bottom',
caption_ground varchar(4) NOT NULL DEFAULT 'band',
caption_show varchar(5) NOT NULL DEFAULT 'start',
subtitle_id bigint(20) unsigned DEFAULT NULL,
subtitle_color varchar(6) NOT NULL DEFAULT 'white',
subtitle_size varchar(6) NOT NULL DEFAULT 'normal',
subtitle_when varchar(6) NOT NULL DEFAULT 'always',
card_style varchar(4) NOT NULL DEFAULT 'card',
card_fallback varchar(7) NOT NULL DEFAULT 'plain',
play_when varchar(6) NOT NULL DEFAULT 'always',
waiting_min tinyint(3) unsigned NOT NULL DEFAULT 0,
video_sound tinyint(1) unsigned NOT NULL DEFAULT 0,
countdown_at datetime DEFAULT NULL,
countdown_show varchar(4) NOT NULL DEFAULT 'd',
stream_end varchar(5) NOT NULL DEFAULT 'video',
stream_turn varchar(5) NOT NULL DEFAULT 'whole',
frequency varchar(6) NOT NULL DEFAULT 'normal',
frequency_every tinyint(3) unsigned NOT NULL DEFAULT 0,
agenda_schedules varchar(255) NOT NULL DEFAULT '',
agenda_spaces varchar(255) NOT NULL DEFAULT '',
agenda_audiences varchar(255) NOT NULL DEFAULT '',
agenda_days tinyint(3) unsigned NOT NULL DEFAULT 0,
agenda_count tinyint(3) unsigned NOT NULL DEFAULT 0,
agenda_show tinyint(3) unsigned NOT NULL DEFAULT 3,
ticker_source varchar(5) NOT NULL DEFAULT 'posts',
ticker_feeds text NOT NULL,
ticker_every smallint(5) unsigned NOT NULL DEFAULT 0,
ticker_site varchar(80) NOT NULL DEFAULT '',
ticker_show tinyint(3) unsigned NOT NULL DEFAULT 0,
ticker_order varchar(9) NOT NULL DEFAULT 'date',
ticker_under varchar(5) NOT NULL DEFAULT 'all',
ticker_kinds varchar(255) NOT NULL DEFAULT '',
ticker_items varchar(255) NOT NULL DEFAULT '',
ticker_on tinyint(3) unsigned NOT NULL DEFAULT 0,
ticker_off tinyint(3) unsigned NOT NULL DEFAULT 0,
paused tinyint(1) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (id),
KEY location_id (location_id)
) $collate;",
			"CREATE TABLE {$t[self::PAUSES]} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
user_id bigint(20) unsigned NOT NULL,
location_id bigint(20) unsigned NOT NULL,
desk_id bigint(20) unsigned NOT NULL,
reason varchar(20) NOT NULL DEFAULT '',
reason_label varchar(40) NOT NULL DEFAULT '',
started_at bigint(20) unsigned NOT NULL,
ended_at bigint(20) unsigned DEFAULT NULL,
PRIMARY KEY  (id),
KEY user_open (user_id,ended_at),
KEY desk_open (desk_id,ended_at),
KEY started_at (started_at)
) $collate;",
			"CREATE TABLE {$t[self::RATINGS]} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
ticket_id bigint(20) unsigned NOT NULL,
day date NOT NULL,
location_id bigint(20) unsigned NOT NULL,
service_id bigint(20) unsigned NOT NULL,
desk_id bigint(20) unsigned DEFAULT NULL,
user_id bigint(20) unsigned DEFAULT NULL,
score tinyint(3) unsigned NOT NULL,
comment_encrypted text NOT NULL,
created_at bigint(20) unsigned NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY ticket_id (ticket_id),
KEY location_day (location_id,day),
KEY created_at (created_at)
) $collate;",
			"CREATE TABLE {$t[self::ALERTS]} (
ticket_id bigint(20) unsigned NOT NULL,
endpoint varchar(500) NOT NULL,
endpoint_hash char(64) NOT NULL,
p256dh varchar(100) NOT NULL,
auth varchar(30) NOT NULL,
created_at bigint(20) unsigned NOT NULL,
near_sent tinyint(1) NOT NULL DEFAULT 0,
called_sent tinyint(1) NOT NULL DEFAULT 0,
PRIMARY KEY  (ticket_id),
KEY endpoint_hash (endpoint_hash)
) $collate;",
			// A person who entered (#377): one row per CPF or RF, by its keyed
			// hash, or one per entry where the issuer asks for none. Every
			// personal value is encrypted; the photo is a file of its own, and
			// the previous one (#379) is kept until previous_photo_until, its
			// date, operator and reason outliving the file. The e-mail's
			// keyed hash finds a person with no account for the privacy
			// tools (#380).
			"CREATE TABLE {$t[self::VISITORS]} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
document_hash char(64) DEFAULT NULL,
document_kind varchar(3) NOT NULL DEFAULT '',
document_encrypted text NOT NULL,
name_encrypted text NOT NULL,
email_encrypted text NOT NULL,
email_hash char(64) NOT NULL DEFAULT '',
photo_file varchar(80) NOT NULL DEFAULT '',
photo_at bigint(20) unsigned DEFAULT NULL,
photo_by bigint(20) unsigned DEFAULT NULL,
previous_photo_file varchar(80) NOT NULL DEFAULT '',
previous_photo_at bigint(20) unsigned DEFAULT NULL,
previous_photo_by bigint(20) unsigned DEFAULT NULL,
previous_photo_reason varchar(10) NOT NULL DEFAULT '',
previous_photo_until bigint(20) unsigned DEFAULT NULL,
user_id bigint(20) unsigned DEFAULT NULL,
created_at bigint(20) unsigned NOT NULL,
updated_at bigint(20) unsigned NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY document_hash (document_hash),
KEY updated_at (updated_at),
KEY previous_photo_until (previous_photo_until),
KEY email_hash (email_hash),
KEY user_id (user_id)
) $collate;",
			// Each entry of a visitor: where, when, and who declared the age.
			"CREATE TABLE {$t[self::ENTRIES]} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
visitor_id bigint(20) unsigned NOT NULL,
location_id bigint(20) unsigned NOT NULL,
issuer_id bigint(20) unsigned NOT NULL,
user_id bigint(20) unsigned DEFAULT NULL,
declared_by varchar(10) NOT NULL,
notice text NOT NULL,
ticket_id bigint(20) unsigned DEFAULT NULL,
entered_at bigint(20) unsigned NOT NULL,
PRIMARY KEY  (id),
KEY visitor_id (visitor_id),
KEY location_entered (location_id,entered_at),
KEY issuer_entered (issuer_id,entered_at),
KEY entered_at (entered_at)
) $collate;",
			// What a panel showed (#649): one row per day, panel and thing
			// shown, the panel's running totals kept by the greater value.
			// The title is kept because the item may be deleted before the
			// report is read; the location is the panel's when it reported.
			"CREATE TABLE {$t[self::PLAYS]} (
day date NOT NULL,
device_id bigint(20) unsigned NOT NULL,
kind varchar(10) NOT NULL,
ref varchar(40) NOT NULL,
location_id bigint(20) unsigned NOT NULL,
title varchar(120) NOT NULL DEFAULT '',
plays int(10) unsigned NOT NULL DEFAULT 0,
seconds int(10) unsigned NOT NULL DEFAULT 0,
first_at bigint(20) unsigned NOT NULL,
last_at bigint(20) unsigned NOT NULL,
PRIMARY KEY  (day,device_id,kind,ref),
KEY location_day (location_id,day)
) $collate;",
			"CREATE TABLE {$t[self::SYNC_GROUPS]} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
location_id bigint(20) unsigned NOT NULL,
label varchar(50) NOT NULL DEFAULT '',
mode varchar(10) NOT NULL DEFAULT 'sync',
PRIMARY KEY  (id),
KEY location_id (location_id)
) $collate;",
			// Attempts counted in a fixed window (#703), one row per limit
			// and subject, counted in one statement by `RateWindow::hit()`.
			"CREATE TABLE {$t[self::RATE_WINDOWS]} (
scope varchar(16) NOT NULL,
subject varchar(64) NOT NULL,
started_at bigint(20) unsigned NOT NULL,
hits int(10) unsigned NOT NULL DEFAULT 0,
expires_at bigint(20) unsigned NOT NULL,
PRIMARY KEY  (scope,subject),
KEY expires_at (expires_at)
) $collate;",
		);
	}
}
