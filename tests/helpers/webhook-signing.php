<?php
/**
 * Sign test callbacks the way each provider signs real ones.
 *
 * Since 1.7.1 Mailgun, Resend and SendGrid callbacks are refused unless this
 * site has their signing key, so a test that drives one of them through
 * Mailhouse_Webhooks::process() needs a key set and the callback signed.
 * The keys are made fresh for each run: an HMAC secret for Mailgun, a Svix
 * whsec_ secret for Resend, and an ECDSA P-256 key pair for SendGrid, whose
 * public half is what a site stores.
 *
 * @package Mailhouse
 */

/**
 * This run's keys.
 *
 * @return array{mailgun:string,resend:string,sendgrid_public:string,sendgrid_private:mixed}
 */
function mailhouse_test_webhook_keys() {
	static $keys = null;

	if ( null === $keys ) {
		$pair    = openssl_pkey_new(
			array(
				'private_key_type' => OPENSSL_KEYTYPE_EC,
				'curve_name'       => 'prime256v1',
			)
		);
		$details = openssl_pkey_get_details( $pair );
		$public  = preg_replace( '/-----[A-Z ]+-----|\s+/', '', $details['key'] );

		$keys = array(
			'mailgun'          => 'key-' . wp_generate_password( 32, false ),
			'resend'           => 'whsec_' . base64_encode( random_bytes( 24 ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'sendgrid_public'  => $public,
			'sendgrid_private' => $pair,
		);
	}

	return $keys;
}

/**
 * The settings that give this site the run's keys.
 *
 * @return array
 */
function mailhouse_test_signing_settings() {
	$keys = mailhouse_test_webhook_keys();

	return array(
		'webhook_mailgun_key'   => $keys['mailgun'],
		'webhook_resend_secret' => $keys['resend'],
		'webhook_sendgrid_key'  => $keys['sendgrid_public'],
	);
}

/**
 * Store the run's keys.
 *
 * @return void
 */
function mailhouse_test_use_signing_keys() {
	Mailhouse_Settings::set( mailhouse_test_signing_settings() );
	Mailhouse_Settings::flush();
}

/**
 * Sign a callback body as its provider would.
 *
 * Mailgun's signature travels inside the body, so that one comes back
 * changed. Resend's and SendGrid's travel in headers, which are put into
 * $_SERVER where the endpoint reads them.
 *
 * @param string $provider Provider id.
 * @param string $body     JSON body.
 * @return string The body to send.
 */
function mailhouse_test_sign( $provider, $body ) {
	$keys = mailhouse_test_webhook_keys();
	$now  = time();

	switch ( $provider ) {
		case 'mailgun':
			$payload = json_decode( $body, true );

			if ( is_array( $payload ) && ! isset( $payload['signature'] ) ) {
				$token                = wp_generate_password( 50, false );
				$payload['signature'] = array(
					'timestamp' => (string) $now,
					'token'     => $token,
					'signature' => hash_hmac( 'sha256', $now . $token, $keys['mailgun'] ),
				);
				$body                 = (string) wp_json_encode( $payload );
			}
			break;

		case 'resend':
			$id     = 'msg_' . wp_generate_password( 12, false );
			$secret = base64_decode( preg_replace( '/^whsec_/', '', $keys['resend'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

			$_SERVER['HTTP_SVIX_ID']        = $id;
			$_SERVER['HTTP_SVIX_TIMESTAMP'] = (string) $now;
			$_SERVER['HTTP_SVIX_SIGNATURE'] = 'v1,' . base64_encode( hash_hmac( 'sha256', $id . '.' . $now . '.' . $body, $secret, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			break;

		case 'sendgrid':
			openssl_sign( $now . $body, $signature, $keys['sendgrid_private'], OPENSSL_ALGO_SHA256 );

			$_SERVER['HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_SIGNATURE'] = base64_encode( $signature ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			$_SERVER['HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_TIMESTAMP'] = (string) $now;
			break;
	}

	return $body;
}

/**
 * Sign and process a callback.
 *
 * @param string $provider Provider id.
 * @param string $body     JSON body.
 * @return array|WP_Error What Mailhouse_Webhooks::process() returned.
 */
function mailhouse_test_process_signed( $provider, $body ) {
	return Mailhouse_Webhooks::process( $provider, mailhouse_test_sign( $provider, $body ) );
}
