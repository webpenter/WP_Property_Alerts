<?php
defined( 'ABSPATH' ) || exit;

/**
 * WhatsApp number capture: E.164 validation, user profile fields, registration, [whatsapp_alert_optin].
 * Stored in user meta: whatsapp_number (+E.164) and whatsapp_optin ("1" when the user consented).
 */
class WPA_Phone {

	public static function init() {
		add_action( 'show_user_profile', array( __CLASS__, 'profile_fields' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'profile_fields' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save_profile' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_profile' ) );
		add_action( 'user_profile_update_errors', array( __CLASS__, 'profile_errors' ), 10, 3 );

		add_action( 'register_form', array( __CLASS__, 'register_fields' ) );
		add_filter( 'registration_errors', array( __CLASS__, 'registration_errors' ) );
		add_action( 'user_register', array( __CLASS__, 'save_registration' ) );

		add_shortcode( 'whatsapp_alert_optin', array( __CLASS__, 'shortcode' ) );
		add_action( 'wp_ajax_wpa_save_optin', array( __CLASS__, 'ajax_save_optin' ) );
	}

	/** Normalises to +E.164 or returns ''. Numbers without a country code use the configured default. */
	public static function normalize( $raw ) {
		$num = preg_replace( '/[^0-9+]/', '', (string) $raw );
		if ( '' === $num ) {
			return '';
		}
		if ( 0 === strpos( $num, '00' ) ) {
			$num = '+' . substr( $num, 2 );
		} elseif ( '+' !== $num[0] ) {
			$cc = preg_replace( '/[^0-9]/', '', (string) WPA_Settings::get( 'default_cc' ) );
			if ( '' === $cc ) {
				return '';
			}
			$num = '+' . $cc . ltrim( $num, '0' );
		}
		$num = '+' . preg_replace( '/[^0-9]/', '', $num );
		return preg_match( '/^\+[1-9][0-9]{7,14}$/', $num ) ? $num : '';
	}

	/**
	 * Contact details for a user. $marketing=true requires explicit opt-in (when enabled in settings);
	 * transactional alerts (reservations) only need a number.
	 */
	public static function user_contact( $user_id, $marketing = true ) {
		$user = get_userdata( (int) $user_id );
		if ( ! $user ) {
			return null;
		}
		$phone = self::normalize( get_user_meta( $user->ID, 'whatsapp_number', true ) );
		if ( $phone && $marketing && WPA_Settings::get( 'require_optin' ) && '1' !== get_user_meta( $user->ID, 'whatsapp_optin', true ) ) {
			$phone = '';
		}
		return array(
			'key'     => 'u:' . $user->ID,
			'user_id' => $user->ID,
			'name'    => $user->display_name ? $user->display_name : $user->user_login,
			'phone'   => $phone,
			'email'   => $user->user_email,
		);
	}

	/* ----------------------------------------------------------- Profile screen */

	public static function profile_fields( $user ) {
		wp_nonce_field( 'wpa_profile', 'wpa_profile_nonce' );
		?>
		<h2><?php esc_html_e( 'WhatsApp alerts', 'wpa' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th><label for="whatsapp_number"><?php esc_html_e( 'WhatsApp number', 'wpa' ); ?></label></th>
				<td>
					<input type="text" name="whatsapp_number" id="whatsapp_number" value="<?php echo esc_attr( get_user_meta( $user->ID, 'whatsapp_number', true ) ); ?>" class="regular-text" placeholder="+923001234567">
					<p class="description"><?php esc_html_e( 'International format with country code, for example +923001234567.', 'wpa' ); ?></p>
					<label><input type="checkbox" name="whatsapp_optin" value="1" <?php checked( '1', get_user_meta( $user->ID, 'whatsapp_optin', true ) ); ?>> <?php esc_html_e( 'Send me property alerts on WhatsApp (price drops, new matches, reservation updates).', 'wpa' ); ?></label>
				</td>
			</tr>
		</table>
		<?php
	}

	private static function posted_number() {
		return isset( $_POST['whatsapp_number'] ) ? sanitize_text_field( wp_unslash( $_POST['whatsapp_number'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- callers verify
	}

	private static function profile_nonce_ok() {
		return isset( $_POST['wpa_profile_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpa_profile_nonce'] ) ), 'wpa_profile' );
	}

	public static function profile_errors( $errors, $update, $user ) {
		if ( ! self::profile_nonce_ok() ) {
			return;
		}
		$raw = self::posted_number();
		if ( '' !== $raw && '' === self::normalize( $raw ) ) {
			$errors->add( 'wpa_phone', __( 'WhatsApp number must be in international format, for example +923001234567.', 'wpa' ) );
		}
	}

	public static function save_profile( $user_id ) {
		if ( ! self::profile_nonce_ok() || ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		$phone = self::normalize( self::posted_number() );
		if ( $phone ) {
			update_user_meta( $user_id, 'whatsapp_number', $phone );
			$optin = ! empty( $_POST['whatsapp_optin'] ) ? '1' : '0'; // phpcs:ignore WordPress.Security.NonceVerification
			update_user_meta( $user_id, 'whatsapp_optin', $optin );
			if ( '1' === $optin ) {
				update_user_meta( $user_id, 'whatsapp_optin_time', time() );
			}
		} elseif ( '' === self::posted_number() ) {
			delete_user_meta( $user_id, 'whatsapp_number' );
			delete_user_meta( $user_id, 'whatsapp_optin' );
		}
	}

	/* ----------------------------------------------------------- Registration */

	public static function register_fields() {
		?>
		<p>
			<label for="whatsapp_number"><?php esc_html_e( 'WhatsApp number (optional)', 'wpa' ); ?><br>
			<input type="text" name="whatsapp_number" id="whatsapp_number" class="input" placeholder="+923001234567"></label>
		</p>
		<p><label><input type="checkbox" name="whatsapp_optin" value="1"> <?php esc_html_e( 'Send me property alerts on WhatsApp', 'wpa' ); ?></label></p>
		<?php
	}

	public static function registration_errors( $errors ) {
		$raw = self::posted_number();
		if ( '' !== $raw && '' === self::normalize( $raw ) ) {
			$errors->add( 'wpa_phone', __( 'WhatsApp number must be in international format, for example +923001234567.', 'wpa' ) );
		}
		return $errors;
	}

	/** Also catches the theme's own AJAX registration forms when they post these fields. */
	public static function save_registration( $user_id ) {
		$phone = self::normalize( self::posted_number() );
		if ( ! $phone ) {
			return;
		}
		update_user_meta( $user_id, 'whatsapp_number', $phone );
		$optin = ! empty( $_POST['whatsapp_optin'] ) ? '1' : '0'; // phpcs:ignore WordPress.Security.NonceVerification
		update_user_meta( $user_id, 'whatsapp_optin', $optin );
		if ( '1' === $optin ) {
			update_user_meta( $user_id, 'whatsapp_optin_time', time() );
		}
	}

	/* ----------------------------------------------------------- Shortcode */

	public static function shortcode() {
		if ( ! is_user_logged_in() ) {
			return '<p class="wpa-optin-note">' . esc_html__( 'Please log in to set up WhatsApp alerts.', 'wpa' ) . '</p>';
		}
		$uid = get_current_user_id();
		wp_enqueue_script( 'wpa-optin', WPA_URL . 'assets/optin.js', array(), WPA_VERSION, true );
		wp_localize_script( 'wpa-optin', 'WPA_OPTIN', array( 'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'wpa_optin' ) ) );
		ob_start();
		?>
		<form class="wpa-optin" novalidate>
			<p>
				<label><?php esc_html_e( 'WhatsApp number', 'wpa' ); ?><br>
				<input type="tel" name="whatsapp_number" class="form-control" value="<?php echo esc_attr( get_user_meta( $uid, 'whatsapp_number', true ) ); ?>" placeholder="+923001234567"></label>
			</p>
			<p><label><input type="checkbox" name="whatsapp_optin" value="1" <?php checked( '1', get_user_meta( $uid, 'whatsapp_optin', true ) ); ?>> <?php esc_html_e( 'Send me property alerts on WhatsApp', 'wpa' ); ?></label></p>
			<p><button type="submit" class="btn btn-primary"><?php esc_html_e( 'Save', 'wpa' ); ?></button> <span class="wpa-optin-msg" role="status"></span></p>
		</form>
		<?php
		return ob_get_clean();
	}

	public static function ajax_save_optin() {
		check_ajax_referer( 'wpa_optin', 'nonce' );
		$uid = get_current_user_id();
		if ( ! $uid ) {
			wp_send_json_error( array( 'message' => __( 'Please log in.', 'wpa' ) ), 403 );
		}
		$raw   = isset( $_POST['whatsapp_number'] ) ? sanitize_text_field( wp_unslash( $_POST['whatsapp_number'] ) ) : '';
		$optin = ! empty( $_POST['whatsapp_optin'] );
		if ( '' === $raw ) {
			delete_user_meta( $uid, 'whatsapp_number' );
			delete_user_meta( $uid, 'whatsapp_optin' );
			wp_send_json_success( array( 'message' => __( 'WhatsApp alerts turned off.', 'wpa' ) ) );
		}
		$phone = self::normalize( $raw );
		if ( ! $phone ) {
			wp_send_json_error( array( 'message' => __( 'Use international format, for example +923001234567.', 'wpa' ) ) );
		}
		update_user_meta( $uid, 'whatsapp_number', $phone );
		update_user_meta( $uid, 'whatsapp_optin', $optin ? '1' : '0' );
		if ( $optin ) {
			update_user_meta( $uid, 'whatsapp_optin_time', time() );
		}
		wp_send_json_success( array( 'message' => $optin ? __( 'Saved. You will get WhatsApp alerts.', 'wpa' ) : __( 'Number saved, alerts are off.', 'wpa' ) ) );
	}
}
