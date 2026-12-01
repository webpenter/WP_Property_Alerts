<?php
defined( 'ABSPATH' ) || exit;

/**
 * Homey triggers: listing price drops, new listings for visitor alerts, reservation status changes.
 * Homey sets a reservation's first status with update_post_meta() on a brand-new post, which WordPress
 * reports as added_post_meta, so both hooks are watched.
 */
class WPA_Homey {

	const PRICE_KEY  = 'homey_night_price';
	const STATUS_KEY = 'reservation_status';

	private static $old_price  = array();
	private static $new_price  = array();
	private static $published = array();
	private static $old_status = array();
	private static $status     = array();

	public static function init() {
		add_action( 'update_post_meta', array( __CLASS__, 'before_meta' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'after_meta' ), 10, 4 );
		add_action( 'added_post_meta', array( __CLASS__, 'after_added' ), 10, 4 );
		add_action( 'transition_post_status', array( __CLASS__, 'transition' ), 10, 3 );
		add_action( 'shutdown', array( __CLASS__, 'flush' ) );
	}

	public static function before_meta( $meta_id, $post_id, $key, $value ) {
		if ( self::PRICE_KEY === $key && 'listing' === get_post_type( $post_id ) && ! isset( self::$old_price[ $post_id ] ) ) {
			self::$old_price[ $post_id ] = get_post_meta( $post_id, $key, true );
		} elseif ( self::STATUS_KEY === $key && 'homey_reservation' === get_post_type( $post_id ) && ! isset( self::$old_status[ $post_id ] ) ) {
			self::$old_status[ $post_id ] = get_post_meta( $post_id, $key, true );
		}
	}

	public static function after_meta( $meta_id, $post_id, $key, $value ) {
		if ( self::PRICE_KEY === $key && isset( self::$old_price[ $post_id ] ) ) {
			self::$new_price[ $post_id ] = $value;
		} elseif ( self::STATUS_KEY === $key && 'homey_reservation' === get_post_type( $post_id ) ) {
			self::$status[ $post_id ] = $value;
		}
	}

	public static function after_added( $meta_id, $post_id, $key, $value ) {
		if ( self::STATUS_KEY === $key && 'homey_reservation' === get_post_type( $post_id ) ) {
			self::$status[ $post_id ] = $value;
			if ( ! isset( self::$old_status[ $post_id ] ) ) {
				self::$old_status[ $post_id ] = '';
			}
		}
	}

	public static function transition( $new_status, $old_status, $post ) {
		if ( 'listing' === $post->post_type && 'publish' === $new_status && 'publish' !== $old_status ) {
			self::$published[ $post->ID ] = true;
		}
	}

	public static function flush() {
		foreach ( self::$published as $post_id => $_ ) {
			if ( 'publish' === get_post_status( $post_id ) && WPA_Settings::trigger_on( 'homey_new_listing' ) ) {
				WPA_Alerts::new_listing( $post_id, 'homey' );
			}
		}

		if ( WPA_Settings::trigger_on( 'homey_price_drop' ) ) {
			foreach ( self::$new_price as $post_id => $new ) {
				if ( isset( self::$published[ $post_id ] ) || 'publish' !== get_post_status( $post_id ) ) {
					continue;
				}
				WPA_Alerts::price_drop( $post_id, WPA_Util::number( self::$old_price[ $post_id ] ), WPA_Util::number( $new ), 'homey' );
			}
		}

		if ( WPA_Settings::trigger_on( 'homey_reservation' ) ) {
			foreach ( self::$status as $res_id => $status ) {
				$old = isset( self::$old_status[ $res_id ] ) ? self::$old_status[ $res_id ] : '';
				if ( $old !== $status ) {
					self::reservation( $res_id, $status );
				}
			}
		}
		self::$old_price = self::$new_price = self::$published = self::$old_status = self::$status = array();
	}

	/** status => array( role => event ) */
	private static function status_map() {
		return array(
			'under_review' => array( 'host' => 'res_under_review' ),
			'available'    => array( 'guest' => 'res_available' ),
			'booked'       => array( 'guest' => 'res_booked_guest', 'host' => 'res_booked_host' ),
			'declined'     => array( 'guest' => 'res_declined' ),
			'cancelled'    => array( 'guest' => 'res_cancelled_guest', 'host' => 'res_cancelled_host' ),
		);
	}

	private static function reservation( $res_id, $status ) {
		$map = self::status_map();
		if ( ! isset( $map[ $status ] ) ) {
			return;
		}
		$guest_id   = (int) get_post_meta( $res_id, 'listing_renter', true );
		$host_id    = (int) get_post_meta( $res_id, 'listing_owner', true );
		$listing_id = (int) get_post_meta( $res_id, 'reservation_listing_id', true );
		$guest      = $guest_id ? get_userdata( $guest_id ) : false;
		$host       = $host_id ? get_userdata( $host_id ) : false;

		$in    = get_post_meta( $res_id, 'reservation_checkin_date', true );
		$out   = get_post_meta( $res_id, 'reservation_checkout_date', true );
		$vars  = array(
			'title' => $listing_id ? get_the_title( $listing_id ) : get_the_title( $res_id ),
			'dates' => trim( $in . ( $out ? ' - ' . $out : '' ) ),
			'url'   => function_exists( 'reservation_detail_link' ) ? reservation_detail_link( $res_id ) : ( $listing_id ? get_permalink( $listing_id ) : home_url( '/' ) ),
		);

		foreach ( $map[ $status ] as $role => $event ) {
			$user  = 'guest' === $role ? $guest : $host;
			$other = 'guest' === $role ? $host : $guest;
			if ( ! $user ) {
				continue;
			}
			$contact = WPA_Phone::user_contact( $user->ID, false ); // transactional: no marketing opt-in needed
			if ( ! $contact ) {
				continue;
			}
			WPA_Queue::add( $event, $contact, array_merge( $vars, array( 'other_name' => $other ? $other->display_name : '' ) ), $res_id . '|' . $status . '|' . $role );
		}
	}
}
