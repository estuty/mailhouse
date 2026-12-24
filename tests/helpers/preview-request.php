<?php
/**
 * One admin-post.php request for the email design preview, for test-admin.php.
 *
 * The preview handler prints a page and exits, so it runs here, in its own
 * process, and the parent reads what it printed. It goes in through the
 * hook, as admin-post.php does: the point is that the hook is registered.
 *
 * Usage: php tests/helpers/preview-request.php <user id> [bad-nonce]
 *
 * @package Mailhouse
 */

define( 'WP_ADMIN', true );

require dirname( __DIR__ ) . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

wp_set_current_user( isset( $argv[1] ) ? (int) $argv[1] : 0 );

$mailhouse_nonce = isset( $argv[2] ) && 'bad-nonce' === $argv[2] ? 'not-a-nonce' : wp_create_nonce( 'mailhouse_preview_template' );

$_GET['_wpnonce']     = $mailhouse_nonce;
$_REQUEST['_wpnonce'] = $mailhouse_nonce;

if ( ! has_action( 'admin_post_mailhouse_preview_template' ) ) {
	echo 'NO HANDLER';
	exit( 3 );
}

do_action( 'admin_post_mailhouse_preview_template' );

// The handler exits; reaching this line means it did nothing.
echo 'HANDLER RETURNED';
exit( 4 );
