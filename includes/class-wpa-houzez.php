<?php
defined( 'ABSPATH' ) || exit;

/**
 * Houzez triggers (post type "property").
 * Work is collected during the request and run on shutdown, once the editor has finished saving
 * meta and taxonomies, so search matching sees the property exactly as visitors will.
 */
class WPA_Houzez {

	const PRICE_KEY = 'fave_property_price';

	private static $old       = array();
	private static $new_price = array();
	private static $published = array();

	public static function init() {
		add_action( 'update_post_meta', array( __CLASS__, 'before_meta' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'after_meta' ), 10, 4 );
		add_action( 'transition_post_status', array( __CLASS__, 'transition' ), 10, 3 );
		add_action( 'shutdown', array( __CLASS__, 'flush' ) );
	}

	/** Runs before the write, so the previous price can still be read. */
	public static function before_meta( $meta_id, $post_id, $key, $value ) {
		if ( self::PRICE_KEY !== $key || 'property' !== get_post_type( $post_id ) || isset( self::$old[ $post_id ] ) ) {
			return;
		}
		self::$old[ $post_id ] = get_post_meta( $post_id, $key, true ); // keep the earliest value of this request
	}

	public static function after_meta( $meta_id, $post_id, $key, $value ) {
		if ( self::PRICE_KEY === $key && isset( self::$old[ $post_id ] ) ) {
			self::$new_price[ $post_id ] = $value; // keep the latest value
		}
	}

	public static function transition( $new_status, $old_status, $post ) {
		if ( 'property' === $post->post_type && 'publish' === $new_status && 'publish' !== $old_status ) {
			self::$published[ $post->ID ] = true;
		}
	}

	public static function flush() {
		foreach ( self::$published as $post_id => $_ ) {
			if ( 'publish' === get_post_status( $post_id ) ) {
				WPA_Alerts::new_listing( $post_id, 'houzez' );
			}
		}

		if ( WPA_Settings::trigger_on( 'houzez_price_drop' ) ) {
			foreach ( self::$new_price as $post_id => $new ) {
				// A property published in this same request is a new listing, not a price drop.
				if ( isset( self::$published[ $post_id ] ) || 'publish' !== get_post_status( $post_id ) ) {
					continue;
				}
				WPA_Alerts::price_drop( $post_id, WPA_Util::number( self::$old[ $post_id ] ), WPA_Util::number( $new ), 'houzez' );
			}
		}
		self::$old = self::$new_price = self::$published = array();
	}
}
