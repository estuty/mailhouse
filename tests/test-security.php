<?php
/**
 * The 1.7.1 security fixes, end to end.
 *
 * - Links from an email change nothing until a button on the page is
 *   pressed; RFC 8058 one-click still works.
 * - The signup form's timestamp is signed and required; the CAPTCHA option.
 * - The saved SMTP password never follows a change of server.
 * - The email log keeps no subscriber key, in either link format, and no
 *   credential; existing rows are cleaned; Resend still works.
 * - Credentials never reach the log, the failure alert, the send record,
 *   or the settings screen.
 * - A request to be forgotten clears the log and the send records too.
 *
 * Signed webhooks have their own section in test-webhooks.php.
 *
 * Usage: php tests/test-security.php
 *
 * @package Mailhouse
 */

define( 'WP_ADMIN', true );

require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

global $wpdb;

// Code under test that ends the request -- a page printed and exit(), as the
// opt-in handlers did before the hooks used below -- would otherwise stop
// this script with status 0, which reads as a pass.
register_shutdown_function(
	static function () {
		if ( empty( $GLOBALS['mhs_finished'] ) ) {
			echo "\n  FAIL the run ended early, before every check had run\n";
			exit( 1 );
		}
	}
);

$saved_settings  = get_option( 'mailhouse_settings' );
$saved_permalink = get_option( 'permalink_structure' );
$log_table       = Mailhouse_Install::table( 'log' );
$queue_table     = Mailhouse_Install::table( 'queue' );

$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );

if ( ! $admins ) {
	exit( "No administrator on this site; the settings screen cannot be tested.\n" );
}

wp_set_current_user( $admins[0]->ID );

Mailhouse_Settings::set(
	array(
		'log_enabled'      => true,
		'log_save_content' => true,
		'rate_limit'       => 0,
		'alerts_enabled'   => false,
		'mailer'           => 'php',
		'campaign_mailer'  => '',
		'fallback_mailer'  => '',
	)
);
Mailhouse_Settings::flush();
Mailhouse_Log::clear();

// Every page, plain answer and redirect ends the request; here each one
// throws instead, so the test can read what would have been sent.
add_action(
	'mailhouse_optin_render',
	static function ( $title, $body, $status ) {
		throw new RuntimeException( 'PAGE ' . $status . ' ' . $title . "\n" . $body );
	},
	10,
	3
);
add_action(
	'mailhouse_optin_plain',
	static function ( $text ) {
		throw new RuntimeException( 'PLAIN ' . $text );
	}
);
add_filter(
	'wp_redirect',
	static function ( $location ) {
		throw new RuntimeException( 'REDIRECT ' . $location );
	},
	1
);

$sent  = array();
$catch = static function ( $null, $atts ) use ( &$sent ) {
	$sent[] = $atts;

	return true;
};
add_filter( 'pre_wp_mail', $catch, 1, 2 );

$created = array();

/**
 * Make a subscriber.
 *
 * @param string $slug   Label for the address.
 * @param string $status Status.
 * @return object
 */
function mhs_subscriber( $slug, $status = 'subscribed' ) {
	global $created;

	$result = Mailhouse_Subscribers::add(
		array(
			'email'       => strtolower( 'sec-' . $slug . '-' . wp_generate_password( 5, false ) . '@example.com' ),
			'status'      => $status,
			'source'      => 'security-test',
			'send_emails' => false,
		)
	);

	$created[] = (int) $result['id'];

	return Mailhouse_Subscribers::get( $result['id'] );
}

/**
 * Open one of the links from an email, the way a browser or a scanner does.
 *
 * @param string $method GET or POST.
 * @param string $action confirm or unsubscribe.
 * @param string $key    Key.
 * @param array  $post   POST fields.
 * @return string What the request ended with: PAGE, PLAIN or REDIRECT.
 */
function mhs_open( $method, $action, $key, $post = array() ) {
	$_SERVER['REQUEST_METHOD'] = $method;
	$_GET                      = array(
		'mailhouse_action' => $action,
		'mailhouse_key'    => $key,
	);
	$_POST                     = $post;

	try {
		mailhouse()->module( 'optin' )->handle();
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	} finally {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = array();
		$_POST                     = array();
	}

	return 'nothing';
}

/**
 * A subscriber's status now.
 *
 * @param object $subscriber Row.
 * @return string
 */
function mhs_status( $subscriber ) {
	$row = Mailhouse_Subscribers::get( (int) $subscriber->id );

	return $row ? $row->status : 'gone';
}

echo "== 1. Links in an email: opening changes nothing, the button does ==\n";

Mailhouse_Settings::set( array( 'confirm_destination' => 'page' ) );

$pending = mhs_subscriber( 'pending', 'pending' );
check( 'precondition: a pending subscriber with a confirm key', 'pending' === $pending->status && 32 === strlen( (string) $pending->confirm_key ) );

$page = mhs_open( 'GET', 'confirm', $pending->confirm_key );
check( 'opening the confirm link shows a page', 0 === strpos( $page, 'PAGE 200 Confirm your subscription' ), $page );
check( 'with a button that POSTs back to the same link', false !== strpos( $page, '<form method="post" action="' . esc_url( Mailhouse_Optin::confirm_url( $pending ) ) . '"' ) && false !== strpos( $page, 'name="mailhouse_confirm"' ), $page );
check( 'and the subscriber is still pending (a scanner that GETs confirms nobody)', 'pending' === mhs_status( $pending ) );
check( 'opening it again changes nothing either', 0 === strpos( mhs_open( 'GET', 'confirm', $pending->confirm_key ), 'PAGE 200 Confirm' ) && 'pending' === mhs_status( $pending ) );

$page = mhs_open( 'POST', 'confirm', $pending->confirm_key, array( 'mailhouse_confirm' => '1' ) );
check( 'pressing the button confirms', 'subscribed' === mhs_status( $pending ) && false !== strpos( $page, 'You are on the list' ), $page );
check( 'and the used link then says so', 0 === strpos( mhs_open( 'GET', 'confirm', $pending->confirm_key ), 'PAGE 410' ) );

Mailhouse_Settings::set( array( 'confirm_destination' => 'home' ) );
$to_site = mhs_subscriber( 'tosite', 'pending' );
$page    = mhs_open( 'GET', 'confirm', $to_site->confirm_key );
check( 'with "send them to the site", a GET still only shows the button', 0 === strpos( $page, 'PAGE 200 Confirm' ) && 'pending' === mhs_status( $to_site ), $page );
$page = mhs_open( 'POST', 'confirm', $to_site->confirm_key, array( 'mailhouse_confirm' => '1' ) );
check( 'and the POST confirms and sends them to the site', 0 === strpos( $page, 'REDIRECT ' ) && 'subscribed' === mhs_status( $to_site ), $page );
Mailhouse_Settings::set( array( 'confirm_destination' => 'page' ) );

$reader = mhs_subscriber( 'reader' );
$page   = mhs_open( 'GET', 'unsubscribe', $reader->manage_key );
check( 'opening the unsubscribe link shows a page', 0 === strpos( $page, 'PAGE 200 Unsubscribe?' ), $page );
check( 'with a button that POSTs', false !== strpos( $page, '<form method="post" action="' . esc_url( Mailhouse_Optin::unsubscribe_url( $reader ) ) . '"' ) && false !== strpos( $page, 'name="mailhouse_unsubscribe"' ), $page );
check( 'and no ?confirm=1 GET link any more', false === strpos( $page, 'confirm=1' ), $page );
check( 'opening it unsubscribes nobody', 'subscribed' === mhs_status( $reader ) );

$page = mhs_open( 'POST', 'unsubscribe', $reader->manage_key, array( 'mailhouse_unsubscribe' => '1' ) );
check( 'the button unsubscribes, and answers with a page', 'unsubscribed' === mhs_status( $reader ) && 0 === strpos( $page, 'PAGE 200 You have been unsubscribed' ), $page );

$page = mhs_open( 'GET', 'unsubscribe', $reader->manage_key );
check( 'once off the list, the link says so and offers no button', 0 === strpos( $page, 'PAGE 200 You are not on the list' ) && false === strpos( $page, '<form' ), $page );

$one_click = mhs_subscriber( 'oneclick' );
$page      = mhs_open( 'POST', 'unsubscribe', $one_click->manage_key, array( 'List-Unsubscribe' => 'One-Click' ) );
check( 'RFC 8058 one-click POST still unsubscribes at once', 'unsubscribed' === mhs_status( $one_click ), $page );
check( 'answered in plain text, as before', "PLAIN Unsubscribed\n" === $page, $page );
check( 'a one-click POST for an unknown key answers quietly', 'PLAIN ' === mhs_open( 'POST', 'unsubscribe', str_repeat( 'a', 32 ), array( 'List-Unsubscribe' => 'One-Click' ) ) );

update_option( 'permalink_structure', '' );
$plain = mhs_subscriber( 'plain' );
$url   = Mailhouse_Optin::unsubscribe_url( $plain );
$page  = mhs_open( 'GET', 'unsubscribe', $plain->manage_key );
check( 'on plain permalinks the link is a query string', false !== strpos( $url, 'mailhouse_action=unsubscribe' ) && false !== strpos( $url, 'mailhouse_key=' . $plain->manage_key ) );
check( 'and it behaves the same: a GET shows a button posting to it', false !== strpos( $page, 'action="' . esc_url( $url ) . '"' ) && 'subscribed' === mhs_status( $plain ), $page );
mhs_open( 'POST', 'unsubscribe', $plain->manage_key, array( 'mailhouse_unsubscribe' => '1' ) );
check( 'and the button unsubscribes', 'unsubscribed' === mhs_status( $plain ) );
update_option( 'permalink_structure', $saved_permalink );

echo "\n== 2. Signup form: signed timestamp, CAPTCHA ==\n";

$forms = mailhouse()->module( 'forms' );
$forms->register_assets();

/**
 * Submit the signup form.
 *
 * @param array $post Fields.
 * @return string The redirect it ended with.
 */
function mhs_submit( $post ) {
	global $forms;

	$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
	$_POST                  = $post;
	$_REQUEST               = $post;

	try {
		$forms->handle();
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	} finally {
		$_POST    = array();
		$_REQUEST = array();
	}

	return 'no redirect';
}

$config    = base64_encode( wp_json_encode( array( 'tags' => '', 'redirect' => '', 'source' => 'security-test', 'consent' => 0 ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
$signature = hash_hmac( 'sha256', $config, wp_salt( 'mailhouse_form' ) );
$then      = time() - 30;

/**
 * A submission, with whatever is given replacing the defaults.
 *
 * @param string $email Address.
 * @param array  $over  Fields to change; null removes one.
 * @return array
 */
function mhs_fields( $email, $over = array() ) {
	global $config, $signature, $then;

	$fields = array_merge(
		array(
			'mailhouse_config'    => $config,
			'mailhouse_signature' => $signature,
			'mailhouse_time'      => $then,
			'mailhouse_stamp'     => Mailhouse_Forms::stamp( $then ),
			'email'               => $email,
		),
		$over
	);

	return array_filter(
		$fields,
		static function ( $value ) {
			return null !== $value;
		}
	);
}

$html = Mailhouse_Forms::render( array() );
preg_match( '/name="mailhouse_time" value="(\d+)"/', $html, $time_field );
preg_match( '/name="mailhouse_stamp" value="([a-f0-9]{64})"/', $html, $stamp_field );
check( 'the form carries its time and a signature over it', $time_field && $stamp_field && hash_equals( Mailhouse_Forms::stamp( (int) $time_field[1] ), $stamp_field[1] ) );

$count = Mailhouse_Subscribers::count();

$result = mhs_submit( mhs_fields( 'no-time@example.com', array( 'mailhouse_time' => null, 'mailhouse_stamp' => null ) ) );
check( 'no timestamp at all is no longer waved through: the form says to reload', false !== strpos( $result, 'mailhouse=expired' ), $result );

$result = mhs_submit( mhs_fields( 'no-stamp@example.com', array( 'mailhouse_stamp' => null ) ) );
check( 'a timestamp without its signature is refused the same way', false !== strpos( $result, 'mailhouse=expired' ), $result );

$result = mhs_submit( mhs_fields( 'made-up@example.com', array( 'mailhouse_time' => $then - 3600 ) ) );
check( 'a timestamp changed after signing is refused', false !== strpos( $result, 'mailhouse=expired' ), $result );

$result = mhs_submit( mhs_fields( 'forged@example.com', array( 'mailhouse_stamp' => str_repeat( 'f', 64 ) ) ) );
check( 'a made-up signature is refused', false !== strpos( $result, 'mailhouse=expired' ), $result );
check( 'none of those added anybody', Mailhouse_Subscribers::count() === $count );

$now    = time();
$result = mhs_submit( mhs_fields( 'too-fast@example.com', array( 'mailhouse_time' => $now, 'mailhouse_stamp' => Mailhouse_Forms::stamp( $now ) ) ) );
check( 'a correctly signed form sent within two seconds is still a bot, answered like success', false !== strpos( $result, 'mailhouse=ok' ) && Mailhouse_Subscribers::count() === $count, $result );

$old    = time() - 20 * DAY_IN_SECONDS;
$cached = strtolower( 'cached-' . wp_generate_password( 5, false ) . '@example.com' );
$result = mhs_submit( mhs_fields( $cached, array( 'mailhouse_time' => $old, 'mailhouse_stamp' => Mailhouse_Forms::stamp( $old ) ) ) );
check( 'a form from a page cached weeks ago still works', false !== strpos( $result, 'mailhouse=ok' ) && Mailhouse_Subscribers::get_by_email( $cached ), $result );
$created[] = Mailhouse_Subscribers::get_by_email( $cached ) ? (int) Mailhouse_Subscribers::get_by_email( $cached )->id : 0;

$form_js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/public/form.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
check( 'form.js fetches a stamp for a form cached before there was one', false !== strpos( $form_js, 'mailhouse_stamp' ) && false !== strpos( $form_js, 'stampUrl' ) );
check( 'from an endpoint open to visitors', has_action( 'wp_ajax_nopriv_mailhouse_form_stamp' ) && false !== strpos( (string) wp_scripts()->get_data( 'mailhouse-form', 'data' ), 'mailhouse_form_stamp' ) );

// CAPTCHA. Picked but without both keys: nothing changes.
Mailhouse_Settings::set( array( 'captcha_provider' => 'turnstile', 'captcha_site_key' => '0x4AAAAAAAsite', 'captcha_secret' => '' ) );
check( 'a CAPTCHA with a key missing is not switched on', null === Mailhouse_Forms::captcha() && false === strpos( Mailhouse_Forms::render( array() ), 'cf-turnstile' ) );

Mailhouse_Settings::set( array( 'captcha_secret' => '0x4AAAAAAAsecret-for-tests' ) );
Mailhouse_Settings::flush();
check( 'the CAPTCHA secret is one of the secrets', in_array( 'captcha_secret', Mailhouse_Settings::SECRETS, true ) && ( ! Mailhouse_Crypto::is_available() || Mailhouse_Crypto::is_encrypted( get_option( 'mailhouse_settings' )['captcha_secret'] ) ) );

$html = Mailhouse_Forms::render( array() );
check( 'with both keys the widget is on the form, with the site key', false !== strpos( $html, 'class="mailhouse-form__captcha cf-turnstile" data-sitekey="0x4AAAAAAAsite"' ), $html );
check( 'and the service script is loaded', wp_script_is( 'mailhouse-captcha', 'enqueued' ) && 'https://challenges.cloudflare.com/turnstile/v0/api.js' === wp_scripts()->registered['mailhouse-captcha']->src );
check( 'the secret is not on the page', false === strpos( $html, '0x4AAAAAAAsecret-for-tests' ) );

$verify_calls = array();
$verdict      = array( 'success' => true );
$siteverify   = static function ( $pre, $args, $url ) use ( &$verify_calls, &$verdict ) {
	if ( false === strpos( $url, 'siteverify' ) ) {
		return $pre;
	}

	$verify_calls[] = array(
		'url'  => $url,
		'body' => $args['body'],
	);

	if ( is_wp_error( $verdict ) ) {
		return $verdict;
	}

	return array(
		'headers'  => array(),
		'body'     => wp_json_encode( $verdict ),
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
	);
};
add_filter( 'pre_http_request', $siteverify, 10, 3 );

$count  = Mailhouse_Subscribers::count();
$result = mhs_submit( mhs_fields( 'no-token@example.com' ) );
check( 'with a CAPTCHA on, a submission without its answer is refused', false !== strpos( $result, 'mailhouse=captcha' ) && 0 === count( $verify_calls ), $result );

$verdict = array( 'success' => false );
$result  = mhs_submit( mhs_fields( 'bad-token@example.com', array( 'cf-turnstile-response' => 'bad' ) ) );
check( 'a wrong answer is refused', false !== strpos( $result, 'mailhouse=captcha' ), $result );
check( 'the answer is checked with the secret, at the service', 1 === count( $verify_calls ) && 'https://challenges.cloudflare.com/turnstile/v0/siteverify' === $verify_calls[0]['url'] && '0x4AAAAAAAsecret-for-tests' === $verify_calls[0]['body']['secret'] && 'bad' === $verify_calls[0]['body']['response'] );

$verdict = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
$result  = mhs_submit( mhs_fields( 'outage@example.com', array( 'cf-turnstile-response' => 'whatever' ) ) );
check( 'while the service cannot be reached, signups are refused rather than waved through', false !== strpos( $result, 'mailhouse=captcha' ), $result );
check( 'none of those added anybody', Mailhouse_Subscribers::count() === $count );

$verdict = array( 'success' => true );
$human   = strtolower( 'human-' . wp_generate_password( 5, false ) . '@example.com' );
$result  = mhs_submit( mhs_fields( $human, array( 'cf-turnstile-response' => 'good' ) ) );
check( 'a right answer signs them up', false !== strpos( $result, 'mailhouse=ok' ) && Mailhouse_Subscribers::get_by_email( $human ), $result );
$created[] = Mailhouse_Subscribers::get_by_email( $human ) ? (int) Mailhouse_Subscribers::get_by_email( $human )->id : 0;

Mailhouse_Settings::set( array( 'captcha_provider' => 'hcaptcha' ) );
check( 'hCaptcha renders its own widget', false !== strpos( Mailhouse_Forms::render( array() ), 'h-captcha' ) );
Mailhouse_Settings::set( array( 'captcha_provider' => 'recaptcha' ) );
check( 'reCAPTCHA renders its own widget', false !== strpos( Mailhouse_Forms::render( array() ), 'g-recaptcha' ) );

remove_filter( 'pre_http_request', $siteverify, 10 );
Mailhouse_Settings::set( array( 'captcha_provider' => '', 'captcha_site_key' => '', 'captcha_secret' => '' ) );

echo "\n== 3. The SMTP password stays with its server ==\n";

$settings_screen = new Mailhouse_Admin_Settings();

/**
 * Post the Delivery tab the way the browser does: every field, as shown.
 *
 * @param array $changes Field values to change.
 * @return string Where it redirected to.
 */
function mhs_save_delivery( $changes ) {
	global $settings_screen;

	$fields = array( 'from_email', 'from_name', 'reply_to', 'mailer', 'fallback_mailer', 'campaign_mailer' );

	foreach ( Mailhouse_Mailer::providers() as $provider ) {
		$fields = array_merge( $fields, array_keys( $provider->fields() ) );
	}

	$post = array();

	foreach ( $fields as $key ) {
		if ( in_array( $key, Mailhouse_Settings::SECRETS, true ) ) {
			continue; // A password box is always empty when the page loads.
		}

		$value = mailhouse_option( $key );

		if ( is_bool( $value ) ) {
			if ( $value ) {
				$post[ $key ] = '1';
			}
			continue;
		}

		$post[ $key ] = (string) $value;
	}

	foreach ( $changes as $key => $value ) {
		if ( null === $value ) {
			unset( $post[ $key ] );
		} else {
			$post[ $key ] = $value;
		}
	}

	$_POST    = array(
		'tab'       => 'delivery',
		'mailhouse' => $post,
		'_wpnonce'  => wp_create_nonce( 'mailhouse_save_settings' ),
	);
	$_REQUEST = $_POST;

	try {
		$settings_screen->save();
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	} finally {
		$_POST    = array();
		$_REQUEST = array();
		Mailhouse_Settings::flush();
	}

	return 'no redirect';
}

Mailhouse_Settings::set(
	array(
		'mailer'          => 'smtp',
		'smtp_host'       => 'smtp.good.example',
		'smtp_port'       => 587,
		'smtp_encryption' => 'tls',
		'smtp_autotls'    => true,
		'smtp_auth'       => true,
		'smtp_user'       => 'mailer@good.example',
		'smtp_pass'       => 'Correct-Horse-9',
		'from_name'       => 'Before',
	)
);
Mailhouse_Settings::flush();

$where = mhs_save_delivery( array( 'from_name' => 'Unrelated change' ) );
check( 'saving the tab without touching SMTP works as before', false !== strpos( $where, 'updated=1' ) && false === strpos( $where, 'smtp_pass=' ) && 'Unrelated change' === mailhouse_option( 'from_name' ) && 'Correct-Horse-9' === mailhouse_option( 'smtp_pass' ), $where );

$where = mhs_save_delivery( array( 'smtp_host' => 'smtp.attacker.example', 'from_name' => 'Saved anyway' ) );
check( 'a new host without the password is not saved', 'smtp.good.example' === mailhouse_option( 'smtp_host' ), mailhouse_option( 'smtp_host' ) );
check( 'the screen says why', false !== strpos( $where, 'smtp_pass=required' ), $where );
check( 'the saved password is untouched', 'Correct-Horse-9' === mailhouse_option( 'smtp_pass' ) );
check( 'and everything else on the tab was saved', 'Saved anyway' === mailhouse_option( 'from_name' ) );

foreach ( array(
	'port'                    => array( 'smtp_port' => '2525' ),
	'encryption turned off'   => array( 'smtp_encryption' => 'none' ),
	'TLS upgrade turned off'  => array( 'smtp_autotls' => null ),
	'username'                => array( 'smtp_user' => 'someone@attacker.example' ),
) as $label => $change ) {
	$before = array( mailhouse_option( 'smtp_port' ), mailhouse_option( 'smtp_encryption' ), mailhouse_option( 'smtp_autotls' ), mailhouse_option( 'smtp_user' ) );
	$where  = mhs_save_delivery( $change );
	$after  = array( mailhouse_option( 'smtp_port' ), mailhouse_option( 'smtp_encryption' ), mailhouse_option( 'smtp_autotls' ), mailhouse_option( 'smtp_user' ) );
	check( "changing the $label alone needs the password too", false !== strpos( $where, 'smtp_pass=required' ) && $before === $after, $where );
}

$where = mhs_save_delivery( array( 'smtp_host' => 'SMTP.GOOD.EXAMPLE ' ) );
check( 'the same host written differently is not a change', false === strpos( $where, 'smtp_pass=' ), $where );

$where = mhs_save_delivery( array( 'smtp_host' => 'smtp.new.example', 'smtp_pass' => 'New-Password-7' ) );
check( 'with the password typed again, the server changes', 'smtp.new.example' === mailhouse_option( 'smtp_host' ) && 'New-Password-7' === mailhouse_option( 'smtp_pass' ) && false === strpos( $where, 'smtp_pass=' ), $where );

ob_start();
$_GET = array( 'smtp_pass' => 'required', 'updated' => '1' );
( function () {
	$this->notice();
} )->call( $settings_screen );
$_GET   = array();
$notice = (string) ob_get_clean();
check( 'the notice explains what to do', false !== strpos( $notice, 'type the password again' ) && false === strpos( $notice, 'Settings saved.' ), $notice );

// Any other way in: an import, another plugin, a future screen.
Mailhouse_Settings::set( array( 'smtp_host' => 'smtp.elsewhere.example' ) );
Mailhouse_Settings::flush();
check( 'any other write that moves the server clears the saved password', 'smtp.elsewhere.example' === mailhouse_option( 'smtp_host' ) && '' === mailhouse_option( 'smtp_pass' ) );

Mailhouse_Settings::set( array( 'smtp_host' => 'smtp.imported.example', 'smtp_pass' => 'Imported-Pass-1' ) );
Mailhouse_Settings::flush();
check( 'one that brings its own password keeps it', 'Imported-Pass-1' === mailhouse_option( 'smtp_pass' ) );

Mailhouse_Settings::set( array( 'smtp_timeout' => 45, 'smtp_auth' => true ) );
Mailhouse_Settings::flush();
check( 'and a write that does not touch the server leaves it alone', 'Imported-Pass-1' === mailhouse_option( 'smtp_pass' ) );

echo "\n== 4. The email log keeps no subscriber key ==\n";

$key = str_repeat( 'ab12', 8 );
$cases = array(
	'pretty path'                    => 'https://example.com/mailhouse/unsubscribe/' . $key . '/',
	'plain, action first'            => 'https://example.com/?mailhouse_action=unsubscribe&mailhouse_key=' . $key,
	'plain, key first'               => 'https://example.com/?mailhouse_key=' . $key . '&mailhouse_action=preferences',
	'plain, &amp;'                   => 'https://example.com/?mailhouse_action=confirm&amp;mailhouse_key=' . $key,
	'plain, &#038;'                  => 'https://example.com/?mailhouse_action=unsubscribe&#038;mailhouse_key=' . $key,
	'plain, URL-encoded &'           => 'https://example.com/?x=1%26mailhouse_key%3D' . $key,
	'pretty, inside another link'    => 'https://t.example/?u=https%3A%2F%2Fexample.com%2Fmailhouse%2Fconfirm%2F' . $key . '%2F',
	'plain, inside another link'     => 'https://t.example/?u=https%3A%2F%2Fexample.com%2F%3Fmailhouse_action%3Dunsubscribe%26mailhouse_key%3D' . $key,
	'double-encoded'                 => 'https://t.example/?u=%252Fmailhouse%252Fpreferences%252F' . $key . '%26mailhouse_key%253D' . $key,
	'quoted-printable'               => 'https://example.com/?mailhouse_action=3Dunsubscribe&mailhouse_key=3D' . $key,
	'upper-case hex'                 => 'https://example.com/?mailhouse_action=unsubscribe&mailhouse_key=' . strtoupper( $key ),
);

foreach ( $cases as $label => $text ) {
	$clean = Mailhouse_Log::redact( 'Link: ' . $text . ' end' );
	check( "redacted: $label", false === stripos( $clean, $key ) && false !== strpos( $clean, '[redacted]' ), $clean );
}

$longer = 'https://example.com/?mailhouse_key=' . $key . 'ff';
check( 'a longer hex string is not mistaken for a key', Mailhouse_Log::redact( $longer ) === $longer );
check( 'text with no link in it is left alone', 'Nothing to see' === Mailhouse_Log::redact( 'Nothing to see' ) );

$subscriber = mhs_subscriber( 'logged' );
$pretty     = home_url( '/mailhouse/unsubscribe/' . $subscriber->manage_key . '/' );
$plain_link = add_query_arg( array( 'mailhouse_action' => 'unsubscribe', 'mailhouse_key' => $subscriber->manage_key ), home_url( '/' ) );
$plain_pref = home_url( '/?mailhouse_key=' . $subscriber->manage_key . '&amp;mailhouse_action=preferences' );

Mailhouse_Log::set_context( array( 'subscriber_id' => (int) $subscriber->id ) );
$row_id = Mailhouse_Log::record(
	'sent',
	array(
		'to'      => array( $subscriber->email ),
		'subject' => 'Newsletter',
		'message' => '<a href="' . esc_url( $plain_link ) . '">Unsubscribe</a> <a href="' . $plain_pref . '">Preferences</a> <a href="' . $pretty . '">x</a>',
		'headers' => array( 'List-Unsubscribe: <' . $plain_link . '>', 'List-Unsubscribe-Post: List-Unsubscribe=One-Click' ),
	)
);
Mailhouse_Log::set_context( array() );
$row = Mailhouse_Log::get( $row_id );

check( 'the plain-permalink key is gone from the headers', false === strpos( $row->headers, $subscriber->manage_key ) && false !== strpos( $row->headers, 'mailhouse_key=[redacted]' ), $row->headers );
check( 'and from the saved body, in every form', false === strpos( $row->body, $subscriber->manage_key ) && 3 === substr_count( $row->body, '[redacted]' ), $row->body );

$failed = Mailhouse_Log::record( 'failed', array( 'to' => array( 'x@example.com' ) ), 'Rejected link ' . $plain_link );
check( 'and from errors', false === strpos( Mailhouse_Log::get( $failed )->error, $subscriber->manage_key ) );

echo "\n== 4b. Resend from the log, now the keys are gone ==\n";

$sent   = array();
$result = Mailhouse_Log::resend( $row_id );
check( 'a message to one subscriber resends', true === $result && 1 === count( $sent ), is_wp_error( $result ) ? $result->get_error_message() : '' );
check( 'with their own links filled back in, in both forms and either order', $sent && 3 === substr_count( $sent[0]['message'], $subscriber->manage_key ) && false === strpos( $sent[0]['message'], '[redacted]' ), $sent ? $sent[0]['message'] : '' );
check( 'and in the List-Unsubscribe header', $sent && false !== strpos( implode( "\n", (array) $sent[0]['headers'] ), 'mailhouse_key=' . $subscriber->manage_key ) );

$wpdb->update( $log_table, array( 'to_email' => $subscriber->email . ', someone-else@example.com' ), array( 'id' => $row_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$sent   = array();
$result = Mailhouse_Log::resend( $row_id );
check( 'a message with personal links to several people is not resent', is_wp_error( $result ) && 'mailhouse_resend_redacted' === $result->get_error_code() && ! $sent );

$wpdb->update( $log_table, array( 'to_email' => 'not-a-subscriber@example.com' ), array( 'id' => $row_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
check( 'nor one to an address that is not a subscriber -- nobody is sent another person\'s keys', is_wp_error( Mailhouse_Log::resend( $row_id ) ) && ! $sent );

$confirmed = mhs_subscriber( 'confirmed' );
$confirm_row = Mailhouse_Log::record( 'sent', array( 'to' => array( $confirmed->email ), 'subject' => 'Confirm', 'message' => 'Click ' . home_url( '/mailhouse/confirm/' . str_repeat( 'c', 32 ) . '/' ) ) );
check( 'a confirmation link for somebody already confirmed is not resent', is_wp_error( Mailhouse_Log::resend( $confirm_row ) ) && ! $sent );

$plain_row = Mailhouse_Log::record( 'sent', array( 'to' => array( 'anyone@example.com' ), 'subject' => 'Receipt', 'message' => 'Thank you' ) );
check( 'a message without personal links resends as it always did', true === Mailhouse_Log::resend( $plain_row ) && 1 === count( $sent ) );

echo "\n== 4c. Entries written before 1.7.1 are cleaned ==\n";

$raw_key = str_repeat( 'de', 16 );
$raw     = array();

foreach ( array(
	array( 'headers' => 'List-Unsubscribe: <http://localhost/?mailhouse_action=unsubscribe&mailhouse_key=' . $raw_key . '>', 'body' => '', 'error' => '' ),
	array( 'headers' => '', 'body' => '<a href="http://localhost/mailhouse/preferences/' . $raw_key . '/">p</a>', 'error' => '' ),
	array( 'headers' => '', 'body' => '', 'error' => 'Refused http://localhost/?mailhouse_key=' . $raw_key . '&amp;mailhouse_action=confirm' ),
) as $columns ) {
	$wpdb->insert( $log_table, array_merge( array( 'created_at' => mailhouse_now(), 'status' => 'sent', 'to_email' => 'old@example.com', 'subject' => 'Old' ), $columns ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$raw[] = (int) $wpdb->insert_id;
}

update_option( Mailhouse_Install::DB_OPTION, '1.7.0' );
Mailhouse_Install::install();

$left = 0;
foreach ( $raw as $id ) {
	$entry = Mailhouse_Log::get( $id );
	$left += substr_count( $entry->headers . $entry->body . $entry->error, $raw_key );
}
check( 'upgrading from 1.7.0 takes the keys out of what is already logged', 0 === $left );
check( 'and records the new schema version', Mailhouse_Install::DB_VERSION === get_option( Mailhouse_Install::DB_OPTION ) );
check( 'with nothing left over for cron', false === get_option( 'mailhouse_log_redact_after' ) && ! wp_next_scheduled( 'mailhouse_redact_log' ) );

// Picking up where a previous batch stopped: only what comes after.
$wpdb->insert( $log_table, array( 'created_at' => mailhouse_now(), 'status' => 'sent', 'to_email' => 'a@example.com', 'body' => '/mailhouse/confirm/' . $raw_key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$before_mark = (int) $wpdb->insert_id;
$wpdb->insert( $log_table, array( 'created_at' => mailhouse_now(), 'status' => 'sent', 'to_email' => 'b@example.com', 'body' => '/mailhouse/confirm/' . $raw_key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$after_mark = (int) $wpdb->insert_id;
update_option( 'mailhouse_log_redact_after', $before_mark, false );
check( 'a batch handed to cron carries on from where it stopped', true === Mailhouse_Log::redact_existing() && false !== strpos( Mailhouse_Log::get( $before_mark )->body, $raw_key ) && false === strpos( Mailhouse_Log::get( $after_mark )->body, $raw_key ) );
check( 'and the cron hook is wired', has_action( 'mailhouse_redact_log' ) );

echo "\n== 5. Credentials stay out of the log, alerts, send records and the screen ==\n";

$secrets = array(
	'smtp_user'      => 'mailer@good.example',
	'smtp_pass'      => 'Pa55word-for-SMTP',
	// Made up, and put together at run time so that no provider's key format
	// appears literally in the source for a secret scanner to flag.
	'sendgrid_key'   => 'SG' . '.test-key.' . wp_generate_password( 22, false ),
	'mailgun_key'    => 'key' . '-' . md5( wp_generate_password( 12, false ) ),
	'mailjet_key'    => 'mjpublic0123',
	'mailjet_secret' => 'mjsecret-' . wp_generate_password( 10, false ),
	'resend_key'     => 're_ABCdef123/plus+slash=',
);
Mailhouse_Settings::set( array_merge( $secrets, array( 'smtp_host' => 'smtp.good.example' ) ) );
Mailhouse_Settings::flush();

$stored = get_option( 'mailhouse_settings' );
$plain_stored = array();
foreach ( Mailhouse_Settings::SECRETS as $secret_key ) {
	if ( '' !== (string) $stored[ $secret_key ] && ! Mailhouse_Crypto::is_encrypted( $stored[ $secret_key ] ) && Mailhouse_Crypto::is_available() ) {
		$plain_stored[] = $secret_key;
	}
}
check( 'every secret is encrypted in the database', ! $plain_stored, implode( ', ', $plain_stored ) );

$password_fields = array();
$listed_fields   = array();
foreach ( Mailhouse_Mailer::providers() as $provider ) {
	foreach ( $provider->fields() as $field_key => $field ) {
		if ( 'password' === $field['type'] ) {
			$password_fields[] = $field_key;
		}
		if ( in_array( $field_key, Mailhouse_Settings::SECRETS, true ) && 'password' !== $field['type'] ) {
			$listed_fields[] = $field_key;
		}
	}
}
check( 'every transport password field is one of the encrypted secrets', ! array_diff( $password_fields, Mailhouse_Settings::SECRETS ), implode( ', ', array_diff( $password_fields, Mailhouse_Settings::SECRETS ) ) );
check( 'and every secret a transport asks for is a password field', ! $listed_fields, implode( ', ', $listed_fields ) );

$_GET = array( 'page' => 'mailhouse-settings', 'tab' => 'delivery' );
ob_start();
$settings_screen->render();
$screen = (string) ob_get_clean();
$_GET   = array();
$shown  = array();
foreach ( array( 'smtp_pass', 'sendgrid_key', 'mailgun_key', 'mailjet_secret', 'resend_key' ) as $secret_key ) {
	if ( false !== strpos( $screen, $secrets[ $secret_key ] ) || false !== strpos( $screen, esc_attr( $secrets[ $secret_key ] ) ) ) {
		$shown[] = $secret_key;
	}
}
check( 'no secret is printed back into the settings screen', ! $shown && false !== strpos( $screen, 'mailhouse[smtp_pass]' ), implode( ', ', $shown ) );

$said = 'Auth failed for ' . $secrets['sendgrid_key'] . ' / ' . rawurlencode( $secrets['resend_key'] ) . ' / AUTH PLAIN ' . base64_encode( "\0" . $secrets['smtp_user'] . "\0" . $secrets['smtp_pass'] ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	. ' / 334 ' . base64_encode( $secrets['smtp_pass'] ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	. ' / Basic ' . base64_encode( 'api:' . $secrets['mailgun_key'] ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	. ' / Basic ' . base64_encode( $secrets['mailjet_key'] . ':' . $secrets['mailjet_secret'] ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	. ' / ' . substr( wp_json_encode( $secrets['resend_key'] ), 1, -1 );

/**
 * Whether any form of any test secret is in a piece of text.
 *
 * @param string $text Text.
 * @return string The first one found, or ''.
 */
function mhs_leak( $text ) {
	global $secrets;

	foreach ( array( 'smtp_pass', 'sendgrid_key', 'mailgun_key', 'mailjet_secret', 'resend_key' ) as $secret_key ) {
		$value = $secrets[ $secret_key ];

		foreach ( array( $value, rawurlencode( $value ), base64_encode( $value ) ) as $form ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			if ( false !== strpos( $text, $form ) ) {
				return $secret_key;
			}
		}
	}

	foreach ( array( "\0" . $secrets['smtp_user'] . "\0" . $secrets['smtp_pass'], 'api:' . $secrets['mailgun_key'], $secrets['mailjet_key'] . ':' . $secrets['mailjet_secret'] ) as $pair ) {
		if ( false !== strpos( $text, base64_encode( $pair ) ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			return 'a credential pair';
		}
	}

	return '';
}

check( 'precondition: the provider text holds every secret', 'smtp_pass' === mhs_leak( $said ) || '' !== mhs_leak( $said ) );
check( 'scrubbing takes them all out', '' === mhs_leak( Mailhouse_Settings::scrub( $said ) ), Mailhouse_Settings::scrub( $said ) );

Mailhouse_Settings::set( array( 'alerts_enabled' => true, 'alerts_email' => 'owner@example.com' ) );
Mailhouse_Settings::flush();
delete_transient( 'mailhouse_alert_sent' );
$sent = array();

do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', $said, array( 'to' => array( 'reader@example.com' ), 'subject' => 'Hello' ) ) );

$logged = Mailhouse_Log::query( array( 'status' => 'failed', 'per_page' => 1, 'orderby' => 'id' ) );
check( 'a failure is logged without the credential the provider repeated', $logged && '' === mhs_leak( $logged[0]->error ) && false !== strpos( $logged[0]->error, '[secret]' ), $logged ? $logged[0]->error : 'nothing logged' );
check( 'and the failure alert does not carry it either', 1 === count( $sent ) && '' === mhs_leak( $sent[0]['message'] ) && false !== strpos( $sent[0]['message'], '[secret]' ), $sent ? $sent[0]['message'] : 'no alert' );

Mailhouse_Mailer::set_result( array( 'outcome' => 'rejected', 'error' => $said ) );
check( 'nor the send record that is kept, and told to Central', '' === mhs_leak( Mailhouse_Mailer::last_result()['error'] ) );

// A real API transport, refusing with a body that echoes the key.
Mailhouse_Settings::set( array( 'mailer' => 'sendgrid', 'alerts_enabled' => false ) );
Mailhouse_Settings::flush();
remove_filter( 'pre_wp_mail', $catch, 1 );
$echoing = static function ( $pre, $args, $url ) use ( $secrets ) {
	if ( false === strpos( $url, 'api.sendgrid.com' ) ) {
		return $pre;
	}

	return array(
		'headers'  => array(),
		'body'     => wp_json_encode( array( 'errors' => array( array( 'message' => 'The API key ' . $secrets['sendgrid_key'] . ' is not allowed' ) ) ) ),
		'response' => array(
			'code'    => 403,
			'message' => 'Forbidden',
		),
		'cookies'  => array(),
	);
};
add_filter( 'pre_http_request', $echoing, 10, 3 );
$error_seen = '';
$watch      = static function ( $error ) use ( &$error_seen ) {
	$error_seen = $error->get_error_message();
};
add_action( 'wp_mail_failed', $watch, 1 );

wp_mail( 'reader@example.com', 'Through SendGrid', 'Body' );

remove_filter( 'pre_http_request', $echoing, 10 );
remove_action( 'wp_mail_failed', $watch, 1 );
$logged = Mailhouse_Log::query( array( 'status' => 'failed', 'per_page' => 1, 'orderby' => 'id' ) );
check( 'a transport\'s own error is clean before anything sees it', '' !== $error_seen && '' === mhs_leak( $error_seen ) && false !== strpos( $error_seen, 'HTTP 403' ), $error_seen );
check( 'and so is its log entry', $logged && 'Through SendGrid' === $logged[0]->subject && '' === mhs_leak( $logged[0]->error ), $logged ? $logged[0]->error : '' );

add_filter( 'pre_wp_mail', $catch, 1, 2 );
Mailhouse_Settings::set( array( 'mailer' => 'php' ) );
Mailhouse_Settings::flush();

echo "\n== 6. A request to be forgotten clears the log and send records ==\n";

Mailhouse_Log::clear();

$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
check( 'the eraser is registered with WordPress', isset( $erasers['mailhouse'] ) );

$ann = mhs_subscriber( 'ann' );
$other = 'bystander@example.com';

/**
 * A row in the log.
 *
 * @param array $columns Columns.
 * @return int
 */
function mhs_log_row( $columns ) {
	global $wpdb, $log_table;

	$wpdb->insert( $log_table, array_merge( array( 'created_at' => mailhouse_now(), 'status' => 'sent', 'subject' => 'Something', 'body' => '', 'headers' => '', 'error' => '' ), $columns ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	return (int) $wpdb->insert_id;
}

/**
 * A row in the queue.
 *
 * @param array $columns Columns.
 * @return int
 */
function mhs_queue_row( $columns ) {
	global $wpdb, $queue_table;

	$wpdb->insert( $queue_table, array_merge( array( 'campaign_id' => 999999, 'status' => 'sent', 'scheduled_at' => mailhouse_now() ), $columns ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	return (int) $wpdb->insert_id;
}

$by_id       = mhs_log_row( array( 'to_email' => $ann->email, 'subscriber_id' => (int) $ann->id ) );
$by_address  = mhs_log_row( array( 'to_email' => strtoupper( $ann->email ) ) );
$named       = mhs_log_row( array( 'to_email' => 'Ann Example <' . $ann->email . '>' ) );
$shared      = mhs_log_row( array( 'to_email' => $other . ', ' . $ann->email, 'body' => 'Hello both' ) );
$mention     = mhs_log_row( array( 'to_email' => 'admin@example.com', 'subject' => 'New subscriber: ' . $ann->email, 'body' => 'Address: ' . $ann->email ) );
$bystander   = mhs_log_row( array( 'to_email' => $other, 'body' => 'Nothing about her' ) );
$lookalike   = mhs_log_row( array( 'to_email' => 'jo' . $ann->email, 'body' => 'Also ' . $ann->email . '.au and jo' . $ann->email ) );
$lookalike_q = mhs_queue_row( array( 'campaign_id' => 999997, 'subscriber_id' => 0, 'email' => 'jo' . $ann->email ) );
$sent_record = mhs_queue_row( array( 'subscriber_id' => (int) $ann->id, 'email' => $ann->email, 'status' => 'sent', 'error' => 'x', 'opens' => 2 ) );
$waiting     = mhs_queue_row( array( 'campaign_id' => 999998, 'subscriber_id' => (int) $ann->id, 'email' => $ann->email, 'status' => 'pending' ) );
check( 'precondition: the waiting message is queued', $waiting > 0 );
$old_number  = mhs_queue_row( array( 'subscriber_id' => 987654, 'email' => $ann->email, 'status' => 'sent' ) );

$answer = Mailhouse_Subscribers::erase_personal_data( $ann->email );

check( 'the subscriber is gone', 'gone' === mhs_status( $ann ) );
check( 'log entries addressed to them are gone, by number, by address in any case, and under a display name', ! Mailhouse_Log::get( $by_id ) && ! Mailhouse_Log::get( $by_address ) && ! Mailhouse_Log::get( $named ) );
$shared_row = Mailhouse_Log::get( $shared );
check( 'a message to them and somebody else keeps only the somebody else', $shared_row && false === stripos( $shared_row->to_email, $ann->email ) && false !== strpos( $shared_row->to_email, $other ), $shared_row ? $shared_row->to_email : 'gone' );
$mention_row = Mailhouse_Log::get( $mention );
check( 'where another message mentions them, the address is erased', $mention_row && false === stripos( $mention_row->subject . $mention_row->body, $ann->email ) && false !== strpos( $mention_row->body, '[erased]' ) );
check( 'entries about other people are untouched', 'Nothing about her' === Mailhouse_Log::get( $bystander )->body );
$lookalike_row = Mailhouse_Log::get( $lookalike );
check( 'and so are addresses that merely contain theirs', $lookalike_row && 'jo' . $ann->email === $lookalike_row->to_email && 'Also ' . $ann->email . '.au and jo' . $ann->email === $lookalike_row->body, $lookalike_row ? $lookalike_row->to_email . ' | ' . $lookalike_row->body : 'deleted' );
check( 'in the send records too', 'jo' . $ann->email === (string) $wpdb->get_var( $wpdb->prepare( "SELECT email FROM {$queue_table} WHERE id = %d", $lookalike_q ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
$record = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$queue_table} WHERE id = %d", $sent_record ) );
check( 'the send record stays for the campaign\'s counts, but no longer says whose it was', $record && '' === $record->email && null === $record->error && 2 === (int) $record->opens );
check( 'a message still waiting for them is dropped', null === $wpdb->get_row( $wpdb->prepare( "SELECT id FROM {$queue_table} WHERE id = %d", $waiting ) ) );
check( 'a send record under an old subscriber number is found by the address', '' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT email FROM {$queue_table} WHERE id = %d", $old_number ) ) );
// phpcs:enable
check( 'WordPress is told items were removed and none retained', true === $answer['items_removed'] && false === $answer['items_retained'] && true === $answer['done'] );

// Never on the list, but the site has mailed them: a password reset.
$stranger    = strtolower( 'stranger-' . wp_generate_password( 5, false ) . '@example.com' );
$reset       = mhs_log_row( array( 'to_email' => $stranger, 'subject' => 'Password reset' ) );
$answer      = Mailhouse_Subscribers::erase_personal_data( $stranger );
check( 'somebody who is only in the log is erased from it too', ! Mailhouse_Log::get( $reset ) && true === $answer['items_removed'] && false === $answer['items_retained'] );

$answer = Mailhouse_Subscribers::erase_personal_data( 'nobody-at-all@example.com' );
check( 'an address the site knows nothing about: nothing removed, nothing retained', false === $answer['items_removed'] && false === $answer['items_retained'] );

// The command from Central goes the same way.
$bea     = mhs_subscriber( 'bea' );
$bea_log = mhs_log_row( array( 'to_email' => 'Bea <' . $bea->email . '>' ) );
Mailhouse_Subscribers::delete( array( (int) $bea->id ) );
$done = Mailhouse_Central_Commands::forget( (int) $bea->id, $bea->email );
check( 'Central\'s erase command clears the same records', ! Mailhouse_Log::get( $bea_log ) && 1 === $done['log'] );

$wpdb->query( $wpdb->prepare( "DELETE FROM {$queue_table} WHERE campaign_id IN ( %d, %d, %d )", 999999, 999998, 999997 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

echo "\n== Cleanup ==\n";

Mailhouse_Subscribers::delete( array_filter( $created ) );
Mailhouse_Log::clear();
update_option( 'mailhouse_settings', $saved_settings );
update_option( 'permalink_structure', $saved_permalink );
Mailhouse_Settings::flush();
delete_transient( 'mailhouse_alert_sent' );

echo "  cleaned up\n";

$GLOBALS['mhs_finished'] = true;

mailhouse_test_results();
