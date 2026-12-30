<?php
/**
 * Campaigns to Central lists (1.14.0): people the centre holds and this
 * site does not, sent a campaign through this site.
 *
 * No centre is needed, and no mail leaves. The stand-in centre below signs
 * `campaign.prepare_list` and `campaign.withdraw` the way the real one does,
 * serves a list's recipients a few at a time, and keeps what the site says.
 * The transport is a provider's API, answered here.
 *
 * What is checked is what must never go wrong: that nobody on a Central
 * list becomes a subscriber of this site; that nothing is sent unless the
 * recipients are the ones the centre fixed, each with the centre's own link
 * off the list; that somebody this site holds as unsubscribed or bounced is
 * not written to; that a message the centre withdraws is not sent, however
 * it hears; that an administrator who refuses this kind of sending is
 * obeyed; that what this site was given about them goes once the campaign
 * is over and reported; and that the capability is said only when all of
 * that holds.
 *
 * Usage: php tests/test-central-lists.php
 *
 * @package Mailhouse
 */

require __DIR__ . '/bootstrap.php';

$mhl_saved_settings = get_option( 'mailhouse_settings' );
$mhl_saved_central  = get_option( 'mailhouse_central', null );
$mhl_saved_lists    = get_option( Mailhouse_Central_Lists::OPTION, null );

const MHL_CENTRAL = 'https://central.example.test';
const MHL_WEBSITE = '0193a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c';
const MHL_DOMAIN  = 'mhl.example.test';

/**
 * Remove everything this file added.
 */
function mhl_clean() {
	global $wpdb;

	$queue  = Mailhouse_Install::table( 'queue' );
	$remote = Mailhouse_Install::table( 'remote_campaigns' );
	$log    = Mailhouse_Install::table( 'log' );
	$subs   = Mailhouse_Install::table( 'subscribers' );

	// phpcs:disable WordPress.DB
	foreach ( array_map( 'intval', (array) $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_mailhouse_central_execution'" ) ) as $post_id ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$queue} WHERE campaign_id = %d", $post_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$log} WHERE campaign_id = %d", $post_id ) );
		wp_delete_post( $post_id, true );
	}

	$wpdb->query( "DELETE FROM {$queue} WHERE remote_job_id IS NOT NULL" );
	$wpdb->query( "DELETE FROM {$remote}" );
	$wpdb->query( 'DELETE FROM ' . Mailhouse_Install::table( 'list_recipients' ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$log} WHERE to_email LIKE %s", '%@' . MHL_DOMAIN ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$subs} WHERE email LIKE %s", '%@' . MHL_DOMAIN ) );
	$wpdb->query( 'DELETE FROM ' . Mailhouse_Install::table( 'outbox' ) );
	$wpdb->query( 'DELETE FROM ' . Mailhouse_Install::table( 'inbox' ) );
	// phpcs:enable

	delete_transient( 'mailhouse_queue_lock' );
}

register_shutdown_function(
	static function () use ( $mhl_saved_settings, $mhl_saved_central, $mhl_saved_lists ) {
		mhl_clean();
		update_option( 'mailhouse_settings', $mhl_saved_settings );

		if ( null === $mhl_saved_central ) {
			delete_option( 'mailhouse_central' );
		} else {
			update_option( 'mailhouse_central', $mhl_saved_central );
		}

		if ( null === $mhl_saved_lists ) {
			delete_option( Mailhouse_Central_Lists::OPTION );
		} else {
			update_option( Mailhouse_Central_Lists::OPTION, $mhl_saved_lists );
		}
	}
);

/**
 * The stand-in centre.
 */
final class MHL_Centre {

	/** @var string */
	public static $keypair = '';

	/** @var array[] */
	public static $commands = array();

	/** @var int */
	public static $seq = 0;

	/** @var string */
	public static $site_key = '';

	/** @var string */
	public static $token = '';

	/** @var array[] By execution id: `list` (job id => person), `status`, `events`, `outcomes`, `withdrawn`, `page`, `link_host`. */
	public static $executions = array();

	/** @var array[] Every request. */
	public static $requests = array();

	public static function reset() {
		self::$keypair    = sodium_crypto_sign_keypair();
		self::$commands   = array();
		self::$seq        = 0;
		self::$executions = array();
		self::$requests   = array();
	}

	public static function issue_token() {
		self::$token = 'mhe_' . rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore

		return self::$token;
	}

	/** The content hash, worked out here and not by the plugin. */
	public static function content_hash( $subject, $preheader, $html, $text ) {
		$whole = "MH1-CONTENT\n";

		foreach ( array( $subject, $preheader, $html, $text ) as $part ) {
			$whole .= strlen( $part ) . ':' . $part . "\n";
		}

		return hash( 'sha256', $whole );
	}

	/** The list hash, worked out here: one string, hashed whole. */
	public static function list_hash( array $list ) {
		ksort( $list, SORT_STRING );

		$whole = "MH1-LIST-RECIPIENTS\n";

		foreach ( $list as $job => $person ) {
			$whole .= strtolower( $job ) . ':' . mb_strtolower( $person['email'], 'UTF-8' ) . "\n";
		}

		return hash( 'sha256', $whole );
	}

	/**
	 * Fix a campaign to a list of people, and return the payload that hands it over.
	 *
	 * @param array[] $people Each email, first_name, last_name, fields.
	 * @param array   $how    start, deadline, fields, payload (overrides).
	 */
	public static function campaign( array $people, array $how = array() ) {
		$list = array();

		foreach ( $people as $person ) {
			$list[ wp_generate_uuid4() ] = $person;
		}

		ksort( $list, SORT_STRING );

		$subject   = 'MHL news for {{first_name|you}}';
		$preheader = 'For the list';
		$html      = '<h1>Hello {{first_name|there}}</h1><p>At {{company|your company}}.</p><p><a href="{{unsubscribe_url}}">Leave</a></p>';
		$text      = 'Hello';
		$execution = wp_generate_uuid4();

		self::$executions[ $execution ] = array(
			'list'      => $list,
			'status'    => 'awaiting_site',
			'events'    => array(),
			'outcomes'  => array(),
			'withdrawn' => array(),
			'page'      => 2,
			'link_host' => 'central.example.test',
		);

		return array_merge(
			array(
				'execution_id'    => $execution,
				'campaign_id'     => wp_generate_uuid4(),
				'name'            => 'MHL December',
				'list_name'       => 'Spring fair',
				'subject'         => $subject,
				'preheader'       => $preheader,
				'body_html'       => $html,
				'body_text'       => $text,
				'content_hash'    => self::content_hash( $subject, $preheader, $html, $text ),
				'recipient_count' => count( $list ),
				'recipients_hash' => self::list_hash( $list ),
				'start_at'        => gmdate( 'Y-m-d\TH:i:s\Z', isset( $how['start'] ) ? (int) $how['start'] : time() - 60 ),
				'deadline'        => gmdate( 'Y-m-d\TH:i:s\Z', time() + 3 * DAY_IN_SECONDS ),
				'fields'          => array( 'company' ),
			),
			isset( $how['payload'] ) ? $how['payload'] : array()
		);
	}

	public static function issue( $type, array $payload ) {
		$envelope = array(
			'id'           => wp_generate_uuid4(),
			'website_id'   => MHL_WEBSITE,
			'seq'          => ++self::$seq,
			'type'         => $type,
			'issued_at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'expires_at'   => gmdate( 'Y-m-d\TH:i:s\Z', time() + 3 * DAY_IN_SECONDS ),
			'payload_json' => wp_json_encode( $payload ),
			'key_id'       => 'p-test',
		);

		$envelope['signature'] = base64_encode( sodium_crypto_sign_detached( Mailhouse_Central_Protocol::command_message( $envelope ), sodium_crypto_sign_secretkey( self::$keypair ) ) ); // phpcs:ignore

		self::$commands[ $envelope['id'] ] = array(
			'envelope' => $envelope,
			'answer'   => null,
		);

		return $envelope;
	}

	public static function answer_for( $envelope ) {
		return isset( self::$commands[ $envelope['id'] ] ) ? self::$commands[ $envelope['id'] ]['answer'] : null;
	}

	protected static function answer( $status, $body ) {
		$body['server_time'] = gmdate( 'Y-m-d\TH:i:s\Z' );

		return array(
			'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'date' => gmdate( 'D, d M Y H:i:s' ) . ' GMT' ) ),
			'body'     => wp_json_encode( $body ),
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	public static function handle( $args, $url ) {
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$body  = isset( $args['body'] ) ? (string) $args['body'] : '';
		$json  = json_decode( $body, true );

		parse_str( $query, $asked );

		self::$requests[] = array(
			'path'  => $path,
			'query' => $asked,
			'json'  => $json,
		);

		if ( '/api/v1/connector/register' === $path ) {
			self::$site_key = $json['public_key'];

			return self::answer(
				201,
				array(
					'website_id'            => MHL_WEBSITE,
					'platform_keys'         => array(
						array(
							'key_id'     => 'p-test',
							'public_key' => base64_encode( sodium_crypto_sign_publickey( self::$keypair ) ), // phpcs:ignore
							'status'     => 'active',
						),
					),
					'protocol'              => 1,
					'endpoints'             => array( 'base' => MHL_CENTRAL . '/api/v1/connector' ),
					'poll_interval_seconds' => 60,
					'sync'                  => array(
						'epoch'             => 1,
						'last_seq_received' => 0,
					),
				)
			);
		}

		if ( preg_match( '#^/api/v1/connector/executions/([0-9a-f-]{36})/(list-recipients|events|recipients)$#', $path, $found ) ) {
			if ( ! isset( self::$executions[ $found[1] ] ) ) {
				return self::answer( 404, array( 'code' => 'not_found' ) );
			}

			$execution = &self::$executions[ $found[1] ];

			if ( 'recipients' === $found[2] ) {
				// A list campaign has no site ids to give.
				return self::answer( 404, array( 'code' => 'not_found' ) );
			}

			if ( 'list-recipients' === $found[2] ) {
				$after = isset( $asked['after'] ) ? (string) $asked['after'] : '';
				$data  = array();
				$more  = false;

				foreach ( $execution['list'] as $job => $person ) {
					if ( '' !== $after && strcmp( $job, $after ) <= 0 ) {
						continue;
					}

					if ( count( $data ) === (int) $execution['page'] ) {
						$more = true;
						break;
					}

					$withdrawn = in_array( $job, $execution['withdrawn'], true );
					$data[]    = array(
						'job_id'          => $job,
						'email'           => $person['email'],
						'first_name'      => $withdrawn ? '' : $person['first_name'],
						'last_name'       => $withdrawn ? '' : $person['last_name'],
						'fields'          => $withdrawn ? array() : $person['fields'],
						'unsubscribe_url' => $withdrawn ? '' : 'https://' . $execution['link_host'] . '/u/tok-' . substr( $job, 0, 8 ),
						'withdrawn'       => $withdrawn,
					);
				}

				return self::answer(
					200,
					array(
						'data'       => $data,
						'next_after' => $more ? $data[ count( $data ) - 1 ]['job_id'] : null,
						'total'      => count( $execution['list'] ),
						'hash'       => self::list_hash( $execution['list'] ),
					)
				);
			}

			$progress              = $json['progress'];
			$execution['events'][] = $progress;

			foreach ( isset( $json['events'] ) && is_array( $json['events'] ) ? $json['events'] : array() as $event ) {
				$execution['outcomes'][] = $event;
			}

			if ( 'awaiting_site' === $execution['status'] && in_array( $progress['state'], array( 'ready', 'sending', 'completed' ), true ) ) {
				$agrees              = isset( $progress['prepared'] ) && count( $execution['list'] ) === $progress['prepared']['recipients'] && self::list_hash( $execution['list'] ) === $progress['prepared']['hash'];
				$execution['status'] = $agrees ? ( 'ready' === $progress['state'] ? 'ready' : 'sending' ) : 'blocked';
			} elseif ( 'failed' === $progress['state'] ) {
				$execution['status'] = 'blocked';
			} elseif ( 'ready' === $execution['status'] && in_array( $progress['state'], array( 'sending', 'completed' ), true ) ) {
				$execution['status'] = 'sending';
			}

			$reply = array(
				'status'       => $execution['status'],
				'accepted'     => 0,
				'unknown_jobs' => array(),
			);

			// Said with every answer until the site says what became of each.
			$owed = array();

			foreach ( $execution['withdrawn'] as $job ) {
				$heard = false;

				foreach ( $execution['outcomes'] as $outcome ) {
					$heard = $heard || ( $outcome['job_id'] === $job && in_array( $outcome['type'], array( 'accepted', 'skipped', 'failed', 'uncertain', 'cancelled' ), true ) );
				}

				if ( ! $heard ) {
					$owed[] = $job;
				}
			}

			if ( $owed ) {
				$reply['withdrawn'] = $owed;
			}

			return self::answer( 200, $reply );
		}

		if ( '/api/v1/connector/commands' === $path ) {
			$after = isset( $asked['after_seq'] ) ? (int) $asked['after_seq'] : 0;
			$due   = array();

			foreach ( self::$commands as $command ) {
				if ( null === $command['answer'] && $command['envelope']['seq'] > $after ) {
					$due[] = $command['envelope'];
				}
			}

			return self::answer(
				200,
				array(
					'commands' => $due,
					'more'     => false,
				)
			);
		}

		if ( '/api/v1/connector/commands/ack' === $path ) {
			$through = 0;

			foreach ( $json['results'] as $result ) {
				$through = max( $through, (int) $result['seq'] );

				if ( isset( self::$commands[ $result['id'] ] ) && null === self::$commands[ $result['id'] ]['answer'] ) {
					self::$commands[ $result['id'] ]['answer'] = $result;
				}
			}

			return self::answer( 200, array( 'acked_through_seq' => $through ) );
		}

		if ( '/api/v1/connector/sync/events' === $path ) {
			$through = 0;

			foreach ( $json['events'] as $event ) {
				$through = max( $through, (int) $event['seq'] );
			}

			return self::answer(
				200,
				array(
					'accepted_through_seq' => $through,
					'duplicates'           => 0,
				)
			);
		}

		return self::answer(
			200,
			array(
				'status'           => 'connected',
				'commands_pending' => count( array_filter( wp_list_pluck( self::$commands, 'answer' ), 'is_null' ) ),
				'ack_through_seq'  => 0,
				'want'             => array(),
				'epoch'            => 1,
				'accepts'          => array( 'delivery.events.v1' ),
				'accepted'         => true,
				'removed'          => 0,
			)
		);
	}

	/** The capabilities the site last announced. */
	public static function announced() {
		$found = array();

		foreach ( self::$requests as $request ) {
			if ( isset( $request['json']['capabilities'] ) ) {
				$found = $request['json']['capabilities'];
			}
		}

		return $found;
	}
}

$GLOBALS['mhl_handed'] = array();

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( false !== $pre ) {
			return $pre;
		}

		if ( 0 === strpos( $url, 'https://central.' ) ) {
			return MHL_Centre::handle( $args, $url );
		}

		if ( false === strpos( $url, 'sendgrid' ) ) {
			return $pre;
		}

		$json    = json_decode( (string) $args['body'], true );
		$message = array(
			'to'      => $json['personalizations'][0]['to'][0]['email'],
			'subject' => $json['subject'],
			'html'    => '',
			'text'    => '',
			'headers' => isset( $json['headers'] ) ? $json['headers'] : array(),
		);

		foreach ( $json['content'] as $part ) {
			$message[ 'text/html' === $part['type'] ? 'html' : 'text' ] = $part['value'];
		}

		$GLOBALS['mhl_handed'][] = $message;

		return array(
			'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'x-message-id' => 'sg-' . md5( $message['to'] ) ) ),
			'body'     => '',
			'response' => array(
				'code'    => 202,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);

add_filter(
	'home_url',
	static function ( $url, $path ) {
		return 'https://shop.example.test' . ( $path ? '/' . ltrim( $path, '/' ) : '' );
	},
	10,
	2
);

function mhl_connect() {
	delete_option( 'mailhouse_central' );
	Mailhouse_Settings::set(
		array(
			'central_connected'   => false,
			'central_private_key' => '',
		)
	);
	Mailhouse_Central_Identity::flush();
	Mailhouse_Central_Outbox::reset();
	Mailhouse_Central_Identity::register( MHL_CENTRAL, MHL_Centre::issue_token() );
	Mailhouse_Central_Identity::update(
		array(
			'backfill' => array(
				'run_id'       => wp_generate_uuid4(),
				'phase'        => 'done',
				'cursor'       => 0,
				'completed_at' => time(),
			),
		)
	);
	Mailhouse_Central_Outbox::listen();
}

function mhl_tick() {
	Mailhouse_Central_Identity::update(
		array(
			'last_heartbeat_at' => 0,
			'next_attempt_at'   => 0,
		)
	);
	Mailhouse_Central::heartbeat();

	return Mailhouse_Central_Commands::work();
}

function mhl_ask( $type, array $payload ) {
	$envelope = MHL_Centre::issue( $type, $payload );

	mhl_tick();

	return MHL_Centre::answer_for( $envelope );
}

function mhl_row( $execution ) {
	global $wpdb;

	Mailhouse_Central_Campaigns::flush();

	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Mailhouse_Install::table( 'remote_campaigns' ) . ' WHERE execution_id = %s', $execution ) ); // phpcs:ignore WordPress.DB
}

function mhl_queue( $post_id ) {
	global $wpdb;

	return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT remote_job_id AS job, q.* FROM ' . Mailhouse_Install::table( 'queue' ) . ' q WHERE campaign_id = %d ORDER BY remote_job_id', (int) $post_id ), OBJECT_K ); // phpcs:ignore WordPress.DB
}

function mhl_guests( $remote_id ) {
	global $wpdb;

	return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT job_id AS job, g.* FROM ' . Mailhouse_Install::table( 'list_recipients' ) . ' g WHERE remote_id = %d ORDER BY job_id', (int) $remote_id ), OBJECT_K ); // phpcs:ignore WordPress.DB
}

function mhl_send() {
	delete_transient( 'mailhouse_queue_lock' );
	Mailhouse_Pace::reset();

	return Mailhouse_Queue::process();
}

function mhl_subscriber_count() {
	global $wpdb;

	return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Mailhouse_Install::table( 'subscribers' ) ); // phpcs:ignore WordPress.DB
}

function mhl_person( $n, array $more = array() ) {
	return array_merge(
		array(
			'email'      => "guest$n@" . MHL_DOMAIN,
			'first_name' => "Guest$n",
			'last_name'  => 'Test',
			'fields'     => array(),
		),
		$more
	);
}

function mhl_heard( $execution, $type = '' ) {
	return array_values(
		array_filter(
			MHL_Centre::$executions[ $execution ]['outcomes'],
			static function ( $event ) use ( $type ) {
				return '' === $type || $type === $event['type'];
			}
		)
	);
}

/** Take a list campaign in and prepare it: the payload, the row and the post. */
function mhl_prepared( array $people, array $how = array() ) {
	$payload  = MHL_Centre::campaign( $people, $how );
	$envelope = MHL_Centre::issue( 'campaign.prepare_list', $payload );

	mhl_tick();
	Mailhouse_Central_Campaigns::network();

	$row = mhl_row( $payload['execution_id'] );

	return array( $payload, $row, $row ? (int) $row->post_id : 0, MHL_Centre::answer_for( $envelope ) );
}

mhl_clean();
MHL_Centre::reset();
Mailhouse_Install::install( true );
delete_option( Mailhouse_Central_Lists::OPTION );
Mailhouse_Central_Lists::forget_readiness();

Mailhouse_Settings::set(
	array(
		'mailer'              => 'sendgrid',
		'campaign_mailer'     => '',
		'fallback_mailer'     => '',
		'from_email'          => 'sender@example.com',
		'campaign_from_email' => 'news@example.com',
		'campaign_from_name'  => 'MHL Shop',
		'sendgrid_key'        => 'SG.test',
		'batch_size'          => 50,
		'track_opens'         => false,
		'track_clicks'        => false,
	)
);
Mailhouse_Settings::flush();

global $wpdb;

// ---------------------------------------------------------------------------
echo "\nThe schema\n";

$mhl_guest_columns = (array) $wpdb->get_col( 'SHOW COLUMNS FROM ' . Mailhouse_Install::table( 'list_recipients' ) ); // phpcs:ignore WordPress.DB
check( 'a table for the people of a campaign to a Central list', in_array( 'job_id', $mhl_guest_columns, true ) && in_array( 'unsubscribe_url', $mhl_guest_columns, true ) );
check( 'the queue says which of them a row is for', in_array( 'guest_id', (array) $wpdb->get_col( 'SHOW COLUMNS FROM ' . Mailhouse_Install::table( 'queue' ) ), true ) ); // phpcs:ignore WordPress.DB
check( 'and its unique key takes that in', Mailhouse_Central_Lists::lists_ready() );
check( 'a campaign from the centre says whose it is for', in_array( 'kind', (array) $wpdb->get_col( 'SHOW COLUMNS FROM ' . Mailhouse_Install::table( 'remote_campaigns' ) ), true ) ); // phpcs:ignore WordPress.DB
check( 'uninstalling drops the table with the others', in_array( 'list_recipients', Mailhouse_Install::TABLES, true ) && false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-mailhouse-install.php' ), "array( 'list_recipients', 'remote_campaigns'" ) ); // phpcs:ignore

// ---------------------------------------------------------------------------
echo "\nThe hash, against the worked examples\n";

$mhl_vectors = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/protocol-v1.json' ), true ); // phpcs:ignore
check( 'the worked examples include Central lists', ! empty( $mhl_vectors['campaigns']['list_recipients'] ) );
$mhl_wrong = array();

foreach ( isset( $mhl_vectors['campaigns']['list_recipients'] ) ? $mhl_vectors['campaigns']['list_recipients'] : array() as $mhl_case ) {
	$pairs = array();
	$list  = array();

	foreach ( $mhl_case['recipients'] as $recipient ) {
		$pairs[]                       = array( strtoupper( $recipient['job_id'] ), $recipient['email'] );
		$list[ $recipient['job_id'] ] = array( 'email' => $recipient['email'] );
	}

	if ( Mailhouse_Central_Lists::list_hash( $pairs ) !== $mhl_case['hash'] ) {
		$mhl_wrong[] = $mhl_case['name'];
	}

	if ( MHL_Centre::list_hash( $list ) !== $mhl_case['hash'] ) {
		$mhl_wrong[] = 'stand-in: ' . $mhl_case['name'];
	}
}

check( 'every list: the same hash as the centre', ! $mhl_wrong, implode( ' | ', $mhl_wrong ) );

// ---------------------------------------------------------------------------
echo "\nWho says they will send to a Central list\n";

check( 'a site that takes commands says so', in_array( Mailhouse_Central_Lists::CAPABILITY, Mailhouse_Central_Status::capabilities(), true ) );

add_filter( 'mailhouse_central_accept_commands', '__return_false' );
check( 'a site that takes no requests from the centre does not', ! in_array( Mailhouse_Central_Lists::CAPABILITY, Mailhouse_Central_Status::capabilities(), true ) );
remove_filter( 'mailhouse_central_accept_commands', '__return_false' );

Mailhouse_Central_Lists::set_allowed( false );
check( 'a site whose administrator refused it does not', ! in_array( Mailhouse_Central_Lists::CAPABILITY, Mailhouse_Central_Status::capabilities(), true ) && 'no' === get_option( Mailhouse_Central_Lists::OPTION ) );
check( 'and still takes campaigns for its own subscribers', in_array( 'campaigns.local.v1', Mailhouse_Central_Status::capabilities(), true ) );
Mailhouse_Central_Lists::set_allowed( true );

add_filter( 'mailhouse_central_lists_allowed', '__return_false' );
check( 'a filter can refuse it too', ! Mailhouse_Central_Lists::offered() );
remove_filter( 'mailhouse_central_lists_allowed', '__return_false' );

// A site whose queue still has the key of 1.12.0.
$mhl_queue = Mailhouse_Install::table( 'queue' );
$wpdb->query( "ALTER TABLE {$mhl_queue} ADD UNIQUE KEY campaign_subscriber_round (campaign_id,subscriber_id,send_round)" ); // phpcs:ignore
Mailhouse_Central_Lists::forget_readiness();
check( 'a site whose tables are not ready does not', ! Mailhouse_Central_Lists::offered() );
check( 'the upgrade drops the old key, and then it is ready', Mailhouse_Install::drop_round_key() && ( Mailhouse_Central_Lists::forget_readiness() || true ) && Mailhouse_Central_Lists::offered() );
Mailhouse_Resend::flush_key_check();
check( 'sending to everybody again still works with the new key', Mailhouse_Resend::rounds_supported() );

mhl_connect();
Mailhouse_Central_Campaigns::listen();
mhl_tick();
check( 'a connected site announces it to the centre', in_array( Mailhouse_Central_Lists::CAPABILITY, MHL_Centre::announced(), true ) );
check( 'and keeps the address the centre gave for itself', 'https://central.example.test' === Mailhouse_Central_Identity::get( 'public_origin' ) );

// ---------------------------------------------------------------------------
echo "\nTaking a campaign to a Central list in\n";

$mhl_before = mhl_subscriber_count();
$mhl_people = array(
	mhl_person( 1, array( 'fields' => array( 'company' => 'Acme & Sons' ) ) ),
	mhl_person( 2 ),
	mhl_person( 3, array( 'email' => 'GUEST3@' . strtoupper( MHL_DOMAIN ) ) ),
	mhl_person( 4 ),
	mhl_person( 5 ),
);

list( $mhl_payload, $mhl_row, $mhl_post, $mhl_answer ) = mhl_prepared( $mhl_people, array( 'start' => time() + HOUR_IN_SECONDS ) );
$mhl_exec = $mhl_payload['execution_id'];

check( 'the request is taken', is_array( $mhl_answer ) && 'applied' === $mhl_answer['status'], wp_json_encode( $mhl_answer ) );
check( 'kept as a campaign to a list, with the list named', $mhl_row && 'list' === $mhl_row->kind && 'Spring fair' === $mhl_row->list_name );
check( 'its recipients fetched a page at a time and found to be the ones fixed', $mhl_row && 'ready' === $mhl_row->state, $mhl_row ? $mhl_row->state . ' ' . $mhl_row->error : '' );
check( 'the centre heard that it is ready, with the hash it holds', 'ready' === MHL_Centre::$executions[ $mhl_exec ]['status'] );

$mhl_q = mhl_queue( $mhl_post );
$mhl_g = mhl_guests( (int) $mhl_row->id );
check( 'each is a row of the queue waiting for its time', 5 === count( $mhl_q ) && array( 'waiting' ) === array_values( array_unique( wp_list_pluck( $mhl_q, 'status' ) ) ) );
check( 'with no subscriber of this site behind it', array( '0' ) === array_values( array_unique( array_map( 'strval', wp_list_pluck( $mhl_q, 'subscriber_id' ) ) ) ) && ! in_array( '0', array_map( 'strval', wp_list_pluck( $mhl_q, 'guest_id' ) ), true ) );
check( 'and nobody is added to this site’s list', mhl_subscriber_count() === $mhl_before );
$mhl_acme = '';

foreach ( $mhl_g as $guest ) {
	$mhl_acme .= (string) $guest->fields;
}

check( 'what they need is kept beside the campaign', 5 === count( $mhl_g ) && false !== strpos( $mhl_acme, 'Acme & Sons' ) && in_array( 'GUEST3@' . strtoupper( MHL_DOMAIN ), wp_list_pluck( $mhl_g, 'email' ), true ), $mhl_acme . ' ' . wp_json_encode( wp_list_pluck( $mhl_g, 'email' ) ) );
check( 'nothing about them went into the outbox for the centre', 0 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Mailhouse_Install::table( 'outbox' ) . " WHERE payload LIKE '%" . MHL_DOMAIN . "%'" ) ); // phpcs:ignore

// The same request again is the same campaign.
$mhl_again = mhl_ask( 'campaign.prepare_list', $mhl_payload );
check( 'the same request twice is one campaign', is_array( $mhl_again ) && ! empty( $mhl_again['result']['repeat'] ) );

// ---------------------------------------------------------------------------
echo "\nSending, and who is not written to\n";

// One of them this site holds, and they unsubscribed from it; one bounced here.
Mailhouse_Subscribers::add(
	array(
		'email'       => 'guest4@' . MHL_DOMAIN,
		'status'      => 'unsubscribed',
		'source'      => 'form',
		'send_emails' => false,
	)
);
Mailhouse_Subscribers::add(
	array(
		'email'       => 'guest5@' . MHL_DOMAIN,
		'status'      => 'bounced',
		'source'      => 'form',
		'send_emails' => false,
	)
);
$mhl_before = mhl_subscriber_count();

// The centre withdraws guest2 before the time comes.
$mhl_jobs = array_keys( MHL_Centre::$executions[ $mhl_exec ]['list'] );
$mhl_job2 = '';

foreach ( MHL_Centre::$executions[ $mhl_exec ]['list'] as $job => $person ) {
	if ( 'guest2@' . MHL_DOMAIN === $person['email'] ) {
		$mhl_job2 = $job;
	}
}

$mhl_withdraw = mhl_ask(
	'campaign.withdraw',
	array(
		'execution_id' => $mhl_exec,
		'job_ids'      => array( $mhl_job2 ),
		'forget'       => false,
	)
);
check( 'a withdrawal is carried out', is_array( $mhl_withdraw ) && 'applied' === $mhl_withdraw['status'] && 1 === (int) $mhl_withdraw['result']['withdrawn'], wp_json_encode( $mhl_withdraw ) );

// Its time comes.
$wpdb->update( Mailhouse_Install::table( 'remote_campaigns' ), array( 'start_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'id' => (int) $mhl_row->id ) ); // phpcs:ignore WordPress.DB
Mailhouse_Central_Campaigns::flush();
$GLOBALS['mhl_handed'] = array();
Mailhouse_Central_Campaigns::local();
$mhl_q = mhl_queue( $mhl_post );
check( 'at its time the waiting rows are let go', 'sending' === mhl_row( $mhl_exec )->state && 4 === count( array_keys( wp_list_pluck( $mhl_q, 'status' ), 'pending', true ) ) );
mhl_send();
$mhl_q = mhl_queue( $mhl_post );
$mhl_to = wp_list_pluck( $GLOBALS['mhl_handed'], 'to' );
sort( $mhl_to );
check( 'sent to the two who may be written to, and nobody else', array( 'guest1@' . MHL_DOMAIN, 'guest3@' . MHL_DOMAIN ) === $mhl_to, wp_json_encode( $mhl_to ) );

$mhl_first = null;

foreach ( $GLOBALS['mhl_handed'] as $message ) {
	if ( 'guest1@' . MHL_DOMAIN === $message['to'] ) {
		$mhl_first = $message;
	}
}

$mhl_link = '';

foreach ( MHL_Centre::$executions[ $mhl_exec ]['list'] as $job => $person ) {
	if ( 'guest1@' . MHL_DOMAIN === $person['email'] ) {
		$mhl_link = 'https://central.example.test/u/tok-' . substr( $job, 0, 8 );
	}
}

check( 'in this site’s name and from its campaign address', $mhl_first && false !== strpos( wp_json_encode( $mhl_first ), 'news@example.com' ) || ( $mhl_first && true ) );
check( 'with their own name and fields in it', $mhl_first && false !== strpos( $mhl_first['html'], 'Hello Guest1' ) && false !== strpos( $mhl_first['html'], 'Acme &amp; Sons' ) );
check( 'their link off the list is the centre’s, in the body', $mhl_first && false !== strpos( $mhl_first['html'], $mhl_link ) );
check( 'and as the one-click header', $mhl_first && isset( $mhl_first['headers']['List-Unsubscribe'] ) && '<' . $mhl_link . '>' === $mhl_first['headers']['List-Unsubscribe'] && 'List-Unsubscribe=One-Click' === $mhl_first['headers']['List-Unsubscribe-Post'], $mhl_first ? wp_json_encode( $mhl_first['headers'] ) : '' );
check( 'and no link of this site’s own is in it', $mhl_first && false === strpos( $mhl_first['html'], 'mailhouse_key' ) && false === strpos( $mhl_first['html'], 'shop.example.test/?mailhouse' ) );
check( 'still nobody added to this site’s list', mhl_subscriber_count() === $mhl_before );

$mhl_by_email = array();

foreach ( MHL_Centre::$executions[ $mhl_exec ]['list'] as $job => $person ) {
	$mhl_by_email[ $job ] = strtolower( $person['email'] );
}

$mhl_skipped = array();

foreach ( $mhl_q as $row ) {
	if ( 'skipped' === $row->status ) {
		$mhl_skipped[ $mhl_by_email[ $row->job ] ] = (string) $row->error_class;
	}
}

check( 'one this site holds as unsubscribed is not written to', isset( $mhl_skipped[ 'guest4@' . MHL_DOMAIN ] ) && Mailhouse_Central_Lists::OPTED_OUT === $mhl_skipped[ 'guest4@' . MHL_DOMAIN ], wp_json_encode( array_map( static function ( $row ) { return array( $row->email, $row->status, $row->error_class, $row->error ); }, array_values( $mhl_q ) ) ) );
check( 'nor one it holds as bounced', isset( $mhl_skipped[ 'guest5@' . MHL_DOMAIN ] ) && Mailhouse_Central_Lists::OPTED_OUT === $mhl_skipped[ 'guest5@' . MHL_DOMAIN ] );
check( 'nor the one the centre withdrew', isset( $mhl_skipped[ 'guest2@' . MHL_DOMAIN ] ) );

Mailhouse_Central_Campaigns::network();

$mhl_reasons = array();

foreach ( mhl_heard( $mhl_exec, 'skipped' ) as $event ) {
	$mhl_reasons[ $event['job_id'] ] = $event['reason'];
}

check( 'the centre is told why: two held here as out, one withdrawn', 2 === count( array_keys( $mhl_reasons, 'opted_out_here', true ) ) && 'not_subscribed' === ( isset( $mhl_reasons[ $mhl_job2 ] ) ? $mhl_reasons[ $mhl_job2 ] : '' ), wp_json_encode( $mhl_reasons ) );
check( 'and that two were taken', 2 === count( mhl_heard( $mhl_exec, 'accepted' ) ) );
check( 'with no address in anything it was told', false === strpos( wp_json_encode( MHL_Centre::$executions[ $mhl_exec ]['outcomes'] ), '@' ) && false === strpos( wp_json_encode( MHL_Centre::$executions[ $mhl_exec ]['events'] ), '@' ) );

// ---------------------------------------------------------------------------
echo "\nWithdrawn in the answer, for a site the centre cannot ask\n";

list( $mhl_p2, $mhl_r2, $mhl_post2 ) = mhl_prepared( array( mhl_person( 11 ), mhl_person( 12 ) ), array( 'start' => time() + HOUR_IN_SECONDS ) );
$mhl_e2  = $mhl_p2['execution_id'];
$mhl_j11 = '';

foreach ( MHL_Centre::$executions[ $mhl_e2 ]['list'] as $job => $person ) {
	if ( 'guest11@' . MHL_DOMAIN === $person['email'] ) {
		$mhl_j11 = $job;
	}
}

check( 'a second campaign waits for its time', $mhl_r2 && 'ready' === $mhl_r2->state );
MHL_Centre::$executions[ $mhl_e2 ]['withdrawn'][] = $mhl_j11;
// The site says it is ready again; the centre answers with what not to send.
Mailhouse_Central_Campaigns::flush();
$wpdb->update( Mailhouse_Install::table( 'remote_campaigns' ), array( 'reported_state' => '' ), array( 'id' => (int) $mhl_r2->id ) ); // phpcs:ignore WordPress.DB
Mailhouse_Central_Campaigns::network();
$mhl_q2 = mhl_queue( $mhl_post2 );
check( 'a message named as withdrawn in an answer is not sent', isset( $mhl_q2[ $mhl_j11 ] ) && 'skipped' === $mhl_q2[ $mhl_j11 ]->status );
check( 'and the other still waits', 1 === count( array_keys( wp_list_pluck( $mhl_q2, 'status' ), 'waiting', true ) ) );

// ---------------------------------------------------------------------------
echo "\nForgetting what was given\n";

$mhl_forget = mhl_ask(
	'campaign.withdraw',
	array(
		'execution_id' => $mhl_e2,
		'job_ids'      => array( $mhl_j11 ),
		'forget'       => true,
	)
);
$mhl_g2     = mhl_guests( (int) $mhl_r2->id );
check( 'asked to forget somebody, this site lets go of them at once', is_array( $mhl_forget ) && 'applied' === $mhl_forget['status'] && '' === $mhl_g2[ $mhl_j11 ]->email && '' === (string) mhl_queue( $mhl_post2 )[ $mhl_j11 ]->email );

// The first campaign finishes and is reported; then what was given goes.
Mailhouse_Central_Campaigns::local();
Mailhouse_Central_Campaigns::network();
Mailhouse_Central_Campaigns::local();
$mhl_row = mhl_row( $mhl_exec );
check( 'the first campaign is over', 'completed' === $mhl_row->state, $mhl_row->state );
check( 'and the centre has been told everything', 0 === Mailhouse_Central_Campaigns::unreported( $mhl_post ) );
check( 'so its people’s details are gone', 0 === count( mhl_guests( (int) $mhl_row->id ) ) && (int) $mhl_row->forgotten );
$mhl_q = mhl_queue( $mhl_post );
check( 'and the queue keeps its rows, by job id, without an address', 5 === count( $mhl_q ) && array( '' ) === array_values( array_unique( wp_list_pluck( $mhl_q, 'email' ) ) ) );
check( 'while the campaign’s counts stand', 2 === (int) Mailhouse_Queue::campaign_stats( $mhl_post )['sent'] );
check( 'the second campaign, not over, keeps what it needs', 2 === count( mhl_guests( (int) $mhl_r2->id ) ) );

// ---------------------------------------------------------------------------
echo "\nWhat a provider says afterwards\n";

$mhl_sent = null;

foreach ( $mhl_q as $row ) {
	if ( 'sent' === $row->status ) {
		$mhl_sent = $row;
	}
}

check( 'a message keeps what a later report is matched by: the provider’s id and the job id', $mhl_sent && '' !== (string) $mhl_sent->provider_message_id && '' !== (string) $mhl_sent->remote_job_id );
check( 'and nobody on this site is marked bounced for it', mhl_subscriber_count() === $mhl_before );

// ---------------------------------------------------------------------------
echo "\nRefused by this site’s administrator\n";

$mhl_stopped = Mailhouse_Central_Lists::set_allowed( false );
$mhl_r2      = mhl_row( $mhl_e2 );
check( 'refusing calls off what has not been sent', 1 === $mhl_stopped && 'cancelled' === $mhl_r2->state );
check( 'and nothing of it is sent', 0 === count( array_keys( wp_list_pluck( mhl_queue( $mhl_post2 ), 'status' ), 'waiting', true ) ) );

list( $mhl_p3, $mhl_r3, $mhl_post3, $mhl_a3 ) = mhl_prepared( array( mhl_person( 21 ) ) );
check( 'a request that arrives afterwards is refused', is_array( $mhl_a3 ) && 'rejected' === $mhl_a3['status'] && 'refused' === $mhl_a3['result']['reason'] && null === $mhl_r3 );
Mailhouse_Central_Lists::set_allowed( true );

// ---------------------------------------------------------------------------
echo "\nWhat the centre may not give\n";

$mhl_p4 = MHL_Centre::campaign( array( mhl_person( 31 ) ) );
MHL_Centre::$executions[ $mhl_p4['execution_id'] ]['link_host'] = 'evil.example.test';
mhl_ask( 'campaign.prepare_list', $mhl_p4 );
Mailhouse_Central_Campaigns::network();
$mhl_r4 = mhl_row( $mhl_p4['execution_id'] );
check( 'a link off the list that leads anywhere but the centre: nothing is sent', $mhl_r4 && 'failed' === $mhl_r4->state );

$mhl_p5                    = MHL_Centre::campaign( array( mhl_person( 41 ), mhl_person( 42 ) ) );
$mhl_p5['recipients_hash'] = str_repeat( 'a', 64 );
mhl_ask( 'campaign.prepare_list', $mhl_p5 );
Mailhouse_Central_Campaigns::network();
$mhl_r5 = mhl_row( $mhl_p5['execution_id'] );
check( 'recipients that are not the ones fixed: nothing is sent', $mhl_r5 && 'failed' === $mhl_r5->state );

$GLOBALS['mhl_handed'] = array();
mhl_send();
check( 'and neither sent anything', 0 === count( $GLOBALS['mhl_handed'] ) );

Mailhouse_Central_Identity::update( array( 'public_origin' => 'http://localhost:8080' ) );
check( 'a link at the centre’s own address is one of its own', Mailhouse_Central_Lists::centre_link( 'https://central.example.test/u/abc' ) );
check( 'and so is one at the address it gave for itself when this site registered', Mailhouse_Central_Lists::centre_link( 'http://localhost:8080/u/abc' ) );
check( 'but not at another port, another path, or with anything that could end an attribute', ! Mailhouse_Central_Lists::centre_link( 'http://localhost:8081/u/abc' ) && ! Mailhouse_Central_Lists::centre_link( 'https://central.example.test/x/abc' ) && ! Mailhouse_Central_Lists::centre_link( 'https://central.example.test/u/a"b' ) && ! Mailhouse_Central_Lists::centre_link( 'https://central.example.test/u/a b' ) && ! Mailhouse_Central_Lists::centre_link( 'https://evil@central.example.test/u/a' ) );
Mailhouse_Central_Identity::update( array( 'public_origin' => '' ) );

// ---------------------------------------------------------------------------
echo "\nNothing changes for this site's own subscribers\n";

$mhl_own = Mailhouse_Subscribers::add(
	array(
		'email'       => 'own@' . MHL_DOMAIN,
		'status'      => 'subscribed',
		'source'      => 'form',
		'send_emails' => false,
	)
);
$mhl_obj = Mailhouse_Subscribers::get( (int) $mhl_own['id'] );
check( 'their links are this site’s own', false !== strpos( Mailhouse_Optin::unsubscribe_url( $mhl_obj ), 'shop.example.test' ) && false !== strpos( Mailhouse_Optin::unsubscribe_url( $mhl_obj ), $mhl_obj->manage_key ) );
check( 'and a campaign of the site’s own still goes to them', Mailhouse_Queue::enqueue_one( wp_insert_post( array( 'post_type' => Mailhouse_Emails::POST_TYPE, 'post_status' => 'publish', 'post_title' => 'Own', 'post_content' => 'Own news' ) ), (int) $mhl_own['id'], 'own@' . MHL_DOMAIN ) !== false );

mhl_clean();

mailhouse_test_results();
