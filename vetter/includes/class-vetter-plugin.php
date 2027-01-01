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
	const REFUSED  = 'vetter_refused'; // 1.0.0/1.0.1 total, folded into STATS.
	const STATS    = 'vetter_stats';
	const CRON     = 'vetter_refresh';
	const WELCOME  = 'vetter_welcome'; // Set on activation: remind the owner once that Vetter is still off.
	const MAX_AGE  = 7 * DAY_IN_SECONDS;  // Stop blocking when the list is older than this.
	const LAZY_AGE = 2 * HOUR_IN_SECONDS; // Queue a refresh when the list is older than this.
	const LATE_AGE = DAY_IN_SECONDS;      // Warn the owner when the list is older than this.
	const MAX_BYTES   = 8 * MB_IN_BYTES;    // Refuse downloads larger than this (the largest Vetter list is under 1 MB).
	const MAX_ENTRIES = 200000;             // Refuse lists with more entries than this.

	/**
	 * Cloudflare edge ranges (https://www.cloudflare.com/ips/). The CF-Connecting-IP header is only
	 * trusted on requests that arrive from these addresses.
	 */
	const CLOUDFLARE = "173.245.48.0/20\n103.21.244.0/22\n103.22.200.0/22\n103.31.4.0/22\n141.101.64.0/18\n108.162.192.0/18\n190.93.240.0/20\n188.114.96.0/20\n197.234.240.0/22\n198.41.128.0/17\n162.158.0.0/15\n104.16.0.0/13\n104.24.0.0/14\n172.64.0.0/13\n131.0.72.0/22\n2400:cb00::/32\n2606:4700::/32\n2803:f800::/32\n2405:b500::/32\n2405:8100::/32\n2a06:98c0::/29\n2c0f:f248::/32";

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
			'custom'       => array( __( 'Vetter Pro list (paste your link)', 'vetter' ), '' ),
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
			'mode'       => 'block',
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
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 15 minutes, only for Vetter Pro lists.
		if ( self::disabled() ) {
			return;
		}
		$settings = self::settings();
		if ( empty( $settings['enabled'] ) ) {
			return;
		}
		// Whole-site mode, xmlrpc.php and every non-GET request: as early as a plugin can run,
		// before themes and other plugins handle the request.
		add_action( 'plugins_loaded', array( __CLASS__, 'early_check' ), 0 );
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
	 * Requests that are never checked: WP-CLI and cron. (The server calling itself comes from a
	 * local address, which is never blocked.)
	 *
	 * @return bool
	 */
	private static function exempt_request() {
		return ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron();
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
		if ( $xmlrpc ) {
			self::enforce( 'xmlrpc' );
		} elseif ( $is_post ) {
			self::enforce( self::post_kind() );
		} elseif ( 'site' === $settings['scope'] ) {
			self::enforce( 'page' );
		}
	}

	/**
	 * What a POST request is for. Only used as a label in the log: every POST is checked either way.
	 *
	 * @return string login, comment, checkout or form.
	 */
	private static function post_kind() {
		// phpcs:disable WordPress.Security.NonceVerification -- only looks at which fields exist, to label the request.
		$script = isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '';
		if ( 'wp-login.php' === $script || isset( $_POST['woocommerce-login-nonce'] ) || isset( $_POST['woocommerce-register-nonce'] ) || isset( $_POST['woocommerce-lost-password-nonce'] ) ) {
			return 'login';
		}
		if ( 'wp-comments-post.php' === $script ) {
			return 'comment';
		}
		$ajax  = isset( $_GET['wc-ajax'] ) ? sanitize_key( wp_unslash( $_GET['wc-ajax'] ) ) : '';
		$route = isset( $_GET['rest_route'] ) ? sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ) : '';
		if ( '' === $route && isset( $_SERVER['REQUEST_URI'] ) ) {
			$route = (string) strtok( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), '?' );
		}
		if ( 'checkout' === $ajax || isset( $_POST['woocommerce-process-checkout-nonce'] ) || isset( $_POST['woocommerce-pay-nonce'] ) || preg_match( '#/wc/store(/v\d+)?/checkout(/|$)#', $route ) ) {
			return 'checkout';
		}
		// phpcs:enable
		return 'form';
	}

	/**
	 * Wp-login.php: login, register, lost password, reset password.
	 */
	public static function check_login_page() {
		if ( ! self::exempt_request() ) {
			self::enforce( 'login' );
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
			self::enforce( 'login' );
		}
		return $user;
	}

	/**
	 * Test mode: listed IPs are logged but nothing is refused.
	 *
	 * @return bool
	 */
	public static function is_test_mode() {
		return 'test' === self::settings()['mode'];
	}

	/**
	 * Refuse the request if the visitor's address is listed. In test mode, only note it.
	 *
	 * @param string $kind What the request was; see kinds().
	 */
	public static function enforce( $kind = 'form' ) {
		$ip = self::client_ip();
		if ( ! self::is_blocked( $ip ) ) {
			return;
		}
		if ( self::is_test_mode() ) {
			static $noted = false; // A login passes several checks; in test mode it goes on to the next one.
			if ( ! $noted ) {
				$noted = true;
				self::log_refused( $ip, $kind, true );
			}
			return;
		}
		self::log_refused( $ip, $kind );

		// Translations load at init; requests refused before that get the English text.
		$translate = did_action( 'init' ) > 0;
		$title     = $translate ? __( 'Access denied', 'vetter' ) : 'Access denied';
		/* translators: %s: visitor IP address */
		$line1 = $translate ? __( 'Your IP address (%s) is on the Vetter blocklist used by this site.', 'vetter' ) : 'Your IP address (%s) is on the Vetter blocklist used by this site.';
		$line2 = $translate ? __( 'If you think this is a mistake, check it at <a href="https://vetter.sh">vetter.sh</a> and email <a href="mailto:delist@vetter.sh">delist@vetter.sh</a>.', 'vetter' ) : 'If you think this is a mistake, check it at <a href="https://vetter.sh">vetter.sh</a> and email <a href="mailto:delist@vetter.sh">delist@vetter.sh</a>.';

		status_header( 403 );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		header( 'X-Content-Type-Options: nosniff' );
		printf(
			'<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>%1$s</title><body style="font:16px/1.5 system-ui,sans-serif;max-width:40em;margin:4em auto;padding:0 1em"><h1>%1$s</h1><p>%2$s</p><p>%3$s</p></body>',
			esc_html( $title ),
			esc_html( sprintf( $line1, $ip ) ),
			wp_kses( $line2, array( 'a' => array( 'href' => array() ) ) )
		);
		exit;
	}

	/**
	 * Kinds of refused request, as stored in the log.
	 *
	 * @return array<string, string> kind => label
	 */
	public static function kinds() {
		return array(
			'login'    => __( 'Login', 'vetter' ),
			'xmlrpc'   => __( 'XML-RPC', 'vetter' ),
			'comment'  => __( 'Comment', 'vetter' ),
			'checkout' => __( 'Checkout', 'vetter' ),
			'form'     => __( 'Form or API change', 'vetter' ),
			'page'     => __( 'Page view', 'vetter' ),
		);
	}

	/**
	 * Note a refused request without touching the database: one short line appended to a log
	 * file in the plugin's uploads folder. Stats are built from it when an admin looks
	 * (settings page, dashboard widget) and by the hourly job.
	 *
	 * @param string $ip   Refused address.
	 * @param string $kind What the request was; see kinds().
	 * @param bool   $test Test mode: the request was let through.
	 */
	private static function log_refused( $ip, $kind, $test = false ) {
		$file = self::log_path();
		if ( ! is_dir( dirname( $file ) ) ) {
			return;
		}
		// Hard cap: if nothing folds the log, stop growing it at 2 MB (about 50,000 requests).
		if ( is_file( $file ) && (int) filesize( $file ) >= 2 * MB_IN_BYTES ) {
			return;
		}
		// Plain keys, no translated labels: this can run before translations load.
		$line = time() . ' ' . ( in_array( $kind, array( 'login', 'xmlrpc', 'comment', 'checkout', 'form', 'page' ), true ) ? $kind : 'form' ) . ' ' . $ip . ( $test ? ' t' : '' ) . "\n";
		@file_put_contents( $file, $line, FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- best effort, never break the 403.
	}

	/**
	 * Where refused requests are logged until the next fold.
	 *
	 * @return string
	 */
	private static function log_path() {
		// Same unguessable token as the list file: the log holds visitor IPs and must not be fetchable from uploads.
		$list = self::list_path();
		return dirname( $list ) . '/refused-' . substr( basename( $list, '.bin' ), 5 ) . '.log';
	}

	/**
	 * Refused-request stats: total, per day (site time zone) and the 50 most recent.
	 * Folds the pending log first.
	 *
	 * @param bool $test Counts for test mode (requests that would have been refused).
	 * @return array{total:int, today:int, week:int, chart:array, recent:array, since:int}
	 */
	public static function stats( $test = false ) {
		self::fold_log();
		$stats = get_option( self::STATS, array() );
		$stats = is_array( $stats ) ? $stats : array();
		$dkey  = $test ? 'test_days' : 'days';
		$tkey  = $test ? 'test_total' : 'total';
		$days  = isset( $stats[ $dkey ] ) && is_array( $stats[ $dkey ] ) ? $stats[ $dkey ] : array();
		$week  = 0;
		$chart = array();
		for ( $i = 6; $i >= 0; $i-- ) {
			$time          = time() - $i * DAY_IN_SECONDS;
			$key           = wp_date( 'Y-m-d', $time );
			$chart[ $key ] = isset( $days[ $key ] ) ? (int) $days[ $key ] : 0;
			$week         += $chart[ $key ];
		}
		$today  = wp_date( 'Y-m-d' );
		$status = self::status();
		return array(
			'total'  => isset( $stats[ $tkey ] ) ? (int) $stats[ $tkey ] : 0,
			'today'  => isset( $days[ $today ] ) ? (int) $days[ $today ] : 0,
			'week'   => $week,
			'chart'  => $chart,
			'recent' => self::recent_of( isset( $stats['recent'] ) && is_array( $stats['recent'] ) ? $stats['recent'] : array(), $test ),
			'since'  => (int) $status['refused_since'],
		);
	}

	/**
	 * The 50 most recent entries of one mode, newest first.
	 *
	 * @param array $recent Rows of [time, ip, kind]; a fourth value marks test mode.
	 * @param bool  $test   Test mode entries, or real blocks.
	 * @return array
	 */
	private static function recent_of( $recent, $test ) {
		$rows = array_filter(
			$recent,
			function ( $row ) use ( $test ) {
				return is_array( $row ) && ! empty( $row[3] ) === $test;
			}
		);
		usort(
			$rows,
			function ( $a, $b ) {
				return $b[0] - $a[0];
			}
		);
		return array_slice( $rows, 0, 50 );
	}

	/**
	 * Move the pending log into the stored stats. Only one fold runs at a time (lock file);
	 * the log is renamed first, so requests refused meanwhile start a new file.
	 */
	private static function fold_log() {
		$file = self::log_path();
		$old  = dirname( $file ) . '/refused.count'; // 1.0.1 counter: one byte per request.
		$prev = dirname( $file ) . '/refused.log'; // 1.0.2/1.0.3 log name; carried over once.
		if ( is_file( $prev ) && ! is_file( $file ) ) {
			@rename( $prev, $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- best effort, same folder.
		}
		if ( ! is_file( $file ) && ! is_file( $old ) && ! get_option( self::REFUSED ) ) {
			return;
		}
		if ( ! is_dir( dirname( $file ) ) ) {
			return;
		}
		$lock = @fopen( dirname( $file ) . '/fold.lock', 'c' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- serialises folds; a read-only folder must not warn admins.
		if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			if ( $lock ) {
				fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- paired with fopen.
			}
			return; // Another request is folding right now.
		}

		$stats  = get_option( self::STATS, array() );
		$stats  = is_array( $stats ) ? $stats : array();
		$total  = isset( $stats['total'] ) ? (int) $stats['total'] : 0;
		$days   = isset( $stats['days'] ) && is_array( $stats['days'] ) ? $stats['days'] : array();
		$recent = isset( $stats['recent'] ) && is_array( $stats['recent'] ) ? $stats['recent'] : array();

		$test_total = isset( $stats['test_total'] ) ? (int) $stats['test_total'] : 0;
		$test_days  = isset( $stats['test_days'] ) && is_array( $stats['test_days'] ) ? $stats['test_days'] : array();

		// Carry over totals from 1.0.0 / 1.0.1 (deleted only after the new stats are saved).
		$total += (int) get_option( self::REFUSED, 0 );
		if ( is_file( $old ) ) {
			clearstatcache( true, $old );
			$total += (int) filesize( $old );
		}

		if ( is_file( $file ) ) {
			$tmp = $file . '.' . wp_generate_password( 8, false ) . '.fold';
			if ( rename( $file, $tmp ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic handover.
				$handle = fopen( $tmp, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- read the renamed log.
				if ( $handle ) {
					flock( $handle, LOCK_SH ); // Waits for a request still appending to it.
					$kinds = self::kinds();
					$dates = array(); // Date per quarter hour: working it out for every line is slow after a flood.
					while ( false !== ( $line = fgets( $handle, 256 ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- line loop.
						$parts = explode( ' ', trim( $line ) );
						$test  = 4 === count( $parts ) && 't' === $parts[3];
						if ( ( 3 !== count( $parts ) && ! $test ) || ! ctype_digit( $parts[0] ) || ! isset( $kinds[ $parts[1] ] ) || ! Vetter_List::isIp( $parts[2] ) ) {
							continue;
						}
						$time = (int) $parts[0];
						$slot = intdiv( $time, 15 * MINUTE_IN_SECONDS );
						if ( ! isset( $dates[ $slot ] ) ) {
							$dates[ $slot ] = wp_date( 'Y-m-d', $time );
						}
						$day = $dates[ $slot ];
						if ( $test ) {
							$test_days[ $day ] = ( isset( $test_days[ $day ] ) ? (int) $test_days[ $day ] : 0 ) + 1;
							++$test_total;
							$recent[] = array( $time, $parts[2], $parts[1], 1 );
						} else {
							$days[ $day ] = ( isset( $days[ $day ] ) ? (int) $days[ $day ] : 0 ) + 1;
							++$total;
							$recent[] = array( $time, $parts[2], $parts[1] );
						}
						if ( count( $recent ) > 2000 ) {
							$recent = array_merge( self::recent_of( $recent, false ), self::recent_of( $recent, true ) );
						}
					}
					flock( $handle, LOCK_UN );
					fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- paired with fopen.
				}
				wp_delete_file( $tmp );
			}
		}

		// Keep 8 days of daily counts and the 50 most recent requests of each mode.
		krsort( $days );
		$days = array_slice( $days, 0, 8, true );
		krsort( $test_days );
		$test_days = array_slice( $test_days, 0, 8, true );
		$recent = array_merge( self::recent_of( $recent, false ), self::recent_of( $recent, true ) );

		update_option(
			self::STATS,
			array(
				'total'      => $total,
				'days'       => $days,
				'test_total' => $test_total,
				'test_days'  => $test_days,
				'recent'     => $recent,
			),
			false
		);
		delete_option( self::REFUSED );
		if ( is_file( $old ) ) {
			wp_delete_file( $old );
		}
		flock( $lock, LOCK_UN );
		fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- paired with fopen.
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
		if ( self::is_allowed( $ip ) ) {
			return false;
		}
		$status = self::status();
		if ( empty( $status['fetched_at'] ) || time() - (int) $status['fetched_at'] > self::MAX_AGE ) {
			return false; // No list, or a stale one: fail open.
		}
		return Vetter_List::contains( self::read_list(), $ip );
	}

	/**
	 * Is the address on the owner's allow list?
	 *
	 * @param string $ip Address.
	 * @return bool
	 */
	public static function is_allowed( $ip ) {
		static $packed = null;
		if ( null === $packed ) {
			$settings = self::settings();
			$packed   = '' === trim( $settings['allow'] ) ? '' : Vetter_List::packText( $settings['allow'] );
		}
		return '' !== $packed && Vetter_List::contains( $packed, $ip );
	}

	/**
	 * Is the connecting address a proxy we may take X-Forwarded-For / X-Real-IP from?
	 * Default: any local or private address. Define VETTER_TRUSTED_PROXIES in wp-config.php
	 * (IPs or CIDR ranges, comma separated) to trust only those, e.g. on a shared private network.
	 *
	 * @param string $ip Connecting address.
	 * @return bool
	 */
	private static function is_trusted_proxy( $ip ) {
		static $packed = null;
		if ( ! defined( 'VETTER_TRUSTED_PROXIES' ) ) {
			return Vetter_List::isLocal( $ip );
		}
		if ( null === $packed ) {
			$packed = Vetter_List::packText( (string) VETTER_TRUSTED_PROXIES );
		}
		return Vetter_List::contains( $packed, $ip );
	}

	/**
	 * Visitor address. Cloudflare is recognized on its own; other proxies are a setting.
	 *
	 * Proxy headers can be forged by anyone, so they are only read when the connection itself
	 * comes from the proxy: Cloudflare's published ranges for CF-Connecting-IP, a local or private
	 * address (a reverse proxy on the same host or network) for X-Forwarded-For and X-Real-IP.
	 * Otherwise the connecting address (REMOTE_ADDR) is used.
	 *
	 * @return string
	 */
	public static function client_ip() {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) ) : '';
		if ( ! Vetter_List::isIp( $remote ) ) {
			return '';
		}
		$source = self::settings()['ip_source'];
		$header = '';

		// 'cloudflare' was a separate choice before 1.3.0.
		if ( in_array( $source, array( 'remote_addr', 'cloudflare' ), true ) && isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) && self::is_cloudflare( $remote ) ) {
			$header = trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) );
		} elseif ( 'x_real_ip' === $source && self::is_trusted_proxy( $remote ) && isset( $_SERVER['HTTP_X_REAL_IP'] ) ) {
			$header = trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REAL_IP'] ) ) );
		} elseif ( 'xff' === $source && self::is_trusted_proxy( $remote ) && isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			// Proxies append to the right; only the right-hand side is trustworthy. Take the
			// right-most address that is not one of our own proxies (local) or Cloudflare.
			$hops = array_reverse( array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) ) ) );
			foreach ( $hops as $hop ) {
				if ( ! Vetter_List::isIp( $hop ) ) {
					break; // Garbage in the chain: stop rather than trust anything further left.
				}
				$header = $hop;
				if ( ! self::is_trusted_proxy( $hop ) && ! Vetter_List::isLocal( $hop ) && ! self::is_cloudflare( $hop ) ) {
					break;
				}
			}
		}

		return Vetter_List::isIp( $header ) ? $header : $remote;
	}

	/**
	 * Is the address one of Cloudflare's edge servers?
	 *
	 * @param string $ip Address.
	 * @return bool
	 */
	private static function is_cloudflare( $ip ) {
		static $packed = null;
		if ( null === $packed ) {
			$packed = Vetter_List::packText( self::CLOUDFLARE );
		}
		return Vetter_List::contains( $packed, $ip );
	}

	/**
	 * Is the list being kept up to date?
	 *
	 * @return string off, ok, missing (never downloaded), late (over a day old) or paused (too old to use).
	 */
	public static function health() {
		if ( empty( self::settings()['enabled'] ) || self::disabled() ) {
			return 'off';
		}
		$status = self::status();
		if ( empty( $status['fetched_at'] ) ) {
			return 'missing';
		}
		$age = time() - (int) $status['fetched_at'];
		if ( $age > self::MAX_AGE ) {
			return 'paused';
		}
		return $age > self::LATE_AGE ? 'late' : 'ok';
	}

	/**
	 * Does the stored list need a download now? No when the chosen list is in place and was checked recently.
	 *
	 * @return bool
	 */
	public static function needs_refresh() {
		$status = self::status();
		return self::list_url() !== $status['url']
			|| $status['error']
			|| ! is_readable( self::list_path() )
			|| time() - (int) $status['checked_at'] > ( self::is_pro_list() ? 15 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS );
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
		$name   = (string) get_option( 'vetter_file', '' );
		if ( ! preg_match( '/^list-[a-z0-9]{24}\.bin$/', $name ) ) {
			// Unguessable name: a Vetter Pro list is paid data and must not be fetchable from uploads.
			$name = 'list-' . strtolower( wp_generate_password( 24, false ) ) . '.bin';
			update_option( 'vetter_file', $name, false );
		}
		return trailingslashit( $upload['basedir'] ) . 'vetter/' . $name;
	}

	/**
	 * Packed list contents ('' when missing).
	 *
	 * @param bool $reset Read the file again (after a new list was written).
	 * @return string
	 */
	public static function read_list( $reset = false ) {
		static $packed = null;
		if ( null === $packed || $reset ) {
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
		self::fold_log();
		$url                    = self::list_url();
		$status['attempted_at'] = time();

		if ( ! wp_http_validate_url( $url ) || 0 !== strpos( $url, 'https://' ) ) {
			$status['error'] = __( 'The list URL must be a public https:// address.', 'vetter' );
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
				'timeout'             => 15,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_BYTES,
				'user-agent'          => 'Vetter-WordPress/' . VETTER_VERSION . ' (+https://vetter.sh)',
				'headers'             => $headers,
				'sslverify'           => true,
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

		$body = wp_remote_retrieve_body( $response );
		if ( strlen( $body ) >= self::MAX_BYTES ) {
			$status['error'] = __( 'The download is too large to be a Vetter list. The previous list is kept.', 'vetter' );
			update_option( self::STATUS, $status, false );
			return ! empty( $status['fetched_at'] );
		}
		$parsed = Vetter_List::parse( $body, self::MAX_ENTRIES );
		unset( $body );
		if ( null === $parsed ) {
			$status['error'] = __( 'The download is not an IP list (one IP or CIDR range per line). The previous list is kept.', 'vetter' );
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
		if ( empty( $status['refused_since'] ) ) {
			$status['refused_since'] = time();
		}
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
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			// Apache/LiteSpeed: nothing in this folder is served. (nginx ignores this; the list file name is unguessable.)
			file_put_contents( $dir . '/.htaccess', "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- tiny guard file.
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
		self::read_list( true );
		return true;
	}

	/**
	 * Is the chosen list a Vetter Pro list? Pro lists are rebuilt every 15 minutes, the free ones every hour.
	 *
	 * @return bool
	 */
	public static function is_pro_list() {
		$settings = self::settings();
		return 'custom' === $settings['list'] && 0 === strpos( $settings['custom_url'], 'https://vetter.sh/pro/' );
	}

	/**
	 * Add the 15-minute schedule.
	 *
	 * @param array $schedules WP-Cron schedules.
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		$schedules['vetter_15min'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => 'Every 15 minutes (Vetter Pro lists)',
		);
		return $schedules;
	}

	/**
	 * Make sure the refresh job exists and runs at the right interval for the chosen list.
	 */
	public static function schedule() {
		$want = self::is_pro_list() ? 'vetter_15min' : 'hourly';
		if ( wp_get_schedule( self::CRON ) === $want ) {
			return;
		}
		wp_clear_scheduled_hook( self::CRON );
		wp_schedule_event( time() + ( self::is_pro_list() ? 15 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS ), $want, self::CRON );
	}

	/**
	 * If cron has not run for a while, queue a refresh (never downloads during a visitor's request).
	 */
	public static function maybe_queue_refresh() {
		$status = self::status();
		$stale  = time() - (int) $status['fetched_at'] > ( self::is_pro_list() ? 30 * MINUTE_IN_SECONDS : self::LAZY_AGE );
		if ( ! $stale || time() - (int) $status['attempted_at'] <= 5 * MINUTE_IN_SECONDS ) {
			return;
		}
		// Record the attempt now, so a site whose cron never runs queues one event per 5 minutes at most.
		$status['attempted_at'] = time();
		update_option( self::STATUS, $status, false );
		self::schedule();
		wp_schedule_single_event( time(), self::CRON );
	}

	/**
	 * Activation: schedule the hourly job. Nothing is downloaded until the owner enables Vetter.
	 */
	public static function activate() {
		self::schedule();
		if ( empty( self::settings()['enabled'] ) ) {
			update_option( self::WELCOME, 1, false );
		}
	}

	/**
	 * Deactivation: stop the hourly job (settings and list are kept until uninstall).
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON );
	}
}
