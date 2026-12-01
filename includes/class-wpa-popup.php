<?php
defined( 'ABSPATH' ) || exit;

/**
 * "Not what you're looking for? We'll tell you" popup on search results pages, plus the subscribe
 * and unsubscribe endpoints. Works the same on Houzez and Homey and needs no login.
 */
class WPA_Popup {

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_footer', array( __CLASS__, 'render' ) );
		add_action( 'wp_ajax_wpa_summary', array( __CLASS__, 'ajax_summary' ) );
		add_action( 'wp_ajax_nopriv_wpa_summary', array( __CLASS__, 'ajax_summary' ) );
		add_action( 'wp_ajax_wpa_subscribe', array( __CLASS__, 'ajax_subscribe' ) );
		add_action( 'wp_ajax_nopriv_wpa_subscribe', array( __CLASS__, 'ajax_subscribe' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_unsubscribe' ) );
	}

	/** Cleaned params of the current request's search, or array(). */
	private static function current_params() {
		$qs = isset( $_SERVER['QUERY_STRING'] ) ? wp_unslash( $_SERVER['QUERY_STRING'] ) : ''; // phpcs:ignore WordPress.Security
		return WPA_Util::clean_params( $qs, WPA_Util::mode() );
	}

	private static function active() {
		if ( is_admin() || ! WPA_Settings::trigger_on( 'visitor_alerts' ) || ! WPA_Util::mode() || is_singular( array( 'listing', 'property' ) ) ) {
			return false;
		}
		// Real filters in the address, or a results page whose filters change by AJAX (half-map).
		return WPA_Util::has_real_filter( self::current_params() ) || self::is_results_template();
	}

	private static function is_results_template() {
		return is_page_template( apply_filters( 'wpa_results_templates', array( 'template/template-search.php', 'template/template-half-map.php', 'template/property-listings-map.php', 'template/template-listing-sticky-map.php' ) ) );
	}

	public static function assets() {
		if ( ! self::active() ) {
			return;
		}
		$params = self::current_params();
		wp_enqueue_style( 'wpa-popup', WPA_URL . 'assets/popup.css', array(), WPA_VERSION );
		wp_enqueue_script( 'wpa-popup', WPA_URL . 'assets/popup.js', array( 'jquery' ), WPA_VERSION, true );

		wp_localize_script( 'wpa-popup', 'WPA_POPUP', array(
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'wpa_subscribe' ),
			'delay' => (int) WPA_Settings::get( 'popup_delay' ),
			'hash'  => md5( http_build_query( $params ) ),
			'error' => __( 'Something went wrong. Please try again.', 'wpa' ),
			'yourSearch' => __( 'Your search:', 'wpa' ),
		) );
	}

	public static function render() {
		if ( ! self::active() ) {
			return;
		}
		?>
		<div id="wpa-popup" class="wpa-popup" role="dialog" aria-labelledby="wpa-popup-title" hidden>
			<button type="button" class="wpa-close" aria-label="<?php esc_attr_e( 'Close', 'wpa' ); ?>">&times;</button>
			<div class="wpa-body">
				<h4 id="wpa-popup-title"><?php echo esc_html( WPA_Settings::get( 'popup_title' ) ); ?></h4>
				<p class="wpa-text"><?php echo esc_html( WPA_Settings::get( 'popup_text' ) ); ?></p>
				<p class="wpa-saved"><?php echo esc_html( WPA_Util::summary( self::current_params() ) ? __( 'Your search:', 'wpa' ) . ' ' . WPA_Util::summary( self::current_params() ) : '' ); ?></p>
				<form class="wpa-form" novalidate autocomplete="off">
					<input type="text" name="name" placeholder="<?php esc_attr_e( 'Your name (optional)', 'wpa' ); ?>" autocomplete="off">
					<input type="email" name="email" placeholder="<?php esc_attr_e( 'Email', 'wpa' ); ?>" autocomplete="off">
					<input type="tel" name="phone" placeholder="<?php esc_attr_e( 'WhatsApp number, e.g. +923001234567', 'wpa' ); ?>" autocomplete="off">
					<input type="text" name="website" class="wpa-hp" tabindex="-1" autocomplete="off" aria-hidden="true">
					<label class="wpa-consent"><input type="checkbox" name="consent" value="1"> <span><?php echo esc_html( WPA_Settings::get( 'popup_consent' ) ); ?></span></label>
					<button type="submit" class="wpa-submit"><?php esc_html_e( 'Alert me', 'wpa' ); ?></button>
					<p class="wpa-msg" role="status"></p>
				</form>
			</div>
		</div>
		<button type="button" id="wpa-pill" class="wpa-pill" hidden>&#128276; <?php esc_html_e( 'Get alerts for this search', 'wpa' ); ?></button>
		<?php
	}

	/** Live summary of the filters the visitor has right now (the half-map changes them without reloading). */
	public static function ajax_summary() {
		$params = WPA_Util::clean_params( isset( $_POST['query'] ) ? sanitize_text_field( wp_unslash( $_POST['query'] ) ) : '', WPA_Util::mode() ); // phpcs:ignore WordPress.Security.NonceVerification -- read-only
		wp_send_json_success( array(
			'real'    => WPA_Util::has_real_filter( $params ),
			'summary' => WPA_Util::summary( $params ),
			'hash'    => md5( http_build_query( $params ) ),
		) );
	}

	/* ----------------------------------------------------------- Subscribe */

	public static function ajax_subscribe() {
		check_ajax_referer( 'wpa_subscribe', 'nonce' );

		if ( ! empty( $_POST['website'] ) ) { // honeypot
			wp_send_json_success( array( 'message' => __( 'Thanks!', 'wpa' ) ) );
		}
		$ip    = md5( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' );
		$tries = (int) get_transient( 'wpa_rl_' . $ip );
		if ( $tries >= 6 ) {
			wp_send_json_error( array( 'message' => __( 'Too many requests. Please try again later.', 'wpa' ) ), 429 );
		}
		set_transient( 'wpa_rl_' . $ip, $tries + 1, HOUR_IN_SECONDS );

		$email   = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$raw_tel = isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';
		$phone   = WPA_Phone::normalize( $raw_tel );
		$name    = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';

		if ( '' !== $raw_tel && ! $phone ) {
			wp_send_json_error( array( 'message' => __( 'Please enter the WhatsApp number with country code, for example +923001234567.', 'wpa' ) ) );
		}
		if ( ! $phone && ! is_email( $email ) ) {
			wp_send_json_error( array( 'message' => __( 'Please enter an email or a WhatsApp number.', 'wpa' ) ) );
		}
		if ( empty( $_POST['consent'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Please tick the box to agree to receive alerts.', 'wpa' ) ) );
		}

		$mode   = WPA_Util::mode();
		$params = WPA_Util::clean_params( isset( $_POST['query'] ) ? sanitize_text_field( wp_unslash( $_POST['query'] ) ) : '', $mode );
		if ( ! WPA_Util::has_real_filter( $params ) ) {
			wp_send_json_error( array( 'message' => __( 'We could not read your search. Please run the search again.', 'wpa' ) ) );
		}
		$query = http_build_query( $params );

		$sub = WPA_DB::add_subscription( array(
			'mode'         => $mode,
			'user_id'      => get_current_user_id(),
			'name'         => $name,
			'email'        => is_email( $email ) ? $email : '',
			'phone'        => $phone,
			'query'        => $query,
			'query_hash'   => md5( $query ),
			'summary'      => WPA_Util::summary( $params ),
			'consent_text' => WPA_Settings::get( 'popup_consent' ),
			'consent_at'   => current_time( 'mysql' ),
			'ip_hash'      => $ip,
		) );

		if ( $sub['new'] ) {
			WPA_Queue::add(
				'sub_confirm',
				array( 'key' => 's:' . $sub['id'], 'name' => $name ? $name : __( 'there', 'wpa' ), 'phone' => $phone, 'email' => is_email( $email ) ? $email : '' ),
				array( 'summary' => WPA_Util::summary( $params ), 'unsubscribe_url' => WPA_Matcher::unsubscribe_url( $sub['token'] ) ),
				'sub' . $sub['id']
			);
		}
		wp_send_json_success( array( 'message' => __( 'Done! We will contact you as soon as something matches your search.', 'wpa' ) ) );
	}

	/* ----------------------------------------------------------- Unsubscribe */

	public static function maybe_unsubscribe() {
		if ( empty( $_GET['wpa_unsub'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- token is the credential
			return;
		}
		$token = preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_GET['wpa_unsub'] ) ); // phpcs:ignore
		$ok    = strlen( $token ) === 32 && WPA_DB::unsubscribe( $token );
		wp_die(
			esc_html( $ok ? __( 'You have been unsubscribed. You will not receive alerts for this search any more.', 'wpa' ) : __( 'This unsubscribe link is invalid or already used.', 'wpa' ) ),
			esc_html__( 'Alerts', 'wpa' ),
			array( 'response' => 200, 'back_link' => true )
		);
	}
}
