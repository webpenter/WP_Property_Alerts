<?php
defined( 'ABSPATH' ) || exit;

/**
 * Message events, their default texts and placeholder handling.
 * For the WhatsApp Cloud API the placeholders of an event's text, in order of appearance,
 * become the template's {{1}}, {{2}}... body parameters.
 */
class WPA_Events {

	/** Events that need consent and count against the daily cap. */
	const MARKETING = array( 'price_drop', 'new_match' );

	public static function all() {
		return array(
			'price_drop'       => array( 'label' => 'Price drop', 'text' => 'Hi {name}, good news! {title} dropped from {old_price} to {new_price}. View it: {url}' ),
			'new_match'        => array( 'label' => 'New listing matches a search', 'text' => 'Hi {name}, a new listing matches your search ({summary}): {title}, {price}. View it: {url}' ),
			'sub_confirm'      => array( 'label' => 'Alert subscription confirmed', 'text' => 'Hi {name}, you are subscribed. We will message you when something new matches: {summary}. Stop alerts: {unsubscribe_url}' ),
			'res_under_review' => array( 'label' => 'Reservation request received (host)', 'text' => 'Hi {name}, you have a new booking request for {title} ({dates}). Review it: {url}' ),
			'res_available'    => array( 'label' => 'Reservation approved by host (guest)', 'text' => 'Hi {name}, the host approved your request for {title} ({dates}). Complete your booking: {url}' ),
			'res_booked_guest' => array( 'label' => 'Reservation booked (guest)', 'text' => 'Hi {name}, your booking for {title} ({dates}) is confirmed. Details: {url}' ),
			'res_booked_host'  => array( 'label' => 'Reservation booked (host)', 'text' => 'Hi {name}, booking confirmed for {title} ({dates}) with {other_name}. Details: {url}' ),
			'res_declined'     => array( 'label' => 'Reservation declined (guest)', 'text' => 'Hi {name}, your request for {title} ({dates}) was declined. Find another place: {url}' ),
			'res_cancelled_guest' => array( 'label' => 'Reservation cancelled (guest)', 'text' => 'Hi {name}, your reservation for {title} ({dates}) was cancelled. Details: {url}' ),
			'res_cancelled_host'  => array( 'label' => 'Reservation cancelled (host)', 'text' => 'Hi {name}, the reservation for {title} ({dates}) with {other_name} was cancelled. Details: {url}' ),
		);
	}

	public static function is_marketing( $event ) {
		return in_array( $event, self::MARKETING, true );
	}

	public static function text( $event ) {
		$all = self::all();
		$own = WPA_Settings::get( 'msg_' . $event );
		if ( is_string( $own ) && '' !== trim( $own ) ) {
			return $own;
		}
		return isset( $all[ $event ] ) ? $all[ $event ]['text'] : '';
	}

	public static function template_name( $event ) {
		$own = WPA_Settings::get( 'tpl_' . $event );
		return ( is_string( $own ) && '' !== trim( $own ) ) ? trim( $own ) : 'wpa_' . $event;
	}

	/** Placeholder names in order of appearance (duplicates kept). */
	public static function placeholders( $text ) {
		preg_match_all( '/\{([a-z_]+)\}/', $text, $m );
		return $m[1];
	}

	public static function render( $text, array $vars ) {
		return preg_replace_callback( '/\{([a-z_]+)\}/', function ( $m ) use ( $vars ) {
			return isset( $vars[ $m[1] ] ) ? (string) $vars[ $m[1] ] : '';
		}, $text );
	}

	/** The same text as a Meta template body: {name} -> {{1}} ... */
	public static function meta_body( $text ) {
		$i = 0;
		return preg_replace_callback( '/\{[a-z_]+\}/', function () use ( &$i ) {
			return '{{' . ( ++$i ) . '}}';
		}, $text );
	}
}
