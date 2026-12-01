<?php
defined( 'ABSPATH' ) || exit;

/**
 * Builds the audience for a property event and queues one alert per person.
 * Shared by the Houzez and Homey trigger classes.
 */
class WPA_Alerts {

	private static function base_vars( $post_id, $mode ) {
		$meta_key = 'houzez' === $mode ? 'fave_property_price' : 'homey_night_price';
		$price    = WPA_Util::number( get_post_meta( $post_id, $meta_key, true ) );
		return array(
			'title' => get_the_title( $post_id ),
			'url'   => get_permalink( $post_id ),
			'price' => $price ? WPA_Util::money( $price, $post_id ) . ( 'homey' === $mode ? ' / night' : '' ) : '',
		);
	}

	/** @param array $targets key => array( recipient, vars ) */
	private static function add_user( array &$targets, $user_id, array $skip_ids, $extra = array() ) {
		if ( in_array( (int) $user_id, $skip_ids, true ) ) {
			return;
		}
		$contact = WPA_Phone::user_contact( $user_id, true );
		if ( $contact && ( $contact['phone'] || $contact['email'] ) && ! isset( $targets[ $contact['key'] ] ) ) {
			$targets[ $contact['key'] ] = array( $contact, $extra );
		}
	}

	private static function add_subscribers( array &$targets, $post_id, $mode ) {
		foreach ( WPA_Matcher::subscription_rows( $post_id, $mode ) as $sub ) {
			$rec = WPA_Matcher::subscriber_recipient( $sub );
			if ( ! isset( $targets[ $rec['key'] ] ) ) {
				$targets[ $rec['key'] ] = array( $rec, array( 'summary' => $sub->summary, 'unsubscribe_url' => WPA_Matcher::unsubscribe_url( $sub->token ) ) );
			}
		}
	}

	public static function price_drop( $post_id, $old, $new, $mode ) {
		$min = (float) WPA_Settings::get( 'min_drop_pct' );
		if ( $old <= 0 || $new <= 0 || $new >= $old || ( ( $old - $new ) / $old * 100 ) < $min ) {
			return 0;
		}
		$author  = (int) get_post_field( 'post_author', $post_id );
		$targets = array();

		foreach ( WPA_Matcher::favorite_user_ids( $post_id, $mode ) as $uid ) {
			self::add_user( $targets, $uid, array( $author ) );
		}
		if ( 'houzez' === $mode ) {
			foreach ( WPA_Matcher::houzez_saved_search_rows( $post_id ) as $row ) {
				self::add_user( $targets, $row->auther_id, array( $author ), array( 'summary' => __( 'your saved search', 'wpa' ) ) );
				if ( ! isset( $targets[ 'u:' . $row->auther_id ] ) && is_email( $row->email ) ) {
					$targets[ 'e:' . md5( $row->email ) ] = array( array( 'key' => 'e:' . md5( $row->email ), 'name' => '', 'phone' => '', 'email' => $row->email ), array() );
				}
			}
		}
		if ( WPA_Settings::trigger_on( 'visitor_alerts' ) ) {
			self::add_subscribers( $targets, $post_id, $mode );
		}

		$vars = array_merge( self::base_vars( $post_id, $mode ), array(
			'old_price' => WPA_Util::money( $old, $post_id ),
			'new_price' => WPA_Util::money( $new, $post_id ),
		) );
		$queued = 0;
		foreach ( $targets as $t ) {
			$queued += (int) WPA_Queue::add( 'price_drop', $t[0], array_merge( $vars, $t[1] ), $post_id . '|' . (int) $new );
		}
		return $queued;
	}

	public static function new_listing( $post_id, $mode ) {
		$author  = (int) get_post_field( 'post_author', $post_id );
		$targets = array();

		if ( 'houzez' === $mode && WPA_Settings::trigger_on( 'houzez_new_listing' ) ) {
			foreach ( WPA_Matcher::houzez_saved_search_rows( $post_id ) as $row ) {
				self::add_user( $targets, $row->auther_id, array( $author ), array( 'summary' => __( 'your saved search', 'wpa' ) ) );
				if ( ! isset( $targets[ 'u:' . $row->auther_id ] ) && is_email( $row->email ) ) {
					$targets[ 'e:' . md5( $row->email ) ] = array( array( 'key' => 'e:' . md5( $row->email ), 'name' => '', 'phone' => '', 'email' => $row->email ), array( 'summary' => __( 'your saved search', 'wpa' ) ) );
				}
			}
		}
		if ( WPA_Settings::trigger_on( 'visitor_alerts' ) ) {
			self::add_subscribers( $targets, $post_id, $mode );
		}

		$vars   = self::base_vars( $post_id, $mode );
		$queued = 0;
		foreach ( $targets as $t ) {
			$queued += (int) WPA_Queue::add( 'new_match', $t[0], array_merge( $vars, $t[1] ), (string) $post_id );
		}
		return $queued;
	}
}
