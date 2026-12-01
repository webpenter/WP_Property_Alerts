<?php
defined( 'ABSPATH' ) || exit;

/**
 * Works out who should hear about a property.
 *
 * Matching never re-implements the themes' search rules: the stored search is replayed through the
 * theme's own search filter (Houzez: houzez20_search_filters, Homey: homey_search_filter) restricted to
 * the single property, so a match here is exactly what the visitor would see on the results page.
 */
class WPA_Matcher {

	/** @var array<string,bool> per-request cache of "does this search match this post" */
	private static $cache = array();

	/* ----------------------------------------------------------- Search replay */

	/** Does a URL-style params array match this post? */
	public static function params_match( array $params, $post_id, $mode ) {
		foreach ( WPA_Util::transient_keys() as $k ) {
			unset( $params[ $k ] );
		}
		$key = $mode . '|' . $post_id . '|' . md5( wp_json_encode( $params ) );
		if ( isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}

		// Not "p": WP_Query treats p as a single-post query and silently skips taxonomy filters.
		$base = array(
			'post_type'      => 'houzez' === $mode ? 'property' : 'listing',
			'post_status'    => 'publish',
			'fields'         => 'ids',
			'posts_per_page' => 1,
			'no_found_rows'  => true,
		);

		$backup = $_GET; // phpcs:ignore WordPress.Security.NonceVerification
		$_GET   = $params;
		$args   = 'houzez' === $mode ? apply_filters( 'houzez20_search_filters', $base ) : apply_filters( 'homey_search_filter', $base );
		$_GET   = $backup;

		$args = self::pin_to_post( $args, $post_id );
		if ( false === $args ) {
			self::$cache[ $key ] = false;
			return false;
		}
		$q                   = new WP_Query( $args );
		self::$cache[ $key ] = ! empty( $q->posts );
		return self::$cache[ $key ];
	}

	/**
	 * Restricts query args to one post. If the search already carries an ID list (radius / availability
	 * results, or a pinned list) the post must be in it. Returns false when it cannot match.
	 */
	private static function pin_to_post( array $args, $post_id ) {
		$post_id = (int) $post_id;
		if ( isset( $args['post__in'] ) && is_array( $args['post__in'] ) && $args['post__in'] && ! in_array( $post_id, array_map( 'intval', $args['post__in'] ), true ) ) {
			return false;
		}
		unset( $args['p'], $args['page_id'], $args['name'] );
		$args['post__in']       = array( $post_id );
		$args['post_status']    = 'publish';
		$args['fields']         = 'ids';
		$args['posts_per_page'] = 1;
		$args['no_found_rows']  = true;
		return $args;
	}

	/** Houzez saved searches are base64(JSON) of WP_Query args (older rows: base64(serialize)). */
	private static function decode_saved( $encoded ) {
		if ( function_exists( 'houzez_decode_search_data' ) ) {
			$args = houzez_decode_search_data( $encoded );
			return is_array( $args ) ? $args : array();
		}
		$raw  = base64_decode( (string) $encoded, true );
		$json = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( is_array( $json ) ) {
			return $json;
		}
		$legacy = is_string( $raw ) ? @unserialize( $raw, array( 'allowed_classes' => false ) ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return is_array( $legacy ) ? $legacy : array();
	}

	/**
	 * Replays a saved search for one property. A post__in restriction (AI / keyword searches pin a fixed ID
	 * list) is kept on purpose: dropping it would turn that search into "match everything".
	 */
	public static function saved_args_match( $encoded, $post_id ) {
		$args = self::decode_saved( $encoded );
		if ( ! $args ) {
			return false;
		}
		foreach ( array( 'paged', 'offset', 'date_query', 'orderby', 'order', 'meta_key', 'fields', 'posts_per_page' ) as $k ) {
			unset( $args[ $k ] );
		}
		$args['post_type'] = 'property';
		$args              = self::pin_to_post( $args, $post_id );
		if ( false === $args ) {
			return false;
		}
		$q = new WP_Query( $args );
		return ! empty( $q->posts );
	}

	/* ----------------------------------------------------------- Audiences */

	/** User IDs that have this post in their favorites. */
	public static function favorite_user_ids( $post_id, $mode ) {
		global $wpdb;
		$post_id = (int) $post_id;
		$ids     = array();

		if ( 'houzez' === $mode ) {
			$users = $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = 'houzez_favorites' AND meta_value LIKE %s", '%' . $wpdb->esc_like( (string) $post_id ) . '%' ) );
			foreach ( $users as $uid ) {
				$fav = get_user_meta( $uid, 'houzez_favorites', true );
				if ( is_array( $fav ) && in_array( $post_id, array_map( 'intval', $fav ), true ) ) {
					$ids[] = (int) $uid;
				}
			}
			return $ids;
		}

		// Homey keeps favorites as one option per user: homey_favorites-{userID}.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value LIKE %s", 'homey_favorites-%', '%' . $wpdb->esc_like( (string) $post_id ) . '%' ) );
		foreach ( $rows as $row ) {
			$fav = maybe_unserialize( $row->option_value );
			if ( is_array( $fav ) && in_array( $post_id, array_map( 'intval', $fav ), true ) ) {
				$ids[] = (int) substr( $row->option_name, strlen( 'homey_favorites-' ) );
			}
		}
		return $ids;
	}

	/** Houzez saved-search rows (theme table) that match this property. */
	public static function houzez_saved_search_rows( $post_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'houzez_search';
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) $wpdb->get_results( "SELECT id, auther_id, query, email, url FROM {$table}" ) as $row ) {
			if ( self::saved_args_match( $row->query, $post_id ) ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/** Visitor subscriptions (our table) that match this post. */
	public static function subscription_rows( $post_id, $mode ) {
		$out = array();
		foreach ( WPA_DB::active_subscriptions( $mode ) as $sub ) {
			parse_str( $sub->query, $params );
			if ( $params && self::params_match( $params, $post_id, $mode ) ) {
				$out[] = $sub;
			}
		}
		return $out;
	}

	/* ----------------------------------------------------------- Recipients */

	public static function subscriber_recipient( $sub ) {
		return array(
			'key'   => 's:' . $sub->id,
			'name'  => $sub->name ? $sub->name : __( 'there', 'wpa' ),
			'phone' => $sub->phone,
			'email' => $sub->email,
		);
	}

	public static function unsubscribe_url( $token ) {
		return add_query_arg( 'wpa_unsub', $token, home_url( '/' ) );
	}
}
