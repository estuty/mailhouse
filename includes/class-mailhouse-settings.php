<?php
/**
 * Settings storage.
 *
 * Everything lives in one option so a page load costs one query. Secrets --
 * API keys, the SMTP password -- are encrypted at rest and can be moved out of
 * the database entirely by defining a constant in wp-config.php, which is the
 * safer place for them: a database dump handed to a developer then carries no
 * live credentials.
 *
 * @package Mailhouse
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the plugin's settings.
 */
class Mailhouse_Settings {

	/**
	 * Option name.
	 */
	const OPTION = 'mailhouse_settings';

	/**
	 * Setting keys holding a secret.
	 *
	 * These are encrypted in the database, never printed back into a form
	 * field, and can be overridden by the matching constant.
	 *
	 * @var string[]
	 */
	const SECRETS = array(
		'smtp_pass',
		'sendgrid_key',
		'mailgun_key',
		'brevo_key',
		'postmark_token',
		'resend_key',
		'ses_secret_key',
		'mailjet_secret',
		'sparkpost_key',
		'smtp2go_key',
		'elasticemail_key',
		'mailersend_key',
		'zeptomail_token',
		'mandrill_key',
		'webhook_mailgun_key',
		'webhook_resend_secret',
		'webhook_bird_secret',
		'webhook_mandrill_key',
		'captcha_secret',
		// This site's signing key for Mailhouse Central. Never on a form.
		'central_private_key',
		// Its next one, while the centre is being asked to register it.
		'central_private_key_next',
	);

	/**
	 * Loaded settings, or null before the first read.
	 *
	 * @var array|null
	 */
	protected static $settings = null;

	/**
	 * The default value of every setting.
	 *
	 * @return array
	 */
	public static function defaults() {
		$defaults = array(
			// Delivery.
			'mailer'              => 'php',
			'from_email'          => '',
			'from_name'           => '',
			'force_from_email'    => false,
			'force_from_name'     => false,
			'reply_to'            => '',
			'return_path'         => true,
			'fallback_mailer'     => '',

			'smtp_host'           => '',
			'smtp_port'           => 587,
			'smtp_encryption'     => 'tls',
			'smtp_autotls'        => true,
			'smtp_auth'           => true,
			'smtp_user'           => '',
			'smtp_pass'           => '',
			'smtp_timeout'        => 30,

			'sendgrid_key'        => '',
			'mailgun_key'         => '',
			'mailgun_domain'      => '',
			'mailgun_region'      => 'us',
			'brevo_key'           => '',
			'postmark_token'      => '',
			'postmark_stream'     => 'outbound',
			'resend_key'          => '',
			'ses_access_key'      => '',
			'ses_secret_key'      => '',
			'ses_region'          => 'us-east-1',
			'ses_config_set'      => '',
			'mailjet_key'         => '',
			'mailjet_secret'      => '',
			'sparkpost_key'       => '',
			'sparkpost_region'    => 'us',
			'smtp2go_key'         => '',
			'elasticemail_key'    => '',
			'mailersend_key'      => '',
			'zeptomail_token'     => '',
			'zeptomail_region'    => 'com',
			'mandrill_key'        => '',
			'smtp_preset'         => '',

			// Log.
			'log_enabled'         => true,
			'log_save_content'    => false,
			'log_retention_days'  => 30,
			'alerts_enabled'      => false,
			'alerts_email'        => '',

			// Bounce and complaint callbacks.
			'webhook_mailgun_key'   => '',
			'webhook_resend_secret' => '',
			'webhook_sendgrid_key'  => '',
			'webhook_ses_topic'     => '',
			'webhook_bird_secret'   => '',
			'webhook_mandrill_key'  => '',
			'webhook_mailchannels_handle' => '',
			'soft_bounce_limit'     => 3,

			// List and opt-in.
			'double_optin'        => true,
			'welcome_enabled'     => true,
			'confirm_destination' => 'home',
			'default_tags'        => array(),
			'subscribe_comment'   => false,
			'subscribe_register'  => false,
			'comment_label'       => '',
			'trust_proxy'         => false,
			'rate_limit'          => 10,
			'captcha_provider'    => '',
			'captcha_site_key'    => '',
			'captcha_secret'      => '',

			// Forms.
			'form_title'          => '',
			'form_description'    => '',
			'form_button'         => '',
			'form_name_fields'    => 'none',
			'form_consent'        => true,
			'form_consent_text'   => '',
			'form_success'        => '',
			'form_styles'         => true,

			// Campaigns.
			'campaign_from_name'  => '',
			'campaign_from_email' => '',
			'campaign_reply_to'   => '',
			// The sending speed: batch_size emails per batch_unit. A site saved
			// before there was a unit has none stored and gets 'minute', which is
			// what its number always meant.
			'batch_size'          => 20,
			'batch_unit'          => 'minute',
			'campaign_mailer'     => '',
			'template_logo'       => '',
			'template_logo_width' => 180,
			'template_header_bg'  => '#ffffff',
			'template_bg'         => '#f3f4f6',
			'template_card_bg'    => '#ffffff',
			'template_ink'        => '#1f2937',
			'template_accent'     => '#2b6cb0',
			'template_button'     => '#2b6cb0',
			'template_footer'     => '',
			'company_address'     => '',
			'template_wrap_all'   => true,
			'social_facebook'     => '',
			'social_x'            => '',
			'social_instagram'    => '',
			'social_linkedin'     => '',
			'social_youtube'      => '',
			'social_tiktok'       => '',
			'track_opens'         => false,
			'track_clicks'        => false,

			// Mailhouse Central. Whether this site is connected is kept here,
			// in the option every request already loads, so that a site which
			// is not connected never looks for the connection's own option.
			'central_connected'   => false,
			'central_private_key' => '',
			'central_private_key_next' => '',

			// Housekeeping.
			'delete_data'         => false,
		);

		/**
		 * Filter the default settings.
		 *
		 * @param array $defaults Defaults.
		 */
		return apply_filters( 'mailhouse_default_settings', $defaults );
	}

	/**
	 * All settings, defaults filled in.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$settings ) {
			$stored = get_option( self::OPTION, array() );

			if ( ! is_array( $stored ) ) {
				$stored = array();
			}

			self::$settings = array_merge( self::defaults(), $stored );
		}

		return self::$settings;
	}

	/**
	 * Read one setting.
	 *
	 * A secret defined as a constant wins over the stored value, so a site can
	 * keep credentials in wp-config.php and out of the database.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback when the key is unknown.
	 * @return mixed
	 */
	public static function get( $key, $default = null ) {
		$constant = self::constant_for( $key );

		if ( $constant && defined( $constant ) ) {
			return constant( $constant );
		}

		$settings = self::all();

		if ( ! array_key_exists( $key, $settings ) ) {
			return $default;
		}

		$value = $settings[ $key ];

		if ( in_array( $key, self::SECRETS, true ) ) {
			$value = Mailhouse_Crypto::decrypt( $value );
		}

		/**
		 * Filter a single setting on read.
		 *
		 * @param mixed  $value Value.
		 * @param string $key   Setting key.
		 */
		return apply_filters( 'mailhouse_option', $value, $key );
	}

	/**
	 * The SMTP settings that say where the password is sent.
	 *
	 * Change any of them and the saved password would go to a server, or
	 * over a connection, it was never typed in for. `smtp_auth` is not among
	 * them: turning authentication on sends the password to the same server.
	 *
	 * @var string[]
	 */
	const SMTP_SERVER = array( 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_autotls', 'smtp_user' );

	/**
	 * The SMTP server settings these values would change.
	 *
	 * @param array $values Key/value pairs about to be written.
	 * @return string[] Keys whose effective value differs from what is saved.
	 */
	public static function smtp_server_changes( array $values ) {
		$current = self::all();
		$changed = array();

		foreach ( self::SMTP_SERVER as $key ) {
			if ( ! array_key_exists( $key, $values ) ) {
				continue;
			}

			$before = isset( $current[ $key ] ) ? $current[ $key ] : null;

			if ( self::normalise_smtp( $key, $before ) !== self::normalise_smtp( $key, $values[ $key ] ) ) {
				$changed[] = $key;
			}
		}

		return $changed;
	}

	/**
	 * One SMTP setting, in the form it is compared in.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Value.
	 * @return mixed
	 */
	protected static function normalise_smtp( $key, $value ) {
		switch ( $key ) {
			case 'smtp_host':
				return strtolower( trim( (string) $value ) );

			case 'smtp_port':
				return (int) $value;

			case 'smtp_autotls':
				return (bool) $value;

			default:
				return trim( (string) $value );
		}
	}

	/**
	 * Write settings, merged over what is already stored.
	 *
	 * A saved SMTP password never follows the server it belongs to being
	 * changed: a write that changes the host, port, encryption, TLS upgrade
	 * or username without supplying a password clears the saved one. The
	 * settings screen asks for it again before it gets that far (see
	 * Mailhouse_Admin_Settings::save()); this is the rule for every other
	 * way in -- an import, another plugin, a future screen -- so that an
	 * admin session in the wrong hands cannot point the transport at its own
	 * server and collect the password at the next send.
	 *
	 * @param array $values Key/value pairs.
	 * @return void
	 */
	public static function set( array $values ) {
		if ( ! array_key_exists( 'smtp_pass', $values ) && self::smtp_server_changes( $values ) ) {
			$values['smtp_pass'] = '';
		}

		$settings = self::all();

		foreach ( $values as $key => $value ) {
			if ( in_array( $key, self::SECRETS, true ) ) {
				$value = Mailhouse_Crypto::encrypt( $value );
			}

			$settings[ $key ] = $value;
		}

		self::$settings = $settings;

		update_option( self::OPTION, $settings, true );
	}

	/**
	 * Forget the in-memory copy, so the next read hits the database.
	 *
	 * @return void
	 */
	public static function flush() {
		self::$settings = null;
	}

	/**
	 * Take every configured credential out of a piece of text.
	 *
	 * Error text arrives from outside -- a provider's JSON, an SMTP server's
	 * reply, a cURL message -- and Mailhouse stores and forwards it: to the
	 * email log, the failure alert, the test-send answer, the debug log, the
	 * send record Mailhouse Central is told about. None of the transports
	 * here put a key in a URL or expect one echoed back, but what a provider
	 * says is not under this plugin's control, so whatever is about to be
	 * kept is checked against the secrets themselves, as typed and in the
	 * encodings they travel in: URL-encoded, base64 (an SMTP AUTH LOGIN
	 * line), and the base64 pairs of HTTP Basic auth and SMTP AUTH PLAIN.
	 *
	 * Values shorter than four characters are left alone: replacing every
	 * "abc" in a message would garble it, and a secret that short is not
	 * protecting much.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function scrub( $text ) {
		$text = (string) $text;

		if ( '' === $text ) {
			return $text;
		}

		$forms = array();

		foreach ( self::SECRETS as $key ) {
			$secret = (string) self::get( $key, '' );

			if ( strlen( $secret ) < 4 ) {
				continue;
			}

			$forms[] = $secret;
			$forms[] = rawurlencode( $secret );
			$forms[] = urlencode( $secret );
			$forms[] = base64_encode( $secret ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			$forms[] = substr( (string) wp_json_encode( $secret ), 1, -1 );
		}

		if ( ! $forms ) {
			return $text;
		}

		// The pairs as they go over the wire, where the secret alone is not
		// a substring of the encoding.
		$user = (string) self::get( 'smtp_user', '' );
		$pass = (string) self::get( 'smtp_pass', '' );

		if ( '' !== $pass ) {
			$forms[] = base64_encode( "\0" . $user . "\0" . $pass ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			$forms[] = base64_encode( $user . ':' . $pass ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		$mailgun = (string) self::get( 'mailgun_key', '' );

		if ( '' !== $mailgun ) {
			$forms[] = base64_encode( 'api:' . $mailgun ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		$mailjet = (string) self::get( 'mailjet_secret', '' );

		if ( '' !== $mailjet ) {
			$forms[] = base64_encode( (string) self::get( 'mailjet_key', '' ) . ':' . $mailjet ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		$forms = array_unique( array_filter( $forms, 'strlen' ) );

		// Longest first, so a secret is not half-replaced by a shorter one
		// it happens to contain.
		usort(
			$forms,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);

		return str_replace( $forms, '[secret]', $text );
	}

	/**
	 * The wp-config.php constant that can override a setting.
	 *
	 * @param string $key Setting key.
	 * @return string Constant name, or an empty string when the key has none.
	 */
	public static function constant_for( $key ) {
		if ( ! in_array( $key, self::SECRETS, true ) ) {
			return '';
		}

		return 'MAILHOUSE_' . strtoupper( $key );
	}

	/**
	 * Whether a secret is currently supplied by a constant.
	 *
	 * @param string $key Setting key.
	 * @return bool
	 */
	public static function is_constant( $key ) {
		$constant = self::constant_for( $key );

		return $constant && defined( $constant );
	}

	/**
	 * Whether a secret has a value at all.
	 *
	 * @param string $key Setting key.
	 * @return bool
	 */
	public static function has_secret( $key ) {
		return '' !== (string) self::get( $key, '' );
	}
}
