<?php
/**
 * Bounce and complaint reports from the senders added in 1.13.0: Amazon SES
 * (through Amazon SNS), Bird, SparkPost, MailChannels, Mailjet and Mailchimp
 * Transactional (Mandrill).
 *
 * Every payload below follows the provider's documented shape, and every
 * signature is made the way the provider makes it, with keys generated for
 * the run: an RSA certificate standing in for Amazon SNS's, a whsec_ secret
 * for Bird, an Ed25519 key pair standing in for MailChannels', and a webhook
 * key for Mandrill. No request leaves the machine: fetching the SNS
 * certificate, confirming a subscription and fetching MailChannels' public
 * key are all answered here.
 *
 * Usage: php tests/test-webhooks-senders.php
 *
 * @package Mailhouse
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/helpers/webhook-signing.php';

$saved_settings = get_option( 'mailhouse_settings' );
$saved_key      = get_option( 'mailhouse_webhook_key' );

// Nothing should actually be sent while this runs.
add_filter(
	'pre_wp_mail',
	function () {
		return true;
	},
	1
);

delete_option( Mailhouse_Webhooks::REFUSED_OPTION );
delete_option( Mailhouse_Webhooks::MAILCHANNELS_KEYS_OPTION );
delete_option( 'mailhouse_ses_subscriptions' );

$created = array();

/**
 * Add a subscriber for one of the cases below.
 *
 * @param string $slug Short label, used in the address.
 * @return object
 */
function mh_sender_fixture( $slug ) {
	global $created;

	$result = Mailhouse_Subscribers::add(
		array(
			'email'       => strtolower( 'snd-' . $slug . '-' . wp_generate_password( 5, false ) . '@example.com' ),
			'first_name'  => 'Sender',
			'status'      => 'subscribed',
			'source'      => 'webhook-test',
			'send_emails' => false,
		)
	);

	$subscriber = Mailhouse_Subscribers::get( $result['id'] );
	$created[]  = (int) $subscriber->id;

	return $subscriber;
}

/**
 * A subscriber's status and soft-bounce count now.
 *
 * @param object $subscriber Subscriber row.
 * @return string e.g. "subscribed/1".
 */
function mh_state( $subscriber ) {
	$fresh = Mailhouse_Subscribers::get( (int) $subscriber->id );

	return $fresh ? $fresh->status . '/' . (int) $fresh->bounces : 'gone';
}

/**
 * The events a callback was parsed into, captured on the way through.
 *
 * @param string   $provider Provider id.
 * @param string   $body     Body.
 * @param callable $sign     Puts the signature in place; may return a new body.
 * @return array{0:array|WP_Error,1:array} What process() returned, and the events.
 */
function mh_run( $provider, $body, $sign = null ) {
	$seen    = array();
	$capture = static function ( $events ) use ( &$seen ) {
		$seen = $events;

		return $events;
	};

	if ( $sign ) {
		$signed = $sign( $body );
		$body   = is_string( $signed ) ? $signed : $body;
	}

	add_filter( 'mailhouse_webhook_events', $capture );
	$result = Mailhouse_Webhooks::process( $provider, $body );
	remove_filter( 'mailhouse_webhook_events', $capture );

	return array( $result, $seen );
}

/**
 * Whether process() refused, and for which reason.
 *
 * @param mixed  $result What process() returned.
 * @param string $code   Expected error code.
 * @return bool
 */
function mh_refused( $result, $code ) {
	return is_wp_error( $result ) && $code === $result->get_error_code();
}

/**
 * Describe a result for a failure message.
 *
 * @param mixed $result What process() returned.
 * @return string
 */
function mh_said( $result ) {
	return is_wp_error( $result ) ? $result->get_error_code() . ': ' . $result->get_error_message() : wp_json_encode( $result );
}

// ---- answering the requests the endpoint makes ------------------------------------------

$GLOBALS['mh_http'] = array(
	'routes' => array(),
	'calls'  => array(),
);

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$GLOBALS['mh_http']['calls'][] = $url;

		foreach ( $GLOBALS['mh_http']['routes'] as $prefix => $answer ) {
			if ( 0 === strpos( $url, $prefix ) ) {
				return array(
					'headers'  => array(),
					'body'     => $answer[1],
					'response' => array(
						'code'    => $answer[0],
						'message' => 200 === $answer[0] ? 'OK' : 'Error',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		}

		// Anything not expected is refused, never sent.
		return new WP_Error( 'mh_offline', 'no network in this test: ' . $url );
	},
	10,
	3
);

/**
 * Requests made to URLs starting with a prefix.
 *
 * @param string $prefix URL prefix.
 * @return int
 */
function mh_calls_to( $prefix ) {
	return count(
		array_filter(
			$GLOBALS['mh_http']['calls'],
			static function ( $url ) use ( $prefix ) {
				return 0 === strpos( $url, $prefix );
			}
		)
	);
}

echo "== Which provider an SMTP server belongs to ==\n";

$hosts = array(
	'email-smtp.eu-west-1.amazonaws.com'      => 'ses',
	'email-smtp-fips.us-east-1.amazonaws.com' => 'ses',
	'eu1.smtp.bird.com'                       => 'bird',
	'us1.smtp.bird.com'                       => 'bird',
	'smtp.sparkpostmail.com'                  => 'sparkpost',
	'smtp.eu.sparkpostmail.com'               => 'sparkpost',
	'smtp.mailchannels.net'                   => 'mailchannels',
	'in-v3.mailjet.com'                       => 'mailjet',
	'SMTP.MANDRILLAPP.COM'                    => 'mandrill',
	// The older five stay as they were: SMTP to them is nobody in particular.
	'smtp.sendgrid.net'                       => '',
	'smtp.mailgun.org'                        => '',
	'smtp.gmail.com'                          => '',
	'email-smtp.evil.example.com'             => '',
	'smtp.mailchannels.net.evil.example'      => '',
);

foreach ( $hosts as $host => $expected ) {
	check( "$host is " . ( $expected ? $expected : 'nobody in particular' ), $expected === Mailhouse_Webhooks::smtp_reporter( $host ), Mailhouse_Webhooks::smtp_reporter( $host ) );
}

Mailhouse_Settings::set( array( 'mailer' => 'smtp', 'campaign_mailer' => '', 'smtp_host' => 'in-v3.mailjet.com' ) );
Mailhouse_Settings::flush();
check( 'a site sending to Mailjet by SMTP is offered the Mailjet endpoint', array( 'mailjet' => 'Mailjet' ) === Mailhouse_Webhooks::active_providers(), wp_json_encode( Mailhouse_Webhooks::active_providers() ) );

Mailhouse_Settings::set( array( 'smtp_host' => 'smtp.sendgrid.net' ) );
Mailhouse_Settings::flush();
check( 'and one sending to SendGrid by SMTP is offered nothing, as before', array() === Mailhouse_Webhooks::active_providers() );

Mailhouse_Settings::set( array( 'mailer' => 'php', 'campaign_mailer' => 'sparkpost' ) );
Mailhouse_Settings::flush();
check( 'the SparkPost transport is answered by the SparkPost endpoint', array( 'sparkpost' ) === array_keys( Mailhouse_Webhooks::active_providers() ) );

foreach ( array( 'ses', 'mailjet', 'mandrill' ) as $transport ) {
	Mailhouse_Settings::set( array( 'campaign_mailer' => $transport ) );
	Mailhouse_Settings::flush();
	check( "the $transport transport is answered by its own endpoint", array( $transport ) === array_keys( Mailhouse_Webhooks::active_providers() ) );
}

check( 'SMTP coverage is as each provider documents it', 'yes' === Mailhouse_Webhooks::smtp_coverage( 'bird' ) && 'yes' === Mailhouse_Webhooks::smtp_coverage( 'ses' ) && 'no' === Mailhouse_Webhooks::smtp_coverage( 'mailchannels' ) && 'unknown' === Mailhouse_Webhooks::smtp_coverage( 'mailjet' ) && 'unknown' === Mailhouse_Webhooks::smtp_coverage( 'mandrill' ) );

echo "== The settings page and the status report ==\n";

require_once ABSPATH . 'wp-admin/includes/admin.php';
wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );

/**
 * The bounce endpoint field as the settings page prints it.
 *
 * @return string
 */
function mh_webhook_field() {
	$method = new ReflectionMethod( 'Mailhouse_Admin_Settings', 'webhook_field' );
	$method->setAccessible( true );
	ob_start();
	$method->invoke( ( new ReflectionClass( 'Mailhouse_Admin_Settings' ) )->newInstanceWithoutConstructor() );

	return (string) ob_get_clean();
}

/**
 * The bounce line of the status report.
 *
 * @return string
 */
function mh_status_line() {
	$method = new ReflectionMethod( 'Mailhouse_Tools', 'webhook_status' );
	$method->setAccessible( true );

	return (string) $method->invoke( ( new ReflectionClass( 'Mailhouse_Tools' ) )->newInstanceWithoutConstructor() );
}

Mailhouse_Settings::set( array( 'mailer' => 'smtp', 'campaign_mailer' => '', 'smtp_host' => 'smtp.mailchannels.net' ) );
Mailhouse_Settings::flush();

$field = mh_webhook_field();
check( 'sending to MailChannels by SMTP still shows the MailChannels address', false !== strpos( $field, 'Paste this into MailChannels' ) && false !== strpos( $field, esc_attr( Mailhouse_Webhooks::url( 'mailchannels' ) ) ) );
check( 'with a warning that MailChannels does not report SMTP mail', false !== strpos( $field, 'MailChannels does not report on mail sent by SMTP' ) && false !== strpos( $field, 'color:#b32d2e' ) );
check( 'and the status report says so', false !== strpos( mh_status_line(), 'MailChannels does not report on mail sent by SMTP' ), mh_status_line() );

Mailhouse_Settings::set( array( 'smtp_host' => 'email-smtp.us-east-1.amazonaws.com', 'webhook_ses_topic' => '' ) );
Mailhouse_Settings::flush();

$field = mh_webhook_field();
check( 'sending to SES by SMTP shows the SES address and how to get reports for SMTP mail', false !== strpos( $field, 'Paste this into Amazon SES' ) && false !== strpos( $field, 'default configuration set' ) );
check( 'the status report says SES is not ready without a topic', false !== strpos( mh_status_line(), 'Amazon SES NOT ready: no SNS topic ARN set' ), mh_status_line() );
check( 'and SES is listed as missing what it needs, by name', isset( Mailhouse_Webhooks::missing_signing_keys()['ses'] ) && 'topic ARN' === Mailhouse_Webhooks::missing_signing_keys()['ses']['noun'] );

set_current_screen( 'toplevel_page_mailhouse' );
ob_start();
( new Mailhouse_Admin() )->notices();
$notice = (string) ob_get_clean();
check( 'the warning asks for the topic ARN, not a signing key', false !== strpos( $notice, 'If Amazon SES sends bounce and complaint reports to this site, they are turned away until its topic ARN is set.' ) && false !== strpos( $notice, 'Set the topic ARN' ), $notice );

Mailhouse_Settings::set( array( 'smtp_host' => 'eu1.smtp.bird.com', 'webhook_bird_secret' => '' ) );
Mailhouse_Settings::flush();
check( 'Bird by SMTP: address offered, and not ready until its secret is set', false !== strpos( mh_webhook_field(), 'Paste this into Bird' ) && false !== strpos( mh_status_line(), 'Bird NOT ready: no signing key set' ) );

Mailhouse_Settings::set( array( 'mailer' => 'mailjet', 'smtp_host' => '' ) );
Mailhouse_Settings::flush();
check( 'Mailjet through its API: ready, cannot sign', 'Mailjet ready (cannot sign callbacks)' === mh_status_line(), mh_status_line() );

Mailhouse_Settings::set( array( 'mailer' => 'php', 'campaign_mailer' => '' ) );
Mailhouse_Settings::flush();
$field = mh_webhook_field();
check( 'every new endpoint is in the table of all of them', false !== strpos( $field, 'mailhouse_webhook=ses' ) && false !== strpos( $field, 'mailhouse_webhook=bird' ) && false !== strpos( $field, 'mailhouse_webhook=sparkpost' ) && false !== strpos( $field, 'mailhouse_webhook=mailchannels' ) && false !== strpos( $field, 'mailhouse_webhook=mailjet' ) && false !== strpos( $field, 'mailhouse_webhook=mandrill' ) );

echo "== Providers that must sign refuse until set up ==\n";

Mailhouse_Settings::set( array( 'webhook_ses_topic' => '', 'webhook_bird_secret' => '', 'webhook_mandrill_key' => '', 'alerts_enabled' => false ) );
Mailhouse_Settings::flush();

$victim = mh_sender_fixture( 'unsigned' );

$unsigned = array(
	'ses'      => wp_json_encode( array( 'Type' => 'Notification', 'TopicArn' => 'arn:aws:sns:us-east-1:123456789012:x', 'Message' => wp_json_encode( array( 'notificationType' => 'Bounce', 'bounce' => array( 'bounceType' => 'Permanent', 'bounceSubType' => 'General', 'bouncedRecipients' => array( array( 'emailAddress' => $victim->email ) ) ) ) ) ) ),
	'bird'     => wp_json_encode( array( 'type' => 'email.bounced', 'data' => array( 'recipient' => $victim->email, 'bounce_type' => 'hard' ) ) ),
	'mandrill' => http_build_query( array( 'mandrill_events' => wp_json_encode( array( array( 'event' => 'hard_bounce', 'msg' => array( 'email' => $victim->email ) ) ) ) ) ),
);

foreach ( $unsigned as $provider_id => $body ) {
	$result = Mailhouse_Webhooks::process( $provider_id, $body );
	check( "$provider_id: refused while nothing is set", mh_refused( $result, 'mailhouse_unsigned' ), mh_said( $result ) );
}

check( 'and the subscriber is untouched', 'subscribed/0' === mh_state( $victim ) );
check( 'each refusal is recorded for the notice', 3 === count( array_intersect( array( 'ses', 'bird', 'mandrill' ), array_keys( (array) get_option( Mailhouse_Webhooks::REFUSED_OPTION ) ) ) ) );
delete_option( Mailhouse_Webhooks::REFUSED_OPTION );

// ============================================================================
echo "== Amazon SES through Amazon SNS ==\n";

$sns_key  = openssl_pkey_new( array( 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048 ) );
$sns_csr  = openssl_csr_new( array( 'commonName' => 'sns.amazonaws.com' ), $sns_key, array( 'digest_alg' => 'sha256' ) );
$sns_cert = '';
openssl_x509_export( openssl_csr_sign( $sns_csr, null, $sns_key, 1, array( 'digest_alg' => 'sha256' ) ), $sns_cert );

$cert_url = 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-' . md5( (string) wp_rand() ) . '.pem';
$topic    = 'arn:aws:sns:us-east-1:123456789012:mailhouse-bounces';

$GLOBALS['mh_http']['routes'][ $cert_url ] = array( 200, $sns_cert );

/**
 * An SNS message, signed as SNS signs it.
 *
 * @param array  $fields  Type-specific fields (Type, Message, ...).
 * @param string $version SignatureVersion.
 * @param array  $tweak   Fields to change after signing.
 * @return string Body.
 */
function mh_sns( array $fields, $version = '2', array $tweak = array() ) {
	global $sns_key, $cert_url, $topic;

	$message = array_merge(
		array(
			'MessageId'        => wp_generate_uuid4(),
			'TopicArn'         => $topic,
			'Timestamp'        => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
			'SignatureVersion' => $version,
			'SigningCertURL'   => $cert_url,
		),
		$fields
	);

	$order = 'Notification' === $message['Type']
		? array( 'Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type' )
		: array( 'Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type' );

	$signed = '';

	foreach ( $order as $name ) {
		if ( isset( $message[ $name ] ) ) {
			$signed .= $name . "\n" . $message[ $name ] . "\n";
		}
	}

	openssl_sign( $signed, $signature, $sns_key, '1' === $version ? OPENSSL_ALGO_SHA1 : OPENSSL_ALGO_SHA256 );

	$message['Signature'] = base64_encode( $signature ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

	return (string) wp_json_encode( array_merge( $message, $tweak ) );
}

/**
 * An SNS Notification carrying an SES report.
 *
 * @param array  $report  The SES report.
 * @param string $version SignatureVersion.
 * @param array  $tweak   Fields to change after signing.
 * @return string Body.
 */
function mh_ses( array $report, $version = '2', array $tweak = array() ) {
	return mh_sns(
		array(
			'Type'    => 'Notification',
			'Message' => (string) wp_json_encode( $report ),
		),
		$version,
		$tweak
	);
}

Mailhouse_Settings::set( array( 'webhook_ses_topic' => $topic ) );
Mailhouse_Settings::flush();

check( 'the topic is read back', array( $topic ) === Mailhouse_Webhooks::ses_topics() );

// A subscription confirmation.
$subscribe = 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription&TopicArn=' . rawurlencode( $topic ) . '&Token=2336412f37fb687f5d51e6e2425f004aed';

$GLOBALS['mh_http']['routes']['https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription'] = array( 200, '<ConfirmSubscriptionResponse/>' );

$confirmation = array(
	'Type'         => 'SubscriptionConfirmation',
	'Token'        => '2336412f37fb687f5d51e6e2425f004aed',
	'Message'      => 'You have chosen to subscribe to the topic ' . $topic . ".\nTo confirm the subscription, visit the SubscribeURL included in this message.",
	'SubscribeURL' => $subscribe,
);

list( $result ) = mh_run( 'ses', mh_sns( $confirmation ) );
check( 'a signed subscription confirmation is confirmed', is_array( $result ) && 'subscription confirmed' === $result['said'], mh_said( $result ) );
check( 'by visiting the SubscribeURL, once', 1 === mh_calls_to( 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription' ) );
check( 'and the topic is noted as confirmed', isset( get_option( 'mailhouse_ses_subscriptions' )[ $topic ] ) );
check( 'the certificate was fetched once', 1 === mh_calls_to( $cert_url ) );

list( $result ) = mh_run( 'ses', mh_sns( array_merge( $confirmation, array( 'SubscribeURL' => 'https://evil.example.com/?Action=ConfirmSubscription&TopicArn=' . rawurlencode( $topic ) ) ) ) );
check( 'a confirmation pointing anywhere but SNS is not followed', mh_refused( $result, 'mailhouse_sns_subscribe' ) && 0 === mh_calls_to( 'https://evil.example.com' ), mh_said( $result ) );

list( $result ) = mh_run( 'ses', mh_sns( array_merge( $confirmation, array( 'SubscribeURL' => 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription&TopicArn=' . rawurlencode( 'arn:aws:sns:us-east-1:999999999999:theirs' ) ) ) ) );
check( 'nor one confirming some other topic', mh_refused( $result, 'mailhouse_sns_subscribe' ) );

list( $result ) = mh_run( 'ses', mh_sns( $confirmation, '2', array( 'Token' => 'changed' ) ) );
check( 'a confirmation changed after signing is refused', mh_refused( $result, 'mailhouse_signature' ) );

$calls = mh_calls_to( 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription' );
list( $result ) = mh_run( 'ses', mh_sns( array_merge( $confirmation, array( 'TopicArn' => 'arn:aws:sns:us-east-1:999999999999:theirs', 'SubscribeURL' => 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription&TopicArn=' . rawurlencode( 'arn:aws:sns:us-east-1:999999999999:theirs' ) ) ) ) );
check( 'a confirmation for a topic that is not this site\'s is refused, and not confirmed', mh_refused( $result, 'mailhouse_signature' ) && $calls === mh_calls_to( 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription' ) );

list( $result ) = mh_run( 'ses', mh_sns( array( 'Type' => 'UnsubscribeConfirmation', 'Token' => 't', 'Message' => 'You have chosen to deactivate subscription', 'SubscribeURL' => $subscribe ) ) );
check( 'an unsubscribe confirmation is acknowledged and not acted on', is_array( $result ) && 'noted' === $result['said'] && $calls === mh_calls_to( 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription' ), mh_said( $result ) );

// Bounces.
$ses_hard  = mh_sender_fixture( 'ses-hard' );
$ses_hard2 = mh_sender_fixture( 'ses-hard2' );

list( $result, $seen ) = mh_run(
	'ses',
	mh_ses(
		array(
			'notificationType' => 'Bounce',
			'bounce'           => array(
				'bounceType'        => 'Permanent',
				'bounceSubType'     => 'General',
				'bouncedRecipients' => array(
					array( 'emailAddress' => $ses_hard->email, 'action' => 'failed', 'status' => '5.1.1', 'diagnosticCode' => 'smtp; 550 5.1.1 user unknown' ),
					array( 'emailAddress' => $ses_hard2->email, 'action' => 'failed', 'status' => '5.1.1' ),
				),
				'timestamp'         => '2026-12-29T14:59:38.605Z',
				'feedbackId'        => '000001378603176d-5a4b5ad9-6f30-4198-a8c3-b1eb0c270a1d-000000',
			),
			'mail'             => array(
				'timestamp'   => '2026-12-29T14:59:37.000Z',
				'messageId'   => '000001378603177f-7a5433e7-8edb-42ae-af10-f0181f34d6ee-000000',
				'destination' => array( $ses_hard->email, $ses_hard2->email ),
			),
		)
	)
);

check( 'SES: a permanent bounce (identity notification) is read for every recipient', is_array( $result ) && 2 === $result['received'] && 2 === $result['applied'], mh_said( $result ) );
check( 'and retires both addresses', 'bounced/1' === mh_state( $ses_hard ) && 'bounced/1' === mh_state( $ses_hard2 ) );
check( 'with the message id, the feedback id, the time and SES\'s words', '000001378603177f-7a5433e7-8edb-42ae-af10-f0181f34d6ee-000000' === $seen[0]['message_id'] && '000001378603176d-5a4b5ad9-6f30-4198-a8c3-b1eb0c270a1d-000000' === $seen[0]['event_id'] && strtotime( '2026-12-29T14:59:38.605Z' ) === $seen[0]['occurred_at'] && false !== strpos( $seen[0]['reason'], '550 5.1.1 user unknown' ), wp_json_encode( $seen ) );

$ses_cases = array(
	// bounceType, bounceSubType, expected state after, label.
	array( 'Permanent', 'Suppressed', 'bounced/1', 'on SES\'s global suppression list, which holds only hard bounces, retires the address' ),
	array( 'Permanent', 'OnAccountSuppressionList', 'subscribed/1', 'on the account\'s suppression list, for a reason SES does not give, counts as a soft bounce' ),
	array( 'Permanent', 'OnTenantSuppressionList', 'subscribed/1', 'on the tenant\'s suppression list counts as a soft bounce' ),
	array( 'Permanent', 'EmailValidationSuppressed', 'subscribed/1', 'refused by SES\'s validation counts as a soft bounce' ),
	array( 'Permanent', 'UnsubscribedRecipient', 'unsubscribed/0', 'refused because the reader unsubscribed, unsubscribes' ),
	array( 'Permanent', 'NoEmail', 'bounced/1', 'NoEmail is a hard bounce' ),
	array( 'Transient', 'MailboxFull', 'subscribed/1', 'a full mailbox counts as a soft bounce' ),
	array( 'Transient', 'General', 'subscribed/1', 'a general soft bounce counts' ),
	array( 'Transient', 'MessageTooLarge', 'subscribed/0', 'a message too large is not the address\'s fault: nothing' ),
	array( 'Transient', 'ContentRejected', 'subscribed/0', 'content rejected: nothing' ),
	array( 'Transient', 'AttachmentRejected', 'subscribed/0', 'attachment rejected: nothing' ),
	array( 'Transient', 'AutoReply', 'subscribed/0', 'an auto-reply: nothing' ),
	array( 'Transient', 'CustomTimeoutExceeded', 'subscribed/0', 'the sender\'s own time limit: nothing' ),
	array( 'Undetermined', 'Undetermined', 'subscribed/0', 'undetermined: nothing' ),
);

foreach ( $ses_cases as $case ) {
	$reader = mh_sender_fixture( 'ses-' . strtolower( $case[1] ) );

	// The event-publishing form, as a configuration set sends it.
	mh_run(
		'ses',
		mh_ses(
			array(
				'eventType' => 'Bounce',
				'bounce'    => array(
					'bounceType'        => $case[0],
					'bounceSubType'     => $case[1],
					'bouncedRecipients' => array( array( 'emailAddress' => $reader->email ) ),
					'timestamp'         => gmdate( 'c' ),
					'feedbackId'        => 'fb-' . $case[1],
				),
				'mail'      => array( 'messageId' => 'm-' . $case[1], 'destination' => array( $reader->email ) ),
			)
		)
	);

	check( "SES: {$case[0]}/{$case[1]} {$case[3]}", $case[2] === mh_state( $reader ), mh_state( $reader ) );
}

$ses_spam = mh_sender_fixture( 'ses-spam' );
$ses_ok   = mh_sender_fixture( 'ses-notspam' );

list( $result, $seen ) = mh_run(
	'ses',
	mh_ses(
		array(
			'notificationType' => 'Complaint',
			'complaint'        => array(
				'userAgent'             => 'ExampleCorp Feedback Loop (V0.01)',
				'complainedRecipients'  => array( array( 'emailAddress' => $ses_spam->email ) ),
				'complaintFeedbackType' => 'abuse',
				'arrivalDate'           => '2026-12-29T04:24:21.000-05:00',
				'timestamp'             => '2026-12-29T14:59:38.623Z',
				'feedbackId'            => '000001378603177f-18c07c78-fa81-4a58-9dd1-fedc3cb8f49a-000000',
			),
			'mail'             => array( 'messageId' => 'm-complaint', 'destination' => array( $ses_spam->email ) ),
		)
	)
);
check( 'SES: a complaint unsubscribes', 'unsubscribed/0' === mh_state( $ses_spam ) && 'complaint' === $seen[0]['type'] );

mh_run( 'ses', mh_ses( array( 'notificationType' => 'Complaint', 'complaint' => array( 'complainedRecipients' => array( array( 'emailAddress' => $ses_ok->email ) ), 'complaintFeedbackType' => 'not-spam' ), 'mail' => array( 'messageId' => 'm-ns' ) ) ) );
check( 'SES: a "not-spam" report is no complaint', 'subscribed/0' === mh_state( $ses_ok ) );

$ses_soft = mh_sender_fixture( 'ses-soft' );
mh_run( 'ses', mh_ses( array( 'notificationType' => 'Bounce', 'bounce' => array( 'bounceType' => 'Transient', 'bounceSubType' => 'MailboxFull', 'bouncedRecipients' => array( array( 'emailAddress' => $ses_soft->email ) ) ), 'mail' => array( 'messageId' => 'm1' ) ) ) );
list( $result, $seen ) = mh_run(
	'ses',
	mh_ses(
		array(
			'notificationType' => 'Delivery',
			'delivery'         => array(
				'timestamp'            => '2026-12-29T22:41:01.184Z',
				'processingTimeMillis' => 546,
				'recipients'           => array( $ses_soft->email ),
				'smtpResponse'         => '250 ok:  Message 64111812 accepted',
			),
			'mail'             => array( 'messageId' => 'm-delivered', 'destination' => array( $ses_soft->email ) ),
		)
	)
);
check( 'SES: a delivery clears the soft-bounce count', 'subscribed/0' === mh_state( $ses_soft ) && 'delivered' === $seen[0]['type'] && 'm-delivered' === $seen[0]['message_id'], mh_state( $ses_soft ) );

$ses_unsub = mh_sender_fixture( 'ses-unsub' );
mh_run(
	'ses',
	mh_ses(
		array(
			'eventType'    => 'Subscription',
			'mail'         => array( 'messageId' => 'm-sub', 'destination' => array( $ses_unsub->email ) ),
			'subscription' => array(
				'contactList'         => 'Newsletter',
				'timestamp'           => gmdate( 'c' ),
				'source'              => 'UnsubscribeHeader',
				'newTopicPreferences' => array( 'unsubscribeAll' => true ),
				'oldTopicPreferences' => array( 'unsubscribeAll' => false ),
			),
		)
	)
);
check( 'SES: leaving the SES contact list unsubscribes', 'unsubscribed/0' === mh_state( $ses_unsub ) );

list( $result, $seen ) = mh_run( 'ses', mh_ses( array( 'eventType' => 'DeliveryDelay', 'deliveryDelay' => array( 'delayType' => 'MailboxFull', 'delayedRecipients' => array( array( 'emailAddress' => $ses_unsub->email ) ) ), 'mail' => array( 'messageId' => 'm-d' ) ) ) );
check( 'SES: a delivery delay, an open, a send are nothing', is_array( $result ) && 0 === $result['received'] );

$v1 = mh_sender_fixture( 'ses-v1' );
list( $result ) = mh_run( 'ses', mh_ses( array( 'notificationType' => 'Bounce', 'bounce' => array( 'bounceType' => 'Permanent', 'bounceSubType' => 'General', 'bouncedRecipients' => array( array( 'emailAddress' => $v1->email ) ) ), 'mail' => array( 'messageId' => 'm-v1' ) ), '1' ) );
check( 'SES: SignatureVersion 1 (SHA1) is verified too', is_array( $result ) && 'bounced/1' === mh_state( $v1 ), mh_said( $result ) );

// Bad signatures.
$target = mh_sender_fixture( 'ses-target' );
$report = array( 'notificationType' => 'Bounce', 'bounce' => array( 'bounceType' => 'Permanent', 'bounceSubType' => 'General', 'bouncedRecipients' => array( array( 'emailAddress' => $target->email ) ) ), 'mail' => array( 'messageId' => 'm-t' ) );

$bad = array(
	'a message changed after signing'             => mh_ses( $report, '2', array( 'Message' => str_replace( 'General', 'Generalx', (string) wp_json_encode( $report ) ) ) ),
	'a signature that is not base64'              => mh_ses( $report, '2', array( 'Signature' => '!!!' ) ),
	'a signature from another key'                => str_replace( '"Signature":"', '"Signature":"A', mh_ses( $report ) ),
	'an unknown SignatureVersion'                 => mh_ses( $report, '2', array( 'SignatureVersion' => '3' ) ),
	'a topic that is not this site\'s'            => mh_ses( $report, '2', array( 'TopicArn' => 'arn:aws:sns:us-east-1:999999999999:theirs' ) ),
	'a certificate from anywhere but SNS'         => mh_ses( $report, '2', array( 'SigningCertURL' => 'https://evil.example.com/cert.pem' ) ),
	'a certificate over plain HTTP'               => mh_ses( $report, '2', array( 'SigningCertURL' => str_replace( 'https:', 'http:', $cert_url ) ) ),
	'a certificate that is not a .pem'            => mh_ses( $report, '2', array( 'SigningCertURL' => 'https://sns.us-east-1.amazonaws.com/cert.txt' ) ),
	'a lookalike SNS host'                        => mh_ses( $report, '2', array( 'SigningCertURL' => 'https://sns.us-east-1.amazonaws.com.evil.example/c.pem' ) ),
	'a message from two days ago'                 => mh_ses( $report, '2', array( 'Timestamp' => gmdate( 'Y-m-d\TH:i:s.000\Z', time() - 2 * DAY_IN_SECONDS ) ) ),
	'no signature at all'                         => wp_json_encode( array( 'Type' => 'Notification', 'MessageId' => 'x', 'TopicArn' => $topic, 'Message' => wp_json_encode( $report ), 'Timestamp' => gmdate( 'c' ) ) ),
	// Raw message delivery on the subscription drops the SNS envelope, and
	// with it the signature: SES's JSON alone cannot be checked.
	'raw message delivery (the bare SES report)'  => wp_json_encode( $report ),
);

$GLOBALS['mh_http']['routes']['https://sns.us-east-1.amazonaws.com/cert.txt'] = array( 200, $sns_cert );
$GLOBALS['mh_http']['routes']['https://evil.example.com/cert.pem']             = array( 200, $sns_cert );

foreach ( $bad as $label => $body ) {
	$result = Mailhouse_Webhooks::process( 'ses', $body );
	check( "SES: $label is refused", mh_refused( $result, 'mailhouse_signature' ), mh_said( $result ) );
}

check( 'and the address is untouched by all of them', 'subscribed/0' === mh_state( $target ) );
check( 'no certificate was fetched from anywhere but SNS', 0 === mh_calls_to( 'https://evil.example.com' ) && 0 === mh_calls_to( 'https://sns.us-east-1.amazonaws.com/cert.txt' ) );

$_SERVER['HTTP_X_AMZ_SNS_TOPIC_ARN'] = 'arn:aws:sns:us-east-1:999999999999:theirs';
check( 'SES: a topic header that disagrees with the body is refused', mh_refused( Mailhouse_Webhooks::process( 'ses', mh_ses( $report ) ), 'mailhouse_signature' ) );
unset( $_SERVER['HTTP_X_AMZ_SNS_TOPIC_ARN'] );

Mailhouse_Settings::set( array( 'webhook_ses_topic' => 'arn:aws:sns:eu-west-1:123456789012:other, ' . $topic ) );
Mailhouse_Settings::flush();
check( 'SES: several topics may be named, comma-separated', is_array( Mailhouse_Webhooks::process( 'ses', mh_ses( $report ) ) ) && 'bounced/1' === mh_state( $target ) );

Mailhouse_Settings::set( array( 'webhook_ses_topic' => 'not an arn' ) );
Mailhouse_Settings::flush();
check( 'SES: a topic setting that is not an ARN believes nothing', mh_refused( Mailhouse_Webhooks::process( 'ses', mh_ses( $report ) ), 'mailhouse_signature' ) );

// ============================================================================
echo "== Bird ==\n";

$bird_secret = 'whsec_' . base64_encode( random_bytes( 32 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

Mailhouse_Settings::set( array( 'webhook_bird_secret' => $bird_secret ) );
Mailhouse_Settings::flush();

/**
 * Sign a body as Bird does (Standard Webhooks) and put the headers in place.
 *
 * @param string $body      Body.
 * @param int    $timestamp When.
 * @param string $secret    Secret; the run's by default.
 * @return string
 */
function mh_bird_sign( $body, $timestamp = 0, $secret = '' ) {
	global $bird_secret;

	$secret    = $secret ? $secret : $bird_secret;
	$timestamp = $timestamp ? $timestamp : time();
	$id        = 'evt_' . wp_generate_password( 12, false );
	$key       = base64_decode( substr( $secret, 6 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

	$_SERVER['HTTP_WEBHOOK_ID']        = $id;
	$_SERVER['HTTP_WEBHOOK_TIMESTAMP'] = (string) $timestamp;
	$_SERVER['HTTP_WEBHOOK_SIGNATURE'] = 'v1,' . base64_encode( hash_hmac( 'sha256', $id . '.' . $timestamp . '.' . $body, $key, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

	return $body;
}

/**
 * A Bird event body, as documented.
 *
 * @param string $type  Event type.
 * @param string $email Recipient.
 * @param array  $extra Extra data fields.
 * @return string
 */
function mh_bird( $type, $email, array $extra = array() ) {
	return (string) wp_json_encode(
		array(
			'type'      => $type,
			'timestamp' => '2026-12-29T14:51:47.107Z',
			'data'      => array_merge(
				array(
					'email_id'       => 'em_01ky7qc398fmxraqtxn604zeq9',
					'recipient_id'   => 'er_01ky7qc398fmwsc96nt6anrbqs',
					'workspace_id'   => 'ws_01ky7m21hjffh9s8kq76gyb1xf',
					'recipient'      => $email,
					'recipient_role' => 'to',
					'tags'           => null,
					'metadata'       => null,
					'broadcast_id'   => null,
					'brand_id'       => null,
				),
				$extra
			),
		)
	);
}

$bird_cases = array(
	array( 'email.bounced', array( 'bounce_type' => 'hard', 'bounce_class' => 10, 'bounce_code' => '550', 'bounce_description' => '5.1.1 user unknown', 'sending_ip' => '192.0.2.1' ), 'bounced/1', 'a hard bounce retires the address' ),
	array( 'email.out_of_band_bounce', array( 'bounce_type' => 'hard', 'bounce_class' => 30 ), 'bounced/1', 'an out-of-band hard bounce retires it' ),
	array( 'email.bounced', array( 'bounce_type' => 'soft', 'bounce_class' => 22, 'bounce_code' => '452', 'bounce_description' => 'mailbox full' ), 'subscribed/1', 'a soft bounce counts' ),
	array( 'email.bounced', array( 'bounce_type' => 'block', 'bounce_class' => 51, 'bounce_code' => '554', 'bounce_description' => 'spam block' ), 'subscribed/0', 'a block is not the address\'s fault: nothing' ),
	array( 'email.bounced', array( 'bounce_type' => 'admin', 'bounce_class' => 25 ), 'subscribed/0', 'an admin failure: nothing' ),
	array( 'email.bounced', array( 'bounce_type' => 'undetermined', 'bounce_class' => 1 ), 'subscribed/0', 'undetermined: nothing' ),
	array( 'email.bounced', array( 'bounce_class' => 10 ), 'bounced/1', 'with no bounce_type, the class decides (10: hard)' ),
	array( 'email.bounced', array( 'bounce_class' => 50 ), 'subscribed/0', 'and class 50 is a block' ),
	array( 'email.complained', array( 'feedback_type' => 'abuse' ), 'unsubscribed/0', 'a complaint unsubscribes' ),
	array( 'email.unsubscribed', array(), 'unsubscribed/0', 'a link unsubscribe unsubscribes' ),
	array( 'email.list_unsubscribed', array(), 'unsubscribed/0', 'a List-Unsubscribe unsubscribes' ),
	array( 'email.rejected', array( 'rejection_reason' => 'recipient_suppressed' ), 'subscribed/1', 'Bird refusing a suppressed address (reason not given) counts as a soft bounce' ),
	array( 'email.rejected', array( 'rejection_reason' => 'policy_rejection' ), 'subscribed/0', 'Bird refusing for its policy: nothing' ),
	array( 'email.rejected', array( 'rejection_reason' => 'quota_exceeded' ), 'subscribed/0', 'Bird refusing for the account\'s quota: nothing' ),
	array( 'email.deferred', array( 'bounce_type' => 'soft', 'bounce_class' => 22, 'defer_reason' => 'mailbox full' ), 'subscribed/0', 'a deferral, still being retried: nothing' ),
	array( 'email.opened', array(), 'subscribed/0', 'an open: nothing' ),
);

foreach ( $bird_cases as $case ) {
	$reader = mh_sender_fixture( 'bird' );
	list( $result ) = mh_run( 'bird', mh_bird( $case[0], $reader->email, $case[1] ), 'mh_bird_sign' );
	check( "Bird {$case[0]}: {$case[3]}", is_array( $result ) && $case[2] === mh_state( $reader ), mh_said( $result ) . ' ' . mh_state( $reader ) );
}

$bird_ok = mh_sender_fixture( 'bird-ok' );
mh_run( 'bird', mh_bird( 'email.bounced', $bird_ok->email, array( 'bounce_type' => 'soft', 'bounce_class' => 22 ) ), 'mh_bird_sign' );
list( $result, $seen ) = mh_run( 'bird', mh_bird( 'email.delivered', $bird_ok->email ), 'mh_bird_sign' );
check( 'Bird email.delivered clears the count', 'subscribed/0' === mh_state( $bird_ok ) );
check( 'with the email id, Bird\'s delivery id from the header, and the time', 'em_01ky7qc398fmxraqtxn604zeq9' === $seen[0]['message_id'] && $_SERVER['HTTP_WEBHOOK_ID'] === $seen[0]['event_id'] && strtotime( '2026-12-29T14:51:47.107Z' ) === $seen[0]['occurred_at'], wp_json_encode( $seen ) );

list( $result ) = mh_run( 'bird', wp_json_encode( array( 'type' => 'email.delivered', 'test' => true ) ), 'mh_bird_sign' );
check( 'Bird\'s test ping is accepted, and is no event', is_array( $result ) && 0 === $result['received'], mh_said( $result ) );

$bird_t = mh_sender_fixture( 'bird-t' );
$body   = mh_bird( 'email.bounced', $bird_t->email, array( 'bounce_type' => 'hard' ) );

mh_bird_sign( $body );
check( 'Bird: a body changed after signing is refused', mh_refused( Mailhouse_Webhooks::process( 'bird', str_replace( '"hard"', '"hard" ', $body ) ), 'mailhouse_signature' ) );

mh_bird_sign( $body, 0, 'whsec_' . base64_encode( random_bytes( 32 ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
check( 'Bird: a body signed with another secret is refused', mh_refused( Mailhouse_Webhooks::process( 'bird', $body ), 'mailhouse_signature' ) );

mh_bird_sign( $body, time() - HOUR_IN_SECONDS );
check( 'Bird: a stale signature is refused', mh_refused( Mailhouse_Webhooks::process( 'bird', $body ), 'mailhouse_signature' ) );

mh_bird_sign( $body );
$_SERVER['HTTP_WEBHOOK_SIGNATURE'] = 'v1,bm90IGl0 ' . $_SERVER['HTTP_WEBHOOK_SIGNATURE'];
check( 'Bird: during a secret rotation, either signature may be the good one', is_array( Mailhouse_Webhooks::process( 'bird', $body ) ) && 'bounced/1' === mh_state( $bird_t ) );

unset( $_SERVER['HTTP_WEBHOOK_ID'], $_SERVER['HTTP_WEBHOOK_TIMESTAMP'], $_SERVER['HTTP_WEBHOOK_SIGNATURE'] );
check( 'Bird: no signature headers is refused', mh_refused( Mailhouse_Webhooks::process( 'bird', $body ), 'mailhouse_signature' ) );

// Resend's headers carry nothing for Bird.
$_SERVER['HTTP_SVIX_ID']        = 'msg_x';
$_SERVER['HTTP_SVIX_TIMESTAMP'] = (string) time();
$_SERVER['HTTP_SVIX_SIGNATURE'] = 'v1,' . base64_encode( hash_hmac( 'sha256', 'msg_x.' . time() . '.' . $body, base64_decode( substr( $bird_secret, 6 ) ), true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
check( 'Bird: Svix-named headers are not Bird\'s', mh_refused( Mailhouse_Webhooks::process( 'bird', $body ), 'mailhouse_signature' ) );
unset( $_SERVER['HTTP_SVIX_ID'], $_SERVER['HTTP_SVIX_TIMESTAMP'], $_SERVER['HTTP_SVIX_SIGNATURE'] );

// ============================================================================
echo "== SparkPost (before Bird) ==\n";

/**
 * A SparkPost batch, as its webhooks post one.
 *
 * @param array $events Each: type plus fields.
 * @return string
 */
function mh_sparkpost( array $events ) {
	$batch = array();

	foreach ( $events as $fields ) {
		$wrapper = in_array( $fields['type'], array( 'list_unsubscribe', 'link_unsubscribe' ), true ) ? 'unsubscribe_event' : 'message_event';
		$batch[] = array(
			'msys' => array(
				$wrapper => array_merge(
					array(
						'event_id'        => (string) wp_rand( 100000000, 999999999 ),
						'message_id'      => '000443ee14578172be22',
						'transmission_id' => '65832150921904138',
						'timestamp'       => '1767020000',
						'raw_reason'      => '',
					),
					$fields
				),
			),
		);
	}

	return (string) wp_json_encode( $batch );
}

$sp = array();

foreach ( array( 'hard', 'soft', 'block', 'admin', 'oob', 'spam', 'unsub', 'policy', 'delay', 'ok' ) as $slug ) {
	$sp[ $slug ] = mh_sender_fixture( 'sp-' . $slug );
}

Mailhouse_Subscribers::update( (int) $sp['ok']->id, array( 'bounces' => 2 ) );

list( $result, $seen ) = mh_run(
	'sparkpost',
	mh_sparkpost(
		array(
			array( 'type' => 'bounce', 'rcpt_to' => $sp['hard']->email, 'bounce_class' => '10', 'error_code' => '550', 'raw_reason' => '550 5.1.1 user unknown' ),
			array( 'type' => 'bounce', 'rcpt_to' => $sp['soft']->email, 'bounce_class' => '22', 'raw_reason' => '452 mailbox full' ),
			array( 'type' => 'bounce', 'rcpt_to' => $sp['block']->email, 'bounce_class' => '51', 'raw_reason' => 'MAIL REFUSED - IP is in black list' ),
			array( 'type' => 'bounce', 'rcpt_to' => $sp['admin']->email, 'bounce_class' => '25', 'raw_reason' => 'suppressed' ),
			array( 'type' => 'out_of_band', 'rcpt_to' => $sp['oob']->email, 'bounce_class' => '30' ),
			array( 'type' => 'spam_complaint', 'rcpt_to' => $sp['spam']->email, 'fbtype' => 'abuse' ),
			array( 'type' => 'link_unsubscribe', 'rcpt_to' => $sp['unsub']->email ),
			array( 'type' => 'policy_rejection', 'rcpt_to' => $sp['policy']->email, 'bounce_class' => '25', 'reason' => 'recipient on suppression list' ),
			array( 'type' => 'delay', 'rcpt_to' => $sp['delay']->email, 'bounce_class' => '21' ),
			array( 'type' => 'delivery', 'rcpt_to' => $sp['ok']->email ),
			array( 'type' => 'open', 'rcpt_to' => $sp['ok']->email ),
		)
	)
);

check( 'SparkPost: a batch is accepted on the URL key alone (SparkPost cannot sign)', is_array( $result ), mh_said( $result ) );
check( 'SparkPost: class 10 retires the address', 'bounced/1' === mh_state( $sp['hard'] ) );
check( 'SparkPost: class 22 (mailbox full) counts as soft', 'subscribed/1' === mh_state( $sp['soft'] ) );
check( 'SparkPost: class 51 (spam block) is nothing', 'subscribed/0' === mh_state( $sp['block'] ) );
check( 'SparkPost: class 25 (admin) is nothing', 'subscribed/0' === mh_state( $sp['admin'] ) );
check( 'SparkPost: an out-of-band class 30 retires the address', 'bounced/1' === mh_state( $sp['oob'] ) );
check( 'SparkPost: a spam complaint unsubscribes', 'unsubscribed/0' === mh_state( $sp['spam'] ) );
check( 'SparkPost: a link unsubscribe unsubscribes', 'unsubscribed/0' === mh_state( $sp['unsub'] ) );
check( 'SparkPost: a policy rejection, whose reason it does not classify, is nothing', 'subscribed/0' === mh_state( $sp['policy'] ) );
check( 'SparkPost: a delay is nothing', 'subscribed/0' === mh_state( $sp['delay'] ) );
check( 'SparkPost: a delivery clears the count', 'subscribed/0' === mh_state( $sp['ok'] ) );
check( 'SparkPost: matched by the transmission id the send call returned, and the event id', '65832150921904138' === $seen[0]['message_id'] && '' !== $seen[0]['event_id'] && 1767020000 === $seen[0]['occurred_at'] && false !== strpos( $seen[0]['reason'], 'user unknown' ), wp_json_encode( $seen[0] ) );
check( 'SparkPost: opens, delays, blocks and policy rejections are dropped', 6 === count( $seen ), (string) count( $seen ) );

list( $result ) = mh_run( 'sparkpost', wp_json_encode( array( array( 'msys' => array() ) ) ) );
check( 'SparkPost: its validation ping (an empty msys) is accepted and is no event', is_array( $result ) && 0 === $result['received'] );

// ============================================================================
echo "== MailChannels ==\n";

$mc_pair   = sodium_crypto_sign_keypair();
$mc_secret = sodium_crypto_sign_secretkey( $mc_pair );
$mc_public = sodium_crypto_sign_publickey( $mc_pair );
$mc_pem    = "-----BEGIN PUBLIC KEY-----\n" . base64_encode( hex2bin( '302a300506032b6570032100' ) . $mc_public ) . "\n-----END PUBLIC KEY-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

$GLOBALS['mh_http']['routes']['https://api.mailchannels.net/tx/v1/webhook/public-key?id=mckey'] = array( 200, wp_json_encode( array( 'id' => 'mckey', 'key' => $mc_pem ) ) );

check( 'an Ed25519 key is read from PEM', $mc_public === Mailhouse_Webhooks::ed25519_raw( $mc_pem ) );
check( 'and from raw base64', $mc_public === Mailhouse_Webhooks::ed25519_raw( base64_encode( $mc_public ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
check( 'and anything else is no key', '' === Mailhouse_Webhooks::ed25519_raw( base64_encode( random_bytes( 40 ) ) ) && '' === Mailhouse_Webhooks::ed25519_raw( 'not base64 !!' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

/**
 * Sign a body as MailChannels does (RFC 9421, Ed25519 over Content-Digest).
 *
 * @param string $body    Body.
 * @param array  $options created, keyid, secret, digest_of.
 * @return string
 */
function mh_mc_sign( $body, array $options = array() ) {
	global $mc_secret;

	$options = array_merge(
		array(
			'created'   => time(),
			'keyid'     => 'mckey',
			'secret'    => $mc_secret,
			'digest_of' => $body,
			'label'     => 'sig_' . time(),
		),
		$options
	);

	$digest = 'sha-256=:' . base64_encode( hash( 'sha256', $options['digest_of'], true ) ) . ':'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	$params = '("content-digest");created=' . $options['created'] . ';alg="ed25519";keyid="' . $options['keyid'] . '"';
	$base   = '"content-digest": ' . $digest . "\n" . '"@signature-params": ' . $params;

	$_SERVER['HTTP_CONTENT_DIGEST']  = $digest;
	$_SERVER['HTTP_SIGNATURE_INPUT'] = $options['label'] . '=' . $params;
	$_SERVER['HTTP_SIGNATURE']       = $options['label'] . '=:' . base64_encode( sodium_crypto_sign_detached( $base, $options['secret'] ) ) . ':'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

	return $body;
}

/**
 * A MailChannels batch.
 *
 * @param array $events Each: event, recipients and any other fields.
 * @return string
 */
function mh_mc( array $events ) {
	$batch = array();

	foreach ( $events as $fields ) {
		$batch[] = array_merge(
			array(
				// The sender, not the reader.
				'email'           => 'news@example.org',
				'customer_handle' => 'abc123',
				'timestamp'       => 1767020000,
				'request_id'      => 'wBLWrCnK0Z965pf-cgxhNg8bo5s=',
				'smtp_id'         => '<a1b2c3@example.org>',
			),
			$fields
		);
	}

	return (string) wp_json_encode( $batch );
}

$mc = array();

foreach ( array( 'hard', 'block', 'soft', 'dropped', 'spam', 'unsub', 'ok', 'pair1', 'pair2' ) as $slug ) {
	$mc[ $slug ] = mh_sender_fixture( 'mc-' . $slug );
}

Mailhouse_Subscribers::update( (int) $mc['ok']->id, array( 'bounces' => 1 ) );

$sender = mh_sender_fixture( 'mc-sender' );

list( $result, $seen ) = mh_run(
	'mailchannels',
	mh_mc(
		array(
			array( 'event' => 'hard-bounced', 'recipients' => array( $mc['hard']->email ), 'status' => '5.1.1', 'reason' => 'mailbox does not exist', 'email' => $sender->email ),
			array( 'event' => 'hard-bounced', 'recipients' => array( $mc['block']->email ), 'status' => '5.7.1', 'reason' => 'message rejected due to policy' ),
			array( 'event' => 'soft-bounced', 'recipients' => array( $mc['soft']->email ), 'status' => '4.2.2', 'reason' => 'mailbox full' ),
			array( 'event' => 'dropped', 'recipients' => array( $mc['dropped']->email ), 'reason' => 'processing error' ),
			array( 'event' => 'complained', 'recipients' => array( $mc['spam']->email ) ),
			array( 'event' => 'unsubscribed', 'recipients' => array( $mc['unsub']->email ) ),
			array( 'event' => 'delivered', 'recipients' => array( $mc['ok']->email ) ),
			array( 'event' => 'hard-bounced', 'recipients' => array( $mc['pair1']->email, $mc['pair2']->email ), 'status' => '5.1.1' ),
			array( 'event' => 'open', 'recipients' => array( $mc['ok']->email ) ),
		)
	),
	'mh_mc_sign'
);

check( 'MailChannels: a signed batch is accepted', is_array( $result ), mh_said( $result ) );
check( 'MailChannels: a hard bounce retires the reader', 'bounced/1' === mh_state( $mc['hard'] ) );
check( 'MailChannels: and not the sender named in `email`', 'subscribed/0' === mh_state( $sender ) );
check( 'MailChannels: a hard bounce for policy (5.7.1) is the sender\'s, nothing', 'subscribed/0' === mh_state( $mc['block'] ) );
check( 'MailChannels: a soft bounce it is still retrying is nothing', 'subscribed/0' === mh_state( $mc['soft'] ) );
check( 'MailChannels: dropped (its own processing error) is nothing', 'subscribed/0' === mh_state( $mc['dropped'] ) );
check( 'MailChannels: a complaint unsubscribes', 'unsubscribed/0' === mh_state( $mc['spam'] ) );
check( 'MailChannels: an unsubscribe unsubscribes', 'unsubscribed/0' === mh_state( $mc['unsub'] ) );
check( 'MailChannels: a delivery clears the count', 'subscribed/0' === mh_state( $mc['ok'] ) );
check( 'MailChannels: a report about a message to two people retires neither', 'subscribed/0' === mh_state( $mc['pair1'] ) && 'subscribed/0' === mh_state( $mc['pair2'] ) );
check( 'MailChannels: the Message-Id and time are kept', 'a1b2c3@example.org' === $seen[0]['message_id'] && 1767020000 === $seen[0]['occurred_at'], wp_json_encode( $seen[0] ) );
check( 'MailChannels: the key was fetched once, by its id', 1 === mh_calls_to( 'https://api.mailchannels.net/tx/v1/webhook/public-key?id=mckey' ) );

list( $result ) = mh_run( 'mailchannels', mh_mc( array( array( 'event' => 'test', 'email' => 'test@mailchannels.com' ) ) ), 'mh_mc_sign' );
check( 'MailChannels: the test event is accepted, from the kept key, and is no event', is_array( $result ) && 0 === $result['received'] && 1 === mh_calls_to( 'https://api.mailchannels.net/tx/v1/webhook/public-key?id=mckey' ), mh_said( $result ) );

$mc_t = mh_sender_fixture( 'mc-t' );
$body = mh_mc( array( array( 'event' => 'hard-bounced', 'recipients' => array( $mc_t->email ), 'status' => '5.1.1' ) ) );

mh_mc_sign( $body );
check( 'MailChannels: a body changed after signing is refused (the digest no longer matches)', mh_refused( Mailhouse_Webhooks::process( 'mailchannels', str_replace( '5.1.1', '5.1.2', $body ) ), 'mailhouse_signature' ) );

mh_mc_sign( str_replace( '5.1.1', '5.1.2', $body ), array( 'digest_of' => $body ) );
$_SERVER['HTTP_CONTENT_DIGEST'] = 'sha-256=:' . base64_encode( hash( 'sha256', str_replace( '5.1.1', '5.1.2', $body ), true ) ) . ':'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
check( 'MailChannels: a new digest over a changed body, under the old signature, is refused', mh_refused( Mailhouse_Webhooks::process( 'mailchannels', str_replace( '5.1.1', '5.1.2', $body ) ), 'mailhouse_signature' ) );

mh_mc_sign( $body, array( 'secret' => sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() ) ) );
check( 'MailChannels: a signature by another key is refused', mh_refused( Mailhouse_Webhooks::process( 'mailchannels', $body ), 'mailhouse_signature' ) );

mh_mc_sign( $body, array( 'created' => time() - HOUR_IN_SECONDS ) );
check( 'MailChannels: a stale signature is refused', mh_refused( Mailhouse_Webhooks::process( 'mailchannels', $body ), 'mailhouse_signature' ) );

mh_mc_sign( $body );
$_SERVER['HTTP_SIGNATURE_INPUT'] = str_replace( '("content-digest")', '("content-digest" "@method")', $_SERVER['HTTP_SIGNATURE_INPUT'] );
check( 'MailChannels: a signature over other components is not one this endpoint can check', mh_refused( Mailhouse_Webhooks::process( 'mailchannels', $body ), 'mailhouse_signature' ) );

mh_mc_sign( $body, array( 'keyid' => 'unknown-key' ) );
check( 'MailChannels: a key id MailChannels does not publish is refused', mh_refused( Mailhouse_Webhooks::process( 'mailchannels', $body ), 'mailhouse_signature' ) );
Mailhouse_Webhooks::process( 'mailchannels', $body );
check( 'MailChannels: and is asked about once, not on every call', 1 === mh_calls_to( 'https://api.mailchannels.net/tx/v1/webhook/public-key?id=unknown-key' ) );

unset( $_SERVER['HTTP_CONTENT_DIGEST'], $_SERVER['HTTP_SIGNATURE_INPUT'], $_SERVER['HTTP_SIGNATURE'] );
check( 'MailChannels: no signature at all is refused', mh_refused( Mailhouse_Webhooks::process( 'mailchannels', $body ), 'mailhouse_signature' ) );
check( 'MailChannels: and the reader is untouched by all of them', 'subscribed/0' === mh_state( $mc_t ) );

Mailhouse_Settings::set( array( 'webhook_mailchannels_handle' => 'someone-else' ) );
Mailhouse_Settings::flush();
list( $result ) = mh_run( 'mailchannels', $body, 'mh_mc_sign' );
check( 'MailChannels: with the account ID set, another account\'s reports are ignored', is_array( $result ) && 0 === $result['received'] && 'subscribed/0' === mh_state( $mc_t ) );

Mailhouse_Settings::set( array( 'webhook_mailchannels_handle' => 'abc123' ) );
Mailhouse_Settings::flush();
mh_run( 'mailchannels', $body, 'mh_mc_sign' );
check( 'MailChannels: and its own are read', 'bounced/1' === mh_state( $mc_t ) );

// ============================================================================
echo "== Mailjet ==\n";

/**
 * A Mailjet event, as documented.
 *
 * @param string $event Event.
 * @param string $email Recipient.
 * @param array  $extra Fields.
 * @return array
 */
function mh_mj( $event, $email, array $extra = array() ) {
	return array_merge(
		array(
			'event'          => $event,
			'time'           => 1767020000,
			'MessageID'      => 19421777396190490,
			'Message_GUID'   => '1ab23cd4-e567-8901-2345-6789f0gh1i2j',
			'email'          => $email,
			'mj_campaign_id' => 7173,
			'mj_contact_id'  => 320,
			'customcampaign' => '',
			'CustomID'       => '',
			'Payload'        => '',
		),
		$extra
	);
}

$mj_cases = array(
	array( 'bounce', array( 'blocked' => false, 'hard_bounce' => true, 'error_related_to' => 'recipient', 'error' => 'user unknown', 'comment' => 'Host or domain name not found' ), 'bounced/1', 'user unknown retires the address' ),
	array( 'bounce', array( 'hard_bounce' => true, 'error_related_to' => 'recipient', 'error' => 'mailbox inactive' ), 'bounced/1', 'mailbox inactive retires it' ),
	array( 'bounce', array( 'hard_bounce' => true, 'error_related_to' => 'domain', 'error' => 'invalid domain' ), 'bounced/1', 'invalid domain retires it' ),
	array( 'bounce', array( 'hard_bounce' => false, 'error_related_to' => 'recipient', 'error' => 'quota exceeded' ), 'subscribed/1', 'quota exceeded counts as soft' ),
	array( 'bounce', array( 'hard_bounce' => false, 'error_related_to' => 'domain', 'error' => 'greylisted' ), 'subscribed/0', 'greylisted is nothing' ),
	array( 'bounce', array( 'hard_bounce' => true, 'error_related_to' => 'domain', 'error' => 'relay/access denied' ), 'subscribed/0', 'relay/access denied is nothing' ),
	array( 'bounce', array( 'hard_bounce' => true, 'error_related_to' => 'spam', 'error' => 'content blocked' ), 'subscribed/0', 'content blocked is nothing' ),
	array( 'bounce', array( 'hard_bounce' => true, 'error_related_to' => 'spam', 'error' => 'sender blocked' ), 'subscribed/0', 'sender blocked is nothing' ),
	array( 'bounce', array( 'hard_bounce' => false, 'error_related_to' => 'system', 'error' => 'connection issue' ), 'subscribed/0', 'a connection issue is nothing' ),
	array( 'blocked', array( 'error_related_to' => 'recipient', 'error' => 'preblocked' ), 'bounced/1', 'blocked, preblocked (bounced before) retires the address' ),
	array( 'blocked', array( 'error_related_to' => 'recipient', 'error' => 'spam reporter' ), 'unsubscribed/0', 'blocked, spam reporter (complained before) unsubscribes' ),
	array( 'blocked', array( 'error_related_to' => 'recipient', 'error' => 'blacklisted' ), 'unsubscribed/0', 'blocked, blacklisted (on the exclusion list) unsubscribes' ),
	array( 'blocked', array( 'error_related_to' => 'mailjet', 'error' => 'duplicate in campaign' ), 'subscribed/0', 'blocked, duplicate in campaign is nothing' ),
	array( 'blocked', array( 'error_related_to' => 'content', 'error' => 'bad or empty template' ), 'subscribed/0', 'blocked, bad template is nothing' ),
	array( 'spam', array( 'source' => 'JMRPP' ), 'unsubscribed/0', 'a spam report unsubscribes' ),
	array( 'unsub', array( 'mj_list_id' => 1, 'ip' => '127.0.0.1', 'geo' => 'FR', 'agent' => 'Mozilla' ), 'unsubscribed/0', 'an unsub unsubscribes' ),
	array( 'open', array( 'ip' => '127.0.0.1' ), 'subscribed/0', 'an open is nothing' ),
);

foreach ( $mj_cases as $case ) {
	$reader = mh_sender_fixture( 'mj' );
	list( $result ) = mh_run( 'mailjet', wp_json_encode( mh_mj( $case[0], $reader->email, $case[1] ) ) );
	check( "Mailjet {$case[0]}: {$case[3]}", is_array( $result ) && $case[2] === mh_state( $reader ), mh_said( $result ) . ' ' . mh_state( $reader ) );
}

$mj_ok = mh_sender_fixture( 'mj-ok' );
$mj_b  = mh_sender_fixture( 'mj-b' );
Mailhouse_Subscribers::update( (int) $mj_ok->id, array( 'bounces' => 2 ) );

// "Group events" on: an array of them.
list( $result, $seen ) = mh_run(
	'mailjet',
	wp_json_encode(
		array(
			mh_mj( 'sent', $mj_ok->email, array( 'mj_message_id' => '19421777396190490', 'smtp_reply' => '250 2.0.0 OK' ) ),
			mh_mj( 'bounce', $mj_b->email, array( 'hard_bounce' => true, 'error_related_to' => 'recipient', 'error' => 'user unknown' ) ),
		)
	)
);
check( 'Mailjet: grouped events are read as a batch', is_array( $result ) && 2 === $result['received'], mh_said( $result ) );
check( 'Mailjet: "sent" (accepted by the receiving server) clears the count', 'subscribed/0' === mh_state( $mj_ok ) );
check( 'Mailjet: matched by the message UUID the send call returned', '1ab23cd4-e567-8901-2345-6789f0gh1i2j' === $seen[0]['message_id'] && 1767020000 === $seen[0]['occurred_at'] );
check( 'Mailjet: Mailjet\'s words are kept', false !== strpos( $seen[1]['reason'], 'recipient: user unknown' ), $seen[1]['reason'] );

// ============================================================================
echo "== Mailchimp Transactional (Mandrill) ==\n";

$mandrill_key = wp_generate_password( 22, false );

Mailhouse_Settings::set( array( 'webhook_mandrill_key' => $mandrill_key ) );
Mailhouse_Settings::flush();

/**
 * A Mandrill webhook body and its signature header.
 *
 * @param array  $events Events.
 * @param string $key    Key; the run's by default.
 * @param string $url    URL signed; the endpoint by default.
 * @return string Form-encoded body.
 */
function mh_md( array $events, $key = '', $url = '' ) {
	global $mandrill_key;

	$json = (string) wp_json_encode( $events );
	$url  = $url ? $url : Mailhouse_Webhooks::url( 'mandrill' );

	$_SERVER['HTTP_X_MANDRILL_SIGNATURE'] = base64_encode( hash_hmac( 'sha1', $url . 'mandrill_events' . $json, $key ? $key : $mandrill_key, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

	return http_build_query( array( 'mandrill_events' => $json ) );
}

/**
 * A Mandrill message event.
 *
 * @param string $event Event.
 * @param string $email Recipient.
 * @param array  $msg   Extra msg fields.
 * @return array
 */
function mh_md_event( $event, $email, array $msg = array() ) {
	return array(
		'event' => $event,
		'_id'   => 'abc123abc123abc123abc123abc123ab',
		'ts'    => 1767020000,
		'msg'   => array_merge(
			array(
				'ts'      => 1767019990,
				'_id'     => 'abc123abc123abc123abc123abc123ab',
				'state'   => 'sent',
				'subject' => 'Newsletter',
				'email'   => $email,
				'sender'  => 'news@example.org',
				'tags'    => array(),
			),
			$msg
		),
	);
}

$md_cases = array(
	array( mh_md_event( 'hard_bounce', '%s', array( 'state' => 'bounced', 'bounce_description' => 'bad_mailbox', 'diag' => 'smtp;550 5.1.1 The email account that you tried to reach does not exist.' ) ), 'bounced/1', 'a hard bounce retires the address' ),
	array( mh_md_event( 'soft_bounce', '%s', array( 'state' => 'soft-bounced', 'bounce_description' => 'mailbox_full', 'diag' => '452 4.2.2 mailbox full' ) ), 'subscribed/1', 'a soft bounce counts' ),
	array( mh_md_event( 'soft_bounce', '%s', array( 'bounce_description' => 'spam_related' ) ), 'subscribed/0', 'a soft bounce Mandrill calls spam related is nothing' ),
	array( mh_md_event( 'hard_bounce', '%s', array( 'bounce_description' => 'content_related' ) ), 'subscribed/0', 'nor a "content related" one' ),
	array( mh_md_event( 'spam', '%s' ), 'unsubscribed/0', 'a spam complaint unsubscribes' ),
	array( mh_md_event( 'unsub', '%s' ), 'unsubscribed/0', 'an unsubscribe unsubscribes' ),
	array( mh_md_event( 'reject', '%s', array( 'state' => 'rejected', 'reject' => array( 'reason' => 'hard-bounce' ) ) ), 'bounced/1', 'refused for a past hard bounce retires the address' ),
	array( mh_md_event( 'reject', '%s', array( 'state' => 'rejected', 'reject' => array( 'reason' => 'spam' ) ) ), 'unsubscribed/0', 'refused for a past complaint unsubscribes' ),
	array( mh_md_event( 'reject', '%s', array( 'state' => 'rejected', 'reject' => array( 'reason' => 'unsub' ) ) ), 'unsubscribed/0', 'refused for an unsubscribe unsubscribes' ),
	array( mh_md_event( 'reject', '%s', array( 'state' => 'rejected', 'reject' => array( 'reason' => 'soft-bounce' ) ) ), 'subscribed/0', 'refused for a day after a soft bounce is nothing' ),
	array( mh_md_event( 'reject', '%s', array( 'state' => 'rejected', 'reject' => array( 'reason' => 'custom' ) ) ), 'subscribed/0', 'refused because somebody added it by hand is nothing' ),
	array( mh_md_event( 'reject', '%s', array( 'state' => 'rejected', 'reject_reason' => 'hard-bounce' ) ), 'bounced/1', 'the reason is read where it sits on the message, too' ),
	array( mh_md_event( 'reject', '%s', array( 'state' => 'rejected' ) ), 'subscribed/0', 'a refusal with no reason is nothing' ),
	array( mh_md_event( 'deferral', '%s' ), 'subscribed/0', 'a deferral is nothing' ),
	array( mh_md_event( 'send', '%s' ), 'subscribed/0', 'a send is nothing' ),
	array( array( 'type' => 'denylist', 'action' => 'add', 'ts' => 1767020000, 'reject' => array( 'email' => '%s', 'reason' => 'spam', 'detail' => '' ) ), 'unsubscribed/0', 'a denylist entry added for spam unsubscribes' ),
	array( array( 'type' => 'denylist', 'action' => 'add', 'ts' => 1767020000, 'reject' => array( 'email' => '%s', 'reason' => 'hard-bounce', 'detail' => '550 5.1.1 User unknown' ) ), 'bounced/1', 'a denylist entry added for a hard bounce retires the address' ),
	array( array( 'type' => 'denylist', 'action' => 'remove', 'ts' => 1767020000, 'reject' => array( 'email' => '%s', 'reason' => 'hard-bounce' ) ), 'subscribed/0', 'a denylist entry removed is nothing' ),
	array( array( 'type' => 'allowlist', 'action' => 'add', 'ts' => 1767020000, 'reject' => array( 'email' => '%s', 'reason' => 'hard-bounce' ) ), 'subscribed/0', 'an allowlist change is nothing' ),
);

foreach ( $md_cases as $case ) {
	$reader = mh_sender_fixture( 'md' );
	$event  = json_decode( str_replace( '%s', $reader->email, (string) wp_json_encode( $case[0] ) ), true );

	list( $result ) = mh_run( 'mandrill', mh_md( array( $event ) ) );
	check( 'Mandrill ' . ( isset( $event['event'] ) ? $event['event'] : $event['type'] . ' ' . $event['action'] ) . ": {$case[2]}", is_array( $result ) && $case[1] === mh_state( $reader ), mh_said( $result ) . ' ' . mh_state( $reader ) );
}

$md_ok = mh_sender_fixture( 'md-ok' );
Mailhouse_Subscribers::update( (int) $md_ok->id, array( 'bounces' => 1 ) );
list( $result, $seen ) = mh_run( 'mandrill', mh_md( array( mh_md_event( 'delivered', $md_ok->email ), mh_md_event( 'open', $md_ok->email ) ) ) );
check( 'Mandrill delivered clears the count', 'subscribed/0' === mh_state( $md_ok ) && 1 === $result['received'], mh_said( $result ) );
check( 'Mandrill: matched by the message id the send call returned, with the time', 'abc123abc123abc123abc123abc123ab' === $seen[0]['message_id'] && 1767020000 === $seen[0]['occurred_at'] );

$md_t   = mh_sender_fixture( 'md-t' );
$events = array( mh_md_event( 'hard_bounce', $md_t->email ) );

$body = mh_md( $events, 'not-the-key' );
check( 'Mandrill: signed with another key is refused', mh_refused( Mailhouse_Webhooks::process( 'mandrill', $body ), 'mailhouse_signature' ) );

$body = mh_md( $events );
check( 'Mandrill: a body changed after signing is refused', mh_refused( Mailhouse_Webhooks::process( 'mandrill', str_replace( 'hard_bounce', 'soft_bounce', $body ) ), 'mailhouse_signature' ) );

$body = mh_md( $events, '', 'https://elsewhere.example.com/hook' );
check( 'Mandrill: signed over some other URL is refused', mh_refused( Mailhouse_Webhooks::process( 'mandrill', $body ), 'mailhouse_signature' ) );

unset( $_SERVER['HTTP_X_MANDRILL_SIGNATURE'] );
check( 'Mandrill: no signature is refused', mh_refused( Mailhouse_Webhooks::process( 'mandrill', http_build_query( array( 'mandrill_events' => wp_json_encode( $events ) ) ) ), 'mailhouse_signature' ) );

$body = mh_md( $events, 'test-webhook' );
check( 'Mandrill: the "test-webhook" key signs nothing with events in it', mh_refused( Mailhouse_Webhooks::process( 'mandrill', $body ), 'mailhouse_signature' ) && 'subscribed/0' === mh_state( $md_t ) );

$body = mh_md( array(), 'test-webhook' );
$result = Mailhouse_Webhooks::process( 'mandrill', $body );
check( 'Mandrill: but its empty test batch is accepted', is_array( $result ) && 0 === $result['received'], mh_said( $result ) );

$_SERVER['HTTP_X_MANDRILL_SIGNATURE'] = base64_encode( hash_hmac( 'sha1', Mailhouse_Webhooks::url( 'mandrill' ) . 'mandrillform' . 'nota', $mandrill_key, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
check( 'Mandrill: a signed form with no mandrill_events is refused as unreadable', mh_refused( Mailhouse_Webhooks::process( 'mandrill', 'not=a&mandrill=form' ), 'mailhouse_json' ) );

// The site behind a proxy sees http; Mandrill signed the https URL typed into it.
$_SERVER['HTTP_HOST']   = 'shop.example.com';
$_SERVER['REQUEST_URI'] = '/?mailhouse_webhook=mandrill&k=' . Mailhouse_Webhooks::key();
$body                   = mh_md( $events, '', 'https://shop.example.com/?mailhouse_webhook=mandrill&k=' . Mailhouse_Webhooks::key() );
check( 'Mandrill: the URL as requested is accepted too', is_array( Mailhouse_Webhooks::process( 'mandrill', $body ) ) && 'bounced/1' === mh_state( $md_t ) );
$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['REQUEST_URI'] = '/';

// ============================================================================
echo "== Mailhouse Central: who may speak ==\n";

Mailhouse_Settings::set( array( 'mailer' => 'smtp', 'campaign_mailer' => '', 'smtp_host' => 'in-v3.mailjet.com' ) );
Mailhouse_Settings::flush();
check( 'newsletters by SMTP to Mailjet: only Mailjet speaks of them', true === Mailhouse_Central_Delivery::may_speak( 'mailjet' ) && false === Mailhouse_Central_Delivery::may_speak( 'brevo' ) );

Mailhouse_Settings::set( array( 'smtp_host' => 'smtp.example.com' ) );
Mailhouse_Settings::flush();
check( 'by SMTP to a server nobody owns: whoever calls, as before', true === Mailhouse_Central_Delivery::may_speak( 'mailjet' ) && true === Mailhouse_Central_Delivery::may_speak( 'brevo' ) );

Mailhouse_Settings::set( array( 'mailer' => 'sparkpost' ) );
Mailhouse_Settings::flush();
check( 'through the SparkPost transport: only SparkPost', true === Mailhouse_Central_Delivery::may_speak( 'sparkpost' ) && false === Mailhouse_Central_Delivery::may_speak( 'bird' ) );

// ============================================================================
echo "\n== Cleanup ==\n";

Mailhouse_Subscribers::delete( $created );

update_option( 'mailhouse_settings', $saved_settings );
update_option( 'mailhouse_webhook_key', $saved_key );
delete_option( Mailhouse_Webhooks::REFUSED_OPTION );
delete_option( Mailhouse_Webhooks::MAILCHANNELS_KEYS_OPTION );
delete_option( 'mailhouse_ses_subscriptions' );
delete_transient( 'mailhouse_sns_cert_' . md5( $cert_url ) );
delete_transient( 'mailhouse_mc_key_miss_' . md5( 'unknown-key' ) );
Mailhouse_Settings::flush();
Mailhouse_Log::clear();

echo "  cleaned up\n";

mailhouse_test_results();
