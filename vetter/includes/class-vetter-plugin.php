<?php
/**
 * Download, store and enforce the Vetter list.
 *
 * @package Vetter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main plugin logic.
 */
class Vetter_Plugin {

	const OPTION   = 'vetter_settings';
	const STATUS   = 'vetter_status';
	const REFUSED  = 'vetter_refused';
	const CRON     = 'vetter_refresh';
	const MAX_AGE  = 7 * DAY_IN_SECONDS;  // Stop blocking when the list is older than this.
	const LAZY_AGE = 2 * HOUR_IN_SECONDS; // Queue a refresh when the list is older than this.

	/**
	 * Built-in lists. Keys are stored in settings; labels are shown in the admin.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function lists() {
		return array(
			'all-7d'       => array( __( 'All attacks, last 7 days (recommended)', 'vetter' ), 'https://vetter.sh/lists/vetter-all-7d.txt' ),
			'all-30d'      => array( __( 'All attacks, last 30 days', 'vetter' ), 'https://vetter.sh/lists/vetter-all-30d.txt' ),
			'wordpress-7d' => array( __( 'WordPress attacks only, last 7 days', 'vetter' ), 'https://vetter.sh/lists/vetter-wordpress-7d.txt' ),
			'web-7d'       => array( __( 'Website attacks only, last 7 days', 'vetter' ), 'https://vetter.sh/lists/vetter-web-7d.txt' ),
			'custom'       => array( __( 'Custom URL (Vetter Pro or your own)', 'vetter' ), '' ),
		);
	}

	/**
	 * Settings with defaults.
	 *
	 * @return array
	 */
	public static function settings() {
		$defaults = array(
			'enabled'    => 0,
			'list'       => 'all-7d',
			'custom_url' => '',
			'scope'      => 'forms',
			'allow'      => '',
			'ip_source'  => 'remote_addr',
		);
		$saved    = get_option( self::OPTION, array() );
		return array_merge( $defaults, is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Status (download metadata) with defaults.
	 *
	 * @return array
	 */
	public static function status() {
		$defaults = array(
			'entries'       => 0,
			'generated'     => '',
			'etag'          => '',
			'last_modified' => '',
			'url'           => '',
			'fetched_at'    => 0,
			'checked_at'    => 0,
			'attempted_at'  => 0,
			'error'         => '',
			'refused_since' => 0,
		);
		$saved    = get_option( self::STATUS, array() );
		return array_merge( $defaults, is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Hook everything up.
	 */
	public static function init() {
		add_action( self::CRON, array( __CLASS__, 'refresh' ) );
		if ( self::disabled() ) {
			return;
		}
		$settings = self::settings();
		if ( empty( $settings['enabled'] ) ) {
			return;
		}
		// Whole-site mode, xmlrpc.php and every non-GET request: first thing at init, before
		// themes and other plugins handle the request.
		add_action( 'init', array( __CLASS__, 'early_check' ), 0 );
		// Login screens: wp-login.php on any method.
		add_action( 'login_init', array( __CLASS__, 'check_login_page' ), 0 );
		// Logins that do not go through wp-login.php (shop account pages, REST application passwords...).
		add_filter( 'authenticate', array( __CLASS__, 'check_authenticate' ), 0 );
		add_action( 'init', array( __CLASS__, 'maybe_queue_refresh' ) );
	}

	/**
	 * Emergency switch: define( 'VETTER_DISABLE', true ); in wp-config.php.
	 *
	 * @return bool
	 */
	public static function disabled() {
		return defined( 'VETTER_DISABLE' ) && VETTER_DISABLE;
	}

	/**
	 * Requests that are never checked: WP-CLI, cron, the server calling itself.
	 *
	 * @return bool
	 */
	private static function exempt_request() {
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
			return true;
		}
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$server = isset( $_SERVER['SERVER_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_ADDR'] ) ) : '';
		return '' !== $remote && $remote === $server;
	}

	/**
	 * Whole site, xmlrpc.php, and every request that is not GET/HEAD/OPTIONS.
	 */
	public static function early_check() {
		if ( self::exempt_request() ) {
			return;
		}
		$settings = self::settings();
		$method   = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$is_post  = ! in_array( $method, array( 'GET', 'HEAD', 'OPTIONS' ), true );
		$xmlrpc   = defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST;
		if ( 'site' === $settings['scope'] || $is_post || $xmlrpc ) {
			self::enforce();
		}
	}

	/**
	 * Wp-login.php: login, register, lost password, reset password.
	 */
	public static function check_login_page() {
		if ( ! self::exempt_request() ) {
			self::enforce();
		}
	}

	/**
	 * Any login attempt, whatever the form.
	 *
	 * @param mixed $user Passed through untouched.
	 * @return mixed
	 */
	public static function check_authenticate( $user ) {
		if ( ! self::exempt_request() ) {
			self::enforce();
		}
		return $user;
	}

	/**
	 * Refuse the request if the visitor's address is listed.
	 */
	public static function enforce() {
		$ip = self::client_ip();
		if ( ! self::is_blocked( $ip ) ) {
			return;
		}
		update_option( self::REFUSED, (int) get_option( self::REFUSED, 0 ) + 1, false );

		status_header( 403 );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		printf(
			'<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>%1$s</title><body style="font:16px/1.5 system-ui,sans-serif;max-width:40em;margin:4em auto;padding:0 1em"><h1>%1$s</h1><p>%2$s</p><p>%3$s</p></body>',
			esc_html__( 'Access denied', 'vetter' ),
			/* translators: %s: visitor IP address */
			esc_html( sprintf( __( 'Your IP address (%s) is on the Vetter blocklist used by this site.', 'vetter' ), $ip ) ),
			wp_kses(
				__( 'If you think this is a mistake, check it at <a href="https://vetter.sh">vetter.sh</a> and email <a href="mailto:delist@vetter.sh">delist@vetter.sh</a>.', 'vetter' ),
				array( 'a' => array( 'href' => array() ) )
			)
		);
		exit;
	}

	/**
	 * Is this address refused right now?
	 *
	 * @param string $ip Address.
	 * @return bool
	 */
	public static function is_blocked( $ip ) {
		if ( ! Vetter_List::isIp( $ip ) || Vetter_List::isLocal( $ip ) ) {
			return false;
		}
		$settings = self::settings();
		if ( '' !== trim( $settings['allow'] ) && Vetter_List::contains( Vetter_List::packText( $settings['allow'] ), $ip ) ) {
			return false;
		}
		$status = self::status();
		if ( empty( $status['fetched_at'] ) || time() - (int) $status['fetched_at'] > self::MAX_AGE ) {
			return false; // No list, or a stale one: fail open.
		}
		return Vetter_List::contains( self::read_list(), $ip );
	}

	/**
	 * Visitor address according to the "Client IP" setting.
	 *
	 * @return string
	 */
	public static function client_ip() {
		$settings = self::settings();
		$headers  = array(
			'cloudflare' => 'HTTP_CF_CONNECTING_IP',
			'xff'        => 'HTTP_X_FORWARDED_FOR',
			'x_real_ip'  => 'HTTP_X_REAL_IP',
		);
		$ip = '';
		if ( isset( $headers[ $settings['ip_source'] ], $_SERVER[ $headers[ $settings['ip_source'] ] ] ) ) {
			$raw = sanitize_text_field( wp_unslash( $_SERVER[ $headers[ $settings['ip_source'] ] ] ) );
			$ip  = trim( explode( ',', $raw )[0] );
		}
		if ( ! Vetter_List::isIp( $ip ) && isset( $_SERVER['REMOTE_ADDR'] ) ) {
			$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
		}
		return Vetter_List::isIp( $ip ) ? $ip : '';
	}

	/**
	 * URL of the selected list.
	 *
	 * @return string
	 */
	public static function list_url() {
		$settings = self::settings();
		if ( 'custom' === $settings['list'] ) {
			return (string) $settings['custom_url'];
		}
		$lists = self::lists();
		return isset( $lists[ $settings['list'] ] ) ? $lists[ $settings['list'] ][1] : $lists['all-7d'][1];
	}

	/**
	 * Where the packed list lives.
	 *
	 * @return string
	 */
	public static function list_path() {
		$upload = wp_upload_dir( null, false );
		return trailingslashit( $upload['basedir'] ) . 'vetter/list.bin';
	}

	/**
	 * Packed list contents ('' when missing).
	 *
	 * @return string
	 */
	public static function read_list() {
		static $packed = null;
		if ( null === $packed ) {
			$path   = self::list_path();
			$packed = is_readable( $path ) ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		}
		return $packed;
	}

	/**
	 * Download the list (hourly cron, "Refresh now", and after saving settings).
	 *
	 * @param bool $force Ignore ETag/Last-Modified and download in full.
	 * @return bool True when a usable list is in place afterwards.
	 */
	public static function refresh( $force = false ) {
		$settings = self::settings();
		$status   = self::status();
		if ( empty( $settings['enabled'] ) || self::disabled() ) {
			return false;
		}
		$url                    = self::list_url();
		$status['attempted_at'] = time();

		if ( ! wp_http_validate_url( $url ) || 0 !== strpos( $url, 'https://' ) ) {
			$status['error'] = __( 'The list URL must start with https://', 'vetter' );
			update_option( self::STATUS, $status, false );
			return false;
		}

		$headers = array();
		if ( ! $force && $url === $status['url'] && is_readable( self::list_path() ) ) {
			if ( $status['etag'] ) {
				$headers['If-None-Match'] = $status['etag'];
			}
			if ( $status['last_modified'] ) {
				$headers['If-Modified-Since'] = $status['last_modified'];
			}
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'     => 15,
				'redirection' => 3,
				'user-agent'  => 'Vetter-WordPress/' . VETTER_VERSION . ' (+https://vetter.sh)',
				'headers'     => $headers,
				'sslverify'   => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			/* translators: %s: error message */
			$status['error'] = sprintf( __( 'Download failed: %s', 'vetter' ), $response->get_error_message() );
			update_option( self::STATUS, $status, false );
			return ! empty( $status['fetched_at'] );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 304 === $code ) {
			$status['checked_at'] = time();
			$status['fetched_at'] = time();
			$status['error']      = '';
			update_option( self::STATUS, $status, false );
			return true;
		}
		if ( 200 !== $code ) {
			/* translators: %d: HTTP status code */
			$status['error'] = sprintf( __( 'Download failed: HTTP %d', 'vetter' ), $code );
			update_option( self::STATUS, $status, false );
			return ! empty( $status['fetched_at'] );
		}

		$parsed = Vetter_List::parse( wp_remote_retrieve_body( $response ) );
		if ( null === $parsed ) {
			$status['error'] = __( 'The download is not an IP list (one address or CIDR range per line). The previous list is kept.', 'vetter' );
			update_option( self::STATUS, $status, false );
			return ! empty( $status['fetched_at'] );
		}

		if ( ! self::write_list( $parsed['packed'] ) ) {
			$status['error'] = __( 'Could not save the list in the uploads folder. Check that it is writable.', 'vetter' );
			update_option( self::STATUS, $status, false );
			return ! empty( $status['fetched_at'] );
		}

		$status = array_merge(
			$status,
			array(
				'entries'       => (int) $parsed['entries'],
				'generated'     => (string) $parsed['generated'],
				'etag'          => (string) wp_remote_retrieve_header( $response, 'etag' ),
				'last_modified' => (string) wp_remote_retrieve_header( $response, 'last-modified' ),
				'url'           => $url,
				'fetched_at'    => time(),
				'checked_at'    => time(),
				'error'         => '',
			)
		);
		update_option( self::STATUS, $status, false );
		return true;
	}

	/**
	 * Save the packed list atomically.
	 *
	 * @param string $packed Packed ranges.
	 * @return bool
	 */
	private static function write_list( $packed ) {
		$path = self::list_path();
		$dir  = dirname( $path );
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- tiny guard file.
		}
		$tmp = $path . '.' . wp_generate_password( 8, false ) . '.tmp';
		if ( false === file_put_contents( $tmp, $packed ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- atomic write needs a temp file + rename.
			return false;
		}
		if ( ! rename( $tmp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic replace.
			wp_delete_file( $tmp );
			return false;
		}
		return true;
	}

	/**
	 * If cron has not run for a while, queue a refresh (never downloads during a visitor's request).
	 */
	public static function maybe_queue_refresh() {
		$status = self::status();
		$stale  = time() - (int) $status['fetched_at'] > self::LAZY_AGE;
		if ( $stale && time() - (int) $status['attempted_at'] > 5 * MINUTE_IN_SECONDS ) {
			if ( ! wp_next_scheduled( self::CRON ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON );
			}
			wp_schedule_single_event( time(), self::CRON );
		}
	}

	/**
	 * Activation: schedule the hourly job. Nothing is downloaded until the owner enables Vetter.
	 */
	public static function activate() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON );
		}
		add_option( self::REFUSED, 0, '', false );
	}

	/**
	 * Deactivation: stop the hourly job (settings and list are kept until uninstall).
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON );
	}
}
