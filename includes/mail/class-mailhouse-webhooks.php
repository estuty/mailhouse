<?php
/**
 * Bounce and complaint webhooks.
 *
 * Sending to an address that no longer exists is the single fastest way to
 * ruin a domain's reputation, and the provider is the only party that knows it
 * happened -- the bounce arrives at them, hours or days after the send. So they
 * have to be able to tell us, and we have to act on it without anybody
 * reading a mailbox.
 *
 * What arrives here is untrusted input from the public internet. Two things
 * guard it: a secret in the URL, which every provider can carry, and a
 * signature over the body, which only some can. Where a signature is
 * available, configure it -- without one, anybody who learns the URL can mark
 * your subscribers as bounced, which is a quiet way of cutting people off the
 * list.
 *
 * Deliberately a query-string endpoint rather than a pretty URL: it needs no
 * rewrite rules, so it cannot break on a site with plain permalinks or one
 * whose rules were never flushed.
 *
 * @package Mailhouse
 */

defined( 'ABSPATH' ) || exit;

/**
 * Receives provider event callbacks and acts on them.
 */
class Mailhouse_Webhooks {

	/**
	 * Option holding the URL secret.
	 */
	const KEY_OPTION = 'mailhouse_webhook_key';

	/**
	 * Option recording callbacks turned away for want of a signing key.
	 */
	const REFUSED_OPTION = 'mailhouse_webhook_refused';

	/**
	 * Providers that sign their callbacks, and the setting holding the key
	 * that checks them.
	 *
	 * Since 1.7.1 a callback from one of these is refused unless that key is
	 * set. Before, an unset key meant the signature went unchecked, and
	 * anybody who learned the URL -- from an access log, a proxy, a
	 * screenshot of the settings -- could mark the list as bounced.
	 */
	const SIGNED = array(
		'mailgun'  => 'webhook_mailgun_key',
		'resend'   => 'webhook_resend_secret',
		'sendgrid' => 'webhook_sendgrid_key',
		'bird'     => 'webhook_bird_secret',
		'mandrill' => 'webhook_mandrill_key',
		// Amazon SNS signs with Amazon's own certificate, which needs nothing
		// from the site to check. What it does need is to know which topic
		// is this site's: any AWS account can create a topic, subscribe this
		// URL to it and publish whatever it likes, signed by SNS all the same.
		'ses'      => 'webhook_ses_topic',
	);

	/**
	 * Providers that sign with a key of their own, published by them, so
	 * there is nothing for the site to set: every callback is checked.
	 */
	const SIGNED_BY_PROVIDER = array( 'mailchannels' );

	/**
	 * Option caching MailChannels' public signing keys, by key id.
	 */
	const MAILCHANNELS_KEYS_OPTION = 'mailhouse_mailchannels_keys';

	/**
	 * SMTP servers that belong to a provider who can report back, by
	 * provider id.
	 *
	 * A site sending through one of these by SMTP still gets bounces from
	 * that provider, and needs its endpoint. Only the providers added in
	 * 1.13.0: the older five have always been offered for their API
	 * transports alone, and a site relaying through their SMTP servers is
	 * left as it was.
	 */
	const SMTP_HOSTS = array(
		'ses'          => '/^email-smtp(-fips)?\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/',
		'bird'         => '/^([a-z0-9-]+\.)?smtp\.bird\.com$/',
		'sparkpost'    => '/^smtp(\.eu)?\.sparkpostmail\.com$/',
		'mailchannels' => '/^smtp\.mailchannels\.net$/',
		'mailjet'      => '/^in(-v3)?\.mailjet\.com$/',
		'mandrill'     => '/^smtp\.mandrillapp\.com$/',
	);

	/**
	 * The provider whose servers a site's SMTP host belongs to.
	 *
	 * @param string $host SMTP host.
	 * @return string Provider id, or '' when the host is nobody's in particular.
	 */
	public static function smtp_reporter( $host ) {
		$host = strtolower( trim( (string) $host, " \t\n\r." ) );

		if ( '' === $host ) {
			return '';
		}

		foreach ( self::SMTP_HOSTS as $id => $pattern ) {
			if ( preg_match( $pattern, $host ) ) {
				return $id;
			}
		}

		return '';
	}

	/**
	 * The provider that reports on mail sent through a transport.
	 *
	 * The transport's own id when that provider can report; for SMTP, the
	 * provider whose server it is, where that is known.
	 *
	 * @param string $transport Transport id (a `mailer` setting).
	 * @return string Provider id, or ''.
	 */
	public static function reporter_for( $transport ) {
		$transport = (string) $transport;

		if ( array_key_exists( $transport, self::providers() ) ) {
			return $transport;
		}

		if ( 'smtp' === $transport ) {
			return self::smtp_reporter( (string) mailhouse_option( 'smtp_host', '' ) );
		}

		return '';
	}

	/**
	 * Whether a provider's reports cover mail sent to it by SMTP, as its
	 * own documentation says.
	 *
	 * @param string $provider Provider id.
	 * @return string yes, no, or unknown (the provider does not say).
	 */
	public static function smtp_coverage( $provider ) {
		$coverage = array(
			'ses'          => 'yes',
			'bird'         => 'yes',
			'sparkpost'    => 'yes',
			// "Messages sent via SMTP do not produce webhooks."
			'mailchannels' => 'no',
			'mailjet'      => 'unknown',
			'mandrill'     => 'unknown',
		);

		return isset( $coverage[ $provider ] ) ? $coverage[ $provider ] : 'unknown';
	}

	/**
	 * A word for a site that sends through a provider by SMTP, about what
	 * it can expect to hear. Empty when it is nothing out of the ordinary.
	 *
	 * @param string $provider Provider id.
	 * @return string
	 */
	public static function smtp_note( $provider ) {
		$labels = self::providers();
		$label  = isset( $labels[ $provider ] ) ? $labels[ $provider ] : $provider;

		switch ( $provider ) {
			case 'mailchannels':
				return __( 'MailChannels does not report on mail sent by SMTP: its webhooks cover only mail sent through its Email API. While this site sends to MailChannels by SMTP, nothing will arrive here, and bounces show only as failures in the log.', 'mailhouse' );

			case 'ses':
				return __( 'For mail sent by SMTP, set up the bounce, complaint and delivery notifications on the verified identity (or give the identity a default configuration set): Mailhouse sends no configuration set header over SMTP.', 'mailhouse' );

			case 'mailjet':
			case 'mandrill':
				return sprintf(
					/* translators: %s: provider name. */
					__( '%s does not say in its documentation whether its event webhooks cover mail sent by SMTP. Send yourself a test and check it shows in the log.', 'mailhouse' ),
					$label
				);
		}

		return '';
	}

	/**
	 * What a provider needs set before its reports are accepted, in a word.
	 *
	 * @param string $provider Provider id.
	 * @return string
	 */
	public static function key_noun( $provider ) {
		return 'ses' === $provider ? __( 'topic ARN', 'mailhouse' ) : __( 'signing key', 'mailhouse' );
	}

	/**
	 * Whether a provider's callbacks can be accepted on this site yet.
	 *
	 * @param string $provider Provider id.
	 * @return bool False for a signing provider whose key is not set.
	 */
	public static function has_signing_key( $provider ) {
		if ( ! isset( self::SIGNED[ $provider ] ) ) {
			return true;
		}

		return '' !== trim( (string) mailhouse_option( self::SIGNED[ $provider ], '' ) );
	}

	/**
	 * Signing providers whose callbacks this site turns away, or will.
	 *
	 * A provider is listed when its key is missing and it is either in use
	 * for sending, or has called in the last thirty days and been refused --
	 * which also covers a site that switched transport and left the old
	 * provider's webhook configured.
	 *
	 * @return array<string,array{label:string,refused_at:int,noun:string}> By provider id.
	 */
	public static function missing_signing_keys() {
		$labels  = self::providers();
		$active  = self::active_providers();
		$refused = get_option( self::REFUSED_OPTION, array() );
		$refused = is_array( $refused ) ? $refused : array();
		$missing = array();

		foreach ( array_keys( self::SIGNED ) as $id ) {
			if ( self::has_signing_key( $id ) ) {
				continue;
			}

			$last = isset( $refused[ $id ] ) ? (int) $refused[ $id ] : 0;

			if ( ! isset( $active[ $id ] ) && $last < time() - 30 * DAY_IN_SECONDS ) {
				continue;
			}

			$missing[ $id ] = array(
				'label'      => $labels[ $id ],
				'refused_at' => $last,
				'noun'       => self::key_noun( $id ),
			);
		}

		return $missing;
	}

	/**
	 * Note a callback refused for want of a signing key, and say so.
	 *
	 * Written at most once a minute per provider, so a provider retrying a
	 * large batch does not turn into a stream of option writes. With failure
	 * alerts on, the alert address hears about it once a day: bounce
	 * handling that has stopped is exactly the kind of failure nobody
	 * notices otherwise.
	 *
	 * @param string $provider Provider id.
	 * @return void
	 */
	protected static function note_refused( $provider ) {
		$refused = get_option( self::REFUSED_OPTION, array() );
		$refused = is_array( $refused ) ? $refused : array();
		$last    = isset( $refused[ $provider ] ) ? (int) $refused[ $provider ] : 0;

		if ( $last > time() - MINUTE_IN_SECONDS ) {
			return;
		}

		$refused[ $provider ] = time();
		update_option( self::REFUSED_OPTION, $refused, false );

		if ( ! mailhouse_option( 'alerts_enabled' ) || get_transient( 'mailhouse_webhook_alert_' . $provider ) ) {
			return;
		}

		$to = mailhouse_clean_email( mailhouse_option( 'alerts_email' ) );

		if ( ! $to ) {
			return;
		}

		set_transient( 'mailhouse_webhook_alert_' . $provider, 1, DAY_IN_SECONDS );

		$labels = self::providers();

		wp_mail(
			$to,
			sprintf(
				/* translators: %s: site name. */
				__( '[%s] Bounce reports are being turned away', 'mailhouse' ),
				get_bloginfo( 'name' )
			),
			'ses' === $provider
				? sprintf(
					/* translators: 1: provider name, 2: settings URL. */
					__( "%1\$s sent a bounce or complaint report, and it was refused because this site has not been told which Amazon SNS topic is its own. Until it is, bounced and complaining addresses stay on the list.\n\nEnter the topic's ARN in Mailhouse, under Log & alerts:\n%2\$s\n\nThis alert is sent at most once a day.", 'mailhouse' ),
					$labels[ $provider ],
					mailhouse_admin_url( 'settings', array( 'tab' => 'log' ) )
				)
				: sprintf(
					/* translators: 1: provider name, 2: settings URL. */
					__( "%1\$s sent a bounce or complaint report, and it was refused because this site has no signing key for %1\$s. Until one is set, bounced and complaining addresses stay on the list.\n\nCopy the signing key from %1\$s's webhook settings into Mailhouse, under Log & alerts:\n%2\$s\n\nThis alert is sent at most once a day.", 'mailhouse' ),
					$labels[ $provider ],
					mailhouse_admin_url( 'settings', array( 'tab' => 'log' ) )
				)
		);
	}

	/**
	 * Providers that can report events.
	 *
	 * @return array<string,string>
	 */
	public static function providers() {
		return array(
			'sendgrid' => 'SendGrid',
			'mailgun'  => 'Mailgun',
			'brevo'    => __( 'Brevo (formerly Sendinblue)', 'mailhouse' ),
			'postmark' => 'Postmark',
			'resend'   => 'Resend',
			// Since 1.13.0.
			'ses'          => 'Amazon SES',
			'bird'         => 'Bird',
			'sparkpost'    => __( 'SparkPost (before Bird)', 'mailhouse' ),
			'mailchannels' => 'MailChannels',
			'mailjet'      => 'Mailjet',
			'mandrill'     => __( 'Mailchimp Transactional (Mandrill)', 'mailhouse' ),
		);
	}

	/**
	 * The providers actually in use, across both mail streams.
	 *
	 * Site mail and campaigns can go out through different transports, and a
	 * bounce reported to one provider says nothing about the other. Both
	 * endpoints therefore need configuring -- and the newsletter stream is the
	 * one bounces matter most on.
	 *
	 * @return array<string,string> Provider id to label, in use and able to report.
	 */
	public static function active_providers() {
		$providers = self::providers();

		$ids = array( (string) mailhouse_option( 'mailer', 'php' ) );

		// Empty, and absent entirely, on a site that sends everything through
		// one transport.
		$campaign = (string) mailhouse_option( 'campaign_mailer', '' );

		if ( '' !== $campaign ) {
			$ids[] = $campaign;
		}

		$active = array();

		foreach ( array_unique( $ids ) as $transport ) {
			// SMTP to a provider's own server counts as that provider.
			$id = self::reporter_for( $transport );

			if ( '' !== $id && isset( $providers[ $id ] ) ) {
				$active[ $id ] = $providers[ $id ];
			}
		}

		return $active;
	}

	/**
	 * Register the hooks.
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'handle' ), 1 );
	}

	/**
	 * The URL secret, created on first use.
	 *
	 * Generated lazily rather than at activation so a site upgrading from a
	 * version without webhooks gets one without needing a schema bump.
	 *
	 * @return string
	 */
	public static function key() {
		$key = get_option( self::KEY_OPTION );

		if ( ! $key ) {
			$key = mailhouse_token( 16 );
			update_option( self::KEY_OPTION, $key, false );
		}

		return $key;
	}

	/**
	 * Replace the secret, invalidating every URL already configured.
	 *
	 * @return string The new secret.
	 */
	public static function rotate_key() {
		$key = mailhouse_token( 16 );

		update_option( self::KEY_OPTION, $key, false );

		return $key;
	}

	/**
	 * The endpoint to paste into a provider's dashboard.
	 *
	 * @param string $provider Provider id.
	 * @return string
	 */
	public static function url( $provider ) {
		return add_query_arg(
			array(
				'mailhouse_webhook' => $provider,
				'k'                 => self::key(),
			),
			home_url( '/' )
		);
	}

	/**
	 * Answer an incoming callback.
	 *
	 * @return void
	 */
	public function handle() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a provider callback authenticated by secret and signature, not a form.
		if ( empty( $_GET['mailhouse_webhook'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$provider = sanitize_key( wp_unslash( $_GET['mailhouse_webhook'] ) );

		if ( ! array_key_exists( $provider, self::providers() ) ) {
			$this->respond( 404, 'unknown provider' );
		}

		// The secret may travel in the query string or in a header. A header
		// keeps it out of access logs, which is worth having where the
		// provider allows one.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$supplied = isset( $_GET['k'] ) ? sanitize_text_field( wp_unslash( $_GET['k'] ) ) : '';

		if ( '' === $supplied && isset( $_SERVER['HTTP_X_MAILHOUSE_KEY'] ) ) {
			$supplied = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_MAILHOUSE_KEY'] ) );
		}

		if ( ! self::authenticates( $supplied ) ) {
			$this->respond( 403, 'bad key' );
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		// A GET with the right secret is how somebody checks the URL works
		// before saving it in a dashboard.
		if ( 'POST' !== $method ) {
			$this->respond( 200, 'mailhouse webhook ready' );
		}

		$body = (string) file_get_contents( 'php://input' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		// A body far larger than any provider sends is not a batch of events.
		if ( strlen( $body ) > 2 * MB_IN_BYTES ) {
			$this->respond( 413, 'body too large' );
		}

		$result = self::process( $provider, $body );

		if ( is_wp_error( $result ) ) {
			$this->respond( in_array( $result->get_error_code(), array( 'mailhouse_signature', 'mailhouse_unsigned' ), true ) ? 403 : 400, $result->get_error_message() );
		}

		// 200 whatever we made of it. A provider that gets an error retries,
		// and retrying will not make an event we do not recognise
		// recognisable -- it only risks the endpoint being switched off for
		// failing too often.
		$this->respond(
			200,
			isset( $result['said'] ) ? $result['said'] : sprintf( 'received %d, applied %d', $result['received'], $result['applied'] )
		);
	}

	/**
	 * Whether a supplied secret matches.
	 *
	 * @param string $supplied Secret from the request.
	 * @return bool
	 */
	public static function authenticates( $supplied ) {
		return '' !== (string) $supplied && hash_equals( self::key(), (string) $supplied );
	}

	/**
	 * Verify, parse and act on a callback body.
	 *
	 * Separate from the request plumbing so it can be driven directly -- by a
	 * test, or by anything else that already has the payload in hand.
	 *
	 * @param string $provider Provider id.
	 * @param string $body     Raw JSON body.
	 * @return array{received:int,applied:int}|WP_Error
	 */
	public static function process( $provider, $body ) {
		if ( ! self::has_signing_key( $provider ) ) {
			self::note_refused( $provider );

			return new WP_Error( 'mailhouse_unsigned', 'signing key not set on this site; see Mailhouse > Settings > Log & alerts' );
		}

		if ( ! self::verify( $provider, $body ) ) {
			return new WP_Error( 'mailhouse_signature', 'signature rejected' );
		}

		$payload = self::decode( $provider, $body );

		if ( ! is_array( $payload ) ) {
			return new WP_Error( 'mailhouse_json', 'body is not JSON' );
		}

		// Amazon SNS asks, once, whether this endpoint wants a topic's
		// messages, and says when it has stopped sending them. Neither is
		// an event. By here the message is signed by SNS and its topic is
		// one this site was told is its own.
		if ( 'ses' === $provider ) {
			$type = isset( $payload['Type'] ) ? (string) $payload['Type'] : '';

			if ( 'SubscriptionConfirmation' === $type ) {
				$confirmed = self::confirm_sns_subscription( $payload );

				if ( is_wp_error( $confirmed ) ) {
					return $confirmed;
				}

				return array(
					'received' => 0,
					'applied'  => 0,
					'said'     => 'subscription confirmed',
				);
			}

			if ( 'Notification' !== $type ) {
				return array(
					'received' => 0,
					'applied'  => 0,
					'said'     => 'noted',
				);
			}
		}

		$events  = self::events( $provider, $payload );
		$applied = 0;

		/**
		 * Fires when a provider has called with something this site could
		 * read: its secret matched, its signature (where one is set) was
		 * good, and its body was JSON. Before any of its events is acted on.
		 *
		 * @param string $provider Provider id.
		 * @param array  $events   Normalised events, possibly none.
		 */
		do_action( 'mailhouse_webhook_received', $provider, $events );

		foreach ( $events as $event ) {
			if ( self::apply( $event ) ) {
				$applied++;
			}
		}

		return array(
			'received' => count( $events ),
			'applied'  => $applied,
		);
	}

	/**
	 * A callback body, as an array.
	 *
	 * JSON for everyone but Mailchimp Transactional, which posts a form
	 * whose one field, `mandrill_events`, holds the JSON.
	 *
	 * @param string $provider Provider id.
	 * @param string $body     Raw body.
	 * @return array|null
	 */
	protected static function decode( $provider, $body ) {
		if ( 'mandrill' === $provider ) {
			$fields = self::form_fields( $body );

			if ( ! isset( $fields['mandrill_events'] ) ) {
				return null;
			}

			$events = json_decode( $fields['mandrill_events'], true );

			return is_array( $events ) ? $events : null;
		}

		$payload = json_decode( $body, true );

		return is_array( $payload ) ? $payload : null;
	}

	/**
	 * The fields of a form-encoded body, as given.
	 *
	 * @param string $body Raw body.
	 * @return array<string,string> Only scalar fields; a field given as a
	 *                              list is no field Mandrill sends.
	 */
	protected static function form_fields( $body ) {
		$fields = array();

		parse_str( (string) $body, $fields );

		return array_filter( $fields, 'is_string' );
	}

	/**
	 * Check the signature, for the providers that offer one.
	 *
	 * Mailgun, Resend, SendGrid, Bird, Mailchimp Transactional and Amazon
	 * SES must sign (see SIGNED), and MailChannels always does. Brevo,
	 * Postmark, Mailjet and SparkPost cannot, and pass here: the URL secret
	 * has already been verified by then, and refusing their events would
	 * mean no bounce handling at all.
	 *
	 * @param string $provider Provider id.
	 * @param string $body     Raw request body.
	 * @return bool
	 */
	protected static function verify( $provider, $body ) {
		switch ( $provider ) {
			case 'mailgun':
				return self::verify_mailgun( $body );

			case 'resend':
				return self::verify_svix( $body );

			case 'sendgrid':
				return self::verify_sendgrid( $body );

			case 'bird':
				return self::verify_standard_webhook( $body, (string) mailhouse_option( 'webhook_bird_secret', '' ), 'HTTP_WEBHOOK_' );

			case 'mandrill':
				return self::verify_mandrill( $body );

			case 'ses':
				return self::verify_sns( $body );

			case 'mailchannels':
				return self::verify_mailchannels( $body );
		}

		return true;
	}

	/**
	 * Mailgun signs a timestamp and token with the webhook signing key.
	 *
	 * @param string $body Raw body.
	 * @return bool
	 */
	protected static function verify_mailgun( $body ) {
		$secret = (string) mailhouse_option( 'webhook_mailgun_key', '' );

		if ( '' === $secret ) {
			return false; // Unreachable through process(), which refuses first; never an open door.
		}

		$payload   = json_decode( $body, true );
		$signature = isset( $payload['signature'] ) && is_array( $payload['signature'] ) ? $payload['signature'] : array();

		foreach ( array( 'timestamp', 'token', 'signature' ) as $field ) {
			if ( empty( $signature[ $field ] ) || ! is_scalar( $signature[ $field ] ) ) {
				return false;
			}
		}

		if ( ! self::timestamp_is_recent( (int) $signature['timestamp'] ) ) {
			return false;
		}

		$expected = hash_hmac( 'sha256', $signature['timestamp'] . $signature['token'], $secret );

		return hash_equals( $expected, (string) $signature['signature'] );
	}

	/**
	 * Resend signs with Svix: id, timestamp and body, keyed by a whsec secret.
	 *
	 * @param string $body Raw body.
	 * @return bool
	 */
	protected static function verify_svix( $body ) {
		return self::verify_standard_webhook( $body, (string) mailhouse_option( 'webhook_resend_secret', '' ), 'HTTP_SVIX_' );
	}

	/**
	 * Standard Webhooks: what Svix does, and Bird does under its own header
	 * names (`webhook-id`, `webhook-timestamp`, `webhook-signature`).
	 *
	 * @param string $body   Raw body.
	 * @param string $secret The whsec_ secret.
	 * @param string $prefix Where the headers sit in $_SERVER.
	 * @return bool
	 */
	protected static function verify_standard_webhook( $body, $secret, $prefix ) {
		if ( '' === $secret ) {
			return false; // As above.
		}

		$id        = isset( $_SERVER[ $prefix . 'ID' ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $prefix . 'ID' ] ) ) : '';
		$timestamp = isset( $_SERVER[ $prefix . 'TIMESTAMP' ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $prefix . 'TIMESTAMP' ] ) ) : '';
		$header    = isset( $_SERVER[ $prefix . 'SIGNATURE' ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $prefix . 'SIGNATURE' ] ) ) : '';

		if ( '' === $id || '' === $timestamp || '' === $header ) {
			return false;
		}

		if ( ! self::timestamp_is_recent( (int) $timestamp ) ) {
			return false;
		}

		// The secret is base64 behind a whsec_ prefix.
		$raw = base64_decode( preg_replace( '/^whsec_/', '', trim( $secret ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( false === $raw || '' === $raw ) {
			return false;
		}

		$expected = base64_encode( hash_hmac( 'sha256', $id . '.' . $timestamp . '.' . $body, $raw, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		// The header carries one or more space-separated version,signature
		// pairs, because a secret being rotated means two are valid at once.
		foreach ( explode( ' ', $header ) as $candidate ) {
			$parts = explode( ',', $candidate, 2 );

			if ( 2 === count( $parts ) && 'v1' === $parts[0] && hash_equals( $expected, $parts[1] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * SendGrid signs with ECDSA over the timestamp and body.
	 *
	 * @param string $body Raw body.
	 * @return bool
	 */
	protected static function verify_sendgrid( $body ) {
		$public_key = (string) mailhouse_option( 'webhook_sendgrid_key', '' );

		if ( '' === $public_key ) {
			return false; // As above.
		}

		if ( ! function_exists( 'openssl_verify' ) ) {
			// Configured but uncheckable. Refusing is the safe answer, and the
			// settings screen says so.
			return false;
		}

		$signature = isset( $_SERVER['HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_SIGNATURE'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_SIGNATURE'] ) )
			: '';

		$timestamp = isset( $_SERVER['HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_TIMESTAMP'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_TIMESTAMP'] ) )
			: '';

		if ( '' === $signature || '' === $timestamp ) {
			return false;
		}

		if ( ! self::timestamp_is_recent( (int) $timestamp ) ) {
			return false;
		}

		$decoded = base64_decode( $signature, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( false === $decoded ) {
			return false;
		}

		$pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( $public_key, 64, "\n" ) . "-----END PUBLIC KEY-----\n";

		return 1 === openssl_verify( $timestamp . $body, $decoded, $pem, OPENSSL_ALGO_SHA256 );
	}

	/**
	 * Mailchimp Transactional signs the URL it posts to, as it was entered
	 * there, followed by each form field's name and value in name order,
	 * with HMAC-SHA1 and the webhook's own key.
	 *
	 * Mandrill has no timestamp to sign, so a captured batch could be posted
	 * again. It would only repeat what was true, and every action below
	 * stops when there is nothing left to change.
	 *
	 * @param string $body Raw body.
	 * @return bool
	 */
	protected static function verify_mandrill( $body ) {
		$key = trim( (string) mailhouse_option( 'webhook_mandrill_key', '' ) );

		if ( '' === $key ) {
			return false; // As above.
		}

		$supplied = isset( $_SERVER['HTTP_X_MANDRILL_SIGNATURE'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_MANDRILL_SIGNATURE'] ) ) ) : '';

		if ( '' === $supplied ) {
			return false;
		}

		$fields = self::form_fields( $body );

		ksort( $fields, SORT_STRING );

		$signed_fields = '';

		foreach ( $fields as $name => $value ) {
			$signed_fields .= $name . $value;
		}

		foreach ( self::mandrill_urls() as $url ) {
			if ( hash_equals( base64_encode( hash_hmac( 'sha1', $url . $signed_fields, $key, true ) ), $supplied ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				return true;
			}
		}

		// Adding a webhook whose URL does not answer a HEAD request makes
		// Mandrill post an empty batch instead, signed with the key
		// "test-webhook" for want of the real one. Saying yes to that says
		// nothing about anybody.
		if ( isset( $fields['mandrill_events'] ) && array() === json_decode( $fields['mandrill_events'], true ) ) {
			foreach ( self::mandrill_urls() as $url ) {
				if ( hash_equals( base64_encode( hash_hmac( 'sha1', $url . $signed_fields, 'test-webhook', true ) ), $supplied ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The URLs a Mandrill signature may have been made over.
	 *
	 * It signs the URL exactly as it was typed into Mandrill, which ought
	 * to be the one the settings show, but a proxy in front of the site can
	 * change the scheme the site sees, and an administrator may have typed
	 * it out by hand.
	 *
	 * @return string[]
	 */
	protected static function mandrill_urls() {
		$urls = array( self::url( 'mandrill' ) );

		if ( isset( $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI'] ) ) {
			$host = sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) );
			// Signed as given, so used as given: compared, never output or stored.
			$path = (string) wp_unslash( $_SERVER['REQUEST_URI'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

			if ( '' !== $host && 0 === strpos( $path, '/' ) ) {
				$urls[] = 'https://' . $host . $path;
				$urls[] = 'http://' . $host . $path;
			}
		}

		/**
		 * Filter the URLs a Mailchimp Transactional signature is checked
		 * against.
		 *
		 * @param string[] $urls URLs.
		 */
		return array_values( array_unique( (array) apply_filters( 'mailhouse_webhook_mandrill_urls', $urls ) ) );
	}

	/**
	 * Amazon SNS signs each message with a certificate of its own, and
	 * says where to fetch it.
	 *
	 * Checked, in order: the message's topic is one this site was told is
	 * its own; the certificate is fetched over HTTPS from an SNS host and
	 * nowhere else; the signature over the fields SNS names is good; and the
	 * message is not old.
	 *
	 * @param string $body Raw body.
	 * @return bool
	 */
	protected static function verify_sns( $body ) {
		$payload = json_decode( $body, true );

		if ( ! is_array( $payload ) ) {
			return false;
		}

		foreach ( array( 'Type', 'MessageId', 'TopicArn', 'Message', 'Timestamp', 'SignatureVersion', 'Signature', 'SigningCertURL' ) as $field ) {
			if ( ! isset( $payload[ $field ] ) || ! is_string( $payload[ $field ] ) ) {
				return false;
			}
		}

		if ( ! in_array( $payload['TopicArn'], self::ses_topics(), true ) ) {
			return false;
		}

		// SNS names the topic in a header as well. Where it does, the two agree.
		if ( isset( $_SERVER['HTTP_X_AMZ_SNS_TOPIC_ARN'] ) && sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_AMZ_SNS_TOPIC_ARN'] ) ) !== $payload['TopicArn'] ) {
			return false;
		}

		switch ( $payload['Type'] ) {
			case 'Notification':
				$fields = array( 'Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type' );
				break;

			case 'SubscriptionConfirmation':
			case 'UnsubscribeConfirmation':
				$fields = array( 'Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type' );
				break;

			default:
				return false;
		}

		$algorithms = array(
			'1' => OPENSSL_ALGO_SHA1,
			'2' => OPENSSL_ALGO_SHA256,
		);

		if ( ! isset( $algorithms[ $payload['SignatureVersion'] ] ) || ! function_exists( 'openssl_verify' ) ) {
			return false;
		}

		/**
		 * Filter how old an Amazon SNS message may be.
		 *
		 * Longer than other providers are allowed, because SNS retries a
		 * message it could not deliver with the signature it had, for as
		 * long as the topic's delivery policy says.
		 *
		 * @param int $tolerance Seconds.
		 */
		$tolerance = (int) apply_filters( 'mailhouse_webhook_sns_tolerance', DAY_IN_SECONDS );
		$sent      = strtotime( $payload['Timestamp'] );

		if ( ! $sent || abs( time() - $sent ) > $tolerance ) {
			return false;
		}

		$signed = '';

		foreach ( $fields as $field ) {
			// Subject is signed only when the message has one.
			if ( ! isset( $payload[ $field ] ) ) {
				if ( 'Subject' === $field ) {
					continue;
				}

				return false;
			}

			if ( ! is_string( $payload[ $field ] ) ) {
				return false;
			}

			$signed .= $field . "\n" . $payload[ $field ] . "\n";
		}

		$signature = base64_decode( $payload['Signature'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( false === $signature ) {
			return false;
		}

		$certificate = self::sns_certificate( $payload['SigningCertURL'] );

		if ( '' === $certificate ) {
			return false;
		}

		return 1 === openssl_verify( $signed, $signature, $certificate, $algorithms[ $payload['SignatureVersion'] ] );
	}

	/**
	 * The SNS topics this site takes SES reports from.
	 *
	 * @return string[]
	 */
	public static function ses_topics() {
		$topics = preg_split( '/[\s,]+/', (string) mailhouse_option( 'webhook_ses_topic', '' ), -1, PREG_SPLIT_NO_EMPTY );

		return array_values(
			array_filter(
				(array) $topics,
				static function ( $topic ) {
					return (bool) preg_match( '/^arn:aws[a-z-]*:sns:[a-z0-9-]+:\d{12}:[A-Za-z0-9_-]{1,256}$/', $topic );
				}
			)
		);
	}

	/**
	 * Whether a URL is one of Amazon SNS's own, over HTTPS.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	protected static function is_sns_url( $url ) {
		$parts = wp_parse_url( (string) $url );

		return is_array( $parts )
			&& isset( $parts['scheme'], $parts['host'] )
			&& 'https' === strtolower( $parts['scheme'] )
			&& ! isset( $parts['user'], $parts['pass'], $parts['port'] )
			&& (bool) preg_match( '/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/', strtolower( $parts['host'] ) );
	}

	/**
	 * The certificate an SNS message was signed with, fetched once a day.
	 *
	 * Only from an SNS host, over HTTPS, and only a .pem: a message that
	 * points elsewhere chose its own certificate, which proves nothing.
	 *
	 * @param string $url SigningCertURL.
	 * @return string PEM, or '' when it cannot be had.
	 */
	protected static function sns_certificate( $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		if ( ! self::is_sns_url( $url ) || '.pem' !== strtolower( substr( $path, -4 ) ) ) {
			return '';
		}

		$cache = 'mailhouse_sns_cert_' . md5( $url );
		$pem   = get_transient( $cache );

		if ( is_string( $pem ) && '' !== $pem ) {
			return $pem;
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 0,
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return '';
		}

		$pem = (string) wp_remote_retrieve_body( $response );

		if ( ! function_exists( 'openssl_x509_read' ) || ! @openssl_x509_read( $pem ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- not a certificate is an answer, not a warning.
			return '';
		}

		set_transient( $cache, $pem, DAY_IN_SECONDS );

		return $pem;
	}

	/**
	 * Say yes to SNS: this endpoint does want the topic's messages.
	 *
	 * Reached only with a verified message from a topic this site was told
	 * is its own. The address visited must still be SNS's own, asking to
	 * confirm that same topic: the message is believed about what it says,
	 * not about where to send this site's server.
	 *
	 * @param array $payload Decoded SubscriptionConfirmation.
	 * @return true|WP_Error
	 */
	protected static function confirm_sns_subscription( $payload ) {
		$url = isset( $payload['SubscribeURL'] ) && is_string( $payload['SubscribeURL'] ) ? $payload['SubscribeURL'] : '';

		if ( ! self::is_sns_url( $url ) ) {
			return new WP_Error( 'mailhouse_sns_subscribe', 'subscribe URL is not an Amazon SNS address' );
		}

		$query = array();
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		if ( ! isset( $query['Action'], $query['TopicArn'] ) || 'ConfirmSubscription' !== $query['Action'] || $query['TopicArn'] !== $payload['TopicArn'] ) {
			return new WP_Error( 'mailhouse_sns_subscribe', 'subscribe URL does not confirm this topic' );
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 0,
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			// SNS sends the confirmation again; an error says to.
			return new WP_Error( 'mailhouse_sns_subscribe', 'could not confirm the subscription with Amazon SNS' );
		}

		$confirmed                         = get_option( 'mailhouse_ses_subscriptions', array() );
		$confirmed                         = is_array( $confirmed ) ? $confirmed : array();
		$confirmed[ $payload['TopicArn'] ] = time();

		update_option( 'mailhouse_ses_subscriptions', array_intersect_key( $confirmed, array_flip( self::ses_topics() ) ), false );

		return true;
	}

	/**
	 * MailChannels signs with Ed25519, as HTTP Message Signatures (RFC 9421)
	 * over the Content-Digest header, which is itself the body's SHA-256.
	 *
	 * The public key is MailChannels' own and is fetched from them by its
	 * id, so there is nothing for a site to set.
	 *
	 * @param string $body Raw body.
	 * @return bool
	 */
	protected static function verify_mailchannels( $body ) {
		$digest = isset( $_SERVER['HTTP_CONTENT_DIGEST'] ) ? trim( (string) wp_unslash( $_SERVER['HTTP_CONTENT_DIGEST'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- signed byte for byte; compared, never output or stored.
		$input  = isset( $_SERVER['HTTP_SIGNATURE_INPUT'] ) ? trim( (string) wp_unslash( $_SERVER['HTTP_SIGNATURE_INPUT'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- as above.
		$header = isset( $_SERVER['HTTP_SIGNATURE'] ) ? trim( (string) wp_unslash( $_SERVER['HTTP_SIGNATURE'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- as above.

		if ( '' === $digest || '' === $input || '' === $header || ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return false;
		}

		// The digest must be of this body. Without that, a good signature
		// over the header would vouch for any body at all.
		$expected = base64_encode( hash( 'sha256', $body, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		if ( ! preg_match( '/(?:^|,)\s*sha-256=:([A-Za-z0-9+\/=]+):/i', $digest, $match ) || ! hash_equals( $expected, $match[1] ) ) {
			return false;
		}

		// Each signature is label=(components);params, comma-separated
		// when more than one.
		if ( ! preg_match_all( '/([a-z0-9_.*-]+)=(\(([^)]*)\)[^,]*)/i', $input, $inputs, PREG_SET_ORDER ) ) {
			return false;
		}

		foreach ( $inputs as $one ) {
			list( , $label, $params, $components ) = $one;

			// Only the digest is something this endpoint can stand behind.
			if ( '"content-digest"' !== trim( $components ) ) {
				continue;
			}

			if ( ! preg_match( '/;\s*created=(\d+)/', $params, $created ) || ! self::timestamp_is_recent( (int) $created[1] ) ) {
				continue;
			}

			if ( preg_match( '/;\s*alg="?([^";]+)"?/', $params, $alg ) && 'ed25519' !== strtolower( $alg[1] ) ) {
				continue;
			}

			if ( ! preg_match( '/;\s*keyid="?([A-Za-z0-9_.-]{1,64})"?/', $params, $keyid ) ) {
				continue;
			}

			if ( ! preg_match( '/(?:^|,)\s*' . preg_quote( $label, '/' ) . '=:([A-Za-z0-9+\/=]+):/', $header, $signature ) ) {
				continue;
			}

			$signature = base64_decode( $signature[1], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$key       = self::mailchannels_key( $keyid[1] );

			if ( false === $signature || 64 !== strlen( $signature ) || '' === $key ) {
				continue;
			}

			$base = '"content-digest": ' . $digest . "\n" . '"@signature-params": ' . trim( $params );

			try {
				if ( sodium_crypto_sign_verify_detached( $signature, $base, $key ) ) {
					return true;
				}
			} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- a malformed signature is a bad one.
				continue;
			}
		}

		return false;
	}

	/**
	 * MailChannels' public key by its id, as 32 raw bytes.
	 *
	 * Fetched from MailChannels the first time an id is seen and kept, as
	 * they say to: a new id is a new key. An id that could not be fetched is
	 * not asked about again for five minutes, so a stream of made-up ids
	 * cannot turn into a stream of requests.
	 *
	 * @param string $id Key id.
	 * @return string
	 */
	protected static function mailchannels_key( $id ) {
		$keys = get_option( self::MAILCHANNELS_KEYS_OPTION, array() );
		$keys = is_array( $keys ) ? $keys : array();

		if ( isset( $keys[ $id ] ) && is_string( $keys[ $id ] ) ) {
			$raw = base64_decode( $keys[ $id ], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

			return false !== $raw && 32 === strlen( $raw ) ? $raw : '';
		}

		$miss = 'mailhouse_mc_key_miss_' . md5( $id );

		if ( get_transient( $miss ) ) {
			return '';
		}

		$response = wp_safe_remote_get(
			add_query_arg( 'id', rawurlencode( $id ), 'https://api.mailchannels.net/tx/v1/webhook/public-key' ),
			array(
				'timeout'     => 10,
				'redirection' => 0,
			)
		);

		$data = is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response )
			? null
			: json_decode( (string) wp_remote_retrieve_body( $response ), true );

		$raw = is_array( $data ) && isset( $data['key'] ) && is_string( $data['key'] ) ? self::ed25519_raw( $data['key'] ) : '';

		if ( '' === $raw ) {
			set_transient( $miss, 1, 5 * MINUTE_IN_SECONDS );

			return '';
		}

		// A handful at most; MailChannels rotates rarely.
		$keys[ $id ] = base64_encode( $raw ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$keys        = array_slice( $keys, -5, null, true );

		update_option( self::MAILCHANNELS_KEYS_OPTION, $keys, false );

		return $raw;
	}

	/**
	 * An Ed25519 public key as 32 raw bytes, from PEM, base64 DER or base64
	 * raw.
	 *
	 * @param string $key Key as published.
	 * @return string Raw key, or ''.
	 */
	public static function ed25519_raw( $key ) {
		$b64 = preg_replace( '/-----[A-Z ]+-----|\s+/', '', (string) $key );
		$der = base64_decode( (string) $b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( false === $der ) {
			return '';
		}

		if ( 32 === strlen( $der ) ) {
			return $der;
		}

		// SubjectPublicKeyInfo for Ed25519 is a fixed 12-byte header and the key.
		$prefix = hex2bin( '302a300506032b6570032100' );

		if ( 44 === strlen( $der ) && 0 === strpos( $der, $prefix ) ) {
			return substr( $der, 12 );
		}

		return '';
	}

	/**
	 * Whether a signed timestamp is close enough to now.
	 *
	 * Without this check a signature captured once could be replayed for ever.
	 *
	 * @param int $timestamp Unix timestamp from the provider.
	 * @return bool
	 */
	protected static function timestamp_is_recent( $timestamp ) {
		/**
		 * Filter how much clock skew a signed webhook may carry.
		 *
		 * @param int $tolerance Seconds.
		 */
		$tolerance = (int) apply_filters( 'mailhouse_webhook_tolerance', 15 * MINUTE_IN_SECONDS );

		return $timestamp > 0 && abs( time() - $timestamp ) <= $tolerance;
	}

	/**
	 * Turn a provider's payload into events this plugin understands.
	 *
	 * Normalised to: email, type (hard, soft, complaint, unsubscribe,
	 * delivered) and a human-readable reason. Anything else -- opens, clicks,
	 * deferrals, processed notices -- is dropped here, because acting on it
	 * either duplicates our own tracking or punishes an address for a
	 * temporary condition the provider is still retrying.
	 *
	 * @param string $provider Provider id.
	 * @param array  $payload  Decoded body.
	 * @return array<int,array{email:string,type:string,reason:string,message_id:string,event_id:string,occurred_at:int}>
	 */
	protected static function events( $provider, $payload ) {
		$events = array();

		switch ( $provider ) {
			case 'sendgrid':
				// SendGrid posts a batch.
				foreach ( $payload as $item ) {
					if ( ! is_array( $item ) ) {
						continue;
					}

					$event  = isset( $item['event'] ) ? strtolower( (string) $item['event'] ) : '';
					$reason = isset( $item['reason'] ) ? (string) $item['reason'] : '';
					$type   = '';

					switch ( $event ) {
						case 'bounce':
							// SendGrid calls a soft bounce a "blocked" bounce.
							$type = ( isset( $item['type'] ) && 'blocked' === $item['type'] ) ? 'soft' : 'hard';
							break;

						case 'blocked':
							$type = 'soft';
							break;

						case 'dropped':
							// Dropped means SendGrid refused to even try,
							// almost always because the address is already
							// suppressed on their side.
							$type = 'hard';
							break;

						case 'spamreport':
							$type = 'complaint';
							break;

						case 'unsubscribe':
						case 'group_unsubscribe':
							$type = 'unsubscribe';
							break;

						case 'delivered':
							$type = 'delivered';
							break;
					}

					if ( $type && ! empty( $item['email'] ) ) {
						$events[] = self::event(
							$item['email'],
							$type,
							$reason,
							// The part before the first dot is the id the send
							// call returned; the rest is SendGrid's own routing.
							isset( $item['sg_message_id'] ) && is_scalar( $item['sg_message_id'] ) ? strtok( (string) $item['sg_message_id'], '.' ) : '',
							isset( $item['sg_event_id'] ) ? $item['sg_event_id'] : '',
							isset( $item['timestamp'] ) ? $item['timestamp'] : 0
						);
					}
				}
				break;

			case 'mailgun':
				$data = isset( $payload['event-data'] ) && is_array( $payload['event-data'] ) ? $payload['event-data'] : array();

				$event  = isset( $data['event'] ) ? strtolower( (string) $data['event'] ) : '';
				$status = isset( $data['delivery-status'] ) && is_array( $data['delivery-status'] ) ? $data['delivery-status'] : array();
				$reason = '';

				foreach ( array( 'message', 'description', 'code' ) as $field ) {
					if ( ! empty( $status[ $field ] ) && is_scalar( $status[ $field ] ) ) {
						$reason = (string) $status[ $field ];
						break;
					}
				}

				if ( '' === $reason && ! empty( $data['reason'] ) && is_scalar( $data['reason'] ) ) {
					$reason = (string) $data['reason'];
				}

				$type = '';

				switch ( $event ) {
					case 'failed':
						$type = ( isset( $data['severity'] ) && 'temporary' === $data['severity'] ) ? 'soft' : 'hard';
						break;

					case 'rejected':
						$type = 'hard';
						break;

					case 'complained':
						$type = 'complaint';
						break;

					case 'unsubscribed':
						$type = 'unsubscribe';
						break;

					case 'delivered':
						$type = 'delivered';
						break;
				}

				if ( $type && ! empty( $data['recipient'] ) ) {
					$events[] = self::event(
						$data['recipient'],
						$type,
						$reason,
						isset( $data['message']['headers']['message-id'] ) ? $data['message']['headers']['message-id'] : '',
						isset( $data['id'] ) ? $data['id'] : '',
						isset( $data['timestamp'] ) ? $data['timestamp'] : 0
					);
				}
				break;

			case 'brevo':
				$event = isset( $payload['event'] ) ? strtolower( (string) $payload['event'] ) : '';
				$type  = '';

				switch ( $event ) {
					case 'hard_bounce':
					case 'invalid_email':
					case 'blocked':
						$type = 'hard';
						break;

					case 'soft_bounce':
					case 'error':
						$type = 'soft';
						break;

					case 'spam':
						$type = 'complaint';
						break;

					case 'unsubscribed':
						$type = 'unsubscribe';
						break;

					case 'delivered':
						$type = 'delivered';
						break;
				}

				if ( $type && ! empty( $payload['email'] ) ) {
					$when = 0;

					foreach ( array( 'ts_event', 'ts' ) as $field ) {
						if ( ! empty( $payload[ $field ] ) ) {
							$when = $payload[ $field ];
							break;
						}
					}

					$events[] = self::event(
						$payload['email'],
						$type,
						isset( $payload['reason'] ) ? (string) $payload['reason'] : '',
						isset( $payload['message-id'] ) ? $payload['message-id'] : '',
						isset( $payload['id'] ) ? $payload['id'] : '',
						$when
					);
				}
				break;

			case 'postmark':
				$record = isset( $payload['RecordType'] ) ? (string) $payload['RecordType'] : '';
				$type   = '';
				$reason = '';

				foreach ( array( 'Description', 'Details' ) as $field ) {
					if ( ! empty( $payload[ $field ] ) && is_scalar( $payload[ $field ] ) ) {
						$reason = (string) $payload[ $field ];
						break;
					}
				}

				if ( 'Bounce' === $record ) {
					$soft = array( 'softbounce', 'transient', 'dnserror', 'smtpapierror', 'dmarcpolicy' );
					$kind = isset( $payload['Type'] ) ? strtolower( (string) $payload['Type'] ) : '';

					// Postmark deactivating the address is the strongest
					// signal it has; it overrides the bounce classification.
					$type = ( ! empty( $payload['Inactive'] ) || ! in_array( $kind, $soft, true ) ) ? 'hard' : 'soft';
				} elseif ( 'SpamComplaint' === $record ) {
					$type = 'complaint';
				} elseif ( 'SubscriptionChange' === $record ) {
					$type = ! empty( $payload['SuppressSending'] ) ? 'unsubscribe' : '';
				} elseif ( 'Delivery' === $record ) {
					$type = 'delivered';
				}

				// A bounce and a complaint name their reader `Email`. A
				// delivery names them `Recipient`, and was never read: no
				// delivery through Postmark was ever heard of.
				$reader = ! empty( $payload['Email'] ) ? $payload['Email'] : '';

				if ( '' === $reader && 'Delivery' === $record && ! empty( $payload['Recipient'] ) ) {
					$reader = $payload['Recipient'];
				}

				if ( $type && $reader ) {
					$when = '';

					foreach ( array( 'BouncedAt', 'DeliveredAt', 'ChangedAt' ) as $field ) {
						if ( ! empty( $payload[ $field ] ) && is_string( $payload[ $field ] ) ) {
							$when = $payload[ $field ];
							break;
						}
					}

					$events[] = self::event(
						$reader,
						$type,
						$reason,
						isset( $payload['MessageID'] ) ? $payload['MessageID'] : '',
						isset( $payload['ID'] ) ? $payload['ID'] : '',
						$when
					);
				}
				break;

			case 'resend':
				$event = isset( $payload['type'] ) ? strtolower( (string) $payload['type'] ) : '';
				$data  = isset( $payload['data'] ) && is_array( $payload['data'] ) ? $payload['data'] : array();
				$type  = '';
				$reason = '';

				if ( 'email.bounced' === $event ) {
					$bounce = isset( $data['bounce'] ) && is_array( $data['bounce'] ) ? $data['bounce'] : array();
					$kind   = isset( $bounce['type'] ) ? strtolower( (string) $bounce['type'] ) : '';
					// A bounce that may pass is `Temporary` in Resend's own
					// words and `Transient` in those of the service under
					// it. Only the second was known, so the first retired
					// an address that was merely full.
					$type   = in_array( $kind, array( 'transient', 'temporary' ), true ) ? 'soft' : 'hard';
					$reason = isset( $bounce['message'] ) ? (string) $bounce['message'] : '';
				} elseif ( 'email.complained' === $event ) {
					$type = 'complaint';
				} elseif ( 'email.delivered' === $event ) {
					$type = 'delivered';
				}

				// Resend reports the whole recipient list on one event.
				$recipients = isset( $data['to'] ) ? (array) $data['to'] : array();

				foreach ( $recipients as $recipient ) {
					if ( $type && is_string( $recipient ) ) {
						$events[] = self::event(
							$recipient,
							$type,
							$reason,
							isset( $data['email_id'] ) ? $data['email_id'] : '',
							// Svix names each delivery in a header, not the body.
							isset( $_SERVER['HTTP_SVIX_ID'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_SVIX_ID'] ) ) : '',
							isset( $payload['created_at'] ) ? $payload['created_at'] : ''
						);
					}
				}
				break;

			case 'ses':
				$events = self::ses_events( $payload );
				break;

			case 'bird':
				$events = self::bird_events( $payload );
				break;

			case 'sparkpost':
				$events = self::sparkpost_events( $payload );
				break;

			case 'mailchannels':
				$events = self::mailchannels_events( $payload );
				break;

			case 'mailjet':
				$events = self::mailjet_events( $payload );
				break;

			case 'mandrill':
				$events = self::mandrill_events( $payload );
				break;
		}

		/**
		 * Filter the normalised events parsed from a provider callback.
		 *
		 * @param array  $events   Normalised events.
		 * @param string $provider Provider id.
		 * @param array  $payload  Decoded body.
		 */
		return apply_filters( 'mailhouse_webhook_events', $events, $provider, $payload );
	}

	/**
	 * A scalar somewhere in a decoded payload, as a string.
	 *
	 * @param mixed    $data Decoded payload.
	 * @param string[] $path Keys, outermost first.
	 * @return string '' when it is not there, or is not a scalar.
	 */
	protected static function pick( $data, array $path ) {
		foreach ( $path as $key ) {
			if ( ! is_array( $data ) || ! array_key_exists( $key, $data ) ) {
				return '';
			}

			$data = $data[ $key ];
		}

		return is_scalar( $data ) ? (string) $data : '';
	}

	/**
	 * Whether a provider's words for a failure say it was a block -- the
	 * sender, the content or a policy refused -- rather than the address.
	 *
	 * Only for the providers that do not classify a failure themselves.
	 *
	 * @param string $status SMTP status, where given.
	 * @param string $reason The provider's wording.
	 * @return bool
	 */
	protected static function looks_like_block( $status, $reason ) {
		// RFC 3463: 5.7.x and 4.7.x are security and policy, never the mailbox.
		if ( preg_match( '/^[45]\.7\./', trim( (string) $status ) ) || preg_match( '/\b[45]\.7\.\d{1,3}\b/', (string) $reason ) ) {
			return true;
		}

		return (bool) preg_match( '/\b(block(ed|list(ed)?)?|black ?list(ed)?|spam|policy|reputation|rate ?limit(ed)?|throttl(ed|ing)|content rejected)\b/i', (string) $reason );
	}

	/**
	 * Amazon SES, through Amazon SNS.
	 *
	 * The SES report is a JSON string inside the SNS message. Both of the
	 * forms SES writes are read: the notifications set on a verified
	 * identity (`notificationType`) and those from a configuration set's
	 * event destination (`eventType`).
	 *
	 * @param array $envelope Decoded SNS Notification.
	 * @return array Normalised events.
	 */
	protected static function ses_events( $envelope ) {
		$message = isset( $envelope['Message'] ) && is_string( $envelope['Message'] ) ? json_decode( $envelope['Message'], true ) : null;

		if ( ! is_array( $message ) ) {
			return array();
		}

		$kind       = '' !== self::pick( $message, array( 'notificationType' ) ) ? self::pick( $message, array( 'notificationType' ) ) : self::pick( $message, array( 'eventType' ) );
		$message_id = self::pick( $message, array( 'mail', 'messageId' ) );
		$sns_id     = self::pick( $envelope, array( 'MessageId' ) );
		$events     = array();

		switch ( $kind ) {
			case 'Bounce':
				$bounce  = isset( $message['bounce'] ) && is_array( $message['bounce'] ) ? $message['bounce'] : array();
				$severity = self::pick( $bounce, array( 'bounceType' ) );
				$subtype  = self::pick( $bounce, array( 'bounceSubType' ) );
				$type     = self::ses_bounce_type( $severity, $subtype );

				if ( '' === $type ) {
					break;
				}

				foreach ( isset( $bounce['bouncedRecipients'] ) && is_array( $bounce['bouncedRecipients'] ) ? $bounce['bouncedRecipients'] : array() as $recipient ) {
					$email = self::pick( $recipient, array( 'emailAddress' ) );

					if ( '' === $email ) {
						continue;
					}

					$said = self::pick( $recipient, array( 'diagnosticCode' ) );

					$events[] = self::event(
						$email,
						$type,
						trim( $severity . ' / ' . $subtype . ( '' !== $said ? ': ' . $said : '' ), ' /' ),
						$message_id,
						'' !== self::pick( $bounce, array( 'feedbackId' ) ) ? self::pick( $bounce, array( 'feedbackId' ) ) : $sns_id,
						self::pick( $bounce, array( 'timestamp' ) )
					);
				}
				break;

			case 'Complaint':
				$complaint = isset( $message['complaint'] ) && is_array( $message['complaint'] ) ? $message['complaint'] : array();
				$feedback  = strtolower( self::pick( $complaint, array( 'complaintFeedbackType' ) ) );

				// A report that the message is *not* spam is no complaint.
				if ( 'not-spam' === $feedback ) {
					break;
				}

				foreach ( isset( $complaint['complainedRecipients'] ) && is_array( $complaint['complainedRecipients'] ) ? $complaint['complainedRecipients'] : array() as $recipient ) {
					$email = self::pick( $recipient, array( 'emailAddress' ) );

					if ( '' !== $email ) {
						$events[] = self::event(
							$email,
							'complaint',
							'' !== $feedback ? 'Complaint: ' . $feedback : 'Complaint',
							$message_id,
							'' !== self::pick( $complaint, array( 'feedbackId' ) ) ? self::pick( $complaint, array( 'feedbackId' ) ) : $sns_id,
							self::pick( $complaint, array( 'timestamp' ) )
						);
					}
				}
				break;

			case 'Delivery':
				$delivery = isset( $message['delivery'] ) && is_array( $message['delivery'] ) ? $message['delivery'] : array();

				foreach ( isset( $delivery['recipients'] ) && is_array( $delivery['recipients'] ) ? $delivery['recipients'] : array() as $email ) {
					if ( is_string( $email ) && '' !== $email ) {
						$events[] = self::event( $email, 'delivered', '', $message_id, $sns_id, self::pick( $delivery, array( 'timestamp' ) ) );
					}
				}
				break;

			case 'Subscription':
				// A contact leaving every topic of an SES contact list. Only
				// a message to one reader says who that was.
				$destination = isset( $message['mail']['destination'] ) && is_array( $message['mail']['destination'] ) ? $message['mail']['destination'] : array();

				if ( 1 === count( $destination ) && is_string( reset( $destination ) ) && ! empty( $message['subscription']['newTopicPreferences']['unsubscribeAll'] ) ) {
					$events[] = self::event( reset( $destination ), 'unsubscribe', 'Unsubscribed from the SES contact list', $message_id, $sns_id, self::pick( $message, array( 'subscription', 'timestamp' ) ) );
				}
				break;
		}

		return $events;
	}

	/**
	 * What an SES bounce means for the address.
	 *
	 * `Permanent` is a hard bounce, except where SES itself declined to send.
	 * It names three lists for that: its global one, which holds only
	 * addresses that hard-bounced (so, hard); the reader's own unsubscribe
	 * (an unsubscribe); and the account's or tenant's list, or its
	 * validation, which may hold an address for a bounce, a complaint or by
	 * hand, without saying which. Those are counted as soft bounces, so an
	 * address SES keeps refusing is retired by the soft-bounce limit without
	 * a reason it did not give.
	 *
	 * `Transient` is soft where the mailbox is at fault (full, or a general
	 * soft bounce), and nothing where it is not: the message too large, its
	 * content or attachment refused, an auto-reply, a time limit of the
	 * sender's own. `Undetermined` says nothing either way.
	 *
	 * @param string $type    bounceType.
	 * @param string $subtype bounceSubType.
	 * @return string hard, soft, unsubscribe or ''.
	 */
	protected static function ses_bounce_type( $type, $subtype ) {
		if ( 'Permanent' === $type ) {
			switch ( $subtype ) {
				case 'UnsubscribedRecipient':
					return 'unsubscribe';

				case 'OnAccountSuppressionList':
				case 'OnTenantSuppressionList':
				case 'EmailValidationSuppressed':
					return 'soft';
			}

			return 'hard';
		}

		if ( 'Transient' === $type ) {
			return in_array( $subtype, array( 'MessageTooLarge', 'ContentRejected', 'AttachmentRejected', 'AutoReply', 'CustomTimeoutExceeded' ), true ) ? '' : 'soft';
		}

		return '';
	}

	/**
	 * What a bounce class means, as Bird documents it (the numbering is
	 * SparkPost's): 10 and 30 hard; 20 to 24, 40, 70 and 100 soft; 25 an
	 * admin failure, 50 to 54 a block and 1 undetermined, none of which is
	 * the address's fault. Anything else Bird calls undetermined.
	 *
	 * @param mixed $class Bounce class.
	 * @return string hard, soft or ''.
	 */
	protected static function bounce_class_type( $class ) {
		$class = is_numeric( $class ) ? (int) $class : 0;

		if ( in_array( $class, array( 10, 30 ), true ) ) {
			return 'hard';
		}

		if ( in_array( $class, array( 20, 21, 22, 23, 24, 40, 70, 100 ), true ) ) {
			return 'soft';
		}

		return '';
	}

	/**
	 * Bird: one event a request, `type`, `timestamp` and `data`.
	 *
	 * @param array $payload Decoded body.
	 * @return array Normalised events.
	 */
	protected static function bird_events( $payload ) {
		$event = strtolower( self::pick( $payload, array( 'type' ) ) );
		$data  = isset( $payload['data'] ) && is_array( $payload['data'] ) ? $payload['data'] : array();
		$email = self::pick( $data, array( 'recipient' ) );
		$type  = '';

		// A test ping from Bird's dashboard has no reader, and is no event.
		if ( '' === $email ) {
			return array();
		}

		$reason = '';

		switch ( $event ) {
			case 'email.bounced':
			case 'email.out_of_band_bounce':
				$kind = strtolower( self::pick( $data, array( 'bounce_type' ) ) );

				// Bird says which it is; the class settles it when it does not.
				if ( in_array( $kind, array( 'hard', 'soft' ), true ) ) {
					$type = $kind;
				} elseif ( '' === $kind ) {
					$type = self::bounce_class_type( self::pick( $data, array( 'bounce_class' ) ) );
				}

				$reason = trim( self::pick( $data, array( 'bounce_code' ) ) . ' ' . self::pick( $data, array( 'bounce_description' ) ) );
				break;

			case 'email.complained':
				$type   = 'complaint';
				$reason = self::pick( $data, array( 'feedback_type' ) );
				break;

			case 'email.unsubscribed':
			case 'email.list_unsubscribed':
				$type = 'unsubscribe';
				break;

			case 'email.delivered':
				$type = 'delivered';
				break;

			case 'email.rejected':
				// Bird refusing to send. Only a suppression is about the
				// address, and Bird does not say what put it there (a hard
				// bounce, a complaint, or somebody's hand), so it counts as a
				// soft bounce. Its other reasons are the sender's.
				if ( 'recipient_suppressed' === self::pick( $data, array( 'rejection_reason' ) ) ) {
					$type   = 'soft';
					$reason = 'Bird did not send: the address is on the suppression list';
				}
				break;
		}

		if ( '' === $type ) {
			return array();
		}

		return array(
			self::event(
				$email,
				$type,
				$reason,
				self::pick( $data, array( 'email_id' ) ),
				// Named in a header, the same on every retry.
				isset( $_SERVER['HTTP_WEBHOOK_ID'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_WEBHOOK_ID'] ) ) : '',
				self::pick( $payload, array( 'timestamp' ) )
			),
		);
	}

	/**
	 * SparkPost: a batch of `msys` wrappers.
	 *
	 * @param array $payload Decoded body.
	 * @return array Normalised events.
	 */
	protected static function sparkpost_events( $payload ) {
		$events = array();

		foreach ( $payload as $item ) {
			$wrappers = isset( $item['msys'] ) && is_array( $item['msys'] ) ? $item['msys'] : array();

			foreach ( $wrappers as $data ) {
				if ( ! is_array( $data ) ) {
					continue;
				}

				$type   = '';
				$reason = '' !== self::pick( $data, array( 'raw_reason' ) ) ? self::pick( $data, array( 'raw_reason' ) ) : self::pick( $data, array( 'reason' ) );

				switch ( self::pick( $data, array( 'type' ) ) ) {
					case 'bounce':
					case 'out_of_band':
						$type = self::bounce_class_type( self::pick( $data, array( 'bounce_class' ) ) );
						break;

					case 'spam_complaint':
						$type = 'not-spam' === strtolower( self::pick( $data, array( 'fbtype' ) ) ) ? '' : 'complaint';
						break;

					case 'list_unsubscribe':
					case 'link_unsubscribe':
						$type = 'unsubscribe';
						break;

					case 'delivery':
						$type = 'delivered';
						break;

					// policy_rejection is SparkPost refusing to send, and says
					// no more about why than its wording: never the address's
					// fault as far as this can tell. delay is still trying.
				}

				$email = self::pick( $data, array( 'rcpt_to' ) );

				if ( '' === $type || '' === $email ) {
					continue;
				}

				$events[] = self::event(
					$email,
					$type,
					$reason,
					// The id the send call returned: the transmission's.
					'' !== self::pick( $data, array( 'transmission_id' ) ) ? self::pick( $data, array( 'transmission_id' ) ) : self::pick( $data, array( 'message_id' ) ),
					self::pick( $data, array( 'event_id' ) ),
					self::pick( $data, array( 'timestamp' ) )
				);
			}
		}

		return $events;
	}

	/**
	 * MailChannels: a batch of flat events.
	 *
	 * Their `email` is the sender, not the reader; the reader is among
	 * `recipients`. A report about a message to several people does not say
	 * which of them it is about, so only a message to one reader is acted
	 * on -- which is every newsletter, sent one to a message.
	 *
	 * `soft-bounced` is a delay MailChannels is still retrying, and
	 * `dropped` its own processing error; neither is the address. A hard
	 * bounce whose status or wording is about policy, spam or a block is
	 * the sender's, not the address's, and is left alone too.
	 *
	 * @param array $payload Decoded body.
	 * @return array Normalised events.
	 */
	protected static function mailchannels_events( $payload ) {
		$events = array();
		$handle = trim( (string) mailhouse_option( 'webhook_mailchannels_handle', '' ) );

		foreach ( $payload as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			// The account these reports belong to, where the site says.
			if ( '' !== $handle && self::pick( $item, array( 'customer_handle' ) ) !== $handle ) {
				continue;
			}

			$recipients = isset( $item['recipients'] ) && is_array( $item['recipients'] ) ? array_values( array_filter( $item['recipients'], 'is_string' ) ) : array();

			if ( 1 !== count( $recipients ) ) {
				continue;
			}

			$status = self::pick( $item, array( 'status' ) );
			$reason = trim( $status . ' ' . self::pick( $item, array( 'reason' ) ) );
			$type   = '';

			switch ( self::pick( $item, array( 'event' ) ) ) {
				case 'hard-bounced':
					$type = self::looks_like_block( $status, $reason ) ? '' : 'hard';
					break;

				case 'complained':
					$type = 'complaint';
					break;

				case 'unsubscribed':
					$type = 'unsubscribe';
					break;

				case 'delivered':
					$type = 'delivered';
					break;
			}

			if ( '' === $type ) {
				continue;
			}

			$events[] = self::event(
				$recipients[0],
				$type,
				$reason,
				self::pick( $item, array( 'smtp_id' ) ),
				'',
				self::pick( $item, array( 'timestamp' ) )
			);
		}

		return $events;
	}

	/**
	 * Mailjet: one event, or a batch of them with "Group events" on.
	 *
	 * A bounce and a block are read by what Mailjet says caused them
	 * (`error_related_to` and `error`), as Mailjet asks: an address that
	 * does not exist is retired; a full mailbox is a soft bounce; a
	 * greylisting, a refused relay, the content, a spam filter or Mailjet's
	 * own systems are nobody's fault but the sender's, and change nothing.
	 *
	 * A block is Mailjet declining to send at all. Its reason says what the
	 * address did: bounced before (`preblocked`), complained before (`spam
	 * reporter`), or was put on the account's exclusion list
	 * (`blacklisted`).
	 *
	 * @param array $payload Decoded body.
	 * @return array Normalised events.
	 */
	protected static function mailjet_events( $payload ) {
		$items  = isset( $payload['event'] ) ? array( $payload ) : $payload;
		$events = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$related = strtolower( self::pick( $item, array( 'error_related_to' ) ) );
			$error   = strtolower( self::pick( $item, array( 'error' ) ) );
			$reason  = trim( ( '' !== $related ? $related . ': ' : '' ) . $error . ( '' !== self::pick( $item, array( 'comment' ) ) ? ' -- ' . self::pick( $item, array( 'comment' ) ) : '' ), ' :' );
			$type    = '';

			switch ( strtolower( self::pick( $item, array( 'event' ) ) ) ) {
				case 'sent':
					// Mailjet's "sent" is the receiving server accepting it.
					$type = 'delivered';
					break;

				case 'spam':
					$type   = 'complaint';
					$reason = self::pick( $item, array( 'source' ) );
					break;

				case 'unsub':
					$type = 'unsubscribe';
					break;

				case 'bounce':
				case 'blocked':
					$type = self::mailjet_failure_type( $related, $error, ! empty( $item['hard_bounce'] ) );
					break;
			}

			$email = self::pick( $item, array( 'email' ) );

			if ( '' === $type || '' === $email ) {
				continue;
			}

			$events[] = self::event(
				$email,
				$type,
				$reason,
				// The transport keeps the UUID where Mailjet gave one.
				'' !== self::pick( $item, array( 'Message_GUID' ) ) ? self::pick( $item, array( 'Message_GUID' ) ) : self::pick( $item, array( 'MessageID' ) ),
				'',
				self::pick( $item, array( 'time' ) )
			);
		}

		return $events;
	}

	/**
	 * What a Mailjet bounce or block means for the address.
	 *
	 * @param string $related error_related_to.
	 * @param string $error   error.
	 * @param bool   $hard    hard_bounce, where given.
	 * @return string hard, soft, complaint, unsubscribe or ''.
	 */
	protected static function mailjet_failure_type( $related, $error, $hard ) {
		switch ( $error ) {
			case 'user unknown':
			case 'mailbox inactive':
			case 'invalid domain':
			case 'typofix':
			case 'preblocked':
				return 'hard';

			case 'quota exceeded':
				return 'soft';

			case 'no mail host':
				return $hard ? 'hard' : 'soft';

			case 'spam reporter':
				return 'complaint';

			case 'blacklisted':
				return 'unsubscribe';
		}

		// A reason Mailjet has added since: the address's, if it says so.
		if ( '' !== $error && in_array( $related, array( 'recipient', 'domain' ), true ) && ! in_array( $error, array( 'greylisted', 'relay/access denied' ), true ) ) {
			return $hard ? 'hard' : 'soft';
		}

		return '';
	}

	/**
	 * Mailchimp Transactional: a batch of message events and list changes.
	 *
	 * A message refused (`reject`), and the address added to the rejection
	 * denylist, are read by Mandrill's reason: a past hard bounce retires
	 * the address, a past complaint and an unsubscribe take it off the list.
	 * A soft bounce there lasts a day, and an entry made by hand says
	 * nothing about the reader, so neither changes anything.
	 *
	 * @param array $payload Decoded mandrill_events.
	 * @return array Normalised events.
	 */
	protected static function mandrill_events( $payload ) {
		$events  = array();
		$reasons = array(
			'hard-bounce' => 'hard',
			'spam'        => 'complaint',
			'unsub'       => 'unsubscribe',
		);

		foreach ( $payload as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$msg    = isset( $item['msg'] ) && is_array( $item['msg'] ) ? $item['msg'] : array();
			$type   = '';
			$email  = self::pick( $msg, array( 'email' ) );
			$reason = '' !== self::pick( $msg, array( 'diag' ) ) ? self::pick( $msg, array( 'diag' ) ) : self::pick( $msg, array( 'bounce_description' ) );

			// A change to the rejection denylist.
			if ( '' === self::pick( $item, array( 'event' ) ) && in_array( self::pick( $item, array( 'type' ) ), array( 'denylist', 'blacklist' ), true ) ) {
				$reject = isset( $item['reject'] ) && is_array( $item['reject'] ) ? $item['reject'] : array();
				$why    = self::pick( $reject, array( 'reason' ) );

				if ( 'add' === self::pick( $item, array( 'action' ) ) && isset( $reasons[ $why ] ) && '' !== self::pick( $reject, array( 'email' ) ) ) {
					$events[] = self::event( self::pick( $reject, array( 'email' ) ), $reasons[ $why ], 'Added to the Mandrill denylist: ' . $why . ( '' !== self::pick( $reject, array( 'detail' ) ) ? ' -- ' . self::pick( $reject, array( 'detail' ) ) : '' ), '', '', self::pick( $item, array( 'ts' ) ) );
				}

				continue;
			}

			switch ( self::pick( $item, array( 'event' ) ) ) {
				case 'hard_bounce':
				case 'soft_bounce':
					// A bounce Mandrill describes as spam or content related is
					// a block of the sender, whatever it filed it under.
					$described = str_replace( '_', ' ', self::pick( $msg, array( 'bounce_description' ) ) );

					if ( ! self::looks_like_block( '', $described ) && ! preg_match( '/\bcontent\b/i', $described ) ) {
						$type = 'hard_bounce' === $item['event'] ? 'hard' : 'soft';
					}
					break;

				case 'spam':
					$type = 'complaint';
					break;

				case 'unsub':
					$type = 'unsubscribe';
					break;

				case 'delivered':
					$type = 'delivered';
					break;

				case 'reject':
					$why    = '' !== self::pick( $msg, array( 'reject', 'reason' ) ) ? self::pick( $msg, array( 'reject', 'reason' ) ) : self::pick( $msg, array( 'reject_reason' ) );
					$type   = isset( $reasons[ $why ] ) ? $reasons[ $why ] : '';
					$reason = 'Mandrill did not send: ' . ( '' !== $why ? $why : 'rejected' );
					break;
			}

			if ( '' === $type || '' === $email ) {
				continue;
			}

			$events[] = self::event(
				$email,
				$type,
				$reason,
				'' !== self::pick( $item, array( '_id' ) ) ? self::pick( $item, array( '_id' ) ) : self::pick( $msg, array( '_id' ) ),
				'',
				self::pick( $item, array( 'ts' ) )
			);
		}

		return $events;
	}

	/**
	 * One normalised event.
	 *
	 * The last three say *which* message and *which* notification this is,
	 * where the provider says. Nothing here acts on them yet; they are what
	 * lets a bounce be matched to the message that bounced, and a repeated
	 * notification be recognised as a repeat.
	 *
	 * @param mixed  $email      Recipient address.
	 * @param string $type       hard, soft, complaint, unsubscribe or delivered.
	 * @param string $reason     What the provider said.
	 * @param mixed  $message_id The provider's id for the message.
	 * @param mixed  $event_id   The provider's id for this notification.
	 * @param mixed  $when       When it happened: a Unix time or a date string.
	 * @return array{email:string,type:string,reason:string,message_id:string,event_id:string,occurred_at:int}
	 */
	protected static function event( $email, $type, $reason, $message_id = '', $event_id = '', $when = 0 ) {
		if ( is_numeric( $when ) ) {
			$when = (int) $when;

			// Milliseconds, from the providers that count in those.
			if ( $when > 100000000000 ) {
				$when = (int) floor( $when / 1000 );
			}
		} else {
			$when = is_string( $when ) && '' !== $when ? (int) strtotime( $when ) : 0;
		}

		return array(
			'email'       => is_scalar( $email ) ? (string) $email : '',
			'type'        => (string) $type,
			'reason'      => (string) $reason,
			'message_id'  => is_scalar( $message_id ) ? trim( (string) $message_id, " \t\n\r<>" ) : '',
			'event_id'    => is_scalar( $event_id ) ? (string) $event_id : '',
			'occurred_at' => max( 0, $when ),
		);
	}

	/**
	 * Act on one event.
	 *
	 * @param array $event email, type, reason.
	 * @return bool Whether it changed anything.
	 */
	protected static function apply( $event ) {
		$email      = mailhouse_clean_email( $event['email'] );
		$subscriber = $email ? Mailhouse_Subscribers::get_by_email( $email ) : null;

		/**
		 * Fires for every event, whether or not the address is on the list.
		 *
		 * @param array       $event      Normalised event.
		 * @param object|null $subscriber Matching subscriber, if any.
		 */
		do_action( 'mailhouse_webhook_event', $event, $subscriber );

		// Transactional mail goes to people who were never subscribers. A
		// bounce for one of them is still worth logging, but there is no list
		// membership to change.
		if ( ! $subscriber ) {
			self::log( $event, 0 );

			return false;
		}

		$id = (int) $subscriber->id;

		// Providers retry a callback they could not deliver, and some send the
		// same event more than once regardless. Every branch below therefore
		// stops when there is nothing left to change: otherwise a retry
		// fortnight keeps bumping the bounce counter and filling the log with
		// copies of one bounce.
		switch ( $event['type'] ) {
			case 'hard':
				if ( 'bounced' === $subscriber->status ) {
					return false;
				}

				Mailhouse_Subscribers::update( $id, array( 'bounces' => (int) $subscriber->bounces + 1 ) );
				Mailhouse_Subscribers::mark_bounced( Mailhouse_Subscribers::get( $id ), $event['reason'] );
				break;

			case 'complaint':
				// Somebody pressing "this is spam" must come off the list
				// immediately, from any status. Continuing to send after that
				// is what gets a domain blocked outright.
				if ( ! Mailhouse_Subscribers::unsubscribe( $subscriber, 'complaint' ) ) {
					return false;
				}
				break;

			case 'unsubscribe':
				if ( ! Mailhouse_Subscribers::unsubscribe( $subscriber, 'provider' ) ) {
					return false;
				}
				break;

			case 'soft':
				// Already retired: counting further soft bounces against the
				// address would achieve nothing.
				if ( 'bounced' === $subscriber->status ) {
					return false;
				}

				$limit   = (int) mailhouse_option( 'soft_bounce_limit', 3 );
				$bounces = (int) $subscriber->bounces + 1;

				Mailhouse_Subscribers::update( $id, array( 'bounces' => $bounces ) );

				// A full mailbox is temporary; a mailbox that is always full
				// is not. The count is cleared again the next time the
				// provider confirms a delivery.
				if ( $limit > 0 && $bounces >= $limit ) {
					Mailhouse_Subscribers::mark_bounced( Mailhouse_Subscribers::get( $id ), $event['reason'], 'soft_limit' );
				}
				break;

			case 'delivered':
				if ( (int) $subscriber->bounces > 0 ) {
					Mailhouse_Subscribers::update( $id, array( 'bounces' => 0 ) );
					break;
				}

				// Nothing to record: a delivery that confirms what we already
				// assumed is not worth a log row per message.
				return false;
		}

		self::log( $event, $id );

		return true;
	}

	/**
	 * Record the event in the email log.
	 *
	 * The log already answers "what happened to mail sent to this address",
	 * and a bounce arriving three hours later is part of that answer.
	 *
	 * @param array $event         Normalised event.
	 * @param int   $subscriber_id Subscriber id, or 0.
	 * @return void
	 */
	protected static function log( $event, $subscriber_id ) {
		if ( 'delivered' === $event['type'] ) {
			return;
		}

		$status = 'complaint' === $event['type'] ? 'complaint' : ( 'unsubscribe' === $event['type'] ? 'unsubscribed' : 'bounced' );

		$subjects = array(
			'hard'        => __( 'Hard bounce reported by the provider', 'mailhouse' ),
			'soft'        => __( 'Soft bounce reported by the provider', 'mailhouse' ),
			'complaint'   => __( 'Marked as spam by the recipient', 'mailhouse' ),
			'unsubscribe' => __( 'Unsubscribed at the provider', 'mailhouse' ),
		);

		Mailhouse_Log::set_context( array( 'subscriber_id' => $subscriber_id ) );

		Mailhouse_Log::record(
			$status,
			array(
				'to'      => array( $event['email'] ),
				'subject' => isset( $subjects[ $event['type'] ] ) ? $subjects[ $event['type'] ] : '',
			),
			$event['reason']
		);

		Mailhouse_Log::set_context( array() );
	}

	/**
	 * Answer the provider and stop.
	 *
	 * @param int    $code    HTTP status.
	 * @param string $message Short message, for a human reading the provider's
	 *                        delivery log.
	 * @return void
	 */
	protected function respond( $code, $message ) {
		nocache_headers();
		status_header( $code );
		header( 'Content-Type: application/json; charset=utf-8' );

		echo wp_json_encode(
			array(
				'ok'      => $code >= 200 && $code < 300,
				'message' => $message,
			)
		);

		exit;
	}
}
