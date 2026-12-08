<?php
/**
 * The Site Manager agent: answers signed requests with an inventory report
 * and applies WordPress's own updates when James asks for them.
 *
 * The protocol it implements is docs/protocol.md in the Site Manager
 * repository. Rule numbers (P21, S6) below refer to that document.
 *
 * @package FoundryToolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// An old must-use copy (foundry-sitemanager.php) returns early when this is
// defined, so whichever loads first answers and the class is declared once.
if ( ! defined( 'SITEMANAGER_AGENT_VERSION' ) ) {
	define( 'SITEMANAGER_AGENT_VERSION', FOUNDRY_TOOLKIT_VERSION );
}

/**
 * The agent. One class, static methods, no state beyond WordPress options.
 */
final class SiteManager_Agent {

	public const NAMESPACE_V1     = 'sitemanager/v1';
	public const TIMESTAMP_WINDOW = 60;
	public const NONCE_TTL        = 180;
	public const NONCE_PREFIX     = 'sm_nonce_';
	public const LAST_FATAL_OPT   = 'sitemanager_last_fatal';
	public const CRON_OPT         = 'sitemanager_cron_last_run';
	public const LOCK_TRANSIENT   = 'sm_update_lock';
	public const LOCK_TTL         = 600;
	public const MAX_MESSAGES     = 50;
	public const MAX_BATCH        = 50;
	public const MAX_BATCH_MSGS   = 200;

	/**
	 * Clock used by the permission callback; tests replace it.
	 *
	 * @var callable(): int|null
	 */
	public static $clock = null;

	/**
	 * Builds the WordPress upgrader for a type; tests inject a fake.
	 *
	 * @var callable(string, Automatic_Upgrader_Skin): object|null
	 */
	public static $upgrader_factory = null;

	/**
	 * Test seam: stands in for loading WordPress's updater code, so tests can
	 * check it happens before the skin is created. Null loads the real files.
	 *
	 * @var callable|null
	 */
	public static $admin_loader = null;

	/**
	 * Test seam for the cache clears after a plugin update (P39b): each of
	 * elementor_files, elementor_library, wp_rocket and rocket_cdn maps to
	 * a callable answering true or an error message, or to null when that
	 * tool is not installed; mute_cdn takes a bool. Null finds the real ones.
	 *
	 * @var array<string, callable|null>|null
	 */
	public static $cache_tools = null;

	/**
	 * Test seam for WP Rocket's pending upgrade before /caches clears (P63):
	 * current is the WP Rocket version loaded, stored answers the version
	 * WP Rocket last recorded, and loopback requests admin-ajax.php and
	 * answers what came back ("HTTP 400", or the request error). Null finds
	 * the real ones, or none when WP Rocket is not loaded.
	 *
	 * @var array{current: string, stored: callable(): string, loopback: callable(): string}|null
	 */
	public static $rocket_upgrade = null;

	/**
	 * Test seam: builds the report returned with a batch update. Null builds
	 * the real one.
	 *
	 * @var callable(): array<string, mixed>|null
	 */
	public static $report_factory = null;

	/**
	 * The plugins directory, for tests. Null means WP_PLUGIN_DIR; a live
	 * site never sets it.
	 *
	 * @var string|null
	 */
	public static $plugin_dir = null;

	/**
	 * Where agents before 1.0.7 kept rollback snapshots, for tests.
	 *
	 * @var string[]|null
	 */
	public static $old_store_dirs = null;

	/**
	 * Whether the shutdown release of the lock has been registered.
	 *
	 * @var bool
	 */
	private static $lock_shutdown_registered = false;

	/**
	 * Whether this request holds the update lock.
	 *
	 * @var bool
	 */
	private static $lock_taken = false;

	/**
	 * Wire the agent into WordPress. Does nothing when the key is not set (P12).
	 *
	 * @return void
	 */
	public static function boot() {
		if ( null === self::public_key() ) {
			error_log( 'Site Manager agent: SITEMANAGER_PUBLIC_KEY is missing or invalid; no routes registered.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return;
		}
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		register_shutdown_function( array( __CLASS__, 'capture_fatal' ) );
		if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
			update_option( self::CRON_OPT, time(), false );
		}
	}

	/**
	 * The 32-byte public key, or null when the constant is unusable.
	 *
	 * @return non-empty-string|null
	 */
	public static function public_key() {
		$raw = (string) constant( 'SITEMANAGER_PUBLIC_KEY' );
		if ( 'REPLACE_WITH_PUBLIC_KEY' === $raw ) {
			return null;
		}
		$key = base64_decode( $raw, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding the key, not code.
		if ( false === $key || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $key ) ) {
			return null;
		}
		return $key;
	}

	/**
	 * Server time, injectable for tests.
	 *
	 * @return int
	 */
	private static function now() {
		return is_callable( self::$clock ) ? (int) call_user_func( self::$clock ) : time();
	}

	/**
	 * Register the REST routes, the POST ones on every site (P32, 1.16.0).
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/report',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'report' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			)
		);
		// P64: read only, so registered always, like the report.
		require_once __DIR__ . '/class-foundry-toolkit-integrity.php';
		register_rest_route(
			self::NAMESPACE_V1,
			'/integrity',
			array(
				'methods'             => 'GET',
				'callback'            => array( 'Foundry_Toolkit_Integrity', 'route' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			)
		);
		// P68: one item's file list, read only. The item is in the route so
		// the signature covers it.
		register_rest_route(
			self::NAMESPACE_V1,
			'/integrity/files/(?P<kind>plugin|theme)/(?P<slug>[A-Za-z0-9._-]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( 'Foundry_Toolkit_Integrity', 'files_route' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			)
		);
		// P32, S2: since 1.16.0 the write routes exist on every site with the
		// Toolkit; SM_ALLOW_UPDATES is no longer read (ADR 0037). Every write
		// is still signed for this site, single use and from James's click.
		register_rest_route(
			self::NAMESPACE_V1,
			'/update',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'update' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/check',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'check' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/caches',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'caches' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			)
		);
		// P69, P70 (1.24.0, ADR 0046): the administrator-level accounts, and
		// removing the ones with no authenticator app. Registered like
		// /update; the rules are Foundry_Toolkit_Administrators'.
		require_once __DIR__ . '/class-foundry-toolkit-administrators.php';
		register_rest_route(
			self::NAMESPACE_V1,
			'/administrators',
			array(
				'methods'             => 'GET',
				'callback'            => array( 'Foundry_Toolkit_Administrators', 'list_route' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/administrators/remove',
			array(
				'methods'             => 'POST',
				'callback'            => array( 'Foundry_Toolkit_Administrators', 'remove_route' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			)
		);
	}

	/**
	 * Verification failure: the same response WordPress gives for a route
	 * that does not exist (P22).
	 *
	 * @return WP_Error
	 */
	public static function no_route() {
		return new WP_Error(
			'rest_no_route',
			'No route was found matching the URL and request method.',
			array( 'status' => 404 )
		);
	}

	/**
	 * Permission callback for every route: verify the signature (P21).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public static function permission( $request ) {
		$reason = self::verify( $request, self::now() );
		if ( '' !== $reason ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'Site Manager agent rejected a request: ' . $reason ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			return self::no_route();
		}
		return true;
	}

	/**
	 * Apply P21 steps 2 to 7. Returns '' when the request is accepted, or a
	 * short reason that is never sent to the client.
	 *
	 * @param WP_REST_Request $request The request.
	 * @param int             $now     Server time, injectable for tests.
	 * @return string
	 */
	public static function verify( $request, $now ) {
		$key = self::public_key();
		if ( null === $key ) {
			return 'no_key';
		}
		$timestamp = (string) $request->get_header( 'x_sm_timestamp' );
		if ( '' === $timestamp ) {
			return 'missing_timestamp';
		}
		if ( 1 !== preg_match( '/^[1-9][0-9]{0,19}$/', $timestamp ) ) {
			return 'bad_timestamp';
		}
		$sig_b64 = (string) $request->get_header( 'x_sm_signature' );
		if ( '' === $sig_b64 ) {
			return 'missing_signature';
		}
		$sig = base64_decode( $sig_b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding a signature, not code.
		if ( false === $sig || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $sig ) ) {
			return 'bad_signature_encoding';
		}
		$method  = strtoupper( (string) $request->get_method() );
		$is_post = 'POST' === $method;
		$nonce   = (string) $request->get_header( 'x_sm_nonce' );
		if ( ! $is_post && '' !== $nonce ) {
			return 'unexpected_nonce';
		}
		if ( $is_post ) {
			if ( '' === $nonce ) {
				return 'missing_nonce';
			}
			if ( 1 !== preg_match( '/^[0-9a-f]{32}$/', $nonce ) ) {
				return 'bad_nonce';
			}
			// P21a: a write only over HTTPS, so nobody on the path can read
			// it or answer in the site's place.
			if ( 0 !== strpos( home_url(), 'https://' ) ) {
				return 'not_https';
			}
		}
		if ( strlen( $timestamp ) > 12 || abs( $now - (int) $timestamp ) > self::TIMESTAMP_WINDOW ) {
			return 'timestamp_out_of_window';
		}
		$canonical = implode(
			"\n",
			array(
				$method,
				(string) $request->get_route(),
				$timestamp,
				$nonce,
				home_url(),
				hash( 'sha256', (string) $request->get_body() ),
			)
		);
		if ( ! sodium_crypto_sign_verify_detached( $sig, $canonical, $key ) ) {
			return 'bad_signature';
		}
		if ( $is_post ) {
			if ( false !== get_transient( self::NONCE_PREFIX . $nonce ) ) {
				return 'nonce_used';
			}
			set_transient( self::NONCE_PREFIX . $nonce, 1, self::NONCE_TTL );
		}
		return '';
	}

	/**
	 * GET /report (P26).
	 *
	 * @return WP_REST_Response
	 */
	public static function report() {
		return self::respond( self::build_report(), 'no-store, no-cache, must-revalidate', true );
	}

	/**
	 * An answer no cache keeps (P6), and no search engine lists for a read.
	 *
	 * @param array<string, mixed> $data          The answer.
	 * @param string               $cache_control The Cache-Control header.
	 * @param bool                 $noindex       Whether to add X-Robots-Tag: noindex.
	 * @return WP_REST_Response
	 */
	public static function respond( $data, $cache_control = 'no-store', $noindex = false ) {
		$response = new WP_REST_Response( $data );
		$response->header( 'Cache-Control', $cache_control );
		if ( $noindex ) {
			$response->header( 'X-Robots-Tag', 'noindex' );
		}
		return $response;
	}

	/**
	 * Ask PHP for more time. Hosts may disable the function, and calling a
	 * disabled function is fatal on PHP 8; a refusal is ignored (P36).
	 *
	 * @param int $seconds Seconds.
	 * @return void
	 */
	public static function time_limit( $seconds ) {
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( $seconds );
		}
	}

	/**
	 * The report document. Reads existing state only; never triggers an
	 * update check (P30, S11).
	 *
	 * @return array<string, mixed>
	 */
	public static function build_report() {
		return array(
			'protocol'     => 1,
			'agent'        => array(
				'version'         => SITEMANAGER_AGENT_VERSION,
				'php_file'        => basename( FOUNDRY_TOOLKIT_FILE ),
				'updates_enabled' => true, // P32: always, since 1.16.0.
			) + Foundry_Toolkit::report_fields(),
			'generated_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'wp'           => self::report_wp(),
			'php'          => self::report_php(),
			'theme'        => self::report_theme(),
			'themes'       => self::report_themes(),
			'plugins'      => self::report_plugins(),
			'users'        => self::report_users(),
			'constants'    => self::report_constants(),
			'security'     => self::report_security(),
			'health'       => self::report_health(),
			'server'       => self::report_server(),
		);
	}

	/**
	 * The address the web server answered this request on, so the app can
	 * tell which sites share a server (P26, Foundry Toolkit 1.19.0). Only
	 * SERVER_ADDR: never REMOTE_ADDR or a forwarded header, which name the
	 * requester, a person (S6). Null when PHP has none or it is not an IP.
	 *
	 * @return array{ip: string|null}
	 */
	private static function report_server() {
		$addr = isset( $_SERVER['SERVER_ADDR'] ) && is_string( $_SERVER['SERVER_ADDR'] ) ? $_SERVER['SERVER_ADDR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated as an IP below.
		$ip   = filter_var( $addr, FILTER_VALIDATE_IP );
		return array( 'ip' => false === $ip ? null : $ip );
	}

	/**
	 * Core facts.
	 *
	 * @return array<string, mixed>
	 */
	private static function report_wp() {
		$update = null;
		$core   = get_site_transient( 'update_core' );
		if ( is_object( $core ) && isset( $core->updates ) && is_array( $core->updates ) ) {
			foreach ( $core->updates as $offer ) {
				if ( is_object( $offer ) && isset( $offer->response, $offer->version ) && 'upgrade' === $offer->response ) {
					$update = (string) $offer->version;
					break;
				}
			}
		}
		return array(
			'version'        => (string) get_bloginfo( 'version' ),
			'update_version' => $update,
			'home_url'       => home_url(),
			'site_url'       => site_url(),
			'multisite'      => is_multisite(),
			'language'       => get_locale(),
			'timezone'       => wp_timezone_string(),
		);
	}

	/**
	 * PHP facts.
	 *
	 * @return array<string, mixed>
	 */
	private static function report_php() {
		$limit = ini_get( 'memory_limit' );
		return array(
			'version'      => PHP_VERSION,
			'memory_limit' => false === $limit ? '' : (string) $limit,
			'extensions'   => array(
				'sodium'  => extension_loaded( 'sodium' ),
				'imagick' => extension_loaded( 'imagick' ),
				'gd'      => extension_loaded( 'gd' ),
				'curl'    => extension_loaded( 'curl' ),
				'zip'     => extension_loaded( 'zip' ),
			),
		);
	}

	/**
	 * The version WordPress offers for a theme, or null (P30: read the
	 * transient, never refresh it).
	 *
	 * @param string $slug Theme stylesheet.
	 * @return string|null
	 */
	private static function theme_offer( $slug ) {
		$updates = get_site_transient( 'update_themes' );
		if ( is_object( $updates ) && isset( $updates->response ) && is_array( $updates->response ) && isset( $updates->response[ $slug ]['new_version'] ) ) {
			return (string) $updates->response[ $slug ]['new_version'];
		}
		return null;
	}

	/**
	 * Every installed theme, active or not (agent 1.0.6).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function report_themes() {
		$active = wp_get_theme();
		$parent = $active->parent();
		$out    = array();
		foreach ( (array) wp_get_themes() as $slug => $theme ) {
			if ( ! $theme instanceof WP_Theme ) {
				continue;
			}
			$slug  = (string) $slug;
			$out[] = array(
				'slug'           => $slug,
				'name'           => (string) $theme->get( 'Name' ),
				'version'        => (string) $theme->get( 'Version' ),
				'update_version' => self::theme_offer( $slug ),
				'active'         => $slug === $active->get_stylesheet(),
				'parent'         => $parent instanceof WP_Theme && $slug === $parent->get_stylesheet(),
			);
		}
		return $out;
	}

	/**
	 * Active theme and its parent.
	 *
	 * @return array<string, mixed>
	 */
	private static function report_theme() {
		$theme  = wp_get_theme();
		$parent = null;
		$p      = $theme->parent();
		if ( $p instanceof WP_Theme ) {
			$parent = array(
				'slug'           => $p->get_stylesheet(),
				'name'           => (string) $p->get( 'Name' ),
				'version'        => (string) $p->get( 'Version' ),
				'update_version' => self::theme_offer( $p->get_stylesheet() ),
			);
		}
		return array(
			'slug'           => $theme->get_stylesheet(),
			'name'           => (string) $theme->get( 'Name' ),
			'version'        => (string) $theme->get( 'Version' ),
			'update_version' => self::theme_offer( $theme->get_stylesheet() ),
			'parent'         => $parent,
		);
	}

	/**
	 * Every installed plugin (P27), from the transient WordPress keeps.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function report_plugins() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$updates = get_site_transient( 'update_plugins' );
		$offered = array();
		if ( is_object( $updates ) && isset( $updates->response ) && is_array( $updates->response ) ) {
			foreach ( $updates->response as $file => $info ) {
				if ( is_object( $info ) && isset( $info->new_version ) ) {
					$offered[ (string) $file ] = (string) $info->new_version;
				}
			}
		}
		$auto = get_site_option( 'auto_update_plugins', array() );
		if ( ! is_array( $auto ) ) {
			$auto = array();
		}
		$out = array();
		foreach ( get_plugins() as $file => $data ) {
			$file  = (string) $file;
			$out[] = array(
				'file'           => $file,
				'slug'           => self::plugin_slug( $file ),
				'name'           => isset( $data['Name'] ) ? (string) $data['Name'] : '',
				'version'        => isset( $data['Version'] ) ? (string) $data['Version'] : '',
				'update_version' => isset( $offered[ $file ] ) ? $offered[ $file ] : null,
				'active'         => is_plugin_active( $file ),
				'network_active' => is_multisite() && is_plugin_active_for_network( $file ),
				'auto_update'    => in_array( $file, $auto, true ),
				'must_use'       => false,
			);
		}
		foreach ( get_mu_plugins() as $file => $data ) {
			$file  = (string) $file;
			$out[] = array(
				'file'           => $file,
				'slug'           => self::plugin_slug( $file ),
				'name'           => isset( $data['Name'] ) ? (string) $data['Name'] : '',
				'version'        => isset( $data['Version'] ) ? (string) $data['Version'] : '',
				'update_version' => null,
				'active'         => true,
				'network_active' => false,
				'auto_update'    => false,
				'must_use'       => true,
			);
		}
		return $out;
	}

	/**
	 * The directory part of a plugin file, or the file name for single-file plugins.
	 *
	 * @param string $file Plugin basename.
	 * @return string
	 */
	private static function plugin_slug( $file ) {
		$slash = strpos( $file, '/' );
		if ( false !== $slash ) {
			return substr( $file, 0, $slash );
		}
		return preg_replace( '/\.php$/', '', $file ) ?? $file;
	}

	/**
	 * Counts and booleans about administrators and privileged accounts. Never
	 * a name or an email (S6).
	 *
	 * @return array<string, mixed>
	 */
	private static function report_users() {
		$counts    = count_users();
		$admins    = isset( $counts['avail_roles']['administrator'] ) ? (int) $counts['avail_roles']['administrator'] : 0;
		$admin_ids = get_users(
			array(
				'role'   => 'administrator',
				'fields' => 'ID',
				'number' => 500,
			)
		);
		$admin_ids = array_map( 'intval', (array) $admin_ids );
		// The Two Factor plugin only: an uninstalled Wordfence leaves its 2FA
		// table behind, and reading it hid every Two Factor user.
		$source   = 'none';
		$with_2fa = 0;
		foreach ( $admin_ids as $id ) {
			$providers = get_user_meta( $id, '_two_factor_enabled_providers', true );
			if ( is_array( $providers ) && ! empty( $providers ) ) {
				$source = 'two-factor';
				++$with_2fa;
			}
		}
		$admin_user = get_user_by( 'login', 'admin' );
		$has_admin  = $admin_user instanceof WP_User && in_array( 'administrator', (array) $admin_user->roles, true );
		$required   = class_exists( 'Foundry_Toolkit_Two_Factor', false ) ? Foundry_Toolkit_Two_Factor::report_fields() : array(
			'two_factor_required'       => false,
			'two_factor_plugin_missing' => false,
		);
		// By capability, so a role other than Administrator given these
		// powers counts; the fingerprint shows one account swapped for
		// another without naming either (ticket 071, S6).
		$privileged = Foundry_Toolkit_Privilege::privileged_user_ids();
		return array(
			'administrators'            => $admins,
			'administrators_with_2fa'   => $with_2fa,
			'two_factor_source'         => $source,
			'has_admin_username'        => $has_admin,
			'two_factor_required'       => $required['two_factor_required'],
			'two_factor_plugin_missing' => $required['two_factor_plugin_missing'],
			'privileged_users'          => count( $privileged ),
			'privileged_users_hash'     => hash( 'sha256', implode( ',', $privileged ) ),
		);
	}

	/**
	 * Hardening constants as booleans (P26).
	 *
	 * @return array<string, bool>
	 */
	private static function report_constants() {
		$names = array( 'DISALLOW_FILE_EDIT', 'DISALLOW_FILE_MODS', 'WP_DEBUG', 'WP_DEBUG_DISPLAY', 'WP_DEBUG_LOG', 'FORCE_SSL_ADMIN', 'WP_AUTO_UPDATE_CORE', 'AUTOMATIC_UPDATER_DISABLED' );
		$out   = array();
		foreach ( $names as $name ) {
			$out[ $name ] = defined( $name ) && false !== constant( $name );
		}
		return $out;
	}

	/**
	 * Wordfence firewall mode and the login path.
	 *
	 * @return array<string, mixed>
	 */
	private static function report_security() {
		global $wpdb;
		$mode = null;
		if ( $wpdb instanceof wpdb ) {
			$table = $wpdb->prefix . 'wfconfig';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
			if ( $exists === $table ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$status = $wpdb->get_var( $wpdb->prepare( 'SELECT val FROM %i WHERE name = %s', $table, 'wafStatus' ) );
				$map    = array(
					'enabled'       => 'enabled',
					'learning-mode' => 'learning',
					'disabled'      => 'disabled',
				);
				$mode   = isset( $map[ (string) $status ] ) ? $map[ (string) $status ] : null;
			}
		}
		$path = wp_parse_url( wp_login_url(), PHP_URL_PATH );
		return array(
			'wordfence_firewall_mode' => $mode,
			'login_path'              => is_string( $path ) && '' !== $path ? $path : '/wp-login.php',
		);
	}

	/**
	 * Cron, sizes, recovery mode and the last fatal error (P28, P31).
	 *
	 * @return array<string, mixed>
	 */
	private static function report_health() {
		$cron           = get_option( self::CRON_OPT );
		$fatal          = get_option( self::LAST_FATAL_OPT );
		$paused_plugins = array();
		$paused_themes  = array();
		if ( function_exists( 'wp_paused_plugins' ) ) {
			$paused_plugins = array_keys( (array) wp_paused_plugins()->get_all() );
		}
		if ( function_exists( 'wp_paused_themes' ) ) {
			$paused_themes = array_keys( (array) wp_paused_themes()->get_all() );
		}
		return array(
			'cron_last_run_at'   => is_numeric( $cron ) ? gmdate( 'Y-m-d\TH:i:s\Z', (int) $cron ) : null,
			'cron_disabled'      => defined( 'DISABLE_WP_CRON' ) && false !== DISABLE_WP_CRON,
			'db_size_bytes'      => self::db_size(),
			'uploads_size_bytes' => self::uploads_size(),
			'recovery_mode'      => function_exists( 'wp_is_recovery_mode' ) && wp_is_recovery_mode(),
			'paused_plugins'     => array_values( array_map( 'strval', $paused_plugins ) ),
			'paused_themes'      => array_values( array_map( 'strval', $paused_themes ) ),
			'last_fatal'         => is_array( $fatal ) && isset( $fatal['at'], $fatal['message'], $fatal['file'], $fatal['line'] ) ? array(
				'at'      => (string) $fatal['at'],
				'message' => self::relative( self::redact( (string) $fatal['message'] ) ),
				'file'    => self::relative( (string) $fatal['file'] ),
				'line'    => (int) $fatal['line'],
			) : null,
		);
	}

	/**
	 * Database size from information_schema, cached for an hour.
	 *
	 * @return int
	 */
	private static function db_size() {
		$cached = get_transient( 'sitemanager_db_size' );
		if ( is_numeric( $cached ) ) {
			return (int) $cached;
		}
		global $wpdb;
		$size = 0;
		if ( $wpdb instanceof wpdb ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$size = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.TABLES WHERE table_schema = %s AND table_name LIKE %s',
					DB_NAME,
					$wpdb->esc_like( $wpdb->prefix ) . '%'
				)
			);
		}
		set_transient( 'sitemanager_db_size', $size, HOUR_IN_SECONDS );
		return $size;
	}

	/**
	 * Uploads directory size, cached for six hours; -1 when unreadable.
	 *
	 * @return int
	 */
	private static function uploads_size() {
		$cached = get_transient( 'sitemanager_uploads_size' );
		if ( is_numeric( $cached ) ) {
			return (int) $cached;
		}
		$dir  = wp_upload_dir();
		$size = -1;
		if ( isset( $dir['basedir'] ) && is_dir( $dir['basedir'] ) && function_exists( 'recurse_dirsize' ) ) {
			$measured = recurse_dirsize( $dir['basedir'], null, 20 );
			if ( is_numeric( $measured ) ) {
				$size = (int) $measured;
			}
		}
		set_transient( 'sitemanager_uploads_size', $size, 6 * HOUR_IN_SECONDS );
		return $size;
	}

	/**
	 * Strip anything that looks like an email address, or a database login
	 * as MySQL quotes one ('user'@'host'), from an error message and cap its
	 * length, so a fatal error can never carry personal data or a database
	 * user into the report (S6, ticket 074).
	 *
	 * @param string $message Raw message.
	 * @return string
	 */
	private static function redact( $message ) {
		$clean = preg_replace(
			array( "/'[^'\\s]*'@'[^'\\s]*'/", '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/' ),
			array( '[login]', '[email]' ),
			$message
		);
		if ( null === $clean ) {
			$clean = '';
		}
		if ( strlen( $clean ) > 300 ) {
			$clean = substr( $clean, 0, 300 ) . '…';
		}
		return $clean;
	}


	/**
	 * Paths relative to the WordPress root, so the report does not describe
	 * the server's directory layout (P28).
	 *
	 * @param string $text A path or a message holding paths.
	 * @return string
	 */
	private static function relative( $text ) {
		return str_replace( ABSPATH, '', $text );
	}

	// ------------------------------------------------------------------
	// Update endpoint (protocol section 7)
	// ------------------------------------------------------------------

	/**
	 * An error in the P47 envelope.
	 *
	 * @param string               $code    Stable code (P48).
	 * @param string               $message Human message.
	 * @param int                  $status  HTTP status.
	 * @param array<string, mixed> $extra   Extra data fields.
	 * @return WP_Error
	 */
	private static function fail( $code, $message, $status, $extra = array() ) {
		return new WP_Error( $code, $message, array_merge( array( 'status' => $status ), $extra ) );
	}

	/**
	 * The request body as an associative array, or null when it is not a JSON object.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array<string, mixed>|null
	 */
	private static function body( $request ) {
		$decoded = json_decode( (string) $request->get_body(), true );
		if ( ! is_array( $decoded ) || array_keys( $decoded ) === range( 0, count( $decoded ) - 1 ) ) {
			return null;
		}
		return $decoded;
	}

	/**
	 * Whether an item has the right shape for its type (P33).
	 *
	 * @param string $type Type.
	 * @param string $item Item.
	 * @return bool
	 */
	private static function item_ok( $type, $item ) {
		switch ( $type ) {
			case 'plugin':
				return 1 === preg_match( '/^[A-Za-z0-9_.-]+(\/[A-Za-z0-9_.-]+)?\.php$/', $item ) && false === strpos( $item, '..' );
			case 'theme':
				return 1 === preg_match( '/^[A-Za-z0-9_.-]+$/', $item ) && false === strpos( $item, '..' );
			case 'core':
				return 'core' === $item;
			case 'translation':
				return 'all' === $item;
		}
		return false;
	}

	/**
	 * Whether a plugin or theme is installed (P35 step 5).
	 *
	 * @param string $type Type.
	 * @param string $item Item.
	 * @return bool
	 */
	private static function installed( $type, $item ) {
		if ( 'plugin' === $type ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			return array_key_exists( $item, get_plugins() );
		}
		if ( 'theme' === $type ) {
			$theme = wp_get_theme( $item );
			return is_object( $theme ) && method_exists( $theme, 'exists' ) && $theme->exists();
		}
		return true;
	}

	/**
	 * What WordPress's own transient offers for an item (P34), and the offer
	 * object core needs. Null version means no update is offered.
	 *
	 * @param string $type Type.
	 * @param string $item Item.
	 * @return array{0: string|null, 1: mixed}
	 */
	private static function offered( $type, $item ) {
		if ( 'plugin' === $type || 'theme' === $type ) {
			$transient = get_site_transient( 'plugin' === $type ? 'update_plugins' : 'update_themes' );
			if ( ! is_object( $transient ) || ! isset( $transient->response ) || ! is_array( $transient->response ) || ! isset( $transient->response[ $item ] ) ) {
				return array( null, null );
			}
			$info = $transient->response[ $item ];
			if ( is_object( $info ) && isset( $info->new_version ) ) {
				return array( (string) $info->new_version, $info );
			}
			if ( is_array( $info ) && isset( $info['new_version'] ) ) {
				return array( (string) $info['new_version'], $info );
			}
			return array( null, null );
		}
		if ( 'core' === $type ) {
			if ( ! function_exists( 'get_core_updates' ) ) {
				require_once ABSPATH . 'wp-admin/includes/update.php';
			}
			$updates = get_core_updates();
			foreach ( is_array( $updates ) ? $updates : array() as $offer ) {
				if ( is_object( $offer ) && isset( $offer->response, $offer->version ) && 'upgrade' === $offer->response ) {
					return array( (string) $offer->version, $offer );
				}
			}
			return array( null, null );
		}
		if ( ! function_exists( 'wp_get_translation_updates' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
		$packs = wp_get_translation_updates();
		return empty( $packs ) ? array( null, null ) : array( '', $packs );
	}

	/**
	 * Why an update the upgrader called a success did not happen, or ''
	 * (P36 step 4): a plugin, theme or core still at the version it started
	 * from, when WordPress offered another. Translations have no version.
	 *
	 * @param string $type     Type.
	 * @param string $item     Item.
	 * @param string $from     Version before.
	 * @param string $now      Version after.
	 * @param string $expected The version WordPress offered.
	 * @return string
	 */
	private static function unchanged( $type, $item, $from, $now, $expected ) {
		if ( 'translation' === $type || '' === $from || $now !== $from || $now === $expected ) {
			return '';
		}
		return 'WordPress said the update worked, but ' . $item . ' is still at ' . $now . ', not ' . $expected . '.';
	}

	/**
	 * The version installed on disk, read from file headers (P36 step 4).
	 *
	 * @param string $type Type.
	 * @param string $item Item.
	 * @return string
	 */
	private static function installed_version( $type, $item ) {
		if ( 'plugin' === $type ) {
			if ( ! function_exists( 'get_plugin_data' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$file = self::plugin_dir() . '/' . $item;
			if ( ! is_file( $file ) ) {
				return '';
			}
			$data = get_plugin_data( $file, false, false );
			return isset( $data['Version'] ) ? (string) $data['Version'] : '';
		}
		if ( 'theme' === $type ) {
			// False keeps WordPress's list of theme updates: by default this
			// call deletes it, and Theme_Upgrader then finds nothing to do.
			wp_clean_themes_cache( false );
			$theme = wp_get_theme( $item );
			return is_object( $theme ) && method_exists( $theme, 'get' ) ? (string) $theme->get( 'Version' ) : '';
		}
		if ( 'core' === $type ) {
			$file = ABSPATH . 'wp-includes/version.php';
			if ( is_file( $file ) ) {
				$read = static function () use ( $file ) {
					$wp_version = '';
					include $file;
					return (string) $wp_version;
				};
				return $read();
			}
			return (string) get_bloginfo( 'version' );
		}
		return '';
	}

	/**
	 * Take the update lock (P38). False when another request holds it.
	 *
	 * @param string $nonce The request nonce, stored as the lock value.
	 * @return bool
	 */
	public static function take_lock( $nonce ) {
		if ( false !== get_transient( self::LOCK_TRANSIENT ) ) {
			return false;
		}
		set_transient( self::LOCK_TRANSIENT, $nonce, self::LOCK_TTL );
		self::$lock_taken = true;
		if ( ! self::$lock_shutdown_registered ) {
			self::$lock_shutdown_registered = true;
			register_shutdown_function( array( __CLASS__, 'release_lock' ) );
		}
		return true;
	}

	/**
	 * Release the update lock. Runs at the end of every request that took
	 * it and again at shutdown, so a fatal error cannot leave it behind.
	 *
	 * @return void
	 */
	public static function release_lock() {
		if ( ! self::$lock_taken ) {
			return;
		}
		self::$lock_taken = false;
		delete_transient( self::LOCK_TRANSIENT );
	}

	/**
	 * The plugins directory.
	 *
	 * @return string
	 */
	private static function plugin_dir() {
		return null !== self::$plugin_dir ? self::$plugin_dir : (string) WP_PLUGIN_DIR;
	}

	/**
	 * Strip URL query strings from upgrader messages, because premium
	 * updaters put licence keys in them (P39), and cap the list.
	 *
	 * @param string[] $messages Raw messages.
	 * @param int      $cap      Most messages kept.
	 * @return string[]
	 */
	private static function clean_messages( $messages, $cap = self::MAX_MESSAGES ) {
		$out = array();
		foreach ( array_slice( $messages, 0, $cap ) as $m ) {
			$cleaned = preg_replace( '/\?[^\s"\'<>]*/', '', (string) $m );
			$out[]   = null === $cleaned ? '' : $cleaned;
		}
		return $out;
	}

	/**
	 * What an upgrader skin collected, cleaned and capped (P39).
	 *
	 * @param object $skin The skin.
	 * @param int    $cap  Most messages kept.
	 * @return string[]
	 */
	private static function skin_messages( $skin, $cap = self::MAX_MESSAGES ) {
		$raw = method_exists( $skin, 'get_upgrade_messages' ) ? (array) $skin->get_upgrade_messages() : array();
		return self::clean_messages( array_map( 'strval', $raw ), $cap );
	}

	/**
	 * Whether the failure looks like a licence problem (P41).
	 *
	 * @param string[] $messages Cleaned messages.
	 * @param string   $error    The upgrader's error message.
	 * @return bool
	 */
	private static function licence_problem( $messages, $error ) {
		$text = implode( "\n", $messages ) . "\n" . $error;
		return 1 === preg_match( '/licen[cs]e|subscription|\b40[13]\b/i', $text );
	}

	/**
	 * Build the WordPress upgrader for a type, or whatever the factory
	 * seam returns in tests.
	 *
	 * @param string                  $type Type.
	 * @param Automatic_Upgrader_Skin $skin Skin.
	 * @return object
	 */
	private static function upgrader( $type, $skin ) {
		if ( is_callable( self::$upgrader_factory ) ) {
			return call_user_func( self::$upgrader_factory, $type, $skin );
		}
		switch ( $type ) {
			case 'plugin':
				return new Plugin_Upgrader( $skin );
			case 'theme':
				return new Theme_Upgrader( $skin );
			case 'core':
				return new Core_Upgrader( $skin );
			default:
				return new Language_Pack_Upgrader( $skin );
		}
	}

	/**
	 * Load the wp-admin code the upgraders and their skin need. WordPress
	 * only loads it on admin screens; a REST request has none of it.
	 * class-wp-upgrader.php brings the upgrader classes and every skin,
	 * including Automatic_Upgrader_Skin.
	 *
	 * @return void
	 */
	private static function load_updater_code() {
		if ( is_callable( self::$admin_loader ) ) {
			call_user_func( self::$admin_loader );
			return;
		}
		foreach ( array( 'file.php', 'misc.php', 'plugin.php', 'update.php', 'class-wp-upgrader.php' ) as $inc ) {
			require_once ABSPATH . 'wp-admin/includes/' . $inc;
		}
	}

	/**
	 * Whether a plugin is switched on, and whether network-wide, before
	 * WordPress touches it.
	 *
	 * @param string $item Plugin file.
	 * @return array{active: bool, network: bool}
	 */
	private static function activation_state( $item ) {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$network = is_multisite() && is_plugin_active_for_network( $item );
		return array(
			'active'  => $network || is_plugin_active( $item ),
			'network' => $network,
		);
	}

	/**
	 * Switch a plugin back on when it was on before and is off now. Silent,
	 * like WordPress's own background updates: the plugin's activation code
	 * does not run again, just as its deactivation code did not run when
	 * WordPress switched it off.
	 *
	 * @param string                             $item  Plugin file.
	 * @param array{active: bool, network: bool} $state From activation_state().
	 * @return bool|WP_Error True when it was switched back on.
	 */
	private static function restore_activation( $item, $state ) {
		if ( empty( $state['active'] ) || is_plugin_active( $item ) ) {
			return false;
		}
		$result = activate_plugin( $item, '', ! empty( $state['network'] ), true );
		return $result instanceof WP_Error ? $result : true;
	}

	/**
	 * POST /update (P33 to P41).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function update( $request ) {
		$started = microtime( true );
		$body    = self::body( $request );
		if ( null === $body ) {
			return self::fail( 'sm_bad_request', 'The body must be a JSON object.', 400 );
		}
		if ( array_key_exists( 'items', $body ) ) {
			return self::update_batch( $request, $body['items'] );
		}
		$type = isset( $body['type'] ) && is_string( $body['type'] ) ? $body['type'] : '';
		if ( ! in_array( $type, array( 'plugin', 'theme', 'core', 'translation' ), true ) ) {
			return self::fail( 'sm_bad_request', 'type must be plugin, theme, core or translation.', 400 );
		}
		$item = isset( $body['item'] ) && is_string( $body['item'] ) ? $body['item'] : '';
		if ( '' === $item || ! self::item_ok( $type, $item ) ) {
			return self::fail( 'sm_bad_request', 'item is missing or not the right shape for its type.', 400 );
		}
		$expected     = isset( $body['expected_version'] ) && is_string( $body['expected_version'] ) ? $body['expected_version'] : '';
		$has_expected = array_key_exists( 'expected_version', $body );
		if ( 'translation' === $type ? $has_expected : '' === $expected ) {
			return self::fail( 'sm_bad_request', 'expected_version is required for plugin, theme and core, and not allowed for translation.', 400 );
		}
		if ( ! self::installed( $type, $item ) ) {
			return self::fail( 'sm_not_installed', 'That item is not installed.', 422 );
		}
		if ( ! self::take_lock( (string) $request->get_header( 'x_sm_nonce' ) ) ) {
			return self::fail( 'sm_busy', 'Another update is running.', 409 );
		}
		try {
			self::remove_old_stores();
			list( $offered_version, $offer ) = self::offered( $type, $item );
			if ( null === $offered_version ) {
				return self::fail( 'sm_no_update_available', 'WordPress offers no update for that item.', 409 );
			}
			if ( 'translation' !== $type && $offered_version !== $expected ) {
				return self::fail( 'sm_version_mismatch', 'WordPress now offers ' . $offered_version . ', not ' . $expected . '.', 409, array( 'offered_version' => $offered_version ) );
			}
			$from = self::installed_version( $type, $item );
			// The update leaves an active plugin on, but note the state now
			// and put it back after, in case anything switched it off.
			$state = 'plugin' === $type ? self::activation_state( $item ) : null;
			// WordPress loads its updater classes only inside wp-admin, and
			// this is a REST request, so load them before making the skin.
			self::load_updater_code();
			$skin     = new Automatic_Upgrader_Skin();
			$upgrader = self::upgrader( $type, $skin );
			self::time_limit( 300 );
			if ( 'translation' === $type ) {
				$result = method_exists( $upgrader, 'bulk_upgrade' ) ? $upgrader->bulk_upgrade( $offer ) : false;
			} elseif ( 'core' === $type ) {
				$result = method_exists( $upgrader, 'upgrade' ) ? $upgrader->upgrade( $offer ) : false;
			} elseif ( 'plugin' === $type ) {
				// The "update now" path from wp-admin's Plugins screen: an
				// active plugin stays on, and the site is in maintenance mode
				// for the seconds the files take. Plugin_Upgrader::upgrade
				// would switch it off first (P39a). The answer is keyed by
				// plugin file, or false when the filesystem is unreachable.
				$results = method_exists( $upgrader, 'bulk_upgrade' ) ? $upgrader->bulk_upgrade( array( $item ) ) : false;
				$result  = is_array( $results ) ? ( $results[ $item ] ?? false ) : $results;
			} else {
				$result = method_exists( $upgrader, 'upgrade' ) ? $upgrader->upgrade( $item ) : false;
			}
			self::rebuild_offers();
			$messages    = self::skin_messages( $skin );
			$now         = self::installed_version( $type, $item );
			$reactivated = null !== $state ? self::restore_activation( $item, $state ) : false;
			if ( $reactivated instanceof WP_Error ) {
				$messages[]  = 'Could not switch the plugin back on: ' . $reactivated->get_error_message();
				$reactivated = false;
			}
			$duration  = (int) round( ( microtime( true ) - $started ) * 1000 );
			$unchanged = self::unchanged( $type, $item, $from, $now, $expected );
			if ( $result instanceof WP_Error || false === $result || null === $result || '' !== $unchanged ) {
				$error = $result instanceof WP_Error ? $result->get_error_message() : ( '' !== $unchanged ? $unchanged : 'The upgrader reported failure.' );
				return self::fail(
					'sm_upgrade_failed',
					$error,
					500,
					array(
						'from_version'           => $from,
						'installed_version'      => $now,
						'messages'               => $messages,
						'likely_licence_problem' => self::licence_problem( $messages, $error ),
					)
				);
			}
			$caches   = 'plugin' === $type ? self::clear_caches( array( $item ) ) : array();
			$duration = (int) round( ( microtime( true ) - $started ) * 1000 );
			return self::respond(
				array(
					'ok'           => true,
					'type'         => $type,
					'item'         => $item,
					'from_version' => $from,
					'to_version'   => $now,
					'duration_ms'  => $duration,
					'messages'     => $messages,
					'reactivated'  => $reactivated,
					'caches'       => $caches,
				)
			);
		} finally {
			self::release_lock();
		}
	}

	/**
	 * POST /check (P33c): ask WordPress to check for updates now, and answer
	 * with a fresh report, as ManageWP's sync does. It changes no plugin,
	 * theme or content, only WordPress's own lists of available updates, and
	 * waits while an update runs. The GET report never does this (P30).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function check( $request ) {
		unset( $request );
		$started = microtime( true );
		if ( false !== get_transient( self::LOCK_TRANSIENT ) ) {
			return self::fail( 'sm_busy', 'An update is running; check again when it has finished.', 409 );
		}
		self::time_limit( 120 );
		if ( class_exists( 'Foundry_Toolkit_Updater' ) ) {
			Foundry_Toolkit_Updater::forget();
		}
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );
		wp_update_plugins();
		wp_update_themes();
		wp_version_check( array(), true );
		$report = is_callable( self::$report_factory ) ? call_user_func( self::$report_factory ) : self::build_report();
		return self::respond(
			array(
				'ok'          => true,
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'report'      => $report,
			)
		);
	}

	/**
	 * POST /caches (P63): clear WP Rocket and then the Rocket.net CDN, the
	 * P39b steps without Elementor. Site Manager calls it only from James's
	 * click or inside the update batch he started, after the site has
	 * settled (A7). It holds the update lock while it clears, so an update
	 * cannot replace WP Rocket's files mid-clear, and answers sm_busy while
	 * an update holds it.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function caches( $request ) {
		$started = microtime( true );
		// The body is exactly {}: decoded without the assoc flag, so [] and
		// {} stay apart.
		$decoded = json_decode( (string) $request->get_body() );
		if ( ! $decoded instanceof stdClass || array() !== get_object_vars( $decoded ) ) {
			return self::fail( 'sm_bad_request', 'The body must be the empty JSON object {}.', 400 );
		}
		if ( ! self::take_lock( (string) $request->get_header( 'x_sm_nonce' ) ) ) {
			return self::fail( 'sm_busy', 'An update is running; clear the caches when it has finished.', 409 );
		}
		try {
			self::time_limit( 120 );
			$upgrade = self::settle_rocket();
			$caches  = self::clear_caches( array() );
			if ( null !== $upgrade ) {
				array_unshift( $caches, $upgrade );
			}
		} finally {
			self::release_lock();
		}
		return self::respond(
			array(
				'ok'          => true,
				'caches'      => $caches,
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
			)
		);
	}

	/**
	 * Let WP Rocket run a pending upgrade before /caches clears (P63, ADR
	 * 0033). WP Rocket upgrades on admin_init, and loads its upgrader and
	 * most of its upgrade handlers only in wp-admin, so a REST request can
	 * neither see nor safely run it. A loopback to admin-ajax.php is a
	 * wp-admin request that needs no login, so WP Rocket's whole upgrade runs
	 * there, the way it would on James's next wp-admin visit.
	 *
	 * @return array{name: string, status: string, detail: string}|null The entry, or null when no upgrade is pending.
	 */
	private static function settle_rocket() {
		$tools = is_array( self::$rocket_upgrade ) ? self::$rocket_upgrade : self::rocket_upgrade_tools();
		if ( null === $tools ) {
			return null;
		}
		$stored = $tools['stored']();
		// An empty stored version is a first install, which is not ours to start.
		if ( '' === $stored || $stored === $tools['current'] ) {
			return null;
		}
		try {
			$answer = $tools['loopback']();
		} catch ( Throwable $e ) {
			$answer = $e->getMessage();
		}
		if ( $tools['stored']() === $tools['current'] ) {
			return array(
				'name'   => 'wp_rocket_upgrade',
				'status' => 'cleared',
				'detail' => '',
			);
		}
		return array(
			'name'   => 'wp_rocket_upgrade',
			'status' => 'failed',
			'detail' => 'still pending after the loopback (' . ( '' !== $answer ? $answer : 'no answer' ) . '), ' . $stored . ' to ' . $tools['current'],
		);
	}

	/**
	 * The real WP Rocket version, stored version and loopback, or null when
	 * WP Rocket is not loaded.
	 *
	 * @return array{current: string, stored: callable(): string, loopback: callable(): string}|null
	 */
	private static function rocket_upgrade_tools() {
		if ( ! defined( 'WP_ROCKET_VERSION' ) ) {
			return null;
		}
		$slug = defined( 'WP_ROCKET_SLUG' ) ? (string) constant( 'WP_ROCKET_SLUG' ) : 'wp_rocket_settings';
		return array(
			'current'  => (string) constant( 'WP_ROCKET_VERSION' ),
			'stored'   => static function () use ( $slug ) {
				// The loopback wrote the option in another request, so read
				// it afresh rather than from this request's cache.
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( $slug, 'options' );
				$options = get_option( $slug );
				return is_array( $options ) && isset( $options['version'] ) && is_string( $options['version'] ) ? $options['version'] : '';
			},
			'loopback' => static function () {
				$response = wp_remote_get(
					add_query_arg( 'action', 'sitemanager_settle', admin_url( 'admin-ajax.php' ) ),
					array(
						'timeout'   => 20,
						'blocking'  => true,
						'headers'   => array( 'Cache-Control' => 'no-cache' ),
						// The filter Site Health's loopback check uses.
						'sslverify' => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter.
					)
				);
				if ( is_wp_error( $response ) ) {
					return $response->get_error_message();
				}
				return 'HTTP ' . wp_remote_retrieve_response_code( $response );
			},
		);
	}

	/**
	 * Check one item of a batch (P33b): its shape, and nothing but type,
	 * item and expected_version (S1: no URL, package or version to install).
	 *
	 * @param mixed $raw The item as sent.
	 * @return array{type: string, item: string, expected: string}|string The item, or why it is refused.
	 */
	private static function batch_item( $raw ) {
		if ( ! is_array( $raw ) || array() !== array_diff( array_keys( $raw ), array( 'type', 'item', 'expected_version' ) ) ) {
			return 'each item is an object with only type, item and expected_version';
		}
		$type = isset( $raw['type'] ) && is_string( $raw['type'] ) ? $raw['type'] : '';
		if ( ! in_array( $type, array( 'plugin', 'theme', 'core', 'translation' ), true ) ) {
			return 'type must be plugin, theme, core or translation';
		}
		$item = isset( $raw['item'] ) && is_string( $raw['item'] ) ? $raw['item'] : '';
		if ( '' === $item || ! self::item_ok( $type, $item ) ) {
			return 'item is missing or not the right shape for its type';
		}
		$expected = isset( $raw['expected_version'] ) && is_string( $raw['expected_version'] ) ? $raw['expected_version'] : '';
		if ( 'translation' === $type ? array_key_exists( 'expected_version', $raw ) : '' === $expected ) {
			return 'expected_version is required for plugin, theme and core, and not allowed for translation';
		}
		return array(
			'type'     => $type,
			'item'     => $item,
			'expected' => $expected,
		);
	}

	/**
	 * Rebuild WordPress's lists of plugin and theme updates after an upgrade
	 * ran (P36c). The upgraders end by deleting them, and only wp-admin
	 * rebuilds them straight away, so in this REST request the next report
	 * would say every other pending update on the site was gone until the
	 * site's own twice-daily check. A list that is still there and current
	 * is left alone by WordPress itself.
	 *
	 * @return void
	 */
	private static function rebuild_offers() {
		wp_update_plugins();
		wp_update_themes();
	}

	/**
	 * Ask WordPress for a fresh list of updates of one type, once, when an
	 * item the app asked for is not on the list it has.
	 *
	 * @param string $type Type.
	 * @return void
	 */
	private static function refresh_offers( $type ) {
		if ( 'plugin' === $type ) {
			if ( class_exists( 'Foundry_Toolkit_Updater' ) ) {
				Foundry_Toolkit_Updater::forget();
			}
			delete_site_transient( 'update_plugins' );
			wp_update_plugins();
		} elseif ( 'theme' === $type ) {
			delete_site_transient( 'update_themes' );
			wp_update_themes();
		} elseif ( 'core' === $type ) {
			wp_version_check( array(), true );
		}
	}

	/**
	 * One result of a batch.
	 *
	 * @param array{type: string, item: string, expected: string} $w      The item.
	 * @param array<string, mixed>                                $fields Fields to set.
	 * @return array<string, mixed>
	 */
	private static function batch_result( $w, $fields ) {
		return array_merge(
			array(
				'type'                   => $w['type'],
				'item'                   => $w['item'],
				'ok'                     => false,
				'from_version'           => '',
				'to_version'             => '',
				'reactivated'            => false,
				'code'                   => '',
				'message'                => '',
				'likely_licence_problem' => false,
			),
			$fields
		);
	}

	/**
	 * POST /update with a list of items (P33b, ADR 0026): every update for a
	 * site in one request, as ManageWP does. Each item is checked against
	 * what WordPress offers, refreshing WordPress's list once per type only
	 * when an item is missing from it. Plugins then go through one bulk
	 * upgrade (one maintenance window), themes through another, then core,
	 * then translations. One item failing never stops the others. Caches are
	 * cleared once, and the answer carries a fresh report.
	 *
	 * @param WP_REST_Request $request The request.
	 * @param mixed           $items   The items as sent.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function update_batch( $request, $items ) {
		$started = microtime( true );
		if ( ! is_array( $items ) || array() === $items || count( $items ) > self::MAX_BATCH || array_keys( $items ) !== range( 0, count( $items ) - 1 ) ) {
			return self::fail( 'sm_bad_request', 'items must be a list of 1 to ' . self::MAX_BATCH . ' updates.', 400 );
		}
		$want = array();
		$seen = array();
		foreach ( $items as $i => $raw ) {
			$w = self::batch_item( $raw );
			if ( is_string( $w ) ) {
				return self::fail( 'sm_bad_request', 'items[' . $i . ']: ' . $w . '.', 400 );
			}
			$key = $w['type'] . ':' . $w['item'];
			if ( isset( $seen[ $key ] ) ) {
				return self::fail( 'sm_bad_request', 'items[' . $i . ']: ' . $w['item'] . ' is listed twice.', 400 );
			}
			$seen[ $key ] = true;
			$want[]       = $w;
		}
		if ( ! self::take_lock( (string) $request->get_header( 'x_sm_nonce' ) ) ) {
			return self::fail( 'sm_busy', 'Another update is running.', 409 );
		}
		try {
			self::remove_old_stores();
			self::load_updater_code();
			self::time_limit( 600 );
			if ( function_exists( 'ignore_user_abort' ) ) { // As above.
				ignore_user_abort( true );
			}

			// 1. Check every item before anything changes.
			$results   = array();
			$run       = array(
				'plugin'      => array(),
				'theme'       => array(),
				'core'        => array(),
				'translation' => array(),
			);
			$offers    = array();
			$refreshed = array();
			foreach ( $want as $i => $w ) {
				if ( ! self::installed( $w['type'], $w['item'] ) ) {
					$results[ $i ] = self::batch_result(
						$w,
						array(
							'code'    => 'sm_not_installed',
							'message' => 'That item is not installed.',
						)
					);
					continue;
				}
				list( $version, $offer ) = self::offered( $w['type'], $w['item'] );
				if ( ( null === $version || ( 'translation' !== $w['type'] && $version !== $w['expected'] ) ) && ! isset( $refreshed[ $w['type'] ] ) ) {
					self::refresh_offers( $w['type'] );
					$refreshed[ $w['type'] ] = true;
					list( $version, $offer ) = self::offered( $w['type'], $w['item'] );
				}
				$from = self::installed_version( $w['type'], $w['item'] );
				if ( null === $version ) {
					$results[ $i ] = self::batch_result(
						$w,
						array(
							'from_version' => $from,
							'to_version'   => $from,
							'code'         => 'sm_no_update_available',
							'message'      => 'WordPress offers no update for that item.',
						)
					);
					continue;
				}
				if ( 'translation' !== $w['type'] && $version !== $w['expected'] ) {
					$results[ $i ] = self::batch_result(
						$w,
						array(
							'from_version'    => $from,
							'to_version'      => $from,
							'code'            => 'sm_version_mismatch',
							'message'         => 'WordPress now offers ' . $version . ', not ' . $w['expected'] . '.',
							'offered_version' => $version,
						)
					);
					continue;
				}
				$run[ $w['type'] ][ $i ] = $from;
				$offers[ $i ]            = $offer;
			}

			// 2. Upgrade, one bulk upgrade per type.
			$messages = array();
			$updated  = array();
			if ( array() !== $run['plugin'] ) {
				$files  = array();
				$states = array();
				foreach ( array_keys( $run['plugin'] ) as $i ) {
					$files[ $i ]  = $want[ $i ]['item'];
					$states[ $i ] = self::activation_state( $want[ $i ]['item'] );
				}
				$skin     = new Automatic_Upgrader_Skin();
				$upgrader = self::upgrader( 'plugin', $skin );
				// The "update now" path: an active plugin stays on (P39a).
				$out      = method_exists( $upgrader, 'bulk_upgrade' ) ? $upgrader->bulk_upgrade( array_values( $files ) ) : false;
				$group    = self::skin_messages( $skin, self::MAX_BATCH_MSGS );
				$messages = array_merge( $messages, $group );
				foreach ( $files as $i => $file ) {
					$r           = is_array( $out ) ? ( $out[ $file ] ?? false ) : $out;
					$reactivated = self::restore_activation( $file, $states[ $i ] );
					if ( $reactivated instanceof WP_Error ) {
						$messages[]  = $file . ': could not switch the plugin back on: ' . $reactivated->get_error_message();
						$reactivated = false;
					}
					$results[ $i ] = self::group_result( $want[ $i ], $run['plugin'][ $i ], $r, $group, (bool) $reactivated );
					if ( $results[ $i ]['ok'] ) {
						$updated[] = $file;
					}
				}
			}
			if ( array() !== $run['theme'] ) {
				$slugs = array();
				foreach ( array_keys( $run['theme'] ) as $i ) {
					$slugs[ $i ] = $want[ $i ]['item'];
				}
				$skin     = new Automatic_Upgrader_Skin();
				$upgrader = self::upgrader( 'theme', $skin );
				$out      = method_exists( $upgrader, 'bulk_upgrade' ) ? $upgrader->bulk_upgrade( array_values( $slugs ) ) : false;
				$group    = self::skin_messages( $skin, self::MAX_BATCH_MSGS );
				$messages = array_merge( $messages, $group );
				foreach ( $slugs as $i => $slug ) {
					$r             = is_array( $out ) ? ( $out[ $slug ] ?? false ) : $out;
					$results[ $i ] = self::group_result( $want[ $i ], $run['theme'][ $i ], $r, $group, false );
				}
			}
			foreach ( array( 'core', 'translation' ) as $type ) {
				foreach ( $run[ $type ] as $i => $from ) {
					$skin     = new Automatic_Upgrader_Skin();
					$upgrader = self::upgrader( $type, $skin );
					if ( 'core' === $type ) {
						$r = method_exists( $upgrader, 'upgrade' ) ? $upgrader->upgrade( $offers[ $i ] ) : false;
					} else {
						$r = method_exists( $upgrader, 'bulk_upgrade' ) ? $upgrader->bulk_upgrade( $offers[ $i ] ) : false;
					}
					$group         = self::skin_messages( $skin, self::MAX_BATCH_MSGS );
					$messages      = array_merge( $messages, $group );
					$results[ $i ] = self::group_result( $want[ $i ], $from, $r, $group, false );
				}
			}

			// 3. Caches once, WordPress's update lists rebuilt (P36c), then a
			// fresh report.
			$caches = array() !== $updated ? self::clear_caches( $updated ) : array();
			if ( array() !== array_filter( $run ) ) {
				self::rebuild_offers();
			}
			ksort( $results );
			$results = array_values( $results );
			$report  = is_callable( self::$report_factory ) ? call_user_func( self::$report_factory ) : self::build_report();
			$all_ok  = array() === array_filter(
				$results,
				static function ( $r ) {
					return ! $r['ok'];
				}
			);
			return self::respond(
				array(
					'ok'          => $all_ok,
					'items'       => $results,
					'messages'    => array_slice( $messages, 0, self::MAX_BATCH_MSGS ),
					'caches'      => $caches,
					'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
					'report'      => $report,
				)
			);
		} finally {
			self::release_lock();
		}
	}

	/**
	 * The result of one item after its group's upgrade ran.
	 *
	 * @param array{type: string, item: string, expected: string} $w           The item.
	 * @param string                                              $from        Version before.
	 * @param mixed                                               $r           The upgrader's answer for it.
	 * @param string[]                                            $messages    The group's messages.
	 * @param bool                                                $reactivated Whether it was switched back on.
	 * @return array<string, mixed>
	 */
	private static function group_result( $w, $from, $r, $messages, $reactivated ) {
		$now       = self::installed_version( $w['type'], $w['item'] );
		$unchanged = self::unchanged( $w['type'], $w['item'], $from, $now, $w['expected'] );
		if ( $r instanceof WP_Error || false === $r || null === $r || '' !== $unchanged ) {
			$error = $r instanceof WP_Error ? $r->get_error_message() : ( '' !== $unchanged ? $unchanged : 'The upgrader reported failure.' );
			return self::batch_result(
				$w,
				array(
					'from_version'           => $from,
					'to_version'             => $now,
					'reactivated'            => $reactivated,
					'code'                   => 'sm_upgrade_failed',
					'message'                => $error,
					'likely_licence_problem' => self::licence_problem( $messages, $error ),
				)
			);
		}
		return self::batch_result(
			$w,
			array(
				'ok'           => true,
				'from_version' => $from,
				'to_version'   => $now,
				'reactivated'  => $reactivated,
			)
		);
	}

	/**
	 * Clear the caches a plugin update leaves stale (P39b): Elementor's files
	 * and library when Elementor or Elementor Pro was updated, then a persistent
	 * object cache (1.11.0), then WP Rocket, then the Rocket.net CDN last so it
	 * refills from fresh pages. Only tools
	 * that are installed are listed. A failed clear is reported, never
	 * fatal: the update itself worked. /caches (P63) calls it with no items.
	 *
	 * @param string[] $items The plugin files just updated.
	 * @return array<int, array{name: string, status: string, detail: string}>
	 */
	private static function clear_caches( $items ) {
		$tools = is_array( self::$cache_tools ) ? self::$cache_tools : self::cache_tools();
		$steps = array();
		if ( array() !== array_intersect( $items, array( 'elementor/elementor.php', 'elementor-pro/elementor-pro.php' ) ) ) {
			$steps[] = 'elementor_files';
			$steps[] = 'elementor_library';
		}
		// After Elementor has dropped its records and before WP Rocket builds
		// pages from them: a stale copy of the options in a persistent object
		// cache made Elementor believe its CSS files still existed (1.11.0).
		$steps[] = 'object_cache';
		$steps[] = 'wp_rocket';
		$mute    = isset( $tools['rocket_cdn'], $tools['mute_cdn'] ) ? $tools['mute_cdn'] : null;
		$out     = array();
		if ( null !== $mute ) {
			// Elementor and WP Rocket each fire a hook the CDN plugin purges
			// on. Muted, the CDN is purged once, by the last step.
			$mute( true );
		}
		try {
			foreach ( $steps as $name ) {
				if ( isset( $tools[ $name ] ) ) {
					$out[] = self::run_cache_step( $name, $tools[ $name ] );
				}
			}
		} finally {
			if ( null !== $mute ) {
				$mute( false );
			}
		}
		if ( isset( $tools['rocket_cdn'] ) ) {
			$out[] = self::run_cache_step( 'rocket_cdn', $tools['rocket_cdn'] );
		}
		if ( isset( $tools['kinsta'] ) ) {
			// Last, so Kinsta's page cache and CDN are emptied after the page
			// builders and WP Rocket have rebuilt their files (1.6.0).
			$out[] = self::run_cache_step( 'kinsta', $tools['kinsta'] );
		}
		return $out;
	}

	/**
	 * Run one cache clear and describe how it went.
	 *
	 * @param string   $name Step name.
	 * @param callable $tool Answers true or an error message.
	 * @return array{name: string, status: string, detail: string}
	 */
	private static function run_cache_step( $name, $tool ) {
		try {
			$answer = $tool();
		} catch ( Throwable $e ) {
			$answer = $e->getMessage();
		}
		if ( true === $answer ) {
			return array(
				'name'   => $name,
				'status' => 'cleared',
				'detail' => '',
			);
		}
		return array(
			'name'   => $name,
			'status' => 'failed',
			'detail' => is_string( $answer ) && '' !== $answer ? $answer : 'It did not say it worked.',
		);
	}

	/**
	 * The cache tools installed on this site (P39b), null for any that are
	 * not. Elementor has already loaded these classes by the time a REST
	 * request runs, so the old copy in memory does the clearing.
	 *
	 * @return array<string, callable|null>
	 */
	private static function cache_tools() {
		$tools = array(
			'elementor_files'   => null,
			'elementor_library' => null,
			'object_cache'      => null,
			'wp_rocket'         => null,
			'rocket_cdn'        => null,
			'mute_cdn'          => null,
			'kinsta'            => null,
		);
		$files = class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ? \Elementor\Plugin::$instance->files_manager : null;
		if ( null !== $files ) {
			$tools['elementor_files'] = static function () use ( $files ) {
				$files->clear_cache();
				return true;
			};
		}
		if ( class_exists( '\Elementor\Api' ) && method_exists( '\Elementor\Api', 'get_library_data' ) ) {
			// What the Sync Library button does: a forced fetch.
			$tools['elementor_library'] = static function () {
				return array() !== \Elementor\Api::get_library_data( true ) ? true : 'Elementor could not fetch its template library.';
			};
		}
		if ( function_exists( 'rocket_clean_domain' ) ) {
			$tools['wp_rocket'] = static function () {
				rocket_clean_domain();
				if ( function_exists( 'rocket_clean_minify' ) ) {
					rocket_clean_minify();
				}
				return true;
			};
		}
		if ( class_exists( 'CDN_Clear_Cache_Hooks' ) && method_exists( 'CDN_Clear_Cache_Hooks', 'purge_cache' ) ) {
			$tools['rocket_cdn'] = static function () {
				if ( class_exists( 'CDN_Clear_Cache_Request_Guard' ) && CDN_Clear_Cache_Request_Guard::disabled() ) {
					return 'Rocket.net has switched off purges from this site. Delete api_requests_disabled in the CDN plugin folder to allow them again.';
				}
				$answer = CDN_Clear_Cache_Hooks::purge_cache();
				if ( is_object( $answer ) && ! empty( $answer->success ) ) {
					return true;
				}
				return is_object( $answer ) && ! empty( $answer->messages ) && is_array( $answer->messages )
					? 'Rocket.net said: ' . implode( ', ', array_map( 'strval', $answer->messages ) )
					: 'Rocket.net did not confirm the purge.';
			};
			$tools['mute_cdn']   = static function ( $mute ) {
				static $removed = array();
				if ( ! $mute ) {
					foreach ( $removed as $hook ) {
						add_action( $hook[0], $hook[1], PHP_INT_MAX );
					}
					$removed = array();
					return;
				}
				$cdn = CDN_Clear_Cache_Hooks::get_instance();
				foreach ( array(
					array( 'elementor/core/files/clear_cache', array( $cdn, 'purge_cache' ) ),
					array( 'after_rocket_clean_domain', array( $cdn, 'purge_wp_rocket_cache_clear' ) ),
					array( 'after_rocket_clean_post', array( $cdn, 'purge_cache_queue' ) ),
					array( 'set_transient_rocket_preload_complete', array( $cdn, 'purge_cache' ) ),
				) as $hook ) {
					if ( remove_action( $hook[0], $hook[1], PHP_INT_MAX ) ) {
						$removed[] = $hook;
					}
				}
			};
		}
		$kinsta = self::kinsta_purge();
		if ( null === $kinsta && function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			// A persistent object cache, such as Object Cache Pro's Redis on
			// Rocket.net. On Kinsta its own step below clears the object cache.
			$tools['object_cache'] = array( __CLASS__, 'flush_object_cache' );
		}
		if ( null !== $kinsta ) {
			// Kinsta's MU plugin: its object cache, then its page cache, then
			// its CDN, each checked the way `wp kinsta cache purge` checks them.
			// Kinsta itself purges nothing on a plugin update.
			$tools['kinsta'] = static function () use ( $kinsta ) {
				$failed = array();
				if ( method_exists( $kinsta, 'purge_complete_object_cache' ) && true !== $kinsta->purge_complete_object_cache() ) {
					$failed[] = 'object cache';
				}
				foreach ( array(
					'page cache' => 'purge_complete_site_cache',
					'CDN'        => 'purge_complete_cdn_cache',
				) as $label => $method ) {
					if ( ! method_exists( $kinsta, $method ) ) {
						continue;
					}
					$answer = $kinsta->$method();
					if ( is_wp_error( $answer ) || 200 !== (int) wp_remote_retrieve_response_code( $answer ) ) {
						$failed[] = $label;
					}
				}
				return array() === $failed ? true : 'Kinsta did not clear its ' . implode( ', ', $failed ) . '.';
			};
		}
		return $tools;
	}

	/**
	 * Flush the persistent object cache (P39b, 1.11.0). The update lock and
	 * this request's used nonce are transients, which live in that cache, so
	 * both are put back: the lock still holds for the steps that follow, and
	 * the request still cannot be replayed (P18, P38).
	 *
	 * @return true|string True, or why it failed.
	 */
	public static function flush_object_cache() {
		$lock    = get_transient( self::LOCK_TRANSIENT );
		$flushed = wp_cache_flush();
		if ( is_string( $lock ) && '' !== $lock ) {
			set_transient( self::LOCK_TRANSIENT, $lock, self::LOCK_TTL );
			set_transient( self::NONCE_PREFIX . $lock, 1, self::NONCE_TTL );
		}
		return false !== $flushed ? true : 'The object cache did not confirm the flush.';
	}

	/**
	 * Kinsta's cache purger, from its MU plugin, or null off Kinsta. It
	 * exists from the MU plugin's init, which has run before any REST
	 * request.
	 *
	 * @return object|null
	 */
	private static function kinsta_purge() {
		global $kinsta_cache;
		if ( ! is_object( $kinsta_cache ) || ! isset( $kinsta_cache->kinsta_cache_purge ) || ! is_object( $kinsta_cache->kinsta_cache_purge ) ) {
			return null;
		}
		return $kinsta_cache->kinsta_cache_purge;
	}

	/**
	 * Remove the rollback stores agents before 1.0.7 kept: zipped copies of
	 * plugins and themes under uploads, where some web servers would serve
	 * them. Runs inside an update, so only after a person's click (A7).
	 *
	 * @return void
	 */
	private static function remove_old_stores() {
		$dirs = self::$old_store_dirs;
		if ( null === $dirs ) {
			// false: do not create this month's uploads folder as a side effect.
			$uploads = wp_upload_dir( null, false );
			$base    = empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ? (string) $uploads['basedir'] : WP_CONTENT_DIR . '/uploads';
			$dirs    = array( $base . '/foundry-site-manager', WP_CONTENT_DIR . '/sitemanager-rollback' );
		}
		foreach ( $dirs as $dir ) {
			self::remove_tree( $dir );
		}
	}

	/**
	 * Delete a file or directory tree.
	 *
	 * @param string $path Path.
	 * @return void
	 */
	private static function remove_tree( $path ) {
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			foreach ( (array) scandir( $path ) as $entry ) {
				if ( '.' !== $entry && '..' !== $entry ) {
					self::remove_tree( $path . '/' . $entry );
				}
			}
			rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- removing the agent's own old store.
		} elseif ( file_exists( $path ) || is_link( $path ) ) {
			unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- removing the agent's own old store.
		}
	}

	/**
	 * Shutdown hook: remember a fatal error so the report can show it (P28).
	 *
	 * @return void
	 */
	public static function capture_fatal() {
		$err = error_get_last();
		if ( null === $err || ! in_array( $err['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
			return;
		}
		update_option(
			self::LAST_FATAL_OPT,
			array(
				'at'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'message' => self::redact( (string) $err['message'] ),
				'file'    => (string) $err['file'],
				'line'    => (int) $err['line'],
			),
			false
		);
	}
}
