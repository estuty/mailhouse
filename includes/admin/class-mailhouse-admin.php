<?php
/**
 * The admin area: menus, assets, the dashboard.
 *
 * @package Mailhouse
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the admin screens.
 */
class Mailhouse_Admin {

	/**
	 * The settings screen.
	 *
	 * @var Mailhouse_Admin_Settings
	 */
	protected $settings;

	/**
	 * The tools screen.
	 *
	 * @var Mailhouse_Tools
	 */
	protected $tools;

	/**
	 * The subscribers and tags screens.
	 *
	 * @var Mailhouse_Subscribers_Screen
	 */
	protected $subscribers;

	/**
	 * The email log screen.
	 *
	 * @var Mailhouse_Log_Screen
	 */
	protected $log;

	/**
	 * The dashboard.
	 *
	 * @var Mailhouse_Dashboard
	 */
	protected $dashboard;

	/**
	 * An email's report.
	 *
	 * @var Mailhouse_Report_Screen
	 */
	protected $report;

	/**
	 * Register the hooks.
	 */
	public function __construct() {
		// Built here rather than at render time: each screen acts on its own
		// row and bulk actions during admin_init, which is the last chance to
		// redirect before output starts.
		$this->settings    = new Mailhouse_Admin_Settings();
		$this->tools       = new Mailhouse_Tools();
		$this->subscribers = new Mailhouse_Subscribers_Screen();
		$this->log         = new Mailhouse_Log_Screen();

		$this->dashboard = new Mailhouse_Dashboard();
		$this->report    = new Mailhouse_Report_Screen();

		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_menu', array( $this, 'order_menu' ), 999 );
		add_action( 'admin_init', array( $this, 'redirect_moved' ), 20 );
		add_filter( 'parent_file', array( $this, 'parent_menu' ) );
		add_filter( 'submenu_file', array( $this, 'highlight_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_filter( 'plugin_action_links_' . MAILHOUSE_BASENAME, array( $this, 'action_links' ) );

		add_action( 'wp_ajax_mailhouse_test_email', array( $this, 'ajax_test_email' ) );
		add_action( 'admin_post_mailhouse_duplicate_email', array( $this, 'duplicate_email' ) );
	}

	/**
	 * Register the menu.
	 *
	 * @return void
	 */
	public function menu() {
		$cap = mailhouse_capability();

		add_menu_page(
			__( 'Mailhouse', 'mailhouse' ),
			__( 'Mailhouse', 'mailhouse' ),
			$cap,
			'mailhouse',
			array( $this, 'dashboard' ),
			'dashicons-email-alt',
			26
		);

		add_submenu_page( 'mailhouse', __( 'Dashboard', 'mailhouse' ), __( 'Dashboard', 'mailhouse' ), $cap, 'mailhouse', array( $this, 'dashboard' ) );
		add_submenu_page( 'mailhouse', __( 'Subscribers', 'mailhouse' ), __( 'Subscribers', 'mailhouse' ), $cap, 'mailhouse-subscribers', array( $this, 'subscribers' ) );
		add_submenu_page( 'mailhouse', __( 'Email log', 'mailhouse' ), __( 'Email log', 'mailhouse' ), $cap, 'mailhouse-log', array( $this, 'log' ) );
		add_submenu_page( 'mailhouse', __( 'Settings', 'mailhouse' ), __( 'Settings', 'mailhouse' ), $cap, 'mailhouse-settings', array( $this->settings, 'render' ) );

		// Pages with an address but no menu item: an email's report, which
		// belongs under Emails, and the Tags and Tools screens from before
		// 1.8.0, which are tabs now. Their old addresses are bookmarked and
		// written into guides, so they still answer -- with a redirect.
		//
		// An empty parent is how WordPress registers a page with no menu
		// item. Removing an item from the menu after adding it instead
		// leaves its page answering "not allowed".
		//
		// WordPress finds no title for such a page in the menu, so each is
		// given its own: see title_hidden_page().
		$this->title_hidden_page( add_submenu_page( '', __( 'Email report', 'mailhouse' ), __( 'Email report', 'mailhouse' ), $cap, Mailhouse_Report_Screen::PAGE, array( $this, 'report' ) ), __( 'Email report', 'mailhouse' ) );
		$this->title_hidden_page( add_submenu_page( '', __( 'Tags', 'mailhouse' ), __( 'Tags', 'mailhouse' ), $cap, 'mailhouse-tags', array( $this, 'tags' ) ), __( 'Tags', 'mailhouse' ) );
		$this->title_hidden_page( add_submenu_page( '', __( 'Tools', 'mailhouse' ), __( 'Tools', 'mailhouse' ), $cap, 'mailhouse-tools', array( $this->tools, 'render' ) ), __( 'Tools', 'mailhouse' ) );
	}

	/**
	 * Keep the Mailhouse menu open on the pages that have no item in it.
	 *
	 * WordPress works the parent out once more after this filter, from the
	 * menu, and would find these pages under the empty parent they were
	 * registered with. This runs just before the menu is printed and long
	 * after the page's permission was checked, so our own entries are taken
	 * out of that empty parent here; nothing else's is touched.
	 *
	 * @param string $parent_file The current top-level menu item.
	 * @return string
	 */
	public function parent_menu( $parent_file ) {
		global $plugin_page, $submenu;

		if ( ! in_array( $plugin_page, self::HIDDEN_PAGES, true ) ) {
			return $parent_file;
		}

		if ( isset( $submenu[''] ) && is_array( $submenu[''] ) ) {
			foreach ( $submenu[''] as $key => $item ) {
				if ( isset( $item[2] ) && in_array( $item[2], self::HIDDEN_PAGES, true ) ) {
					unset( $submenu[''][ $key ] );
				}
			}
		}

		return 'mailhouse';
	}

	/**
	 * The submenu as it should read: five items, in the order the work goes.
	 *
	 * Runs after everything else has added to the menu. Emails is added by
	 * WordPress itself, for the post type, wherever its hook happened to run.
	 *
	 * @return void
	 */
	public function order_menu() {
		global $submenu;

		if ( empty( $submenu['mailhouse'] ) || ! is_array( $submenu['mailhouse'] ) ) {
			return;
		}

		$order = array_flip( self::menu_order() );
		$items = array_values( $submenu['mailhouse'] );
		$at    = array_flip( array_keys( $items ) );

		// Anything another plugin added keeps its place, after ours.
		uksort(
			$items,
			static function ( $a, $b ) use ( $items, $order, $at ) {
				$x = isset( $order[ $items[ $a ][2] ] ) ? $order[ $items[ $a ][2] ] : 100 + $at[ $a ];
				$y = isset( $order[ $items[ $b ][2] ] ) ? $order[ $items[ $b ][2] ] : 100 + $at[ $b ];

				return $x - $y;
			}
		);

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reordering our own submenu.
		$submenu['mailhouse'] = array_values( $items );
	}

	/**
	 * Pages registered without a menu item.
	 */
	const HIDDEN_PAGES = array( 'mailhouse-report', 'mailhouse-tags', 'mailhouse-tools' );

	/**
	 * The slugs of the menu items, in order.
	 *
	 * @return string[]
	 */
	public static function menu_order() {
		return array(
			'mailhouse',
			'edit.php?post_type=' . Mailhouse_Emails::POST_TYPE,
			'mailhouse-subscribers',
			'mailhouse-log',
			'mailhouse-settings',
		);
	}

	/**
	 * Where an address from before 1.8.0 lives now, or '' if it has not
	 * moved.
	 *
	 * @param array $query The request's query arguments.
	 * @return string
	 */
	public static function moved_url( $query ) {
		$page = isset( $query['page'] ) ? sanitize_key( (string) $query['page'] ) : '';
		$map  = array(
			'mailhouse-tags'  => array( 'subscribers', 'tags' ),
			'mailhouse-tools' => array( 'settings', 'tools' ),
		);

		if ( ! isset( $map[ $page ] ) ) {
			return '';
		}

		// Everything else the old address carried -- a notice to show, the
		// tag being edited -- comes along. Keys and values are cleaned the
		// way add_query_arg() expects; anything that is not a plain value
		// is dropped.
		$keep = array();

		foreach ( $query as $key => $value ) {
			if ( 'page' === $key || 'tab' === $key || ! is_scalar( $value ) ) {
				continue;
			}

			$keep[ sanitize_key( (string) $key ) ] = rawurlencode( sanitize_text_field( (string) $value ) );
		}

		return mailhouse_admin_url( $map[ $page ][0], array_merge( array( 'tab' => $map[ $page ][1] ), $keep ) );
	}

	/**
	 * Send a request for an old address to where the screen is now.
	 *
	 * Runs late on admin_init, after the screens have had their chance to
	 * act on a request -- deleting a tag from an old link still works -- and
	 * only for plain page views.
	 *
	 * @return void
	 */
	public function redirect_moved() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'GET' !== $_SERVER['REQUEST_METHOD'] || wp_doing_ajax() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only reads where to go.
		$url = self::moved_url( wp_unslash( $_GET ) );

		if ( '' === $url || ! mailhouse_can_manage() ) {
			return;
		}

		wp_safe_redirect( $url, 301 );
		exit;
	}

	/**
	 * Keep Emails lit in the menu while an email's report is open.
	 *
	 * @param string|null $submenu_file The current submenu item.
	 * @return string|null
	 */
	public function highlight_menu( $submenu_file ) {
		global $plugin_page;

		if ( Mailhouse_Report_Screen::PAGE === $plugin_page ) {
			return 'edit.php?post_type=' . Mailhouse_Emails::POST_TYPE;
		}

		return $submenu_file;
	}

	/**
	 * Give a page with no menu item its title, before WordPress asks for it.
	 *
	 * WordPress takes a page's title from the menu. A page registered under
	 * the empty parent is in no menu it looks through, so the title comes
	 * back null; admin-header.php passes that to strip_tags(), which on PHP
	 * 8.1 and later prints a deprecation at the top of the page, and the
	 * headers sent after it then fail too. The page's load hook runs just
	 * before, and a title set there is the one WordPress uses, in the
	 * heading of the browser tab as well.
	 *
	 * @param string $hook  The page's hook suffix, from add_submenu_page().
	 * @param string $label Its title.
	 * @return void
	 */
	protected function title_hidden_page( $hook, $label ) {
		if ( ! $hook ) {
			return;
		}

		add_action(
			'load-' . $hook,
			static function () use ( $label ) {
				global $title;

				if ( empty( $title ) ) {
					$title = $label; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- what WordPress would have set from the menu.
				}
			}
		);
	}

	/**
	 * Load the admin stylesheet and script on our screens.
	 *
	 * @param string $hook Current screen hook.
	 * @return void
	 */
	public function assets( $hook ) {
		$screen = get_current_screen();
		$ours   = ( $screen && Mailhouse_Emails::POST_TYPE === $screen->post_type ) || false !== strpos( $hook, 'mailhouse' );

		if ( ! $ours ) {
			return;
		}

		// The logo picker on the design tab uses the Media Library.
		if ( false !== strpos( $hook, 'mailhouse-settings' ) && current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
		}

		wp_enqueue_style( 'mailhouse-admin', MAILHOUSE_URL . 'assets/admin/admin.css', array(), MAILHOUSE_VERSION );
		wp_enqueue_script( 'mailhouse-admin', MAILHOUSE_URL . 'assets/admin/admin.js', array(), MAILHOUSE_VERSION, true );

		wp_localize_script(
			'mailhouse-admin',
			'mailhouseAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'sending' => __( 'Sending...', 'mailhouse' ),
				'failed'  => __( 'Could not reach the site. Try again.', 'mailhouse' ),
				'logo'    => __( 'Choose a logo', 'mailhouse' ),
				'useLogo' => __( 'Use this image', 'mailhouse' ),
				/* translators: %s: chart title. */
				'chart'   => __( '%s. Use the left and right arrow keys to read each period.', 'mailhouse' ),
				'locale'  => str_replace( '_', '-', determine_locale() ),
			)
		);
	}

	/**
	 * Add a settings link on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public function action_links( $links ) {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( mailhouse_admin_url( 'settings' ) ), esc_html__( 'Settings', 'mailhouse' ) )
		);

		return $links;
	}

	/**
	 * Warn about the things that silently break mail.
	 *
	 * @return void
	 */
	public function notices() {
		if ( ! mailhouse_can_manage() ) {
			return;
		}

		$screen = get_current_screen();
		$ours   = $screen && ( false !== strpos( $screen->id, 'mailhouse' ) || Mailhouse_Emails::POST_TYPE === $screen->post_type );

		// Conflicts are worth saying anywhere in the admin: two plugins both
		// reconfiguring PHPMailer is a coin toss over which one wins.
		foreach ( self::conflicts() as $name ) {
			printf(
				'<div class="notice notice-warning"><p>%s</p></div>',
				sprintf(
					/* translators: %s: plugin name. */
					esc_html__( 'Mailhouse and %s both take over how WordPress sends email. Deactivate one of them, or delivery will depend on which loads last.', 'mailhouse' ),
					'<strong>' . esc_html( $name ) . '</strong>'
				)
			);
		}

		// Since 1.7.1 the providers that can sign must. Reports actually
		// being turned away is said anywhere in the admin: a site that
		// updated without setting the key has lost bounce handling without
		// anything visibly breaking. A provider in use that has not called
		// (yet) is mentioned on Mailhouse's own screens only, since plenty of
		// sites send through one without ever setting up its callbacks.
		foreach ( Mailhouse_Webhooks::missing_signing_keys() as $missing ) {
			if ( ! $missing['refused_at'] && ! $ours ) {
				continue;
			}

			$what = $missing['refused_at']
				? sprintf(
					/* translators: 1: provider name, 2: how long ago, 3: what is missing, e.g. "signing key". */
					__( 'Mailhouse is turning away bounce and complaint reports from %1$s (the last one %2$s ago), because no %1$s %3$s is set.', 'mailhouse' ),
					$missing['label'],
					human_time_diff( $missing['refused_at'] ),
					$missing['noun']
				)
				: sprintf(
					/* translators: 1: provider name, 2: what is missing, e.g. "signing key". */
					__( 'If %1$s sends bounce and complaint reports to this site, they are turned away until its %2$s is set.', 'mailhouse' ),
					$missing['label'],
					$missing['noun']
				);

			printf(
				'<div class="notice %s"><p>%s %s <a href="%s">%s</a></p></div>',
				$missing['refused_at'] ? 'notice-error' : 'notice-warning',
				esc_html( $what ),
				esc_html__( 'Without it, anyone who learns the callback URL could mark your subscribers as bounced, so unsigned reports are no longer accepted. Until it is set, bounced addresses stay on the list.', 'mailhouse' ),
				esc_url( mailhouse_admin_url( 'settings', array( 'tab' => 'log' ) ) ),
				esc_html( sprintf( /* translators: what is missing, e.g. "signing key". */ __( 'Set the %s', 'mailhouse' ), $missing['noun'] ) )
			);
		}

		if ( ! $ours ) {
			return;
		}

		if ( ! Mailhouse_Mailer::is_ready() ) {
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'Mail is still going out through PHP mail(), which most inboxes distrust.', 'mailhouse' ),
				esc_url( mailhouse_admin_url( 'settings' ) ),
				esc_html__( 'Set up a transport', 'mailhouse' )
			);
		}

		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON && ! wp_next_scheduled( 'mailhouse_process_queue' ) ) {
			printf(
				'<div class="notice notice-warning"><p>%s</p></div>',
				esc_html__( 'WP-Cron is disabled on this site. Campaigns will only send while a real cron job is calling wp-cron.php.', 'mailhouse' )
			);
		}
	}

	/**
	 * Other active plugins that also intercept wp_mail().
	 *
	 * @return string[]
	 */
	public static function conflicts() {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$known = array(
			'wp-mail-smtp/wp_mail_smtp.php'            => 'WP Mail SMTP',
			'easy-wp-smtp/easy-wp-smtp.php'            => 'Easy WP SMTP',
			'post-smtp/postman-smtp.php'               => 'Post SMTP',
			'wp-smtp/wp-smtp.php'                      => 'WP SMTP',
			'fluent-smtp/fluent-smtp.php'              => 'FluentSMTP',
			'gmail-smtp/main.php'                      => 'Gmail SMTP',
			'newsletter/plugin.php'                    => 'Newsletter',
			'newsletter-optin-box/noptin.php'          => 'Noptin',
			'mailpoet/mailpoet.php'                    => 'MailPoet',
		);

		$found = array();

		foreach ( $known as $file => $name ) {
			if ( is_plugin_active( $file ) ) {
				$found[] = $name;
			}
		}

		return $found;
	}

	/**
	 * The dashboard screen.
	 *
	 * @return void
	 */
	public function dashboard() {
		$this->dashboard->render();
	}

	/**
	 * An email's report.
	 *
	 * @return void
	 */
	public function report() {
		$this->report->render();
	}

	/**
	 * The subscribers screen.
	 *
	 * @return void
	 */
	public function subscribers() {
		$this->subscribers->render();
	}

	/**
	 * The tags screen.
	 *
	 * @return void
	 */
	public function tags() {
		$this->subscribers->render_tags();
	}

	/**
	 * The email log screen.
	 *
	 * @return void
	 */
	public function log() {
		$this->log->render();
	}

	/**
	 * Send a test message and report what happened.
	 *
	 * @return void
	 */
	public function ajax_test_email() {
		check_ajax_referer( 'mailhouse_test_email', 'nonce' );

		if ( ! mailhouse_can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do that.', 'mailhouse' ) ) );
		}

		$to      = isset( $_POST['email'] ) ? mailhouse_clean_email( wp_unslash( $_POST['email'] ) ) : '';
		$post_id = isset( $_POST['post'] ) ? absint( $_POST['post'] ) : 0;

		if ( ! $to ) {
			wp_send_json_error( array( 'message' => __( 'That is not a valid email address.', 'mailhouse' ) ) );
		}

		// Only Mailhouse emails can be previewed. Any other post id would
		// let this mail out drafts, private posts or protected content.
		if ( $post_id && Mailhouse_Emails::POST_TYPE !== get_post_type( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'That is not a Mailhouse email.', 'mailhouse' ) ) );
		}

		// Catch the reason rather than only the fact of a failure.
		$error = '';

		$capture = static function ( $wp_error ) use ( &$error ) {
			$error = Mailhouse_Log::redact( $wp_error->get_error_message() );
		};

		add_action( 'wp_mail_failed', $capture );

		if ( $post_id ) {
			$sent = $this->send_preview( $post_id, $to );
		} else {
			$sent = Mailhouse_Mailer::send(
				$to,
				sprintf(
					/* translators: %s: site name. */
					__( 'Mailhouse test from %s', 'mailhouse' ),
					get_bloginfo( 'name' )
				),
				Mailhouse_Template::wrap(
					'<p>' . esc_html__( 'If you are reading this, mail is leaving the site correctly.', 'mailhouse' ) . '</p>' .
					'<p>' . sprintf(
						/* translators: %s: transport name. */
						esc_html__( 'Sent through: %s', 'mailhouse' ),
						esc_html( Mailhouse_Mailer::provider() ? Mailhouse_Mailer::provider()->label() : '-' )
					) . '</p>',
					array( 'subject' => __( 'Mailhouse test', 'mailhouse' ) )
				)
			);
		}

		remove_action( 'wp_mail_failed', $capture );

		if ( $sent ) {
			wp_send_json_success(
				array(
					'message' => sprintf(
						/* translators: %s: email address. */
						__( 'Sent to %s. If it does not arrive, check the spam folder and the domain records.', 'mailhouse' ),
						$to
					),
				)
			);
		}

		wp_send_json_error(
			array(
				'message' => $error ? $error : __( 'The transport refused the message and gave no reason.', 'mailhouse' ),
			)
		);
	}

	/**
	 * Send one campaign to a single address as a preview.
	 *
	 * @param int    $post_id Email id.
	 * @param string $to      Address.
	 * @return bool
	 */
	protected function send_preview( $post_id, $to ) {
		// A real subscriber if the tester is on the list, so the merge tags
		// and the unsubscribe link resolve to something real.
		$subscriber = Mailhouse_Subscribers::get_by_email( $to );

		if ( ! $subscriber ) {
			$subscriber = (object) array(
				'id'         => 0,
				'email'      => $to,
				'first_name' => wp_get_current_user()->first_name,
				'last_name'  => wp_get_current_user()->last_name,
				'status'     => 'subscribed',
				'fields'     => '',
				'confirm_key' => '',
				'manage_key' => '',
				'sent'       => 0,
			);
		}

		$message = Mailhouse_Emails::render( $post_id, $subscriber );

		return Mailhouse_Mailer::send(
			$to,
			/* translators: %s: subject line. */
			sprintf( __( '[Test] %s', 'mailhouse' ), $message['subject'] ),
			$message['html'],
			array(
				'text'        => $message['text'],
				'from'        => mailhouse_clean_email( mailhouse_option( 'campaign_from_email' ) ),
				'from_name'   => (string) mailhouse_option( 'campaign_from_name' ),
				'reply_to'    => mailhouse_clean_email( mailhouse_option( 'campaign_reply_to' ) ),
				'campaign_id' => $post_id,
			)
		);
	}

	/**
	 * Copy an email, so last month's issue can be this month's starting point.
	 *
	 * @return void
	 */
	public function duplicate_email() {
		$post_id = isset( $_GET['email'] ) ? absint( $_GET['email'] ) : 0;

		check_admin_referer( 'mailhouse_duplicate_email_' . $post_id );

		if ( ! mailhouse_can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'mailhouse' ), '', array( 'response' => 403 ) );
		}

		$original = get_post( $post_id );

		if ( ! $original || Mailhouse_Emails::POST_TYPE !== $original->post_type ) {
			wp_die( esc_html__( 'That email does not exist.', 'mailhouse' ) );
		}

		$copy = wp_insert_post(
			array(
				'post_type'    => Mailhouse_Emails::POST_TYPE,
				'post_status'  => 'draft',
				/* translators: %s: original title. */
				'post_title'   => sprintf( __( '%s (copy)', 'mailhouse' ), $original->post_title ),
				'post_content' => $original->post_content,
			)
		);

		if ( $copy && ! is_wp_error( $copy ) ) {
			foreach ( array( '_mailhouse_type', '_mailhouse_subject', '_mailhouse_preview', '_mailhouse_tag', '_mailhouse_post_types' ) as $key ) {
				$value = get_post_meta( $post_id, $key, true );

				if ( '' !== $value ) {
					update_post_meta( $copy, $key, $value );
				}
			}

			wp_safe_redirect( (string) get_edit_post_link( $copy, 'raw' ) );
			exit;
		}

		wp_safe_redirect( admin_url( 'edit.php?post_type=' . Mailhouse_Emails::POST_TYPE ) );
		exit;
	}
}
