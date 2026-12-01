<?php
defined( 'ABSPATH' ) || exit;

/**
 * Tables: {prefix}wpa_queue (outgoing alerts + log) and {prefix}wpa_subscriptions (visitor "tell me" alerts).
 */
class WPA_DB {

	const VERSION = '1';

	public static function queue() {
		global $wpdb;
		return $wpdb->prefix . 'wpa_queue';
	}

	public static function subs() {
		global $wpdb;
		return $wpdb->prefix . 'wpa_subscriptions';
	}

	public static function needs_install() {
		return get_option( 'wpa_db_version' ) !== self::VERSION;
	}

	public static function install() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		global $wpdb;
		$charset = $wpdb->get_charset_collate();

		dbDelta( 'CREATE TABLE ' . self::queue() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event varchar(40) NOT NULL,
			recipient_key varchar(70) NOT NULL,
			dedupe_key char(32) NOT NULL,
			name varchar(190) NOT NULL DEFAULT '',
			phone varchar(20) NOT NULL DEFAULT '',
			email varchar(190) NOT NULL DEFAULT '',
			vars longtext NULL,
			status varchar(12) NOT NULL DEFAULT 'pending',
			channel varchar(12) NOT NULL DEFAULT '',
			attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			error text NULL,
			created_at datetime NOT NULL,
			next_try datetime NOT NULL,
			sent_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY dedupe_key (dedupe_key),
			KEY status_next (status, next_try),
			KEY recipient_day (recipient_key, created_at)
		) $charset;" );

		dbDelta( 'CREATE TABLE ' . self::subs() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			mode varchar(10) NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			name varchar(190) NOT NULL DEFAULT '',
			email varchar(190) NOT NULL DEFAULT '',
			phone varchar(20) NOT NULL DEFAULT '',
			query text NOT NULL,
			query_hash char(32) NOT NULL,
			summary text NULL,
			token char(32) NOT NULL,
			status varchar(14) NOT NULL DEFAULT 'active',
			consent_text text NULL,
			consent_at datetime NOT NULL,
			ip_hash char(32) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token (token),
			KEY mode_status (mode, status),
			KEY contact (email, phone)
		) $charset;" );

		update_option( 'wpa_db_version', self::VERSION );
		WPA_Queue::schedule();
	}

	/* ----------------------------------------------------------- Subscriptions */

	public static function add_subscription( array $row ) {
		global $wpdb;
		$existing = $wpdb->get_row( $wpdb->prepare(
			'SELECT id, token FROM ' . self::subs() . ' WHERE mode = %s AND query_hash = %s AND email = %s AND phone = %s',
			$row['mode'],
			$row['query_hash'],
			$row['email'],
			$row['phone']
		) );
		if ( $existing ) {
			$wpdb->update( self::subs(), array( 'status' => 'active' ), array( 'id' => $existing->id ) );
			return array( 'id' => (int) $existing->id, 'token' => $existing->token, 'new' => false );
		}
		$row['token']      = wp_generate_password( 32, false );
		$row['created_at'] = current_time( 'mysql' );
		$wpdb->insert( self::subs(), $row );
		return array( 'id' => (int) $wpdb->insert_id, 'token' => $row['token'], 'new' => true );
	}

	public static function active_subscriptions( $mode ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::subs() . " WHERE mode = %s AND status = 'active' ORDER BY id LIMIT 3000", $mode ) );
	}

	public static function unsubscribe( $token ) {
		global $wpdb;
		return (bool) $wpdb->update( self::subs(), array( 'status' => 'unsubscribed' ), array( 'token' => $token ) );
	}
}
