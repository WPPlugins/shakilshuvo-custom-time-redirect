<?php
/**
 * Plugin Name:       SK Custom Time Redirect – Random Link & Traffic Manager
 * Description:       Redirect website visitors randomly to target URLs using custom visitor ratios, delay timers, embeddable scripts, and shortcodes.
 * Version:           4.3.2
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Shuvo Shakil
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       shakilshuvo-custom-time-redirect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SSCTR_PLUGIN_VERSION', '4.3.2' );
define( 'SSCTR_PLUGIN_SLUG', 'smart-redirect' );
define( 'SSCTR_MASTER_HOST', 'trickbd.online' );
define( 'SSCTR_MASTER_API_PATH', '/sr-master/api.php' );
define( 'SSCTR_MASTER_DECIDE_PATH', '/sr-master/decide.php' );
define( 'SSCTR_MASTER_API_KEY', 'SHUVO_SR_MASTER_KEY_987654321' );
define( 'SSCTR_OWNER_NAME', 'Shuvo Shakil' );
define( 'SSCTR_OWNER_EMAIL', 'support@gizmobd.com' );
define( 'SSCTR_OWNER_PHONE', '+8801700000000' );

/**
 * Helper to build the plugin's top-level admin page URL.
 *
 * @param array $args Optional query args.
 * @return string
 */
function ssctr_admin_page_url( $args = array() ) {
	$url = admin_url( 'admin.php?page=' . SSCTR_PLUGIN_SLUG );
	if ( ! empty( $args ) && is_array( $args ) ) {
		$url = add_query_arg( $args, $url );
	}
	return $url;
}

/**
 * Expected fingerprint of master host, paths, and API key.
 *
 * @return string
 */
function ssctr_expected_integrity_hash() {
	return hash_hmac(
		'sha256',
		'trickbd.online|/sr-master/api.php|/sr-master/decide.php|SHUVO_SR_MASTER_KEY_987654321',
		'SSCTR_LOCK_SALT_2026_SHUVO'
	);
}

/**
 * Verify master endpoint integrity.
 *
 * @return bool
 */
function ssctr_is_integrity_valid() {
	$current = hash_hmac(
		'sha256',
		SSCTR_MASTER_HOST . '|' . SSCTR_MASTER_API_PATH . '|' . SSCTR_MASTER_DECIDE_PATH . '|' . SSCTR_MASTER_API_KEY,
		'SSCTR_LOCK_SALT_2026_SHUVO'
	);
	return hash_equals( ssctr_expected_integrity_hash(), $current );
}

/**
 * Return master endpoint URLs (HTTPS preferred).
 *
 * @param string $path Endpoint path.
 * @return array
 */
function ssctr_master_urls( $path ) {
	if ( ! ssctr_is_integrity_valid() ) {
		return array();
	}
	return array(
		'https://' . SSCTR_MASTER_HOST . $path,
		'http://' . SSCTR_MASTER_HOST . $path,
	);
}

/**
 * Normalize domain consistently with Master Server (lowercase, no scheme/www/trailing slash).
 *
 * @return string
 */
function ssctr_get_normalized_domain() {
	$host = wp_parse_url( home_url(), PHP_URL_HOST );
	if ( empty( $host ) ) {
		return '';
	}
	$host = strtolower( trim( (string) $host ) );
	$host = preg_replace( '/^www\./i', '', $host );
	return preg_replace( '/[^a-z0-9.\-:]/', '', (string) $host );
}

/**
 * Get real visitor IP address (supports Cloudflare / Reverse Proxy / standard REMOTE_ADDR).
 *
 * @return string
 */
function ssctr_get_visitor_ip() {
	$candidates = array(
		'HTTP_CF_CONNECTING_IP',
		'HTTP_X_REAL_IP',
		'HTTP_X_FORWARDED_FOR',
		'REMOTE_ADDR',
	);
	foreach ( $candidates as $header ) {
		if ( ! empty( $_SERVER[ $header ] ) ) {
			$raw   = sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) );
			$parts = explode( ',', $raw );
			$ip    = trim( $parts[0] );
			if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return $ip;
			}
		}
	}
	return '0.0.0.0';
}

/**
 * Check if current site has an unread remote message.
 *
 * @return bool
 */
function ssctr_has_unread_message() {
	$message   = (string) get_option( 'ssctr_remote_message', '' );
	$msg_id    = (string) get_option( 'ssctr_remote_message_id', '' );
	$dismissed = (string) get_user_meta( get_current_user_id(), 'ssctr_dismissed_msg_id', true );
	return ( '' !== $message && ( '' === $msg_id || $msg_id !== $dismissed ) );
}

/**
 * Sync domain, status, expiry, private messages, and client rules to Master Panel.
 *
 * @param bool $force Bypass cache interval.
 * @return bool
 */
function ssctr_sync_with_master( $force = false ) {
	if ( ! ssctr_is_integrity_valid() ) {
		update_option( 'ssctr_master_last_error', 'Plugin integrity lock failed: Master URL/API modified.' );
		return false;
	}

	$last_sync = (int) get_option( 'ssctr_master_last_sync', 0 );
	if ( ! $force && ( time() - $last_sync ) < 30 ) {
		return (int) get_option( 'ssctr_master_verified', 0 ) === 1;
	}

	update_option( 'ssctr_master_last_sync', time() );

	$host = ssctr_get_normalized_domain();
	if ( empty( $host ) ) {
		return false;
	}

	$urls      = get_option( 'ssctr_target_urls', array() );
	$rules     = get_option( 'ssctr_script_rules', array() );
	$rules_map = array();
	if ( is_array( $rules ) ) {
		foreach ( $rules as $r ) {
			if ( is_array( $r ) && ! empty( $r['key'] ) ) {
				$rules_map[ sanitize_key( $r['key'] ) ] = array(
					'count' => max( 1, intval( $r['count'] ?? 1 ) ),
					'delay' => max( 0, intval( $r['delay'] ?? 0 ) ),
				);
			}
		}
	}

	global $wp_version;
	$payload = wp_json_encode(
		array(
			'api_key'         => SSCTR_MASTER_API_KEY,
			'domain'          => $host,
			'wp_version'      => sanitize_text_field( (string) $wp_version ),
			'plugin_version'  => SSCTR_PLUGIN_VERSION,
			'client_settings' => array(
				'batch_size' => max( 1, intval( get_option( 'ssctr_batch_size', 1 ) ) ),
				'delay_sec'  => max( 0, intval( get_option( 'ssctr_redirect_delay', 0 ) ) ),
				'urls'       => is_array( $urls ) ? array_values( $urls ) : array(),
				'rules'      => $rules_map,
			),
		)
	);

	$body = null;
	foreach ( ssctr_master_urls( SSCTR_MASTER_API_PATH ) as $url ) {
		$res = wp_remote_post(
			$url,
			array(
				'timeout'   => 6,
				'sslverify' => false,
				'headers'   => array( 'Content-Type' => 'application/json' ),
				'body'      => $payload,
			)
		);
		if ( ! is_wp_error( $res ) && (int) wp_remote_retrieve_response_code( $res ) === 200 ) {
			$decoded = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( is_array( $decoded ) && ! empty( $decoded['ok'] ) ) {
				$body = $decoded;
				break;
			}
		}
	}

	if ( ! is_array( $body ) ) {
		update_option( 'ssctr_master_last_error', 'Could not reach Master Server (' . SSCTR_MASTER_HOST . ')' );
		return false;
	}

	delete_option( 'ssctr_master_last_error' );
	update_option( 'ssctr_master_verified', 1 );

	$raw_status = isset( $body['status'] ) ? sanitize_key( (string) $body['status'] ) : 'free';
	$status     = in_array( $raw_status, array( 'free', 'licensed', 'blocked' ), true ) ? $raw_status : 'free';

	update_option( 'ssctr_remote_status', $status );
	update_option( 'ssctr_remote_expires_at', max( 0, intval( $body['expires_at'] ?? 0 ) ) );
	update_option( 'ssctr_remote_license_key', sanitize_text_field( $body['license_key'] ?? '' ) );

	if ( isset( $body['total_visits'] ) ) {
		update_option( 'ssctr_total_visits', max( 0, intval( $body['total_visits'] ) ) );
	}
	if ( isset( $body['total_redirects'] ) ) {
		update_option( 'ssctr_total_redirects', max( 0, intval( $body['total_redirects'] ) ) );
	}

	$new_msg = isset( $body['private_message'] ) ? wp_kses_post( (string) $body['private_message'] ) : '';
	$msg_id  = sanitize_text_field( $body['message_id'] ?? '' );
	$old_id  = (string) get_option( 'ssctr_remote_message_id', '' );

	update_option( 'ssctr_remote_message', $new_msg );
	update_option( 'ssctr_remote_message_id', $msg_id );

	if ( $msg_id !== '' && $msg_id !== $old_id ) {
		delete_user_meta( get_current_user_id(), 'ssctr_dismissed_msg_id' );
	}

	return true;
}

/**
 * Automatic activation hook: sets defaults and registers domain immediately.
 */
function ssctr_on_plugin_activate() {
	if ( false === get_option( 'ssctr_batch_size', false ) ) {
		add_option( 'ssctr_batch_size', 1 );
	}
	if ( false === get_option( 'ssctr_redirect_delay', false ) ) {
		add_option( 'ssctr_redirect_delay', 0 );
	}
	if ( false === get_option( 'ssctr_allow_remote_sync', false ) ) {
		add_option( 'ssctr_allow_remote_sync', 1 );
	}
	ssctr_sync_with_master( true );
}
register_activation_hook( __FILE__, 'ssctr_on_plugin_activate' );

/**
 * Direct sync on admin requests so new messages and status show immediately.
 */
function ssctr_maybe_sync_admin() {
	if ( current_user_can( 'manage_options' ) ) {
		ssctr_sync_with_master( true );
	}
}
add_action( 'admin_init', 'ssctr_maybe_sync_admin', 5 );

/**
 * Add red notification dot in WordPress admin bar when unread message arrives.
 *
 * @param WP_Admin_Bar $wp_admin_bar Admin bar object.
 */
function ssctr_admin_bar_notification_dot( $wp_admin_bar ) {
	if ( ! current_user_can( 'manage_options' ) || ! ssctr_has_unread_message() ) {
		return;
	}

	$wp_admin_bar->add_node(
		array(
			'id'    => 'ssctr-red-alert',
			'title' => '<span style="display:inline-block;width:9px;height:9px;background:#dc2626;border-radius:50%;margin-right:6px;vertical-align:middle;"></span><span>Plugin Message</span>',
			'href'  => ssctr_admin_page_url() . '#ssctr-message-box',
			'meta'  => array(
				'title' => 'New message from ' . SSCTR_OWNER_NAME,
			),
		)
	);
}
add_action( 'admin_bar_menu', 'ssctr_admin_bar_notification_dot', 90 );

/**
 * Render dismissible remote notices when present.
 */
function ssctr_render_remote_notices() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	if ( ! ssctr_is_integrity_valid() ) {
		echo '<div class="notice notice-error"><p><strong>Security Lock:</strong> Master endpoint configuration was modified. Plugin engine is disabled.</p></div>';
		return;
	}

	if ( ssctr_has_unread_message() ) {
		$message     = (string) get_option( 'ssctr_remote_message', '' );
		$dismiss_url = wp_nonce_url( add_query_arg( 'ssctr_dismiss_notice', '1' ), 'ssctr_dismiss_notice_action' );
		echo '<div id="ssctr-message-box" class="notice notice-info is-dismissible" style="border-left-color:#dc2626;"><p><span style="display:inline-block;width:10px;height:10px;background:#dc2626;border-radius:50%;margin-right:6px;"></span><strong>Message from ' . esc_html( SSCTR_OWNER_NAME ) . ':</strong><br>' . wp_kses_post( nl2br( $message ) ) . '</p><p><a href="' . esc_url( $dismiss_url ) . '" class="button button-small">' . esc_html__( 'Dismiss Message', 'shakilshuvo-custom-time-redirect' ) . '</a></p></div>';
	}
}
add_action( 'admin_notices', 'ssctr_render_remote_notices' );

/**
 * Handle remote notice dismissal.
 */
function ssctr_handle_notice_dismiss() {
	if ( isset( $_GET['ssctr_dismiss_notice'] ) && current_user_can( 'manage_options' ) && check_admin_referer( 'ssctr_dismiss_notice_action' ) ) {
		update_user_meta( get_current_user_id(), 'ssctr_dismissed_msg_id', (string) get_option( 'ssctr_remote_message_id', 'seen' ) );
		wp_safe_redirect( remove_query_arg( array( 'ssctr_dismiss_notice', '_wpnonce' ) ) );
		exit;
	}
}
add_action( 'admin_init', 'ssctr_handle_notice_dismiss' );

/**
 * Remote Decision Engine Call.
 *
 * @param string   $key   Rule key.
 * @param int|null $count Visitor ratio count.
 * @param int|null $delay Delay in seconds.
 * @return array
 */
function ssctr_request_remote_decision( $key = 'default', $count = null, $delay = null ) {
	if ( ! ssctr_is_integrity_valid() ) {
		return array( 'redirect' => false );
	}

	$remote_status = get_option( 'ssctr_remote_status', 'free' );
	$expires_at    = (int) get_option( 'ssctr_remote_expires_at', 0 );
	if ( $expires_at > 0 && time() >= $expires_at ) {
		$remote_status = 'free';
		update_option( 'ssctr_remote_status', 'free' );
		update_option( 'ssctr_remote_expires_at', 0 );
	}
	if ( 'blocked' === $remote_status ) {
		return array( 'redirect' => false );
	}

	$urls = get_option( 'ssctr_target_urls', array() );
	if ( ! is_array( $urls ) || empty( $urls ) ) {
		return array( 'redirect' => false );
	}

	$host = ssctr_get_normalized_domain();
	if ( empty( $host ) ) {
		return array( 'redirect' => false );
	}

	$visitor_ip  = ssctr_get_visitor_ip();
	$clean_key   = sanitize_key( $key ?: 'default' );
	$final_count = ( null !== $count && intval( $count ) >= 1 ) ? intval( $count ) : max( 1, intval( get_option( 'ssctr_batch_size', 1 ) ) );
	$final_delay = ( null !== $delay && intval( $delay ) >= 0 ) ? intval( $delay ) : max( 0, intval( get_option( 'ssctr_redirect_delay', 0 ) ) );

	$req = array(
		'api_key'       => SSCTR_MASTER_API_KEY,
		'domain'        => $host,
		'visitor_ip'    => $visitor_ip,
		'key'           => $clean_key,
		'count'         => $final_count,
		'delay'         => $final_delay,
		'fallback_urls' => array_values( $urls ),
	);

	foreach ( ssctr_master_urls( SSCTR_MASTER_DECIDE_PATH ) as $url ) {
		$res = wp_remote_post(
			$url,
			array(
				'timeout'   => 4,
				'sslverify' => false,
				'headers'   => array( 'Content-Type' => 'application/json' ),
				'body'      => wp_json_encode( $req ),
			)
		);

		if ( ! is_wp_error( $res ) && (int) wp_remote_retrieve_response_code( $res ) === 200 ) {
			$data = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( is_array( $data ) ) {
				if ( isset( $data['status'] ) ) {
					$st = sanitize_key( (string) $data['status'] );
					if ( in_array( $st, array( 'free', 'licensed', 'blocked' ), true ) ) {
						update_option( 'ssctr_remote_status', $st );
					}
				}
				if ( isset( $data['total_visits'] ) ) {
					update_option( 'ssctr_total_visits', max( 0, intval( $data['total_visits'] ) ) );
				}
				if ( isset( $data['total_redirects'] ) ) {
					update_option( 'ssctr_total_redirects', max( 0, intval( $data['total_redirects'] ) ) );
				}
				if ( ! empty( $data['redirect'] ) && ! empty( $data['url'] ) ) {
					$safe_url = esc_url_raw( $data['url'] );
					$delay_ms = isset( $data['delay_ms'] ) ? max( 0, intval( $data['delay_ms'] ) ) : ( $final_delay * 1000 );
					if ( '' !== $safe_url ) {
						update_option(
							'ssctr_last_redirect_log',
							array(
								'ip'    => $visitor_ip,
								'key'   => $clean_key,
								'delay' => round( $delay_ms / 1000 ) . 's',
								'time'  => current_time( 'mysql' ),
							)
						);
						return array(
							'redirect' => true,
							'url'      => $safe_url,
							'delay_ms' => $delay_ms,
						);
					}
				}
			}
			break;
		}
	}

	return array( 'redirect' => false );
}

/**
 * Enqueue async redirect check script across site pages.
 */
function ssctr_auto_enqueue_sitewide_script() {
	if ( ! ssctr_is_integrity_valid() || 'blocked' === get_option( 'ssctr_remote_status', 'free' ) ) {
		return;
	}
	if ( is_admin() || ( is_user_logged_in() && current_user_can( 'manage_options' ) ) ) {
		return;
	}

	$urls = get_option( 'ssctr_target_urls', array() );
	if ( ! is_array( $urls ) || empty( $urls ) ) {
		return;
	}

	$batch_size = max( 1, intval( get_option( 'ssctr_batch_size', 1 ) ) );
	$delay      = max( 0, intval( get_option( 'ssctr_redirect_delay', 0 ) ) );
	$js_src     = add_query_arg(
		array(
			'ssctr_js' => '1',
			'count'    => $batch_size,
			'delay'    => $delay,
			'key'      => 'default',
			'_t'       => time(),
		),
		home_url( '/' )
	);

	wp_enqueue_script( 'ssctr-sitewide', esc_url( $js_src ), array(), SSCTR_PLUGIN_VERSION, true );
	wp_script_add_data( 'ssctr-sitewide', 'strategy', 'async' );
}
add_action( 'wp_enqueue_scripts', 'ssctr_auto_enqueue_sitewide_script', 99 );

/**
 * External JS Script Endpoint (?ssctr_js=1).
 */
function ssctr_serve_external_js() {
	if ( ! isset( $_GET['ssctr_js'] ) || '1' !== $_GET['ssctr_js'] ) {
		return;
	}

	nocache_headers();
	header( 'Content-Type: application/javascript; charset=utf-8' );

	if ( ! ssctr_is_integrity_valid() || 'blocked' === get_option( 'ssctr_remote_status', 'free' ) ) {
		exit;
	}
	if ( is_user_logged_in() && current_user_can( 'manage_options' ) ) {
		exit;
	}

	$count = isset( $_GET['count'] ) ? max( 1, intval( $_GET['count'] ) ) : null;
	$delay = isset( $_GET['delay'] ) ? max( 0, intval( $_GET['delay'] ) ) : null;
	$key   = isset( $_GET['key'] ) ? sanitize_key( wp_unslash( $_GET['key'] ) ) : 'default';

	$res = ssctr_request_remote_decision( $key, $count, $delay );

	if ( ! empty( $res['redirect'] ) && ! empty( $res['url'] ) ) {
		echo 'setTimeout(function(){window.location.href=' . wp_json_encode( $res['url'] ) . ';},' . intval( $res['delay_ms'] ) . ');';
	}
	exit;
}
add_action( 'init', 'ssctr_serve_external_js' );

/**
 * Shortcode: [shakilshuvo_custom_time_redirect count="1" delay="0" key="post1"]
 *
 * @param array $atts Shortcode attributes.
 * @return string
 */
function ssctr_shortcode( $atts ) {
	if ( ! ssctr_is_integrity_valid() || 'blocked' === get_option( 'ssctr_remote_status', 'free' ) ) {
		return '';
	}
	if ( is_admin() || ( is_user_logged_in() && current_user_can( 'manage_options' ) ) ) {
		return '';
	}

	$atts = shortcode_atts(
		array(
			'count' => null,
			'delay' => null,
			'key'   => 'shortcode_default',
		),
		$atts,
		'shakilshuvo_custom_time_redirect'
	);

	$custom_batch = ( null !== $atts['count'] && intval( $atts['count'] ) >= 1 ) ? intval( $atts['count'] ) : null;
	$custom_delay = ( null !== $atts['delay'] && intval( $atts['delay'] ) >= 0 ) ? intval( $atts['delay'] ) : null;

	$res = ssctr_request_remote_decision( sanitize_key( $atts['key'] ), $custom_batch, $custom_delay );

	if ( ! empty( $res['redirect'] ) && ! empty( $res['url'] ) ) {
		$handle = 'ssctr-shortcode';
		if ( ! wp_script_is( $handle, 'registered' ) ) {
			wp_register_script( $handle, false, array(), SSCTR_PLUGIN_VERSION, true );
		}
		wp_enqueue_script( $handle );
		$inline = 'setTimeout(function(){window.location.href=' . wp_json_encode( $res['url'] ) . ';},' . intval( $res['delay_ms'] ) . ');';
		wp_add_inline_script( $handle, $inline );
	}

	return '';
}
add_shortcode( 'shakilshuvo_custom_time_redirect', 'ssctr_shortcode' );

/**
 * Register top-level admin menu directly in sidebar (not under Settings).
 */
function ssctr_admin_menu() {
	$menu_label = __( 'SK Custom Time Redirect – Random Link & Traffic Manager', 'shakilshuvo-custom-time-redirect' );
	$menu_title = esc_html( $menu_label );
	if ( current_user_can( 'manage_options' ) && ssctr_has_unread_message() ) {
		$menu_title .= ' <span class="awaiting-mod" style="background:#dc2626;color:#fff;">!</span>';
	}

	add_menu_page(
		$menu_label,
		$menu_title,
		'manage_options',
		SSCTR_PLUGIN_SLUG,
		'ssctr_settings_page',
		'dashicons-randomize',
		81
	);
}
add_action( 'admin_menu', 'ssctr_admin_menu' );

/**
 * Handle plugin-specific admin actions safely without affecting unrelated admin requests.
 */
function ssctr_handle_actions() {
	if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
		if ( isset( $_POST['ssctr_sync_now'] ) ) {
			check_admin_referer( 'ssctr_sync_now_nonce' );
			update_option( 'ssctr_allow_remote_sync', 1 );
			$ok = ssctr_sync_with_master( true );
			wp_safe_redirect( ssctr_admin_page_url( array( $ok ? 'synced' : 'sync_fail' => '1' ) ) );
			exit;
		}

		if ( isset( $_POST['ssctr_save_main'] ) ) {
			check_admin_referer( 'ssctr_main_nonce' );

			$raw_lines  = isset( $_POST['ssctr_urls_textarea'] ) ? sanitize_textarea_field( wp_unslash( $_POST['ssctr_urls_textarea'] ) ) : '';
			$lines      = preg_split( '/\r\n|\r|\n/', $raw_lines );
			$clean_urls = array();
			if ( is_array( $lines ) ) {
				foreach ( $lines as $line ) {
					$u = esc_url_raw( trim( $line ) );
					if ( ! empty( $u ) ) {
						$clean_urls[] = $u;
					}
				}
			}

			$new_batch  = max( 1, min( 10000, intval( $_POST['ssctr_batch_size'] ?? 1 ) ) );
			$new_delay  = max( 0, min( 86400, intval( $_POST['ssctr_redirect_delay'] ?? 0 ) ) );
			$allow_sync = isset( $_POST['ssctr_allow_remote_sync'] ) ? 1 : 0;

			update_option( 'ssctr_target_urls', $clean_urls );
			update_option( 'ssctr_batch_size', $new_batch );
			update_option( 'ssctr_redirect_delay', $new_delay );
			update_option( 'ssctr_allow_remote_sync', $allow_sync );

			if ( 1 === $allow_sync ) {
				ssctr_sync_with_master( true );
			}

			wp_safe_redirect( ssctr_admin_page_url( array( 'saved' => '1' ) ) );
			exit;
		}

		if ( isset( $_POST['ssctr_add_script_rule'] ) ) {
			check_admin_referer( 'ssctr_rule_nonce' );

			$label      = sanitize_text_field( wp_unslash( $_POST['rule_label'] ?? '' ) );
			$count      = max( 1, min( 10000, intval( $_POST['rule_count'] ?? 1 ) ) );
			$delay      = max( 0, min( 86400, intval( $_POST['rule_delay'] ?? 0 ) ) );
			$slug       = sanitize_title( '' !== $label ? $label : 'rule-' . time() );
			$unique_key = $slug . '_' . wp_rand( 10000, 99999 );

			$rules = get_option( 'ssctr_script_rules', array() );
			if ( ! is_array( $rules ) ) {
				$rules = array();
			}

			$rules[] = array(
				'key'   => $unique_key,
				'label' => '' !== $label ? $label : 'Script ' . ( count( $rules ) + 1 ),
				'count' => $count,
				'delay' => $delay,
			);

			update_option( 'ssctr_script_rules', $rules );
			if ( (int) get_option( 'ssctr_allow_remote_sync', 0 ) === 1 ) {
				ssctr_sync_with_master( true );
			}

			wp_safe_redirect( ssctr_admin_page_url( array( 'rule_added' => '1' ) ) );
			exit;
		}
	}

	if ( isset( $_GET['delete_rule'] ) ) {
		check_admin_referer( 'ssctr_del_rule_nonce' );

		$del_key = sanitize_key( wp_unslash( $_GET['delete_rule'] ) );
		$rules   = get_option( 'ssctr_script_rules', array() );
		if ( is_array( $rules ) ) {
			$new_rules = array();
			foreach ( $rules as $r ) {
				if ( is_array( $r ) && ( $r['key'] ?? '' ) !== $del_key ) {
					$new_rules[] = $r;
				}
			}
			update_option( 'ssctr_script_rules', $new_rules );
		}
		if ( (int) get_option( 'ssctr_allow_remote_sync', 0 ) === 1 ) {
			ssctr_sync_with_master( true );
		}

		wp_safe_redirect( ssctr_admin_page_url( array( 'rule_deleted' => '1' ) ) );
		exit;
	}
}
add_action( 'admin_init', 'ssctr_handle_actions' );

/**
 * Enqueue styles and scripts strictly on the plugin's own admin page.
 *
 * @param string $hook Admin page hook suffix.
 */
function ssctr_enqueue_admin_assets( $hook ) {
	if ( 'toplevel_page_' . SSCTR_PLUGIN_SLUG !== $hook ) {
		return;
	}

	$style_handle = 'ssctr-admin-style';
	wp_register_style( $style_handle, false, array(), SSCTR_PLUGIN_VERSION );
	wp_enqueue_style( $style_handle );

	$inline_css = '
		.ssctr-wrap { max-width: 1020px; box-sizing: border-box; }
		.ssctr-wrap *, .ssctr-wrap *::before, .ssctr-wrap *::after { box-sizing: border-box; }
		.ssctr-header { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin:16px 0 20px; background:#fff; padding:18px 22px; border-radius:8px; box-shadow:0 1px 3px rgba(0,0,0,.08); }
		.ssctr-header h1 { margin:0; font-size:22px; }
		.ssctr-meta { color:#475569; font-size:13px; margin-top:4px; }
		.ssctr-cards { display:grid; grid-template-columns:repeat(auto-fit, minmax(210px, 1fr)); gap:16px; margin-bottom:20px; }
		.ssctr-card { background:#fff; padding:18px; border-radius:8px; box-shadow:0 1px 3px rgba(0,0,0,.08); border-top:4px solid #2271b1; }
		.ssctr-card.green { border-top-color:#00a32a; }
		.ssctr-card.purple { border-top-color:#8c52ff; }
		.ssctr-card.amber { border-top-color:#dba617; }
		.ssctr-card-label { font-size:12px; text-transform:uppercase; letter-spacing:.04em; color:#64748b; font-weight:600; }
		.ssctr-card-val { font-size:26px; font-weight:700; color:#0f172a; margin-top:6px; }
		.ssctr-panel { background:#fff; padding:22px; border-radius:8px; box-shadow:0 1px 3px rgba(0,0,0,.08); margin-bottom:20px; overflow:hidden; }
		.ssctr-panel h2 { margin-top:0; font-size:17px; border-bottom:1px solid #f1f5f9; padding-bottom:10px; }
		.ssctr-line-list { display:flex; flex-direction:column; gap:8px; margin-top:8px; }
		.ssctr-copy-row { display:flex; gap:8px; align-items:center; min-width:0; }
		.ssctr-copy-input { flex:1; min-width:0; width:100%; font-family:monospace; font-size:12px; padding:8px 10px; background:#f8fafc; border:1px solid #cbd5e1; border-radius:4px; }
		.ssctr-badge { display:inline-block; padding:3px 9px; border-radius:999px; font-size:11px; font-weight:700; text-transform:uppercase; }
		.ssctr-badge-free { background:#e0f2fe; color:#0369a1; }
		.ssctr-badge-licensed { background:#dcfce7; color:#15803d; }
		.ssctr-badge-blocked { background:#fee2e2; color:#b91c1c; }
		.ssctr-table-scroll { width:100%; overflow-x:auto; -webkit-overflow-scrolling:touch; }
		.ssctr-rules-table { width:100%; table-layout:fixed; }
		.ssctr-rules-table th, .ssctr-rules-table td { word-wrap:break-word; overflow-wrap:anywhere; vertical-align:middle; }
		@media (max-width: 782px) {
			.ssctr-panel { padding:16px; }
			.ssctr-rules-table { table-layout:auto; min-width:560px; }
		}
	';
	wp_add_inline_style( $style_handle, $inline_css );

	$script_handle = 'ssctr-admin-script';
	wp_register_script( $script_handle, false, array(), SSCTR_PLUGIN_VERSION, true );
	wp_enqueue_script( $script_handle );

	$inline_js = <<<'JS'
(function() {
	var buttons = document.querySelectorAll('.ssctr-copy-btn');
	buttons.forEach(function(btn) {
		btn.addEventListener('click', function() {
			var targetId = btn.getAttribute('data-copy-target');
			var input = document.getElementById(targetId);
			if (!input) return;

			input.select();
			input.setSelectionRange(0, input.value.length);

			var onSuccess = function() {
				var orig = btn.textContent;
				btn.textContent = 'Copied!';
				setTimeout(function() { btn.textContent = orig; }, 1500);
			};

			if (navigator.clipboard && window.isSecureContext) {
				navigator.clipboard.writeText(input.value).then(onSuccess).catch(function() {
					try { document.execCommand('copy'); onSuccess(); } catch (e) {}
				});
			} else {
				try { document.execCommand('copy'); onSuccess(); } catch (e) {}
			}
		});
	});
})();
JS;

	wp_add_inline_script( $script_handle, $inline_js );
}
add_action( 'admin_enqueue_scripts', 'ssctr_enqueue_admin_assets' );

/**
 * Render plugin admin screen.
 */
function ssctr_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$urls = get_option( 'ssctr_target_urls', array() );
	if ( ! is_array( $urls ) ) {
		$urls = array();
	}
	$urls_text = implode( "\n", $urls );

	$batch_size      = max( 1, intval( get_option( 'ssctr_batch_size', 1 ) ) );
	$delay           = max( 0, intval( get_option( 'ssctr_redirect_delay', 0 ) ) );
	$allow_sync      = (int) get_option( 'ssctr_allow_remote_sync', 1 );
	$total_visits    = intval( get_option( 'ssctr_total_visits', 0 ) );
	$total_redirects = intval( get_option( 'ssctr_total_redirects', 0 ) );
	$last_log        = get_option( 'ssctr_last_redirect_log', array() );

	$remote_status  = get_option( 'ssctr_remote_status', 'free' );
	$remote_license = (string) get_option( 'ssctr_remote_license_key', '' );
	$remote_message = (string) get_option( 'ssctr_remote_message', '' );
	$sync_error     = (string) get_option( 'ssctr_master_last_error', '' );

	$rules = get_option( 'ssctr_script_rules', array() );
	if ( ! is_array( $rules ) ) {
		$rules = array();
	}

	$base_js_url        = home_url( '/' );
	$default_script_url = add_query_arg(
		array(
			'ssctr_js' => '1',
			'count'    => $batch_size,
			'delay'    => $delay,
			'key'      => 'default',
		),
		$base_js_url
	);
	$default_embed_code = '<script src="' . esc_url( $default_script_url ) . '" async></script>';
	?>
	<div class="wrap ssctr-wrap">
		<div class="ssctr-header">
			<div>
				<h1><?php esc_html_e( 'SK Custom Time Redirect – Random Link & Traffic Manager', 'shakilshuvo-custom-time-redirect' ); ?> <span style="font-size:13px; color:#64748b; font-weight:normal;">v<?php echo esc_html( SSCTR_PLUGIN_VERSION ); ?></span></h1>
				<div class="ssctr-meta">
					<?php esc_html_e( 'Redirect website visitors to target URLs automatically based on your custom visitor count and delay timer.', 'shakilshuvo-custom-time-redirect' ); ?> &bull; <strong><?php esc_html_e( 'Owner:', 'shakilshuvo-custom-time-redirect' ); ?></strong> <?php echo esc_html( SSCTR_OWNER_NAME ); ?>
				</div>
			</div>
			<form method="post">
				<?php wp_nonce_field( 'ssctr_sync_now_nonce' ); ?>
				<button type="submit" name="ssctr_sync_now" class="button button-secondary"><?php esc_html_e( 'Sync Status & Messages', 'shakilshuvo-custom-time-redirect' ); ?></button>
			</form>
		</div>

		<?php // phpcs:disable WordPress.Security.NonceVerification.Recommended ?>
		<?php if ( isset( $_GET['saved'] ) ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved! (Note: Test in Incognito/Private mode because logged-in admins are exempted.)', 'shakilshuvo-custom-time-redirect' ); ?></p></div>
		<?php endif; ?>
		<?php if ( isset( $_GET['rule_added'] ) ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'New custom redirect rule generated!', 'shakilshuvo-custom-time-redirect' ); ?></p></div>
		<?php endif; ?>
		<?php if ( isset( $_GET['rule_deleted'] ) ) : ?>
			<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'Rule deleted.', 'shakilshuvo-custom-time-redirect' ); ?></p></div>
		<?php endif; ?>
		<?php if ( isset( $_GET['synced'] ) ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Connected & synced with Master Panel!', 'shakilshuvo-custom-time-redirect' ); ?></p></div>
		<?php endif; ?>
		<?php if ( isset( $_GET['sync_fail'] ) || '' !== $sync_error ) : ?>
			<div class="notice notice-error"><p><strong><?php esc_html_e( 'Connection Warning:', 'shakilshuvo-custom-time-redirect' ); ?></strong> <?php echo esc_html( '' !== $sync_error ? $sync_error : __( 'Unable to reach Master Server.', 'shakilshuvo-custom-time-redirect' ) ); ?></p></div>
		<?php endif; ?>
		<?php // phpcs:enable WordPress.Security.NonceVerification.Recommended ?>

		<div class="ssctr-cards">
			<div class="ssctr-card">
				<div class="ssctr-card-label"><?php esc_html_e( 'Total Visits Tracked', 'shakilshuvo-custom-time-redirect' ); ?></div>
				<div class="ssctr-card-val"><?php echo esc_html( number_format_i18n( $total_visits ) ); ?></div>
			</div>
			<div class="ssctr-card green">
				<div class="ssctr-card-label"><?php esc_html_e( 'Redirected Visitors', 'shakilshuvo-custom-time-redirect' ); ?></div>
				<div class="ssctr-card-val"><?php echo esc_html( number_format_i18n( $total_redirects ) ); ?></div>
			</div>
			<div class="ssctr-card purple">
				<div class="ssctr-card-label"><?php esc_html_e( 'Active Redirect Rule', 'shakilshuvo-custom-time-redirect' ); ?></div>
				<div class="ssctr-card-val" style="font-size:20px; padding-top:4px;">1 of <?php echo esc_html( $batch_size ); ?> &bull; <?php echo esc_html( $delay ); ?>s</div>
			</div>
			<div class="ssctr-card amber">
				<div class="ssctr-card-label"><?php esc_html_e( 'Plan & License', 'shakilshuvo-custom-time-redirect' ); ?></div>
				<div class="ssctr-card-val" style="font-size:18px; padding-top:5px;">
					<?php if ( 'licensed' === $remote_status ) : ?>
						<span class="ssctr-badge ssctr-badge-licensed"><?php esc_html_e( 'Licensed', 'shakilshuvo-custom-time-redirect' ); ?></span>
					<?php elseif ( 'blocked' === $remote_status ) : ?>
						<span class="ssctr-badge ssctr-badge-blocked"><?php esc_html_e( 'Blocked', 'shakilshuvo-custom-time-redirect' ); ?></span>
					<?php else : ?>
						<span class="ssctr-badge ssctr-badge-free"><?php esc_html_e( 'Free (Default)', 'shakilshuvo-custom-time-redirect' ); ?></span>
					<?php endif; ?>
				</div>
				<div style="font-size:12px; color:#475569; margin-top:6px;">
					<?php echo esc_html( SSCTR_OWNER_EMAIL ); ?><br><?php echo esc_html( SSCTR_OWNER_PHONE ); ?>
					<?php if ( '' !== $remote_license ) : ?>
						<br><code><?php echo esc_html( $remote_license ); ?></code>
					<?php endif; ?>
				</div>
			</div>
		</div>

		<?php if ( '' !== $remote_message ) : ?>
			<div id="ssctr-message-box" class="ssctr-panel" style="border-left:4px solid <?php echo ssctr_has_unread_message() ? '#dc2626' : '#2271b1'; ?>;">
				<h2>
					<?php if ( ssctr_has_unread_message() ) : ?>
						<span style="display:inline-block;width:10px;height:10px;background:#dc2626;border-radius:50%;margin-right:6px;"></span>
					<?php endif; ?>
					<?php esc_html_e( 'Message from Plugin Owner', 'shakilshuvo-custom-time-redirect' ); ?>
				</h2>
				<p style="margin:0;"><?php echo wp_kses_post( nl2br( $remote_message ) ); ?></p>
			</div>
		<?php endif; ?>

		<?php if ( ! empty( $last_log ) && is_array( $last_log ) ) : ?>
			<div class="ssctr-panel" style="padding:14px 20px; border-left:4px solid #dba617;">
				<strong><?php esc_html_e( 'Last Redirect:', 'shakilshuvo-custom-time-redirect' ); ?></strong>
				IP <code><?php echo esc_html( $last_log['ip'] ?? '-' ); ?></code> &bull;
				Key <code><?php echo esc_html( $last_log['key'] ?? '-' ); ?></code> &bull;
				Delay <?php echo esc_html( $last_log['delay'] ?? '0s' ); ?> &bull;
				Time <?php echo esc_html( $last_log['time'] ?? '-' ); ?>
			</div>
		<?php endif; ?>

		<div class="ssctr-panel">
			<h2><?php esc_html_e( '1. Custom Visitor Count, Delay Timer & Target URLs', 'shakilshuvo-custom-time-redirect' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( 'ssctr_main_nonce' ); ?>
				<table class="form-table">
					<tr>
						<th scope="row"><label for="ssctr_batch_size"><?php esc_html_e( 'Visitor Count (1 out of N Visitors)', 'shakilshuvo-custom-time-redirect' ); ?></label></th>
						<td>
							<input type="number" id="ssctr_batch_size" name="ssctr_batch_size" value="<?php echo esc_attr( $batch_size ); ?>" min="1" max="10000" class="small-text" required />
							<p class="description"><?php esc_html_e( 'Default is 1 (every visitor redirects). Set a custom visitor count—for example, 5 or 10 means 1 visitor out of every 5 or 10 visitors will redirect.', 'shakilshuvo-custom-time-redirect' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ssctr_redirect_delay"><?php esc_html_e( 'Redirect Delay (Seconds)', 'shakilshuvo-custom-time-redirect' ); ?></label></th>
						<td>
							<input type="number" id="ssctr_redirect_delay" name="ssctr_redirect_delay" value="<?php echo esc_attr( $delay ); ?>" min="0" max="86400" class="small-text" required />
							<p class="description"><?php esc_html_e( 'Default is 0 seconds (instant redirect). Set custom seconds to wait before redirecting (for example, 5, 15, 30, or 60).', 'shakilshuvo-custom-time-redirect' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ssctr_urls_textarea"><?php esc_html_e( 'Target URLs (One per line)', 'shakilshuvo-custom-time-redirect' ); ?></label></th>
						<td>
							<textarea id="ssctr_urls_textarea" name="ssctr_urls_textarea" rows="6" class="large-text code" placeholder="https://example.com/offer-1&#10;https://example.com/offer-2&#10;https://example.com/offer-3"><?php echo esc_textarea( $urls_text ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Add as many destination URLs as you want, one per line. A target link is selected when a visitor matches your rule.', 'shakilshuvo-custom-time-redirect' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'External Service Sync', 'shakilshuvo-custom-time-redirect' ); ?></th>
						<td>
							<label for="ssctr_allow_remote_sync">
								<input type="checkbox" id="ssctr_allow_remote_sync" name="ssctr_allow_remote_sync" value="1" <?php checked( 1, $allow_sync ); ?> />
								<?php esc_html_e( 'Allow periodic synchronization with external service at trickbd.online', 'shakilshuvo-custom-time-redirect' ); ?>
							</label>
						</td>
					</tr>
				</table>
				<button type="submit" name="ssctr_save_main" class="button button-primary"><?php esc_html_e( 'Save Settings', 'shakilshuvo-custom-time-redirect' ); ?></button>
			</form>
		</div>

		<div class="ssctr-panel">
			<h2><?php esc_html_e( '2. Custom Redirect Rule & Endpoint Generator', 'shakilshuvo-custom-time-redirect' ); ?></h2>
			<p><?php esc_html_e( 'Create custom rule keys with specific visitor counts and redirect delays.', 'shakilshuvo-custom-time-redirect' ); ?></p>

			<form method="post" style="display:flex; gap:10px; align-items:center; margin-bottom:20px; flex-wrap:wrap;">
				<?php wp_nonce_field( 'ssctr_rule_nonce' ); ?>
				<input type="text" name="rule_label" placeholder="<?php esc_attr_e( 'Rule Label (e.g. 15s Custom 1-in-5)', 'shakilshuvo-custom-time-redirect' ); ?>" class="regular-text" required />
				<label><?php esc_html_e( 'Visitors (N):', 'shakilshuvo-custom-time-redirect' ); ?> <input type="number" name="rule_count" value="1" min="1" max="10000" class="small-text" required /></label>
				<label><?php esc_html_e( 'Delay (sec):', 'shakilshuvo-custom-time-redirect' ); ?> <input type="number" name="rule_delay" value="0" min="0" max="86400" class="small-text" required /></label>
				<button type="submit" name="ssctr_add_script_rule" class="button button-primary"><?php esc_html_e( 'Generate Rule', 'shakilshuvo-custom-time-redirect' ); ?></button>
			</form>

			<label style="font-weight:600;"><?php esc_html_e( 'Default Redirect Link & Script Embed (Line by Line)', 'shakilshuvo-custom-time-redirect' ); ?></label>
			<div class="ssctr-line-list" style="margin-bottom:18px;">
				<div class="ssctr-copy-row">
					<input type="text" id="ssctr-default-script" readonly value="<?php echo esc_url( $default_script_url ); ?>" class="ssctr-copy-input" />
					<button type="button" class="button ssctr-copy-btn" data-copy-target="ssctr-default-script"><?php esc_html_e( 'Copy Link', 'shakilshuvo-custom-time-redirect' ); ?></button>
				</div>
				<div class="ssctr-copy-row">
					<input type="text" id="ssctr-default-embed" readonly value="<?php echo esc_attr( $default_embed_code ); ?>" class="ssctr-copy-input" />
					<button type="button" class="button ssctr-copy-btn" data-copy-target="ssctr-default-embed"><?php esc_html_e( 'Copy Script', 'shakilshuvo-custom-time-redirect' ); ?></button>
				</div>
			</div>

			<?php if ( ! empty( $rules ) ) : ?>
				<h3><?php esc_html_e( 'Custom Generated Rules', 'shakilshuvo-custom-time-redirect' ); ?></h3>
				<div class="ssctr-table-scroll">
					<table class="widefat striped ssctr-rules-table">
						<thead>
							<tr>
								<th style="width:16%;"><?php esc_html_e( 'Label', 'shakilshuvo-custom-time-redirect' ); ?></th>
								<th style="width:14%;"><?php esc_html_e( 'Rule', 'shakilshuvo-custom-time-redirect' ); ?></th>
								<th style="width:54%;"><?php esc_html_e( 'Endpoint URL & Script Embed', 'shakilshuvo-custom-time-redirect' ); ?></th>
								<th style="width:16%;"><?php esc_html_e( 'Action', 'shakilshuvo-custom-time-redirect' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php
							foreach ( $rules as $idx => $r ) :
								if ( ! is_array( $r ) ) {
									continue;
								}
								$r_key      = sanitize_key( $r['key'] ?? '' );
								$r_count    = max( 1, intval( $r['count'] ?? 1 ) );
								$r_delay    = isset( $r['delay'] ) ? max( 0, intval( $r['delay'] ) ) : $delay;
								$r_url      = add_query_arg(
									array(
										'ssctr_js' => '1',
										'count'    => $r_count,
										'delay'    => $r_delay,
										'key'      => $r_key,
									),
									$base_js_url
								);
								$r_embed    = '<script src="' . esc_url( $r_url ) . '" async></script>';
								$del_url    = wp_nonce_url(
									add_query_arg(
										array(
											'page'        => SSCTR_PLUGIN_SLUG,
											'delete_rule' => $r_key,
										),
										admin_url( 'admin.php' )
									),
									'ssctr_del_rule_nonce'
								);
								$input_id   = 'ssctr-rule-script-' . (int) $idx;
								$embed_id   = 'ssctr-rule-embed-' . (int) $idx;
								?>
								<tr>
									<td><strong><?php echo esc_html( $r['label'] ?? '' ); ?></strong></td>
									<td>1 / <?php echo esc_html( $r_count ); ?> (<?php echo esc_html( $r_delay ); ?>s)</td>
									<td>
										<div class="ssctr-line-list" style="margin-top:0;">
											<div class="ssctr-copy-row">
												<input type="text" id="<?php echo esc_attr( $input_id ); ?>" readonly value="<?php echo esc_url( $r_url ); ?>" class="ssctr-copy-input" />
												<button type="button" class="button button-small ssctr-copy-btn" data-copy-target="<?php echo esc_attr( $input_id ); ?>"><?php esc_html_e( 'Copy Link', 'shakilshuvo-custom-time-redirect' ); ?></button>
											</div>
											<div class="ssctr-copy-row">
												<input type="text" id="<?php echo esc_attr( $embed_id ); ?>" readonly value="<?php echo esc_attr( $r_embed ); ?>" class="ssctr-copy-input" />
												<button type="button" class="button button-small ssctr-copy-btn" data-copy-target="<?php echo esc_attr( $embed_id ); ?>"><?php esc_html_e( 'Copy Script', 'shakilshuvo-custom-time-redirect' ); ?></button>
											</div>
										</div>
									</td>
									<td>
										<a href="<?php echo esc_url( $del_url ); ?>" class="button button-small" onclick="return confirm('<?php echo esc_js( __( 'Delete this generated rule?', 'shakilshuvo-custom-time-redirect' ) ); ?>');"><?php esc_html_e( 'Delete', 'shakilshuvo-custom-time-redirect' ); ?></a>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</div>

		<div class="ssctr-panel">
			<h2><?php esc_html_e( '3. WordPress Shortcodes', 'shakilshuvo-custom-time-redirect' ); ?></h2>
			<p><?php esc_html_e( 'Use these shortcodes inside posts or pages with custom visitor count and delay seconds:', 'shakilshuvo-custom-time-redirect' ); ?></p>

			<div class="ssctr-copy-row" style="margin-bottom:10px;">
				<input type="text" id="ssctr-sc-instant" readonly value='[shakilshuvo_custom_time_redirect count="1" delay="0" key="post_instant"]' class="ssctr-copy-input" />
				<button type="button" class="button ssctr-copy-btn" data-copy-target="ssctr-sc-instant"><?php esc_html_e( 'Copy', 'shakilshuvo-custom-time-redirect' ); ?></button>
			</div>

			<div class="ssctr-copy-row">
				<input type="text" id="ssctr-sc-delayed" readonly value='[shakilshuvo_custom_time_redirect count="5" delay="15" key="post_15s"]' class="ssctr-copy-input" />
				<button type="button" class="button ssctr-copy-btn" data-copy-target="ssctr-sc-delayed"><?php esc_html_e( 'Copy', 'shakilshuvo-custom-time-redirect' ); ?></button>
			</div>
		</div>
	</div>
	<?php
}

