<?php
defined( 'ABSPATH' ) || exit;

/**
 * Small shared helpers: theme detection, money formatting, search-query sanitising.
 */
class WPA_Util {

	/** Active theme mode: houzez | homey | '' (neither). */
	public static function mode() {
		$setting = WPA_Settings::get( 'mode' );
		if ( in_array( $setting, array( 'houzez', 'homey' ), true ) ) {
			return $setting;
		}
		$template = strtolower( (string) wp_get_theme()->get_template() );
		if ( 'houzez' === $template || 0 === strpos( $template, 'houzez' ) ) {
			return 'houzez';
		}
		if ( 'homey' === $template || 0 === strpos( $template, 'homey' ) ) {
			return 'homey';
		}
		if ( function_exists( 'houzez_option' ) ) {
			return 'houzez';
		}
		if ( function_exists( 'homey_option' ) ) {
			return 'homey';
		}
		return '';
	}

	public static function post_type() {
		return 'houzez' === self::mode() ? 'property' : 'listing';
	}

	/** Numeric value of a stored price ("1,250.50", "$300") or 0. */
	public static function number( $raw ) {
		$clean = preg_replace( '/[^0-9.]/', '', (string) $raw );
		return '' === $clean ? 0.0 : (float) $clean;
	}

	public static function money( $amount, $post_id = 0 ) {
		$amount = (float) $amount;
		if ( function_exists( 'homey_formatted_price' ) ) {
			return trim( wp_strip_all_tags( homey_formatted_price( $amount, false ) ) );
		}
		if ( function_exists( 'houzez_get_property_price' ) ) {
			$formatted = trim( wp_strip_all_tags( houzez_get_property_price( $amount, $post_id ?: null ) ) );
			if ( '' !== $formatted ) {
				return $formatted;
			}
		}
		return '$' . number_format_i18n( $amount, floor( $amount ) === $amount ? 0 : 2 );
	}

	/** Search-form keys we keep for each theme (everything else in a URL is ignored). */
	public static function search_keys( $mode ) {
		if ( 'houzez' === $mode ) {
			return array( 'keyword', 'status', 'type', 'country', 'state', 'states', 'city', 'location', 'area', 'areas', 'label', 'feature', 'features', 'bedrooms', 'bedrooms-operator', 'min-beds', 'max-beds', 'bathrooms', 'bathrooms-operator', 'min-baths', 'max-baths', 'rooms', 'rooms-operator', 'min-price', 'max-price', 'min-area', 'max-area', 'min-land-area', 'max-land-area', 'property_id', 'currency', 'garage', 'garage-operator', 'year-built', 'year-built-operator', 'search_location', 'lat', 'lng', 'latitude', 'longitude', 'radius', 'use_radius' );
		}
		return array( 'guest', 'pets', 'bedrooms', 'rooms', 'room_size', 'search_country', 'search_state', 'search_city', 'search_area', 'country', 'state', 'city', 'area', 'listing_type', 'lat', 'lng', 'radius', 'location', 'keyword', 'min-price', 'max-price', 'amenity', 'amenities', 'facility', 'facilities' );
	}

	/** Params the search forms add by themselves (map position, currency...). They are not something the visitor searched for. */
	public static function helper_keys() {
		return array( 'lat', 'lng', 'latitude', 'longitude', 'radius', 'use_radius', 'search_location', 'currency', 'zoom' );
	}

	/** True when the params contain at least one real filter (price, bedrooms, city, keyword...). */
	public static function has_real_filter( array $params ) {
		return (bool) array_diff( array_keys( $params ), self::helper_keys() );
	}

	/** Keys that depend on a date window and so make no sense in a standing alert. */
	public static function transient_keys() {
		return array( 'arrive', 'depart', 'start', 'end', 'start_hour', 'end_hour', 'paged', 'page', 'sort_by', 'sortby', 'orderby', 'layout' );
	}

	/** Parses a URL query string into a whitelisted, sanitised params array. */
	public static function clean_params( $query_string, $mode ) {
		$query_string = ltrim( (string) $query_string, '?' );
		parse_str( $query_string, $raw );
		$keys   = self::search_keys( $mode );
		$params = array();
		foreach ( (array) $raw as $k => $v ) {
			$k = sanitize_key( $k );
			if ( 'search_lat' === $k ) { // Homey's half-map AJAX names the map position differently
				$k = 'lat';
			} elseif ( 'search_lng' === $k ) {
				$k = 'lng';
			}
			if ( ! in_array( $k, $keys, true ) ) {
				continue;
			}
			$v = map_deep( wp_unslash( $v ), 'sanitize_text_field' );
			if ( is_array( $v ) ) {
				$v = array_values( array_filter( $v, 'strlen' ) );
			}
			if ( '' === $v || array() === $v || 'any' === $v || '-1' === $v ) {
				continue;
			}
			$params[ $k ] = $v;
		}
		return $params;
	}

	/** Short human summary of a search, e.g. "3 bedrooms · city: lahore · max price: 500". */
	public static function summary( array $params ) {
		$parts = array();
		foreach ( $params as $k => $v ) {
			if ( in_array( $k, self::helper_keys(), true ) ) {
				continue;
			}
			$label   = str_replace( array( '_', '-' ), ' ', $k );
			$parts[] = ( 'keyword' === $k ? '"' . $v . '"' : $label . ': ' . ( is_array( $v ) ? implode( ', ', $v ) : $v ) );
		}
		return implode( ' · ', array_slice( $parts, 0, 6 ) );
	}

	public static function bool( $value ) {
		return ! empty( $value ) && '0' !== $value;
	}
}
