<?php
defined( 'ABSPATH' ) || exit;

/**
 * Delivery: Webhook (Make / n8n / Zapier), Meta WhatsApp Cloud API, or "log only" for testing.
 * Email is used when a recipient has no WhatsApp number and the email fallback is on.
 */
class WPA_Sender {

	/** @return array{ok:bool,channel:string,error:string} */
	public static function send( $row ) {
		$vars  = json_decode( (string) $row->vars, true );
		$vars  = is_array( $vars ) ? $vars : array();
		$text  = WPA_Events::render( WPA_Events::text( $row->event ), $vars );
		$items = WPA_Events::placeholders( WPA_Events::text( $row->event ) );

		if ( $row->phone ) {
			$mode = WPA_Settings::get( 'delivery' );
			if ( 'cloud' === $mode ) {
				return self::cloud( $row, $items, $vars );
			}
			if ( 'webhook' === $mode ) {
				return self::webhook( $row, $text, $vars );
			}
			return array( 'ok' => true, 'channel' => 'log', 'error' => '' ); // "log only": the queue row is the record
		}

		if ( $row->email && WPA_Settings::get( 'email_fallback' ) ) {
			return self::email( $row, $text, $vars );
		}
		return array( 'ok' => false, 'channel' => '', 'error' => 'No delivery channel for this recipient.' );
	}

	private static function result( $ok, $channel, $error = '' ) {
		return array( 'ok' => $ok, 'channel' => $channel, 'error' => $error );
	}

	private static function webhook( $row, $text, array $vars ) {
		$url = WPA_Settings::get( 'webhook_url' );
		if ( ! $url || ! preg_match( '#^https?://#i', $url ) ) {
			return self::result( false, 'webhook', 'Webhook URL is not set or invalid.' );
		}
		$body = wp_json_encode( array(
			'event'     => $row->event,
			'site'      => home_url(),
			'timestamp' => time(),
			'recipient' => array( 'name' => $row->name, 'phone' => $row->phone, 'email' => $row->email ),
			'message'   => $text,
			'data'      => $vars,
		) );
		$headers = array( 'Content-Type' => 'application/json' );
		$secret  = WPA_Settings::get( 'webhook_secret' );
		if ( $secret ) {
			$headers['X-WPA-Signature'] = hash_hmac( 'sha256', $body, $secret );
		}
		$res = wp_remote_post( $url, array( 'timeout' => 15, 'headers' => $headers, 'body' => $body ) );
		if ( is_wp_error( $res ) ) {
			return self::result( false, 'webhook', $res->get_error_message() );
		}
		$code = wp_remote_retrieve_response_code( $res );
		return $code >= 200 && $code < 300 ? self::result( true, 'webhook' ) : self::result( false, 'webhook', 'Webhook returned HTTP ' . $code );
	}

	private static function cloud( $row, array $items, array $vars ) {
		$id    = WPA_Settings::get( 'cloud_phone_id' );
		$token = WPA_Settings::get( 'cloud_token' );
		if ( ! $id || ! $token ) {
			return self::result( false, 'cloud', 'WhatsApp Cloud API credentials are not set.' );
		}
		$params = array();
		foreach ( $items as $name ) {
			// Template parameters cannot contain newlines, tabs or runs of spaces.
			$value    = isset( $vars[ $name ] ) ? trim( preg_replace( '/\s+/', ' ', (string) $vars[ $name ] ) ) : '';
			$params[] = array( 'type' => 'text', 'text' => '' === $value ? '-' : $value );
		}
		$template = array(
			'name'     => WPA_Events::template_name( $row->event ),
			'language' => array( 'code' => WPA_Settings::get( 'cloud_lang' ) ),
		);
		if ( $params ) {
			$template['components'] = array( array( 'type' => 'body', 'parameters' => $params ) );
		}
		$res = wp_remote_post( 'https://graph.facebook.com/' . rawurlencode( WPA_Settings::get( 'cloud_version' ) ) . '/' . rawurlencode( $id ) . '/messages', array(
			'timeout' => 20,
			'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array(
				'messaging_product' => 'whatsapp',
				'to'                => ltrim( $row->phone, '+' ),
				'type'              => 'template',
				'template'          => $template,
			) ),
		) );
		if ( is_wp_error( $res ) ) {
			return self::result( false, 'cloud', $res->get_error_message() );
		}
		$code = wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code >= 200 && $code < 300 ) {
			return self::result( true, 'cloud' );
		}
		return self::result( false, 'cloud', isset( $body['error']['message'] ) ? $body['error']['message'] : 'HTTP ' . $code );
	}

	private static function email( $row, $text, array $vars ) {
		$all     = WPA_Events::all();
		$subject = isset( $all[ $row->event ] ) ? $all[ $row->event ]['label'] : __( 'Property alert', 'wpa' );
		$subject = ( isset( $vars['title'] ) && $vars['title'] ? $vars['title'] . ' - ' : '' ) . $subject;
		$sent    = wp_mail( $row->email, '[' . get_bloginfo( 'name' ) . '] ' . $subject, $text );
		return $sent ? self::result( true, 'email' ) : self::result( false, 'email', 'wp_mail() failed.' );
	}
}
