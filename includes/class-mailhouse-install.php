<?php
/**
 * Database schema and first-run setup.
 *
 * @package Mailhouse
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades the plugin's tables.
 */
class Mailhouse_Install {

	/**
	 * Schema version. Bumped whenever a CREATE TABLE below changes.
	 */
	const DB_VERSION = '1.14.0';

	/**
	 * Option holding the installed schema version.
	 */
	const DB_OPTION = 'mailhouse_db_version';

	/**
	 * Every table the plugin has, by short name, in the order created.
	 */
	const TABLES = array( 'subscribers', 'tags', 'subscriber_tags', 'queue', 'log', 'outbox', 'inbox', 'remote_campaigns', 'list_recipients' );

	/**
	 * The name of one of the plugin's tables.
	 *
	 * @param string $name Short name: one of TABLES.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;

		return $wpdb->prefix . 'mailhouse_' . $name;
	}

	/**
	 * Option held while one request is upgrading the schema.
	 */
	const LOCK_OPTION = 'mailhouse_install_lock';

	/**
	 * Bring the schema up to date on whatever request notices it is behind.
	 *
	 * Neither the activation hook nor `admin_init` fires when WordPress
	 * updates a plugin in the background, so on a site nobody logs in to the
	 * new code would otherwise run against the old tables indefinitely. This
	 * runs on `init`, ahead of the webhook and tracking handlers, and costs
	 * one read of an autoloaded option once the schema is current.
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if ( get_option( self::DB_OPTION ) === self::DB_VERSION ) {
			return;
		}

		// add_option() is an INSERT against a unique key, so of two requests
		// arriving together only one gets to do the work. A lock older than
		// five minutes belongs to a request that died holding it.
		if ( ! add_option( self::LOCK_OPTION, time(), '', false ) ) {
			$held = (int) get_option( self::LOCK_OPTION );

			if ( $held && ( time() - $held ) < 5 * MINUTE_IN_SECONDS ) {
				return;
			}

			update_option( self::LOCK_OPTION, time(), false );
		}

		self::install();

		delete_option( self::LOCK_OPTION );
	}

	/**
	 * Create or upgrade every table, then record the version.
	 *
	 * Safe to call on every admin load: it returns after a single option read
	 * once the schema is current. That matters because uploading a new copy of
	 * a plugin over the old one never re-runs the activation hook.
	 *
	 * @param bool $force Run dbDelta even when the version matches.
	 * @return void
	 */
	public static function install( $force = false ) {
		if ( ! $force && get_option( self::DB_OPTION ) === self::DB_VERSION ) {
			return;
		}

		global $wpdb;

		$previous = (string) get_option( self::DB_OPTION, '' );

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// InnoDB wherever the server has it, whatever its default: a table
		// created as MyISAM on a host that defaults to it is one Mailhouse
		// Central will not accept. Only a new table is affected. dbDelta
		// leaves the engine of a table that exists alone; Settings > Central
		// converts those (Mailhouse_Tables).
		$collate = ltrim( Mailhouse_Tables::create_options() . ' ' . $wpdb->get_charset_collate() );

		// 191, not 255: the longest VARCHAR that still fits a unique index
		// under utf8mb4 on MySQL 5.6.
		$subscribers = self::table( 'subscribers' );
		dbDelta(
			"CREATE TABLE {$subscribers} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				email varchar(191) NOT NULL,
				first_name varchar(100) NOT NULL DEFAULT '',
				last_name varchar(100) NOT NULL DEFAULT '',
				status varchar(20) NOT NULL DEFAULT 'pending',
				source varchar(60) NOT NULL DEFAULT '',
				ip varchar(45) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				confirm_key varchar(64) DEFAULT NULL,
				manage_key varchar(64) NOT NULL,
				fields longtext DEFAULT NULL,
				sent int(10) unsigned NOT NULL DEFAULT 0,
				opens int(10) unsigned NOT NULL DEFAULT 0,
				clicks int(10) unsigned NOT NULL DEFAULT 0,
				bounces int(10) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				confirmed_at datetime DEFAULT NULL,
				unsubscribed_at datetime DEFAULT NULL,
				bounced_at datetime DEFAULT NULL,
				updated_at datetime NOT NULL,
				revision int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY email (email),
				KEY status (status),
				KEY manage_key (manage_key),
				KEY confirm_key (confirm_key),
				KEY created_at (created_at),
				KEY confirmed_at (confirmed_at),
				KEY unsubscribed_at (unsubscribed_at),
				KEY bounced_at (bounced_at)
			) {$collate};"
		);

		$tags = self::table( 'tags' );
		dbDelta(
			"CREATE TABLE {$tags} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				name varchar(191) NOT NULL,
				slug varchar(191) NOT NULL,
				description text DEFAULT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY slug (slug)
			) {$collate};"
		);

		$pivot = self::table( 'subscriber_tags' );
		dbDelta(
			"CREATE TABLE {$pivot} (
				subscriber_id bigint(20) unsigned NOT NULL,
				tag_id bigint(20) unsigned NOT NULL,
				added_at datetime NOT NULL,
				PRIMARY KEY  (subscriber_id,tag_id),
				KEY tag_id (tag_id)
			) {$collate};"
		);

		// One row per recipient per campaign per send. It starts life as a
		// queue entry and stays on afterwards as the send record, which is
		// what the open and click columns hang off. send_round is 0 for the
		// first send, and counts up each time an email is sent again to
		// everybody on its list (Mailhouse_Resend). guest_id is 0 for every
		// subscriber of this site; for somebody on a Central list, whom this
		// site does not hold, it is their row of list_recipients (since
		// 1.14.0), and subscriber_id is 0.
		$queue = self::table( 'queue' );
		dbDelta(
			"CREATE TABLE {$queue} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				campaign_id bigint(20) unsigned NOT NULL DEFAULT 0,
				subscriber_id bigint(20) unsigned NOT NULL DEFAULT 0,
				email varchar(191) NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'pending',
				attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
				error text DEFAULT NULL,
				scheduled_at datetime NOT NULL,
				sent_at datetime DEFAULT NULL,
				opened_at datetime DEFAULT NULL,
				clicked_at datetime DEFAULT NULL,
				opens int(10) unsigned NOT NULL DEFAULT 0,
				clicks int(10) unsigned NOT NULL DEFAULT 0,
				claim_token varchar(32) DEFAULT NULL,
				claimed_at datetime DEFAULT NULL,
				provider_message_id varchar(191) DEFAULT NULL,
				remote_job_id char(36) DEFAULT NULL,
				reported tinyint(3) unsigned NOT NULL DEFAULT 0,
				attempt_started_at datetime DEFAULT NULL,
				error_class varchar(10) DEFAULT NULL,
				delivered_at datetime DEFAULT NULL,
				bounced_at datetime DEFAULT NULL,
				bounce_class varchar(4) DEFAULT NULL,
				bounce_reason varchar(300) DEFAULT NULL,
				complained_at datetime DEFAULT NULL,
				unsubscribed_at datetime DEFAULT NULL,
				send_round smallint(5) unsigned NOT NULL DEFAULT 0,
				guest_id bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY campaign_subscriber_guest_round (campaign_id,subscriber_id,guest_id,send_round),
				UNIQUE KEY remote_job (remote_job_id),
				KEY status_scheduled (status,scheduled_at),
				KEY campaign_status (campaign_id,status),
				KEY claim (claim_token),
				KEY report (reported,id),
				KEY provider_message (provider_message_id),
				KEY subscriber_sent (subscriber_id,sent_at),
				KEY campaign_sent (campaign_id,sent_at),
				KEY sent_at (sent_at,opened_at,clicked_at),
				KEY opened_at (opened_at),
				KEY clicked_at (clicked_at),
				KEY bounced_at (bounced_at)
			) {$collate};"
		);

		$log = self::table( 'log' );
		dbDelta(
			"CREATE TABLE {$log} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'sent',
				mailer varchar(30) NOT NULL DEFAULT '',
				from_email varchar(191) NOT NULL DEFAULT '',
				to_email text DEFAULT NULL,
				subject text DEFAULT NULL,
				error text DEFAULT NULL,
				headers longtext DEFAULT NULL,
				body longtext DEFAULT NULL,
				attachments text DEFAULT NULL,
				campaign_id bigint(20) unsigned NOT NULL DEFAULT 0,
				subscriber_id bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY status (status),
				KEY created_at (created_at),
				KEY campaign_id (campaign_id)
			) {$collate};"
		);

		// What has changed on this site and not yet been told to a Mailhouse
		// Central installation. Empty, and never written to, on a site that
		// is not connected to one.
		$outbox = self::table( 'outbox' );
		dbDelta(
			"CREATE TABLE {$outbox} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				event_id char(36) NOT NULL,
				type varchar(40) NOT NULL,
				subject_type varchar(12) NOT NULL DEFAULT 'subscriber',
				subject_id bigint(20) unsigned NOT NULL DEFAULT 0,
				origin varchar(48) NOT NULL DEFAULT 'local',
				payload longtext NOT NULL,
				occurred_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY occurred_at (occurred_at)
			) {$collate};"
		);

		// What a Mailhouse Central installation has asked this site to do,
		// and what became of each request: the record that makes a command
		// arriving twice a command carried out once. It holds an id, a kind
		// and an outcome, and nothing about any subscriber. Empty on a site
		// that is not connected.
		$inbox = self::table( 'inbox' );
		dbDelta(
			"CREATE TABLE {$inbox} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				command_id char(36) NOT NULL,
				seq bigint(20) unsigned NOT NULL DEFAULT 0,
				type varchar(40) NOT NULL DEFAULT '',
				status varchar(12) NOT NULL DEFAULT 'applying',
				result text DEFAULT NULL,
				received_at datetime NOT NULL,
				acked tinyint(1) NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY command_id (command_id),
				KEY acked (acked)
			) {$collate};"
		);

		// Campaigns written in a Mailhouse Central installation and sent by
		// this site: what each says, where to stop, and how far fetching its
		// recipients has got. The recipients themselves are rows of the
		// queue, like anybody else's. Empty on a site that is not connected.
		$remote = self::table( 'remote_campaigns' );
		dbDelta(
			"CREATE TABLE {$remote} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				execution_id char(36) NOT NULL,
				campaign_id char(36) NOT NULL,
				post_id bigint(20) unsigned NOT NULL DEFAULT 0,
				name varchar(191) NOT NULL DEFAULT '',
				subject text NOT NULL,
				preheader text NOT NULL,
				body_html longtext NOT NULL,
				body_text longtext NOT NULL,
				content_hash char(64) NOT NULL,
				recipient_count int(10) unsigned NOT NULL DEFAULT 0,
				recipients_hash char(64) NOT NULL,
				fields text NOT NULL,
				start_at datetime NOT NULL,
				deadline_at datetime NOT NULL,
				state varchar(20) NOT NULL DEFAULT 'preparing',
				fetch_after bigint(20) unsigned NOT NULL DEFAULT 0,
				fetched tinyint(1) NOT NULL DEFAULT 0,
				unknown longtext NOT NULL,
				unknown_count int(10) unsigned NOT NULL DEFAULT 0,
				error text DEFAULT NULL,
				reported_state varchar(20) NOT NULL DEFAULT '',
				reported_at int(10) unsigned NOT NULL DEFAULT 0,
				next_at int(10) unsigned NOT NULL DEFAULT 0,
				started_at datetime DEFAULT NULL,
				hold varchar(10) NOT NULL DEFAULT '',
				unknown_reported tinyint(1) NOT NULL DEFAULT 0,
				kind varchar(10) NOT NULL DEFAULT 'site',
				list_name varchar(191) NOT NULL DEFAULT '',
				fetch_job varchar(36) NOT NULL DEFAULT '',
				forgotten tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY execution_id (execution_id),
				KEY post_id (post_id),
				KEY state (state)
			) {$collate};"
		);

		// The people on a Central list a campaign from the centre is sent to
		// (since 1.14.0): people this site does not hold, and never adds to
		// its own list. Each is kept only while the campaign is sent and its
		// outcomes are told to the centre: then the address, the names and
		// the link go, and only the job id stays, in the queue
		// (Mailhouse_Central_Campaigns::forget_list()). Empty on a site that
		// does not send for Central lists.
		$guests = self::table( 'list_recipients' );
		dbDelta(
			"CREATE TABLE {$guests} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				remote_id bigint(20) unsigned NOT NULL DEFAULT 0,
				job_id char(36) NOT NULL,
				email varchar(191) NOT NULL DEFAULT '',
				first_name varchar(100) NOT NULL DEFAULT '',
				last_name varchar(100) NOT NULL DEFAULT '',
				fields text DEFAULT NULL,
				unsubscribe_url text DEFAULT NULL,
				withdrawn tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY job_id (job_id),
				KEY remote_id (remote_id)
			) {$collate};"
		);

		self::seed_defaults();

		// Added in 1.1.0, so it runs on upgrades too, not just new installs.
		Mailhouse_Emails::create_default_new_post();

		// Before 1.7.1 the log kept subscriber keys from plain-permalink
		// links, and from links in saved bodies and errors in either form.
		// Taken out of what is already there; a large log is finished by cron.
		if ( '' !== $previous && version_compare( $previous, '1.7.1', '<' ) ) {
			Mailhouse_Log::redact_existing();
		}

		// Before 1.8.0 an address retired as undeliverable kept no date of
		// it. Nothing is sent to a retired address, so its row stops
		// changing: the last time it changed is the best date there is.
		if ( '' !== $previous && version_compare( $previous, '1.8.0', '<' ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$wpdb->query( "UPDATE {$subscribers} SET bounced_at = updated_at WHERE status = 'bounced' AND bounced_at IS NULL" );
		}

		// Before 1.12.0 one person could have one row per email, and the
		// unique key said so. It now says one per email per send: dbDelta
		// has added the wider key above, and never drops one, so the old
		// key goes here. Until it has gone, a second send to everybody would
		// be refused row by row, and Mailhouse_Resend says so rather than
		// offer it.
		self::drop_old_queue_key();

		// Since 1.14.0 the key also says which of a Central list's people a
		// row is for. dbDelta has added the wider key and never drops one:
		// the narrower one goes here, once the wider is there.
		self::drop_round_key();

		update_option( self::DB_OPTION, self::DB_VERSION );
	}

	/**
	 * Drop the unique key on (campaign, subscriber) that came before send rounds.
	 *
	 * Only once the wider key is there to stand in for it, so that at no
	 * moment does nothing stop a double click from queueing somebody twice.
	 *
	 * @return bool Whether the old key is gone.
	 */
	public static function drop_old_queue_key() {
		global $wpdb;

		$queue = self::table( 'queue' );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$keys = array_map( 'strval', (array) $wpdb->get_col( "SHOW INDEX FROM {$queue}", 2 ) );

		if ( ! in_array( 'campaign_subscriber', $keys, true ) ) {
			return true;
		}

		// The wider key of 1.12.0, or the one of 1.14.0 that took its place.
		if ( ! in_array( 'campaign_subscriber_round', $keys, true ) && ! in_array( 'campaign_subscriber_guest_round', $keys, true ) ) {
			return false;
		}

		$wpdb->query( "ALTER TABLE {$queue} DROP INDEX campaign_subscriber" );

		$keys = array_map( 'strval', (array) $wpdb->get_col( "SHOW INDEX FROM {$queue}", 2 ) );
		// phpcs:enable

		return ! in_array( 'campaign_subscriber', $keys, true );
	}

	/**
	 * Drop the queue's key of 1.12.0, campaign_subscriber_round, once the
	 * key of 1.14.0, campaign_subscriber_guest_round, is in its place. Until
	 * then a second person from a Central list in one campaign would be
	 * refused as a repeat of the first (both have no subscriber id), and
	 * this site does not say it can send to Central lists
	 * (Mailhouse_Central_Campaigns::lists_ready()).
	 *
	 * @return bool Whether the queue is as 1.14.0 has it.
	 */
	public static function drop_round_key() {
		global $wpdb;

		$queue = self::table( 'queue' );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$keys = array_map( 'strval', (array) $wpdb->get_col( "SHOW INDEX FROM {$queue}", 2 ) );

		if ( ! in_array( 'campaign_subscriber_guest_round', $keys, true ) ) {
			return false;
		}

		if ( in_array( 'campaign_subscriber_round', $keys, true ) ) {
			$wpdb->query( "ALTER TABLE {$queue} DROP INDEX campaign_subscriber_round" );
			$keys = array_map( 'strval', (array) $wpdb->get_col( "SHOW INDEX FROM {$queue}", 2 ) );
		}
		// phpcs:enable

		return ! in_array( 'campaign_subscriber_round', $keys, true ) && ! in_array( 'campaign_subscriber', $keys, true );
	}

	/**
	 * Fill in the settings and automated emails a new install needs.
	 *
	 * Runs once. Re-activating the plugin will not overwrite anything the site
	 * has since edited.
	 *
	 * @return void
	 */
	protected static function seed_defaults() {
		if ( get_option( 'mailhouse_installed' ) ) {
			return;
		}

		$domain = wp_parse_url( home_url(), PHP_URL_HOST );
		$domain = preg_replace( '/^www\./', '', (string) $domain );

		// On a fresh install the theme's own colours are a far better starting
		// point than a generic blue. Only here, never on upgrade: changing the
		// look of a site's email behind its back would be worse than a
		// mismatch it has already accepted.
		$colours = Mailhouse_Palette::detect();

		Mailhouse_Settings::set(
			array_merge(
				array(
					'from_email'          => get_option( 'admin_email' ),
					'from_name'           => get_bloginfo( 'name' ),
					'campaign_from_name'  => get_bloginfo( 'name' ),
					'campaign_from_email' => 'newsletter@' . $domain,
					'alerts_email'        => get_option( 'admin_email' ),
				),
				$colours
			)
		);

		Mailhouse_Emails::create_default_emails();

		update_option( 'mailhouse_installed', gmdate( 'Y-m-d H:i:s' ), false );
	}

	/**
	 * Drop every table. Used by uninstall.php, and only when asked.
	 *
	 * @return void
	 */
	public static function drop_tables() {
		global $wpdb;

		foreach ( array( 'list_recipients', 'remote_campaigns', 'inbox', 'outbox', 'log', 'queue', 'subscriber_tags', 'tags', 'subscribers' ) as $name ) {
			$table = self::table( $name );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		}
	}
}
