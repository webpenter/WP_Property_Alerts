<?php
defined( 'ABSPATH' ) || exit;

/**
 * Settings > WhatsApp Alerts: theme mode, delivery method, triggers, popup, message texts, and a delivery log.
 */
class WPA_Settings {

	const OPTION  = 'wpa_settings';
	const SECRETS = array( 'webhook_secret', 'cloud_token' );

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_wpa_process_now', array( __CLASS__, 'process_now' ) );
		add_action( 'admin_post_wpa_test_message', array( __CLASS__, 'test_message' ) );
	}

	public static function triggers() {
		return array(
			'houzez_price_drop'  => 'Houzez: price drop (favorites, saved searches, visitor alerts)',
			'houzez_new_listing' => 'Houzez: new listing matches a saved search / visitor alert',
			'homey_reservation'  => 'Homey: reservation status changes (guest and host)',
			'homey_price_drop'   => 'Homey: nightly price drop (favorites, visitor alerts)',
			'homey_new_listing'  => 'Homey: new listing matches a visitor alert',
			'visitor_alerts'     => 'Search popup: let visitors subscribe to a search',
		);
	}

	public static function defaults() {
		$d = array(
			'mode'           => 'auto',
			'delivery'       => 'log',
			'webhook_url'    => '',
			'webhook_secret' => '',
			'cloud_phone_id' => '',
			'cloud_token'    => '',
			'cloud_lang'     => 'en_US',
			'cloud_version'  => 'v21.0',
			'default_cc'     => '',
			'email_fallback' => 1,
			'require_optin'  => 1,
			'daily_cap'      => 5,
			'min_drop_pct'   => 1,
			'popup_delay'    => 8,
			'popup_title'    => 'Not what you are looking for?',
			'popup_text'     => 'Tell us how to reach you and we will message you as soon as a property matching this search appears.',
			'popup_consent'  => 'I agree to receive alerts about this search by WhatsApp and/or email. I can unsubscribe at any time.',
			'triggers'       => array_keys( self::triggers() ),
		);
		return $d;
	}

	public static function get( $key = null ) {
		$all = wp_parse_args( get_option( self::OPTION, array() ), self::defaults() );
		return null === $key ? $all : ( isset( $all[ $key ] ) ? $all[ $key ] : null );
	}

	public static function trigger_on( $name ) {
		return in_array( $name, (array) self::get( 'triggers' ), true );
	}

	public static function menu() {
		add_options_page( 'WhatsApp Alerts', 'WhatsApp Alerts', 'manage_options', 'wpa-settings', array( __CLASS__, 'render' ) );
	}

	public static function register() {
		register_setting( 'wpa_group', self::OPTION, array( 'sanitize_callback' => array( __CLASS__, 'sanitize' ) ) );
	}

	public static function sanitize( $in ) {
		$old = self::get();
		$out = array();
		foreach ( array( 'webhook_url' => 'esc_url_raw', 'cloud_phone_id' => 'sanitize_text_field', 'cloud_lang' => 'sanitize_text_field', 'cloud_version' => 'sanitize_text_field', 'default_cc' => 'sanitize_text_field', 'popup_title' => 'sanitize_text_field', 'popup_text' => 'sanitize_textarea_field', 'popup_consent' => 'sanitize_textarea_field' ) as $k => $fn ) {
			$out[ $k ] = isset( $in[ $k ] ) ? call_user_func( $fn, wp_unslash( $in[ $k ] ) ) : $old[ $k ];
		}
		foreach ( self::SECRETS as $k ) {
			$val       = isset( $in[ $k ] ) ? sanitize_text_field( wp_unslash( $in[ $k ] ) ) : '';
			$out[ $k ] = '' === $val ? $old[ $k ] : $val; // blank keeps the stored secret
		}
		$out['mode']          = in_array( isset( $in['mode'] ) ? $in['mode'] : '', array( 'auto', 'houzez', 'homey' ), true ) ? $in['mode'] : 'auto';
		$out['delivery']      = in_array( isset( $in['delivery'] ) ? $in['delivery'] : '', array( 'log', 'webhook', 'cloud' ), true ) ? $in['delivery'] : 'log';
		$out['email_fallback'] = empty( $in['email_fallback'] ) ? 0 : 1;
		$out['require_optin'] = empty( $in['require_optin'] ) ? 0 : 1;
		$out['daily_cap']     = max( 1, (int) ( isset( $in['daily_cap'] ) ? $in['daily_cap'] : 5 ) );
		$out['min_drop_pct']  = max( 0, (float) ( isset( $in['min_drop_pct'] ) ? $in['min_drop_pct'] : 1 ) );
		$out['popup_delay']   = max( 0, (int) ( isset( $in['popup_delay'] ) ? $in['popup_delay'] : 8 ) );
		$out['triggers']      = array_values( array_intersect( (array) ( isset( $in['triggers'] ) ? $in['triggers'] : array() ), array_keys( self::triggers() ) ) );
		foreach ( array_keys( WPA_Events::all() ) as $event ) {
			$out[ 'msg_' . $event ] = isset( $in[ 'msg_' . $event ] ) ? sanitize_textarea_field( wp_unslash( $in[ 'msg_' . $event ] ) ) : '';
			$out[ 'tpl_' . $event ] = isset( $in[ 'tpl_' . $event ] ) ? sanitize_key( $in[ 'tpl_' . $event ] ) : '';
		}
		return $out;
	}

	/* ----------------------------------------------------------- Actions */

	private static function back( $args ) {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'options-general.php?page=wpa-settings' ) ) );
		exit;
	}

	public static function process_now() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'wpa_process_now' ) ) {
			wp_die( 'Not allowed.' );
		}
		self::back( array( 'wpa_done' => WPA_Queue::process() ) );
	}

	public static function test_message() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'wpa_test_message' ) ) {
			wp_die( 'Not allowed.' );
		}
		$phone = WPA_Phone::normalize( isset( $_POST['test_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['test_phone'] ) ) : '' );
		if ( ! $phone ) {
			self::back( array( 'wpa_err' => 'phone' ) );
		}
		WPA_Queue::add( 'price_drop', array( 'key' => 'test:' . $phone, 'name' => 'Test', 'phone' => $phone ), array(
			'title' => 'Sample property', 'old_price' => '$300,000', 'new_price' => '$280,000', 'url' => home_url( '/' ),
		), 'test-' . time() );
		self::back( array( 'wpa_done' => WPA_Queue::process() ) );
	}

	/* ----------------------------------------------------------- Page */

	private static function input( $name, $label, $type = 'text', $help = '' ) {
		$secret = in_array( $name, self::SECRETS, true );
		$value  = $secret ? '' : self::get( $name );
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input type="%3$s" id="%1$s" name="%4$s[%1$s]" value="%5$s" placeholder="%6$s" class="regular-text" autocomplete="off">%7$s</td></tr>',
			esc_attr( $name ),
			esc_html( $label ),
			esc_attr( $type ),
			esc_attr( self::OPTION ),
			esc_attr( $value ),
			esc_attr( $secret && self::get( $name ) ? 'Saved - leave blank to keep' : '' ),
			$help ? '<p class="description">' . wp_kses_post( $help ) . '</p>' : '' // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
		);
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s   = self::get();
		$opt = esc_attr( self::OPTION );
		global $wpdb;
		?>
		<div class="wrap">
			<h1>WhatsApp Alerts</h1>
			<?php if ( isset( $_GET['wpa_done'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-success is-dismissible"><p>Queue processed: <?php echo (int) $_GET['wpa_done']; // phpcs:ignore ?> message(s) handled.</p></div>
			<?php elseif ( isset( $_GET['wpa_err'] ) ) : // phpcs:ignore ?>
				<div class="notice notice-error"><p>Enter the test number in international format, for example +923001234567.</p></div>
			<?php endif; ?>

			<form method="post" action="options.php">
				<?php settings_fields( 'wpa_group' ); ?>

				<h2>Theme</h2>
				<table class="form-table">
					<tr><th scope="row">Active mode</th><td>
						<select name="<?php echo $opt; // phpcs:ignore ?>[mode]">
							<option value="auto" <?php selected( $s['mode'], 'auto' ); ?>>Auto-detect (currently: <?php echo esc_html( WPA_Util::mode() ?: 'none found' ); ?>)</option>
							<option value="houzez" <?php selected( $s['mode'], 'houzez' ); ?>>Houzez</option>
							<option value="homey" <?php selected( $s['mode'], 'homey' ); ?>>Homey</option>
						</select></td></tr>
				</table>

				<h2>Delivery</h2>
				<table class="form-table">
					<tr><th scope="row">Method</th><td>
						<select name="<?php echo $opt; // phpcs:ignore ?>[delivery]">
							<option value="log" <?php selected( $s['delivery'], 'log' ); ?>>Log only (testing - nothing is sent)</option>
							<option value="webhook" <?php selected( $s['delivery'], 'webhook' ); ?>>Webhook URL (Make / n8n / Zapier)</option>
							<option value="cloud" <?php selected( $s['delivery'], 'cloud' ); ?>>Meta WhatsApp Cloud API</option>
						</select></td></tr>
					<?php
					self::input( 'webhook_url', 'Webhook URL', 'url', 'Receives a JSON POST per alert: event, recipient, message, data.' );
					self::input( 'webhook_secret', 'Webhook secret', 'password', 'Optional. Sent as an HMAC-SHA256 signature in the <code>X-WPA-Signature</code> header.' );
					self::input( 'cloud_phone_id', 'Phone Number ID', 'text', 'From Meta Business > WhatsApp > API setup.' );
					self::input( 'cloud_token', 'Access token', 'password', 'Use a permanent system-user token.' );
					self::input( 'cloud_lang', 'Template language code', 'text', 'For example <code>en_US</code>. Must match the language of your approved templates.' );
					self::input( 'cloud_version', 'Graph API version' );
					self::input( 'default_cc', 'Default country code', 'text', 'Optional, for example <code>+92</code>. Used when someone types a local number without a country code.' );
					?>
					<tr><th scope="row">Options</th><td>
						<label><input type="checkbox" name="<?php echo $opt; // phpcs:ignore ?>[email_fallback]" value="1" <?php checked( $s['email_fallback'] ); ?>> Send an email when the person has no WhatsApp number</label><br>
						<label><input type="checkbox" name="<?php echo $opt; // phpcs:ignore ?>[require_optin]" value="1" <?php checked( $s['require_optin'] ); ?>> Only send price-drop and new-match alerts to people who ticked the WhatsApp opt-in</label>
					</td></tr>
					<?php
					self::input( 'daily_cap', 'Max marketing alerts per person per day', 'number' );
					self::input( 'min_drop_pct', 'Minimum price drop (%)', 'number', 'Ignore tiny changes. 0 alerts on any reduction.' );
					?>
				</table>

				<h2>Alert triggers</h2>
				<table class="form-table">
					<tr><th scope="row">Enabled</th><td>
						<?php foreach ( self::triggers() as $k => $label ) : ?>
							<label style="display:block;margin-bottom:4px"><input type="checkbox" name="<?php echo $opt; // phpcs:ignore ?>[triggers][]" value="<?php echo esc_attr( $k ); ?>" <?php checked( in_array( $k, $s['triggers'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
						<?php endforeach; ?>
					</td></tr>
				</table>

				<h2>Search popup</h2>
				<table class="form-table">
					<?php
					self::input( 'popup_delay', 'Show after (seconds)', 'number' );
					self::input( 'popup_title', 'Title' );
					?>
					<tr><th scope="row"><label for="popup_text">Text</label></th><td><textarea id="popup_text" name="<?php echo $opt; // phpcs:ignore ?>[popup_text]" rows="2" class="large-text"><?php echo esc_textarea( $s['popup_text'] ); ?></textarea></td></tr>
					<tr><th scope="row"><label for="popup_consent">Consent text</label></th><td><textarea id="popup_consent" name="<?php echo $opt; // phpcs:ignore ?>[popup_consent]" rows="2" class="large-text"><?php echo esc_textarea( $s['popup_consent'] ); ?></textarea></td></tr>
				</table>

				<h2>Messages</h2>
				<p>Placeholders: <code>{name} {title} {url} {price} {old_price} {new_price} {dates} {other_name} {summary} {unsubscribe_url} {site}</code>. Leave a text empty to use the default.
				For the Cloud API, create one approved template per alert whose body is the text with each placeholder replaced by <code>{{1}}</code>, <code>{{2}}</code>... in the same order (shown under each text).</p>
				<table class="widefat striped">
					<thead><tr><th style="width:22%">Alert</th><th>Message text</th><th style="width:20%">Cloud API template name</th></tr></thead>
					<tbody>
					<?php foreach ( WPA_Events::all() as $event => $def ) : ?>
						<tr>
							<td><strong><?php echo esc_html( $def['label'] ); ?></strong><br><code><?php echo esc_html( $event ); ?></code></td>
							<td>
								<textarea name="<?php echo $opt; // phpcs:ignore ?>[msg_<?php echo esc_attr( $event ); ?>]" rows="2" class="large-text" placeholder="<?php echo esc_attr( $def['text'] ); ?>"><?php echo esc_textarea( isset( $s[ 'msg_' . $event ] ) ? $s[ 'msg_' . $event ] : '' ); ?></textarea>
								<p class="description">Meta body: <code><?php echo esc_html( WPA_Events::meta_body( WPA_Events::text( $event ) ) ); ?></code></p>
							</td>
							<td><input type="text" name="<?php echo $opt; // phpcs:ignore ?>[tpl_<?php echo esc_attr( $event ); ?>]" value="<?php echo esc_attr( isset( $s[ 'tpl_' . $event ] ) ? $s[ 'tpl_' . $event ] : '' ); ?>" placeholder="wpa_<?php echo esc_attr( $event ); ?>" class="regular-text" style="width:100%"></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2>Tools</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:20px">
				<input type="hidden" name="action" value="wpa_process_now">
				<?php wp_nonce_field( 'wpa_process_now' ); ?>
				<button class="button">Process queue now</button>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
				<input type="hidden" name="action" value="wpa_test_message">
				<?php wp_nonce_field( 'wpa_test_message' ); ?>
				<input type="text" name="test_phone" placeholder="+923001234567" class="regular-text">
				<button class="button">Send test alert</button>
			</form>

			<h2>Recent alerts</h2>
			<?php $rows = $wpdb->get_results( 'SELECT * FROM ' . WPA_DB::queue() . ' ORDER BY id DESC LIMIT 30' ); ?>
			<table class="widefat striped">
				<thead><tr><th>ID</th><th>Alert</th><th>To</th><th>Status</th><th>Channel</th><th>Tries</th><th>Error</th><th>Created</th></tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?>
					<tr><td colspan="8">No alerts yet.</td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $r ) : ?>
					<tr>
						<td><?php echo (int) $r->id; ?></td>
						<td><?php echo esc_html( $r->event ); ?></td>
						<td><?php echo esc_html( trim( $r->name . ' ' . ( $r->phone ? $r->phone : $r->email ) ) ); ?></td>
						<td><?php echo esc_html( $r->status ); ?></td>
						<td><?php echo esc_html( $r->channel ); ?></td>
						<td><?php echo (int) $r->attempts; ?></td>
						<td><?php echo esc_html( $r->error ); ?></td>
						<td><?php echo esc_html( $r->created_at ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
