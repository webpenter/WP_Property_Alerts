<?php
defined( 'ABSPATH' ) || exit;

/**
 * Outgoing alert queue. Triggers only insert rows; a one-minute cron sends them so saving a
 * listing never waits on WhatsApp. Duplicate alerts are blocked by a unique dedupe key.
 */
class WPA_Queue {

	const HOOK     = 'wpa_process_queue';
	const BATCH    = 20;
	const ATTEMPTS = 3;

	public static function init() {
		add_filter( 'cron_schedules', function ( $s ) {
			$s['wpa_minute'] = array( 'interval' => 60, 'display' => 'Every minute (WPA)' );
			return $s;
		} );
		add_action( self::HOOK, array( __CLASS__, 'process' ) );
		self::schedule();
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, 'wpa_minute', self::HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/** Ask WP-Cron to run the queue right away. */
	public static function kick() {
		if ( ! wp_next_scheduled( self::HOOK, array( 'now' ) ) ) {
			wp_schedule_single_event( time(), self::HOOK, array( 'now' ) );
		}
		if ( function_exists( 'spawn_cron' ) && ! defined( 'DOING_CRON' ) ) {
			spawn_cron();
		}
	}

	/**
	 * @param string $event       WPA_Events key
	 * @param array  $recipient   key, name, phone, email (+ user_id)
	 * @param array  $vars        placeholders for the message
	 * @param string $dedupe_part what makes this alert unique for the recipient (post id, price...)
	 * @return bool queued
	 */
	public static function add( $event, array $recipient, array $vars, $dedupe_part = '' ) {
		global $wpdb;
		$phone = ! empty( $recipient['phone'] ) ? $recipient['phone'] : '';
		$email = ! empty( $recipient['email'] ) && is_email( $recipient['email'] ) ? $recipient['email'] : '';
		if ( ! $phone && ! ( $email && WPA_Settings::get( 'email_fallback' ) ) ) {
			return false; // nowhere to send it
		}
		if ( '' === trim( WPA_Events::text( $event ) ) ) {
			return false; // event switched off by blanking its text
		}

		$key = $recipient['key'];
		if ( WPA_Events::is_marketing( $event ) && self::sent_today( $key ) >= (int) WPA_Settings::get( 'daily_cap' ) ) {
			return false;
		}

		$vars['name'] = isset( $vars['name'] ) ? $vars['name'] : ( isset( $recipient['name'] ) ? $recipient['name'] : '' );
		$vars['site'] = get_bloginfo( 'name' );
		$now          = current_time( 'mysql' );

		$ok = $wpdb->query( $wpdb->prepare(
			'INSERT IGNORE INTO ' . WPA_DB::queue() . ' (event, recipient_key, dedupe_key, name, phone, email, vars, status, created_at, next_try) VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s)',
			$event,
			$key,
			md5( $key . '|' . $event . '|' . $dedupe_part ),
			isset( $recipient['name'] ) ? $recipient['name'] : '',
			$phone,
			$email,
			wp_json_encode( $vars ),
			'pending',
			$now,
			$now
		) );
		if ( $ok ) {
			self::kick();
		}
		return (bool) $ok;
	}

	private static function sent_today( $recipient_key ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . WPA_DB::queue() . " WHERE recipient_key = %s AND status <> 'skipped' AND event IN ('price_drop','new_match') AND created_at >= %s",
			$recipient_key,
			current_time( 'Y-m-d' ) . ' 00:00:00'
		) );
	}

	/** Cron worker. Returns number of rows handled. */
	public static function process() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . WPA_DB::queue() . " WHERE status = 'pending' AND next_try <= %s ORDER BY id LIMIT %d",
			current_time( 'mysql' ),
			self::BATCH
		) );
		$done = 0;
		foreach ( $rows as $row ) {
			// Claim the row so overlapping cron runs cannot send it twice.
			if ( ! $wpdb->update( WPA_DB::queue(), array( 'status' => 'sending' ), array( 'id' => $row->id, 'status' => 'pending' ) ) ) {
				continue;
			}
			$res      = WPA_Sender::send( $row );
			$attempts = (int) $row->attempts + 1;
			if ( $res['ok'] ) {
				$wpdb->update( WPA_DB::queue(), array( 'status' => 'sent', 'channel' => $res['channel'], 'attempts' => $attempts, 'error' => '', 'sent_at' => current_time( 'mysql' ) ), array( 'id' => $row->id ) );
			} elseif ( $attempts >= self::ATTEMPTS ) {
				$wpdb->update( WPA_DB::queue(), array( 'status' => 'failed', 'channel' => $res['channel'], 'attempts' => $attempts, 'error' => $res['error'] ), array( 'id' => $row->id ) );
			} else {
				$wpdb->update( WPA_DB::queue(), array( 'status' => 'pending', 'attempts' => $attempts, 'error' => $res['error'], 'next_try' => gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) + $attempts * 300 ) ), array( 'id' => $row->id ) );
			}
			++$done;
		}
		return $done;
	}
}
