<?php
/**
 * Settings › Vetter.
 *
 * @package Vetter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin screen.
 */
class Vetter_Admin {

	const PAGE = 'vetter';

	/**
	 * Hook up the admin screen.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'scripts' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_vetter_refresh', array( __CLASS__, 'refresh_now' ) );
		add_action( 'admin_post_vetter_turn_on', array( __CLASS__, 'turn_on' ) );
		add_action( 'admin_post_vetter_allow', array( __CLASS__, 'allow_ip' ) );
		add_action( 'admin_notices', array( __CLASS__, 'welcome' ) );
		add_filter( 'site_status_tests', array( __CLASS__, 'site_health' ) );
		add_action( 'add_option_' . Vetter_Plugin::OPTION, array( __CLASS__, 'after_save' ), 10, 0 );
		add_action( 'update_option_' . Vetter_Plugin::OPTION, array( __CLASS__, 'after_save' ), 10, 0 );
		add_filter( 'plugin_action_links_' . plugin_basename( VETTER_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Menu entry.
	 */
	public static function menu() {
		add_options_page( __( 'Vetter', 'vetter' ), __( 'Vetter', 'vetter' ), 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	/**
	 * Styles for the settings page and the Dashboard widget; the Pro URL field only shows for that list.
	 *
	 * @param string $hook Current admin page.
	 */
	public static function scripts( $hook ) {
		$page = 'settings_page_' . self::PAGE === $hook;
		if ( ! $page && 'index.php' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'vetter-admin', plugins_url( 'assets/admin.css', VETTER_FILE ), array(), VETTER_VERSION );
		if ( ! $page ) {
			return;
		}
		wp_register_script( 'vetter-admin', false, array(), VETTER_VERSION, true );
		wp_enqueue_script( 'vetter-admin' );
		wp_add_inline_script(
			'vetter-admin',
			"(function(){var s=document.getElementById('vetter-list'),r=document.getElementById('vetter-url-row');if(!s||!r){return;}s.addEventListener('change',function(){r.classList.toggle('hidden',s.value!=='custom');if(s.value==='custom'){document.getElementById('vetter-url').focus();}});})();"
		);
	}

	/**
	 * Address of one of the page's tabs.
	 *
	 * @param string $tab overview or settings.
	 * @return string
	 */
	public static function tab_url( $tab ) {
		return admin_url( 'options-general.php?page=' . self::PAGE . ( 'settings' === $tab ? '&tab=settings' : '' ) );
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Settings', 'vetter' ) . '</a>' );
		return $links;
	}

	/**
	 * Register the option.
	 */
	public static function register() {
		register_setting(
			self::PAGE,
			Vetter_Plugin::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Validate and clean the submitted settings.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		static $done = null;
		if ( null !== $done ) {
			return $done; // WordPress runs this twice when the option is first created.
		}
		$old   = Vetter_Plugin::settings();
		$input = is_array( $input ) ? $input : array();
		$out   = array();

		$out['enabled'] = empty( $input['enabled'] ) ? 0 : 1;

		$list        = isset( $input['list'] ) ? sanitize_key( $input['list'] ) : 'all-7d';
		$out['list'] = array_key_exists( $list, Vetter_Plugin::lists() ) ? $list : 'all-7d';

		$url               = isset( $input['custom_url'] ) ? trim( sanitize_text_field( $input['custom_url'] ) ) : '';
		$out['custom_url'] = '' === $url ? '' : esc_url_raw( $url, array( 'https' ) );
		// Only Vetter links since 1.3.0. Another link that was saved before then keeps working.
		if ( '' !== $out['custom_url'] && 0 !== strpos( $out['custom_url'], 'https://vetter.sh/' ) && $out['custom_url'] !== $old['custom_url'] ) {
			$out['custom_url'] = '';
		}
		if ( 'custom' === $out['list'] && '' === $out['custom_url'] ) {
			add_settings_error( Vetter_Plugin::OPTION, 'vetter_url', __( 'List not changed. Paste your Vetter Pro link, which starts with https://vetter.sh/, or choose one of the other lists.', 'vetter' ) );
			$out['list']       = $old['list'];
			$out['custom_url'] = $old['custom_url'];
		}

		$out['scope'] = ( isset( $input['scope'] ) && 'site' === $input['scope'] ) ? 'site' : 'forms';

		$out['mode'] = ( isset( $input['mode'] ) && 'test' === $input['mode'] ) ? 'test' : 'block';

		$allow = isset( $input['allow'] ) ? sanitize_textarea_field( $input['allow'] ) : '';
		$bad   = Vetter_List::invalidLines( $allow );
		if ( $bad ) {
			add_settings_error(
				Vetter_Plugin::OPTION,
				'vetter_allow',
				/* translators: %s: list of invalid lines */
				sprintf( __( 'Allow list not saved. These lines are not IP addresses or CIDR ranges: %s', 'vetter' ), implode( ', ', $bad ) )
			);
			$allow = $old['allow'];
		}
		$out['allow'] = $allow;

		$source           = isset( $input['ip_source'] ) ? sanitize_key( $input['ip_source'] ) : 'remote_addr';
		$out['ip_source'] = in_array( $source, array( 'remote_addr', 'xff', 'x_real_ip' ), true ) ? $source : 'remote_addr';

		$done = $out;
		return $out;
	}

	/**
	 * After saving: make sure the scheduled job exists, and download the list if it isn't there yet.
	 */
	public static function after_save() {
		$settings = Vetter_Plugin::settings();
		if ( empty( $settings['enabled'] ) ) {
			return;
		}
		Vetter_Plugin::schedule();
		$status = Vetter_Plugin::status();
		if ( empty( $status['refused_since'] ) ) {
			$status['refused_since'] = time();
			update_option( Vetter_Plugin::STATUS, $status, false );
		}
		if ( Vetter_Plugin::needs_refresh() ) {
			Vetter_Plugin::refresh();
		}
	}

	/**
	 * First screen and Test mode: turn blocking or Test mode on with one click.
	 */
	public static function turn_on() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'vetter' ), 403 );
		}
		check_admin_referer( 'vetter_turn_on' );
		$settings            = Vetter_Plugin::settings();
		$settings['enabled'] = 1;
		$settings['mode']    = isset( $_POST['vetter_mode'] ) && 'test' === sanitize_key( wp_unslash( $_POST['vetter_mode'] ) ) ? 'test' : 'block';
		update_option( Vetter_Plugin::OPTION, $settings );
		wp_safe_redirect( 'block' === $settings['mode'] ? add_query_arg( 'vetter_on', 1, self::tab_url( 'overview' ) ) : self::tab_url( 'overview' ) );
		exit;
	}

	/**
	 * "Allow" buttons: add one IP to the allow list.
	 */
	public static function allow_ip() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'vetter' ), 403 );
		}
		check_admin_referer( 'vetter_allow' );
		$ip = isset( $_POST['vetter_ip'] ) ? sanitize_text_field( wp_unslash( $_POST['vetter_ip'] ) ) : '';
		if ( ! Vetter_List::isIp( $ip ) ) {
			wp_die( esc_html__( 'That is not an IP address.', 'vetter' ), 400 );
		}
		if ( ! Vetter_Plugin::is_allowed( $ip ) ) {
			$settings          = Vetter_Plugin::settings();
			$settings['allow'] = ltrim( rtrim( $settings['allow'] ) . "\n" . $ip . ' # ' . wp_date( 'Y-m-d' ) );
			update_option( Vetter_Plugin::OPTION, $settings );
		}
		wp_safe_redirect( add_query_arg( 'vetter_allowed', rawurlencode( $ip ), self::tab_url( 'overview' ) ) );
		exit;
	}

	/**
	 * After activating, remind the owner once that Vetter is still off.
	 */
	public static function welcome() {
		if ( ! current_user_can( 'manage_options' ) || ! get_option( Vetter_Plugin::WELCOME ) ) {
			return;
		}
		delete_option( Vetter_Plugin::WELCOME );
		$screen = get_current_screen();
		if ( ! empty( Vetter_Plugin::settings()['enabled'] ) || ( $screen && 'settings_page_' . self::PAGE === $screen->id ) ) {
			return;
		}
		printf(
			'<div class="notice notice-info is-dismissible"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
			esc_html__( 'Vetter isn\'t on yet.', 'vetter' ),
			esc_html__( 'It won\'t block anything until you turn it on.', 'vetter' ),
			esc_url( self::tab_url( 'overview' ) ),
			esc_html__( 'Set up Vetter', 'vetter' )
		);
	}

	/**
	 * What to tell the owner when the list isn't being updated.
	 *
	 * @return string Empty when all is well.
	 */
	private static function health_message() {
		switch ( Vetter_Plugin::health() ) {
			case 'missing':
				return __( 'Vetter isn\'t blocking anyone because it couldn\'t download the list.', 'vetter' );
			case 'paused':
				return __( 'Blocking is paused. The list is more than 7 days old.', 'vetter' );
			case 'late':
				return __( 'The list hasn\'t been updated for more than a day. Vetter stops blocking when it\'s 7 days old.', 'vetter' );
		}
		return '';
	}

	/**
	 * Add a check to Tools > Site Health, only while Vetter is on.
	 *
	 * @param array $tests Site Health tests.
	 * @return array
	 */
	public static function site_health( $tests ) {
		if ( 'off' !== Vetter_Plugin::health() ) {
			$tests['direct']['vetter_list'] = array(
				'label' => __( 'Vetter list', 'vetter' ),
				'test'  => array( __CLASS__, 'site_health_test' ),
			);
		}
		return $tests;
	}

	/**
	 * The Site Health check.
	 *
	 * @return array
	 */
	public static function site_health_test() {
		$health  = Vetter_Plugin::health();
		$message = self::health_message();
		$error   = Vetter_Plugin::status()['error'];
		$good    = '' === $message;
		return array(
			'label'       => $good ? __( 'The Vetter blocklist is up to date', 'vetter' ) : __( 'The Vetter blocklist isn\'t being updated', 'vetter' ),
			'status'      => $good ? 'good' : ( 'late' === $health ? 'recommended' : 'critical' ),
			'badge'       => array(
				'label' => __( 'Security', 'vetter' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $good ? __( 'Vetter is getting updates as expected.', 'vetter' ) : trim( $message . ' ' . $error ) ) . '</p>',
			'actions'     => $good ? '' : '<p><a href="' . esc_url( self::tab_url( 'overview' ) ) . '">' . esc_html__( 'Open Vetter', 'vetter' ) . '</a></p>',
			'test'        => 'vetter_list',
		);
	}

	/**
	 * "Try again now" button, shown after a failed download.
	 */
	public static function refresh_now() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'vetter' ), 403 );
		}
		check_admin_referer( 'vetter_refresh' );
		Vetter_Plugin::refresh( true );
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE . '&vetter_refreshed=1' ) );
		exit;
	}

	/**
	 * Table of recent refusals (or a friendly empty state).
	 *
	 * @param array $recent  Rows of [time, ip, kind], newest first; a fourth value marks Test mode.
	 * @param int   $limit   Rows to show.
	 * @param bool  $compact Narrow layout (Dashboard).
	 */
	public static function recent_table( $recent, $limit, $compact = false ) {
		$kinds = Vetter_Plugin::kinds();

		// Group back-to-back refusals of the same IP doing the same thing into one row.
		$groups = array();
		foreach ( (array) $recent as $row ) {
			if ( ! is_array( $row ) || count( $row ) < 3 || ! Vetter_List::isIp( (string) $row[1] ) ) {
				continue;
			}
			$test = ! empty( $row[3] );
			$last = count( $groups ) - 1;
			if ( $last >= 0 && $groups[ $last ]['ip'] === $row[1] && $groups[ $last ]['kind'] === $row[2] && $groups[ $last ]['test'] === $test ) {
				++$groups[ $last ]['count'];
				continue;
			}
			$groups[] = array(
				'ip'    => (string) $row[1],
				'kind'  => (string) $row[2],
				'test'  => $test,
				'count' => 1,
				'last'  => (int) $row[0],
			);
		}
		if ( ! $groups ) {
			echo '<div class="vetter-empty"><p><strong>' . esc_html__( 'Nothing blocked yet', 'vetter' ) . '</strong></p><p>' . esc_html__( 'Blocked requests will show up here. If Cloudflare or a firewall already uses the Vetter list, it stops those IPs first, so this can stay empty.', 'vetter' ) . '</p></div>';
			return;
		}

		$head = '<table class="vetter-table"><thead><tr><th scope="col">' . esc_html__( 'IP', 'vetter' ) . '</th><th scope="col">' . esc_html__( 'Tried', 'vetter' ) . '</th><th scope="col">' . esc_html__( 'When', 'vetter' ) . '</th></tr></thead><tbody>';
		if ( ! $compact ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="vetter_allow">';
			wp_nonce_field( 'vetter_allow' );
		}
		echo $head; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
		foreach ( array_slice( $groups, 0, $limit ) as $i => $g ) {
			if ( 10 === $i && $limit > 10 ) {
				echo '</tbody></table><details class="vetter-more"><summary>' . esc_html__( 'Show older requests', 'vetter' ) . '</summary>' . $head; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- see above.
			}
			$kind = isset( $kinds[ $g['kind'] ] ) ? $kinds[ $g['kind'] ] : $kinds['form'];
			if ( $g['count'] > 1 ) {
				/* translators: 1: what was tried, 2: number of times */
				$kind = sprintf( __( '%1$s, %2$s times', 'vetter' ), $kind, number_format_i18n( $g['count'] ) );
			}
			$allow = '';
			if ( ! $compact ) {
				$allow = Vetter_Plugin::is_allowed( $g['ip'] )
					? '<span class="vetter-allowed">' . esc_html__( 'Allowed', 'vetter' ) . '</span>'
					/* translators: %s: IP address */
					: '<button class="button-link vetter-allow" name="vetter_ip" value="' . esc_attr( $g['ip'] ) . '" aria-label="' . esc_attr( sprintf( __( 'Allow %s', 'vetter' ), $g['ip'] ) ) . '">' . esc_html__( 'Allow', 'vetter' ) . '</button>';
			}
			printf(
				'<tr><td><span class="vetter-ip">%1$s</span> <a href="%2$s" target="_blank" rel="noopener">%3$s</a>%8$s</td><td>%4$s%5$s</td><td title="%6$s">%7$s</td></tr>',
				esc_html( $g['ip'] ),
				esc_url( 'https://vetter.sh/?ip=' . rawurlencode( $g['ip'] ) . '#check' ),
				esc_html__( 'Why listed?', 'vetter' ),
				esc_html( $kind ),
				$g['test'] ? '<span class="vetter-note">' . esc_html__( 'Test mode, not blocked', 'vetter' ) . '</span>' : '',
				esc_attr( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $g['last'] ) ),
				esc_html( self::ago( $g['last'] ) ),
				$allow // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
			);
		}
		echo '</tbody></table>';
		if ( count( $groups ) > 10 && $limit > 10 ) {
			echo '</details>';
		}
		if ( ! $compact ) {
			echo '</form>';
		}
	}

	/**
	 * Seven columns, one per day, today last.
	 *
	 * @param array $chart Date => count, oldest first.
	 */
	private static function chart( $chart ) {
		$max  = max( 1, max( $chart ) );
		$days = array_keys( $chart );
		echo '<ol class="vetter-chart">';
		foreach ( $chart as $date => $count ) {
			$time = (int) strtotime( $date . ' 12:00:00 UTC' );
			printf(
				'<li title="%1$s"><span class="vetter-count">%2$s</span><span class="vetter-bar" style="height:%3$dpx"></span><span class="vetter-day">%4$s</span></li>',
				esc_attr( wp_date( get_option( 'date_format' ), $time, new DateTimeZone( 'UTC' ) ) ),
				esc_html( number_format_i18n( $count ) ),
				(int) ( $count ? max( 3, round( 96 * $count / $max ) ) : 0 ),
				esc_html( end( $days ) === $date ? __( 'Today', 'vetter' ) : wp_date( 'D', $time, new DateTimeZone( 'UTC' ) ) )
			);
		}
		echo '</ol>';
	}

	/**
	 * Dashboard widget for administrators.
	 */
	public static function dashboard() {
		if ( current_user_can( 'manage_options' ) ) {
			wp_add_dashboard_widget( 'vetter_dashboard', __( 'Vetter', 'vetter' ), array( __CLASS__, 'render_dashboard' ) );
		}
	}

	/**
	 * Dashboard widget contents.
	 */
	public static function render_dashboard() {
		$s = Vetter_Plugin::settings();
		echo '<div class="vetter-ui">';
		if ( empty( $s['enabled'] ) || Vetter_Plugin::disabled() ) {
			echo '<p><strong>' . esc_html__( 'Vetter is off.', 'vetter' ) . '</strong> <a href="' . esc_url( self::tab_url( 'overview' ) ) . '">' . esc_html__( 'Turn it on', 'vetter' ) . '</a></p></div>';
			return;
		}
		$test  = Vetter_Plugin::is_test_mode();
		$stats = Vetter_Plugin::stats( $test );
		$alert = self::health_message();
		if ( $alert ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $alert ) . '</p></div>';
		}
		echo '<p class="vetter-figure"><strong>' . esc_html( number_format_i18n( $stats['week'] ) ) . '</strong> ';
		echo $test ? esc_html__( 'requests would have been blocked in the last 7 days', 'vetter' ) : esc_html__( 'requests blocked in the last 7 days', 'vetter' );
		echo '</p>';
		self::recent_table( $stats['recent'], 5, true );
		echo '<p><a href="' . esc_url( self::tab_url( 'overview' ) ) . '">' . esc_html__( 'Open Vetter', 'vetter' ) . '</a></p></div>';
	}

	/**
	 * Human time ("12 minutes ago").
	 *
	 * @param int $ts Unix time.
	 * @return string
	 */
	private static function ago( $ts ) {
		if ( empty( $ts ) ) {
			return __( 'never', 'vetter' );
		}
		/* translators: %s: time difference, e.g. "5 minutes" */
		return sprintf( __( '%s ago', 'vetter' ), human_time_diff( (int) $ts ) );
	}

	/**
	 * A small label that shows the current state.
	 *
	 * @param string $text    Label.
	 * @param bool   $on      Blocking is on: with a check mark.
	 * @param bool   $animate Draw the check mark, right after turning blocking on.
	 */
	private static function tag( $text, $on, $animate = false ) {
		echo '<span class="vetter-tag ' . ( $on ? 'is-on' : 'is-off' ) . ( $animate ? ' is-new' : '' ) . '">';
		if ( $on ) {
			echo '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 8.5l3.4 3.4L13 4.8"/></svg>';
		}
		echo esc_html( $text ) . '</span>';
	}

	/**
	 * The Vetter wordmark.
	 */
	private static function logo() {
		echo '<svg class="vetter-logo" viewBox="-30 -1420 5666 1470" role="img" aria-label="Vetter"><path fill="#121516" d="M455 0 39 -1118H317L521 -510Q546 -436 565.5 -361.0Q585 -286 604 -210Q622 -286 641.0 -361.0Q660 -436 685 -510L888 -1118H1164L746 0ZM1755.04 23Q1586.04 23 1464.54 -48.0Q1343.04 -119 1277.54 -248.0Q1212.04 -377 1212.04 -552Q1212.04 -724 1276.54 -854.5Q1341.04 -985 1459.54 -1058.5Q1578.04 -1132 1738.04 -1132Q1874.04 -1132 1990.54 -1072.5Q2107.04 -1013 2178.04 -888.5Q2249.04 -764 2249.04 -568V-486H1471.04Q1476.04 -337 1554.54 -259.0Q1633.04 -181 1758.04 -181Q1844.04 -181 1905.54 -218.0Q1967.04 -255 1993.04 -326L2232.04 -277Q2192.04 -142 2066.54 -59.5Q1941.04 23 1755.04 23ZM1472.04 -663H1996.04Q1984.04 -783 1919.54 -855.5Q1855.04 -928 1739.04 -928Q1620.04 -928 1550.54 -851.5Q1481.04 -775 1472.04 -663ZM2948.08 -1118V-914H2732.08V-315Q2732.08 -254 2757.58 -225.5Q2783.08 -197 2843.08 -197Q2861.08 -197 2890.08 -201.5Q2919.08 -206 2938.08 -210L2979.08 -9Q2936.08 4 2891.08 9.5Q2846.08 15 2805.08 15Q2644.08 15 2558.08 -65.0Q2472.08 -145 2472.08 -293V-914H2313.08V-1118H2472.08V-1384H2732.08V-1118ZM3616.12 -1118V-914H3400.12V-315Q3400.12 -254 3425.62 -225.5Q3451.12 -197 3511.12 -197Q3529.12 -197 3558.12 -201.5Q3587.12 -206 3606.12 -210L3647.12 -9Q3604.12 4 3559.12 9.5Q3514.12 15 3473.12 15Q3312.12 15 3226.12 -65.0Q3140.12 -145 3140.12 -293V-914H2981.12V-1118H3140.12V-1384H3400.12V-1118ZM4255.16 23Q4086.16 23 3964.66 -48.0Q3843.16 -119 3777.66 -248.0Q3712.16 -377 3712.16 -552Q3712.16 -724 3776.66 -854.5Q3841.16 -985 3959.66 -1058.5Q4078.16 -1132 4238.16 -1132Q4374.16 -1132 4490.66 -1072.5Q4607.16 -1013 4678.16 -888.5Q4749.16 -764 4749.16 -568V-486H3971.16Q3976.16 -337 4054.66 -259.0Q4133.16 -181 4258.16 -181Q4344.16 -181 4405.66 -218.0Q4467.16 -255 4493.16 -326L4732.16 -277Q4692.16 -142 4566.66 -59.5Q4441.16 23 4255.16 23ZM3972.16 -663H4496.16Q4484.16 -783 4419.66 -855.5Q4355.16 -928 4239.16 -928Q4120.16 -928 4050.66 -851.5Q3981.16 -775 3972.16 -663ZM4931.2 0V-1118H5183.2V-931H5195.2Q5225.2 -1028 5300.2 -1080.5Q5375.2 -1133 5471.2 -1133Q5521.2 -1133 5566.2 -1126V-887Q5550.2 -891 5514.2 -895.5Q5478.2 -900 5443.2 -900Q5334.2 -900 5262.7 -832.5Q5191.2 -765 5191.2 -658V0Z"/><path fill="#0F5C63" d="M2313.08 -1118H3616.12V-914H2313.08Z"/></svg>';
	}

	/**
	 * The page: header, tabs, then Overview or Settings.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$tab       = isset( $_GET['tab'] ) && 'settings' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ? 'settings' : 'overview';
		$refreshed = isset( $_GET['vetter_refreshed'] );
		$added     = isset( $_GET['vetter_allowed'] ) ? sanitize_text_field( wp_unslash( $_GET['vetter_allowed'] ) ) : '';
		// phpcs:enable
		$s       = Vetter_Plugin::settings();
		$status  = Vetter_Plugin::status();
		$ip      = Vetter_Plugin::client_ip();
		$stale   = ! empty( $status['fetched_at'] ) && time() - (int) $status['fetched_at'] > Vetter_Plugin::MAX_AGE;
		$listed  = $ip && ! empty( $status['fetched_at'] ) && Vetter_List::contains( Vetter_Plugin::read_list(), $ip );
		$allowed = $ip && Vetter_Plugin::is_allowed( $ip );
		?>
		<div class="wrap vetter-ui vetter-page">
			<h1 class="screen-reader-text"><?php esc_html_e( 'Vetter', 'vetter' ); ?></h1>
			<header class="vetter-header">
				<?php self::logo(); ?>
				<nav aria-label="<?php esc_attr_e( 'Vetter', 'vetter' ); ?>">
					<a href="<?php echo esc_url( self::tab_url( 'overview' ) ); ?>"<?php echo 'overview' === $tab ? ' aria-current="page"' : ''; ?>><?php esc_html_e( 'Overview', 'vetter' ); ?></a>
					<a href="<?php echo esc_url( self::tab_url( 'settings' ) ); ?>"<?php echo 'settings' === $tab ? ' aria-current="page"' : ''; ?>><?php esc_html_e( 'Settings', 'vetter' ); ?></a>
				</nav>
				<a class="vetter-help" href="https://vetter.sh/setup/wordpress/" target="_blank" rel="noopener"><?php esc_html_e( 'Help', 'vetter' ); ?></a>
			</header>
			<hr class="wp-header-end">

			<?php if ( $refreshed && ! $status['error'] ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'The list is up to date.', 'vetter' ); ?></p></div>
			<?php endif; ?>
			<?php if ( Vetter_List::isIp( $added ) && Vetter_Plugin::is_allowed( $added ) ) : ?>
				<div class="notice notice-success is-dismissible"><p>
					<?php
					/* translators: %s: IP address */
					echo esc_html( sprintf( __( '%s is on your allow list, so Vetter won\'t block it.', 'vetter' ), $added ) );
					?>
					<a href="<?php echo esc_url( self::tab_url( 'settings' ) . '#vetter-allow' ); ?>"><?php esc_html_e( 'Edit the allow list', 'vetter' ); ?></a>
				</p></div>
			<?php endif; ?>
			<?php if ( Vetter_Plugin::disabled() ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'VETTER_DISABLE is set in wp-config.php, so nothing is blocked or downloaded.', 'vetter' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $listed && ! $allowed ) : ?>
				<div class="notice notice-warning vetter-error">
					<p>
						<?php
						/* translators: %s: the admin's IP address */
						echo esc_html( sprintf( __( 'Your own IP (%s) is on the Vetter list. Allow it so you don\'t get locked out.', 'vetter' ), $ip ) );
						?>
					</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="vetter_allow">
						<?php wp_nonce_field( 'vetter_allow' ); ?>
						<button class="button" name="vetter_ip" value="<?php echo esc_attr( $ip ); ?>"><?php esc_html_e( 'Allow my IP', 'vetter' ); ?></button>
					</form>
				</div>
			<?php endif; ?>
			<?php if ( $status['error'] || $stale ) : ?>
				<div class="notice notice-error vetter-error">
					<p><strong><?php echo $stale ? esc_html__( 'Blocking is paused. The list is more than 7 days old.', 'vetter' ) : esc_html__( 'Vetter couldn\'t update the list.', 'vetter' ); ?></strong>
						<?php echo esc_html( $status['error'] ? $status['error'] : __( 'Check that WP-Cron runs on your site.', 'vetter' ) ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="vetter_refresh">
						<?php wp_nonce_field( 'vetter_refresh' ); ?>
						<button class="button"><?php esc_html_e( 'Try again now', 'vetter' ); ?></button>
					</form>
				</div>
			<?php endif; ?>

			<?php
			if ( 'settings' === $tab ) {
				self::render_settings( $s );
			} elseif ( empty( $s['enabled'] ) ) {
				self::render_start();
			} else {
				self::render_overview( $s, $status, $ip, $listed, $allowed, $stale );
			}
			?>
			<footer class="vetter-footer">
				<?php
				echo wp_kses(
					__( 'The list is free to use on your own systems. You can\'t resell or republish it (<a href="https://vetter.sh/terms.html" target="_blank" rel="noopener">terms</a>). Locked out? Add <code>define( \'VETTER_DISABLE\', true );</code> to wp-config.php.', 'vetter' ),
					array(
						'a'    => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
						'code' => array(),
					)
				);
				?>
			</footer>
		</div>
		<?php
	}

	/**
	 * First screen, while Vetter is off.
	 */
	private static function render_start() {
		?>
		<section class="vetter-start">
			<h2><?php esc_html_e( 'Keep known attackers away from your logins, forms, and checkout', 'vetter' ); ?></h2>
			<p><?php esc_html_e( 'Vetter checks every login, registration, comment, contact form, and checkout against a list of up to 10,000 IPs caught attacking other servers. Visitors who aren\'t on the list won\'t notice a thing.', 'vetter' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="vetter_turn_on">
				<?php wp_nonce_field( 'vetter_turn_on' ); ?>
				<button class="button button-primary button-hero" name="vetter_mode" value="block"><?php esc_html_e( 'Turn on blocking', 'vetter' ); ?></button>
				<button class="button button-hero" name="vetter_mode" value="test"><?php esc_html_e( 'Try Test mode first', 'vetter' ); ?></button>
			</form>
			<p class="vetter-note"><?php esc_html_e( 'Test mode doesn\'t block anyone. It only shows what would have been blocked.', 'vetter' ); ?></p>
			<p class="vetter-note">
				<?php
				echo wp_kses(
					__( 'Both options download the free IP blocklist from <a href="https://vetter.sh" target="_blank" rel="noopener">vetter.sh</a> and update it every hour.', 'vetter' ),
					array(
						'a' => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
					)
				);
				?>
			</p>
			<p class="vetter-note"><?php esc_html_e( 'Nothing about your visitors is ever sent.', 'vetter' ); ?></p>
		</section>
		<?php
	}

	/**
	 * Overview tab, while Vetter is on.
	 *
	 * @param array  $s       Settings.
	 * @param array  $status  Download status.
	 * @param string $ip      The admin's IP.
	 * @param bool   $listed  Is it on the list.
	 * @param bool   $allowed Is it on the allow list.
	 * @param bool   $stale   Is the list too old to use.
	 */
	private static function render_overview( $s, $status, $ip, $listed, $allowed, $stale ) {
		$test    = Vetter_Plugin::is_test_mode();
		$stats   = Vetter_Plugin::stats( $test );
		$just_on = isset( $_GET['vetter_on'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$look  = 'on';
		if ( Vetter_Plugin::disabled() || $stale || empty( $status['fetched_at'] ) ) {
			$state = __( 'Vetter is on, but it isn\'t blocking right now', 'vetter' );
			$look  = 'idle';
		} elseif ( $test ) {
			$state = __( 'Test mode is on, so <mark>nothing is blocked</mark>', 'vetter' );
			$look  = 'test';
		} elseif ( 'site' === $s['scope'] ) {
			$state = __( 'Vetter is protecting your whole site', 'vetter' );
		} else {
			$state = class_exists( 'WooCommerce' ) ? __( 'Vetter is protecting your logins, forms, and checkout', 'vetter' ) : __( 'Vetter is protecting your logins and forms', 'vetter' );
		}
		?>
		<section class="vetter-state is-<?php echo esc_attr( $look ); ?>">
			<div class="vetter-state-line">
				<h2><?php echo wp_kses( $state, array( 'mark' => array() ) ); ?></h2>
				<?php if ( 'on' === $look ) : ?>
					<?php self::tag( __( 'Blocking enabled', 'vetter' ), true, $just_on ); ?>
				<?php elseif ( 'test' === $look ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="vetter_turn_on">
						<?php wp_nonce_field( 'vetter_turn_on' ); ?>
						<button class="button button-primary" name="vetter_mode" value="block"><?php esc_html_e( 'Turn on blocking', 'vetter' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
			<p class="vetter-covers"><?php echo 'site' === $s['scope'] ? esc_html__( 'Covers every page WordPress creates, plus logins, comments, forms, and checkout.', 'vetter' ) : esc_html__( 'Covers the login page, registrations, password resets, comments, contact forms, checkout, XML-RPC, and REST API changes.', 'vetter' ); ?></p>
		</section>
		<section class="vetter-summary">
			<div>
				<p class="vetter-figure"><strong><?php echo esc_html( number_format_i18n( $stats['week'] ) ); ?></strong>
					<?php echo $test ? esc_html__( 'requests would have been blocked in the last 7 days', 'vetter' ) : esc_html__( 'requests blocked in the last 7 days', 'vetter' ); ?></p>
				<p class="vetter-note">
					<?php
					if ( ! $test && ! empty( $stats['since'] ) ) {
						/* translators: 1: total count, 2: date */
						echo esc_html( sprintf( __( '%1$s in total since %2$s', 'vetter' ), number_format_i18n( $stats['total'] ), wp_date( get_option( 'date_format' ), (int) $stats['since'] ) ) );
					} else {
						/* translators: %s: total count */
						echo esc_html( sprintf( __( '%s in total', 'vetter' ), number_format_i18n( $stats['total'] ) ) );
					}
					?>
				</p>
			</div>
			<?php
			if ( $stats['week'] ) {
				self::chart( $stats['chart'] );
			}
			?>
		</section>

		<div class="vetter-columns">
			<section>
				<h3><?php echo $test ? esc_html__( 'Recent requests from listed IPs', 'vetter' ) : esc_html__( 'Recent blocks', 'vetter' ); ?></h3>
				<?php self::recent_table( $stats['recent'], 50 ); ?>
			</section>
			<section>
				<h3><?php esc_html_e( 'Your list', 'vetter' ); ?></h3>
				<dl class="vetter-facts">
					<dt><?php esc_html_e( 'IPs and ranges', 'vetter' ); ?></dt><dd><?php echo esc_html( number_format_i18n( (int) $status['entries'] ) ); ?></dd>
					<dt><?php esc_html_e( 'Last checked', 'vetter' ); ?></dt><dd><?php echo esc_html( self::ago( $status['checked_at'] ) ); ?></dd>
					<dt><?php esc_html_e( 'Checks for updates', 'vetter' ); ?></dt><dd><?php echo Vetter_Plugin::is_pro_list() ? esc_html__( 'Every 15 minutes', 'vetter' ) : esc_html__( 'Every hour', 'vetter' ); ?></dd>
					<dt><?php esc_html_e( 'Your IP', 'vetter' ); ?></dt><dd><span class="vetter-ip"><?php echo esc_html( $ip ? $ip : __( 'unknown', 'vetter' ) ); ?></span>
						<?php
						if ( $allowed ) {
							esc_html_e( 'On your allow list', 'vetter' );
						} elseif ( $listed ) {
							echo '<strong>' . esc_html__( 'On the Vetter list', 'vetter' ) . '</strong>';
						} else {
							esc_html_e( 'Not listed', 'vetter' );
						}
						?>
					</dd>
				</dl>
			</section>
		</div>
		<?php
	}

	/**
	 * Settings tab.
	 *
	 * @param array $s Settings.
	 */
	private static function render_settings( $s ) {
		$name = Vetter_Plugin::OPTION;
		?>
		<form method="post" action="options.php" class="vetter-settings">
			<?php settings_fields( self::PAGE ); ?>

			<section>
				<h3><?php esc_html_e( 'Protection', 'vetter' ); ?></h3>
				<div>
					<label class="vetter-choice"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[enabled]" value="1" <?php checked( $s['enabled'], 1 ); ?>>
						<span><strong><?php esc_html_e( 'Turn Vetter on', 'vetter' ); ?></strong> <?php esc_html_e( 'Nothing is downloaded or blocked while this is off.', 'vetter' ); ?></span></label>
					<fieldset><legend><?php esc_html_e( 'Mode', 'vetter' ); ?></legend>
						<label class="vetter-choice"><input type="radio" name="<?php echo esc_attr( $name ); ?>[mode]" value="block" <?php checked( $s['mode'], 'block' ); ?>>
							<span><strong><?php esc_html_e( 'Block listed IPs', 'vetter' ); ?><?php $s['enabled'] && 'block' === $s['mode'] && self::tag( __( 'Enabled', 'vetter' ), true ); ?></strong></span></label>
						<label class="vetter-choice"><input type="radio" name="<?php echo esc_attr( $name ); ?>[mode]" value="test" <?php checked( $s['mode'], 'test' ); ?>>
							<span><strong><?php esc_html_e( 'Test mode', 'vetter' ); ?><?php $s['enabled'] && 'test' === $s['mode'] && self::tag( __( 'Blocking disabled', 'vetter' ), false ); ?></strong> <?php esc_html_e( 'Doesn\'t block anyone. Shows what would have been blocked, so you can review it first.', 'vetter' ); ?></span></label>
					</fieldset>
					<fieldset><legend><?php esc_html_e( 'What to protect', 'vetter' ); ?></legend>
						<label class="vetter-choice"><input type="radio" name="<?php echo esc_attr( $name ); ?>[scope]" value="forms" <?php checked( $s['scope'], 'forms' ); ?>>
							<span><strong><?php esc_html_e( 'Logins, forms, and checkout (recommended)', 'vetter' ); ?></strong> <?php esc_html_e( 'Also covers registrations, password resets, comments, XML-RPC, and REST API changes. Listed IPs can still view your pages.', 'vetter' ); ?></span></label>
						<label class="vetter-choice"><input type="radio" name="<?php echo esc_attr( $name ); ?>[scope]" value="site" <?php checked( $s['scope'], 'site' ); ?>>
							<span><strong><?php esc_html_e( 'Whole site', 'vetter' ); ?></strong> <?php esc_html_e( 'Listed IPs can\'t open any page. Cached pages and plain files, such as images, never reach WordPress, so they can\'t be blocked here.', 'vetter' ); ?></span></label>
					</fieldset>
				</div>
			</section>

			<section>
				<h3><?php esc_html_e( 'Blocklist', 'vetter' ); ?></h3>
				<div>
					<p><label for="vetter-list"><?php esc_html_e( 'List', 'vetter' ); ?></label>
						<select id="vetter-list" name="<?php echo esc_attr( $name ); ?>[list]">
							<?php foreach ( Vetter_Plugin::lists() as $key => $list ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $s['list'], $key ); ?>><?php echo esc_html( $list[0] ); ?></option>
							<?php endforeach; ?>
						</select>
						<span class="vetter-note"><?php esc_html_e( 'The recommended list is right for most sites. Free lists are checked for updates every hour.', 'vetter' ); ?></span></p>
					<p id="vetter-url-row"<?php echo 'custom' === $s['list'] ? '' : ' class="hidden"'; ?>>
						<label for="vetter-url"><?php esc_html_e( 'Your Vetter Pro link', 'vetter' ); ?></label>
						<input type="url" id="vetter-url" class="code" name="<?php echo esc_attr( $name ); ?>[custom_url]" value="<?php echo esc_attr( $s['custom_url'] ); ?>" placeholder="https://vetter.sh/pro/…/vetter-all-7d.txt">
						<span class="vetter-note">
							<?php
							echo wp_kses(
								__( 'Paste a link from your Vetter Pro page. Pro lists include every listed IP, and Vetter checks them for updates every 15 minutes. <a href="https://vetter.sh/pro.html" target="_blank" rel="noopener">About Vetter Pro</a>', 'vetter' ),
								array(
									'a' => array(
										'href'   => array(),
										'target' => array(),
										'rel'    => array(),
									),
								)
							);
							?>
						</span></p>
				</div>
			</section>

			<section>
				<h3><?php esc_html_e( 'Allow list', 'vetter' ); ?></h3>
				<div>
					<p><label for="vetter-allow"><?php esc_html_e( 'Never block these IPs', 'vetter' ); ?></label>
						<textarea id="vetter-allow" class="code" rows="5" name="<?php echo esc_attr( $name ); ?>[allow]" placeholder="203.0.113.7&#10;198.51.100.0/24 # office"><?php echo esc_textarea( $s['allow'] ); ?></textarea>
						<span class="vetter-note"><?php esc_html_e( 'One IP or range per line, such as your home or office. You can add a note after a #.', 'vetter' ); ?></span></p>
				</div>
			</section>

			<section>
				<h3><?php esc_html_e( 'Visitor IPs', 'vetter' ); ?></h3>
				<div>
					<p><label for="vetter-ip"><?php esc_html_e( 'Where to read the visitor\'s IP', 'vetter' ); ?></label>
						<select id="vetter-ip" name="<?php echo esc_attr( $name ); ?>[ip_source]">
							<option value="remote_addr" <?php selected( in_array( $s['ip_source'], array( 'remote_addr', 'cloudflare' ), true ) ); ?>><?php esc_html_e( 'Automatic (recommended)', 'vetter' ); ?></option>
							<option value="xff" <?php selected( $s['ip_source'], 'xff' ); ?>><?php esc_html_e( 'Proxy, X-Forwarded-For header', 'vetter' ); ?></option>
							<option value="x_real_ip" <?php selected( $s['ip_source'], 'x_real_ip' ); ?>><?php esc_html_e( 'Proxy, X-Real-IP header', 'vetter' ); ?></option>
						</select>
						<span class="vetter-note">
							<?php
							$ip = Vetter_Plugin::client_ip();
							/* translators: %s: the admin's IP address */
							echo esc_html( sprintf( __( 'Vetter sees your IP as %s. If that\'s the IP you get when you search "what is my IP," leave this alone.', 'vetter' ), $ip ? $ip : __( 'unknown', 'vetter' ) ) );
							?>
						</span></p>
					<details><summary><?php esc_html_e( 'My IP is different', 'vetter' ); ?></summary>
						<p><?php esc_html_e( 'Then your site is behind a proxy, and Vetter is checking the proxy\'s IP instead of the visitor\'s. Ask your host which header its proxy sets, and choose it here. Cloudflare is detected automatically.', 'vetter' ); ?></p>
						<p><?php esc_html_e( 'Visitors can\'t use this to fake their IP. Vetter only trusts these headers when the request really comes from Cloudflare or your own proxy.', 'vetter' ); ?></p>
					</details>
				</div>
			</section>

			<div class="vetter-save"><button class="button button-primary"><?php esc_html_e( 'Save changes', 'vetter' ); ?></button></div>
		</form>
		<?php
	}
}
