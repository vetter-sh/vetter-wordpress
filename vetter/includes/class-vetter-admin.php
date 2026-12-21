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
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_vetter_refresh', array( __CLASS__, 'refresh_now' ) );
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
	 * Show the Pro URL field only when that list is chosen.
	 *
	 * @param string $hook Current admin page.
	 */
	public static function scripts( $hook ) {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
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
		if ( 'custom' === $out['list'] && '' === $out['custom_url'] ) {
			add_settings_error( Vetter_Plugin::OPTION, 'vetter_url', __( 'Enter a list URL starting with https://, or choose one of the Vetter lists.', 'vetter' ) );
			$out['list'] = $old['list'];
		}

		$out['scope'] = ( isset( $input['scope'] ) && 'site' === $input['scope'] ) ? 'site' : 'forms';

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
		$out['ip_source'] = in_array( $source, array( 'remote_addr', 'cloudflare', 'xff', 'x_real_ip' ), true ) ? $source : 'remote_addr';

		$done = $out;
		return $out;
	}

	/**
	 * After saving: download straight away and make sure the hourly job exists.
	 */
	public static function after_save() {
		$settings = Vetter_Plugin::settings();
		if ( empty( $settings['enabled'] ) ) {
			return;
		}
		if ( ! wp_next_scheduled( Vetter_Plugin::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', Vetter_Plugin::CRON );
		}
		$status = Vetter_Plugin::status();
		if ( empty( $status['refused_since'] ) ) {
			$status['refused_since'] = time();
			update_option( Vetter_Plugin::STATUS, $status, false );
		}
		Vetter_Plugin::refresh();
	}

	/**
	 * "Refresh now" button.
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
	 * The page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s      = Vetter_Plugin::settings();
		$status = Vetter_Plugin::status();
		$ip     = Vetter_Plugin::client_ip();
		$name   = Vetter_Plugin::OPTION;
		$stale  = ! empty( $status['fetched_at'] ) && time() - (int) $status['fetched_at'] > Vetter_Plugin::MAX_AGE;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$refreshed = isset( $_GET['vetter_refreshed'] );

		$listed  = $ip && ! empty( $status['fetched_at'] ) && Vetter_List::contains( Vetter_Plugin::read_list(), $ip );
		$allowed = $ip && Vetter_Plugin::is_allowed( $ip );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Vetter', 'vetter' ); ?></h1>
			<p><?php esc_html_e( 'Blocks IPs on the Vetter blocklist: IPs caught attacking real servers, websites and decoys. The list updates hourly.', 'vetter' ); ?>
				<a href="https://vetter.sh" target="_blank" rel="noopener">vetter.sh</a></p>

			<?php if ( $refreshed ) : ?>
				<div class="notice notice-<?php echo $status['error'] ? 'error' : 'success'; ?> is-dismissible"><p>
					<?php echo $status['error'] ? esc_html( $status['error'] ) : esc_html__( 'List refreshed.', 'vetter' ); ?>
				</p></div>
			<?php endif; ?>
			<?php if ( Vetter_Plugin::disabled() ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'VETTER_DISABLE is set in wp-config.php: nothing is blocked or downloaded.', 'vetter' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $listed && ! $allowed ) : ?>
				<div class="notice notice-warning"><p>
					<?php
					/* translators: %s: the admin's IP address */
					echo esc_html( sprintf( __( 'Your own IP (%s) is on the Vetter list. Add it to the allow list below so you are not locked out.', 'vetter' ), $ip ) );
					?>
				</p></div>
			<?php endif; ?>
			<?php if ( $stale ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'The list has not been refreshed for over 7 days, so blocking is paused. Check the error below and that WP-Cron runs.', 'vetter' ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! empty( $s['enabled'] ) ) : ?>
			<h2><?php esc_html_e( 'Status', 'vetter' ); ?></h2>
			<table class="widefat striped" style="max-width:720px">
				<tbody>
					<tr><th scope="row"><?php esc_html_e( 'IPs and ranges loaded', 'vetter' ); ?></th><td><?php echo esc_html( number_format_i18n( (int) $status['entries'] ) ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'List generated', 'vetter' ); ?></th><td><?php echo $status['generated'] ? esc_html( $status['generated'] ) : '&mdash;'; ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Last checked', 'vetter' ); ?></th><td><?php echo esc_html( self::ago( $status['checked_at'] ) ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Last error', 'vetter' ); ?></th><td><?php echo $status['error'] ? esc_html( $status['error'] ) : esc_html__( 'none', 'vetter' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Requests refused', 'vetter' ); ?></th><td>
						<?php
						echo esc_html( number_format_i18n( Vetter_Plugin::refused_total() ) );
						if ( ! empty( $status['refused_since'] ) ) {
							/* translators: %s: date */
							echo ' ' . esc_html( sprintf( __( 'since %s', 'vetter' ), wp_date( get_option( 'date_format' ), (int) $status['refused_since'] ) ) );
						}
						?>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Your IP', 'vetter' ); ?></th><td>
						<?php
						echo esc_html( $ip ? $ip : __( 'unknown', 'vetter' ) ) . ' &mdash; ';
						if ( $allowed ) {
							esc_html_e( 'on your allow list', 'vetter' );
						} elseif ( $listed ) {
							esc_html_e( 'LISTED', 'vetter' );
						} else {
							esc_html_e( 'not listed', 'vetter' );
						}
						?>
					</td></tr>
				</tbody>
			</table>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px">
				<input type="hidden" name="action" value="vetter_refresh">
				<?php wp_nonce_field( 'vetter_refresh' ); ?>
				<?php submit_button( __( 'Refresh now', 'vetter' ), 'secondary', 'vetter-refresh', false ); ?>
			</form>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Settings', 'vetter' ); ?></h2>
			<form method="post" action="options.php">
				<?php settings_fields( self::PAGE ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enable Vetter', 'vetter' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[enabled]" value="1" <?php checked( $s['enabled'], 1 ); ?>>
							<?php esc_html_e( 'Download the Vetter list and block the IPs on it', 'vetter' ); ?></label>
							<p class="description"><?php esc_html_e( 'Nothing is downloaded until this is on. The list is downloaded from vetter.sh once an hour. Nothing about your site or visitors is sent.', 'vetter' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="vetter-list"><?php esc_html_e( 'List', 'vetter' ); ?></label></th>
						<td><select id="vetter-list" name="<?php echo esc_attr( $name ); ?>[list]">
							<?php foreach ( Vetter_Plugin::lists() as $key => $list ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $s['list'], $key ); ?>><?php echo esc_html( $list[0] ); ?></option>
							<?php endforeach; ?>
						</select>
							<p class="description"><?php esc_html_e( 'Most sites should keep the recommended list. The other free lists are smaller and narrower.', 'vetter' ); ?></p></td>
					</tr>
					<tr id="vetter-url-row"<?php echo 'custom' === $s['list'] ? '' : ' class="hidden"'; ?>>
						<th scope="row"><label for="vetter-url"><?php esc_html_e( 'Vetter Pro list URL', 'vetter' ); ?></label></th>
						<td><input type="url" id="vetter-url" class="large-text code" name="<?php echo esc_attr( $name ); ?>[custom_url]" value="<?php echo esc_attr( $s['custom_url'] ); ?>" placeholder="https://vetter.sh/pro/…/vetter-all-7d.txt">
							<p class="description">
								<?php
								echo wp_kses(
									__( 'Paste a list URL from your Vetter Pro page. Pro lists are complete (no 10,000 limit) and update every 15 minutes. <a href="https://vetter.sh/pro.html" target="_blank" rel="noopener">About Vetter Pro</a>.', 'vetter' ),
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
							<p class="description"><?php esc_html_e( 'Advanced: any https address of a plain text list with one IP or CIDR range per line also works.', 'vetter' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Protect', 'vetter' ); ?></th>
						<td><fieldset>
							<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[scope]" value="forms" <?php checked( $s['scope'], 'forms' ); ?>> <?php esc_html_e( 'Logins and forms (recommended)', 'vetter' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[scope]" value="site" <?php checked( $s['scope'], 'site' ); ?>> <?php esc_html_e( 'Whole site', 'vetter' ); ?></label>
							<p class="description"><?php esc_html_e( 'Logins and forms blocks listed IPs from the login page, XML-RPC, comments, contact forms, registrations, checkout and every other form or API change. They can still read your pages.', 'vetter' ); ?></p>
							<p class="description"><?php esc_html_e( 'Whole site also blocks them from viewing any page. Pages served from a page cache (a caching plugin, your host or a CDN) never reach WordPress, so they cannot be blocked here.', 'vetter' ); ?></p>
						</fieldset></td>
					</tr>
					<tr>
						<th scope="row"><label for="vetter-allow"><?php esc_html_e( 'Allow list', 'vetter' ); ?></label></th>
						<td><textarea id="vetter-allow" class="large-text code" rows="4" name="<?php echo esc_attr( $name ); ?>[allow]" placeholder="203.0.113.7&#10;198.51.100.0/24 # office"><?php echo esc_textarea( $s['allow'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'IPs that are never blocked, such as your home or office. One IP or CIDR range per line; # starts a comment. Local and private IPs are never blocked.', 'vetter' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="vetter-ip"><?php esc_html_e( 'Client IP', 'vetter' ); ?></label></th>
						<td><select id="vetter-ip" name="<?php echo esc_attr( $name ); ?>[ip_source]">
							<option value="remote_addr" <?php selected( $s['ip_source'], 'remote_addr' ); ?>><?php esc_html_e( 'Direct connection (recommended)', 'vetter' ); ?></option>
							<option value="cloudflare" <?php selected( $s['ip_source'], 'cloudflare' ); ?>><?php esc_html_e( 'Cloudflare', 'vetter' ); ?></option>
							<option value="xff" <?php selected( $s['ip_source'], 'xff' ); ?>><?php esc_html_e( 'Proxy or load balancer: X-Forwarded-For', 'vetter' ); ?></option>
							<option value="x_real_ip" <?php selected( $s['ip_source'], 'x_real_ip' ); ?>><?php esc_html_e( 'Proxy or load balancer: X-Real-IP', 'vetter' ); ?></option>
						</select>
							<p class="description"><strong><?php esc_html_e( 'Most sites do not need to change this.', 'vetter' ); ?></strong>
								<?php esc_html_e( 'To check, compare "Your IP" in the Status table with the IP a "what is my IP" search shows you. If they match, keep "Direct connection".', 'vetter' ); ?></p>
							<ul class="description" style="list-style:disc;margin-left:1.5em">
								<li><?php esc_html_e( 'Direct connection: uses the IP that connects to your server. Right for most sites, including most hosts and Cloudflare setups where the host already passes on the real visitor IP.', 'vetter' ); ?></li>
								<li><?php esc_html_e( 'Cloudflare: choose this only if your site uses Cloudflare and "Your IP" shows a Cloudflare IP instead of yours.', 'vetter' ); ?></li>
								<li><?php esc_html_e( 'Proxy or load balancer: choose one of these only if a proxy on your own server or network sits in front of WordPress and "Your IP" shows a private IP such as 10.x.x.x or 192.168.x.x. Your host can tell you which header it sets.', 'vetter' ); ?></li>
							</ul>
							<p class="description"><?php esc_html_e( 'Vetter only trusts these headers when the request really comes from Cloudflare or your own proxy, so a wrong choice cannot let visitors fake their IP. At worst it checks the proxy IP instead.', 'vetter' ); ?></p></td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<p class="description">
				<?php
				echo wp_kses(
					__( 'List data: free for use on your own systems, no resale or republishing (<a href="https://vetter.sh/terms.html" target="_blank" rel="noopener">terms</a>). Emergency off switch: add <code>define( \'VETTER_DISABLE\', true );</code> to wp-config.php.', 'vetter' ),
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
			</p>
		</div>
		<?php
	}
}
