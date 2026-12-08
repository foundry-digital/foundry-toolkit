<?php
/**
 * The administrator-level accounts, for Site Manager: who they are, and
 * removing the ones that never set up an authenticator app (P69, P70, S15
 * and ADR 0046 in the Site Manager repository, ticket 119).
 *
 * @package FoundryToolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Two signed routes the agent registers. The rules are decided here, on the
 * site, at the moment of the request, so a bug in Site Manager cannot remove
 * the wrong kind of account: only administrator-level accounts with no
 * authenticator app, only on a single site that requires 2FA, and only when
 * an administrator who has one inherits their content. It creates no account
 * and changes no role, password, email or 2FA setting.
 *
 * Who is administrator-level is Foundry_Toolkit_Privilege's answer, and who
 * has an authenticator app is Foundry_Toolkit_Two_Factor's: neither is
 * decided again here. FOUNDRY_ALLOW_ADMIN_CHANGES is not read: that lock
 * covers logged-in users, and a signed request has none (ADR 0036).
 */
final class Foundry_Toolkit_Administrators {

	/** The most accounts the list names (P69). */
	public const MAX_LISTED = 500;

	/** The most accounts one request removes (P70). */
	public const MAX_REMOVED = 50;

	/**
	 * GET /administrators (P69): every administrator-level account by name,
	 * with whether it has an authenticator app. The one answer that names a
	 * person; Site Manager draws it and keeps none of it (S6, S15). It
	 * changes nothing.
	 *
	 * @return WP_REST_Response
	 */
	public static function list_route() {
		$users = array();
		foreach ( array_slice( Foundry_Toolkit_Privilege::privileged_user_ids(), 0, self::MAX_LISTED ) as $id ) {
			$user = get_userdata( $id );
			if ( $user instanceof WP_User ) {
				$users[ $id ] = $user;
			}
		}
		$posts          = self::post_counts( array_keys( $users ) );
		$administrators = array();
		foreach ( $users as $id => $user ) {
			$administrators[] = array(
				'id'           => $id,
				'login'        => (string) $user->user_login,
				'display_name' => (string) $user->display_name,
				'email'        => (string) $user->user_email,
				'registered'   => self::registered( (string) $user->user_registered ),
				'posts'        => isset( $posts[ $id ] ) ? $posts[ $id ] : 0,
				'two_factor'   => self::has_authenticator( $user ),
			);
		}
		return SiteManager_Agent::respond(
			array(
				'ok'                  => true,
				'two_factor_required' => self::two_factor_required(),
				'multisite'           => is_multisite(),
				'administrators'      => $administrators,
			),
			'no-store',
			true
		);
	}

	/**
	 * POST /administrators/remove (P70): delete the accounts in remove and
	 * hand their content to reassign_to. Every rule is checked first, in
	 * the order P70 gives, and any one failing removes nobody. An error
	 * names nobody: no login, name or email, and only status in its data.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function remove_route( $request ) {
		$started = microtime( true );
		$body    = self::body( (string) $request->get_body() );
		if ( null === $body ) {
			return self::fail( 'sm_bad_request', 'The body must be a JSON object with exactly remove, a list of 1 to 50 distinct user IDs, and reassign_to, a user ID.', 400 );
		}
		if ( is_multisite() ) {
			return self::fail( 'sm_unsupported', 'Accounts cannot be removed this way on a multisite network. Nobody was removed.', 409 );
		}
		if ( ! self::two_factor_required() ) {
			return self::fail( 'sm_two_factor_not_required', 'This site does not require two-factor authentication, so no account can be removed for lacking it. Nobody was removed.', 409 );
		}
		$privileged = Foundry_Toolkit_Privilege::privileged_user_ids();
		foreach ( $body['remove'] as $id ) {
			$user = self::administrator( $id, $privileged );
			if ( null === $user || self::has_authenticator( $user ) ) {
				return self::fail( 'sm_not_removable', 'An account to remove is not an administrator-level account, or has an authenticator app. Nobody was removed.', 409 );
			}
		}
		$inheritor = in_array( $body['reassign_to'], $body['remove'], true ) ? null : self::administrator( $body['reassign_to'], $privileged );
		if ( null === $inheritor || ! self::has_authenticator( $inheritor ) ) {
			return self::fail( 'sm_bad_inheritor', 'The account to inherit the content must be an administrator-level account with an authenticator app that is not being removed. Nobody was removed.', 409 );
		}
		if ( ! SiteManager_Agent::take_lock( (string) $request->get_header( 'x_sm_nonce' ) ) ) {
			return self::fail( 'sm_busy', 'An update is running; remove the accounts when it has finished. Nobody was removed.', 409 );
		}
		$results = array();
		$ok      = true;
		try {
			SiteManager_Agent::time_limit( 120 );
			if ( ! function_exists( 'wp_delete_user' ) ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
			}
			foreach ( $body['remove'] as $id ) {
				try {
					$removed = true === wp_delete_user( $id, $body['reassign_to'] );
				} catch ( Throwable $e ) {
					// A plugin's delete_user hook threw: this one failed, the rest are still attempted.
					$removed = false;
				}
				$ok        = $ok && $removed;
				$results[] = array(
					'id'     => $id,
					'status' => $removed ? 'removed' : 'failed',
				);
			}
		} finally {
			SiteManager_Agent::release_lock();
		}
		return SiteManager_Agent::respond(
			array(
				'ok'          => $ok,
				'results'     => $results,
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
			)
		);
	}

	/**
	 * Whether the site requires 2FA: the report's users.two_factor_required
	 * (P26), which is the Toolkit asking for it and the Two Factor plugin
	 * being active. False where an old must-use hardening file has kept the
	 * 2FA class from loading.
	 *
	 * @return bool
	 */
	private static function two_factor_required() {
		return class_exists( 'Foundry_Toolkit_Two_Factor', false ) && Foundry_Toolkit_Two_Factor::report_fields()['two_factor_required'];
	}

	/**
	 * Whether an account has an authenticator app, by the 2FA wizard's own test.
	 *
	 * @param WP_User $user The account.
	 * @return bool
	 */
	private static function has_authenticator( $user ) {
		return class_exists( 'Foundry_Toolkit_Two_Factor', false ) && Foundry_Toolkit_Two_Factor::has_authenticator( $user );
	}

	/**
	 * The account, when it exists and is administrator-level.
	 *
	 * @param int   $id         The user ID.
	 * @param int[] $privileged Foundry_Toolkit_Privilege::privileged_user_ids().
	 * @return WP_User|null
	 */
	private static function administrator( $id, $privileged ) {
		if ( ! in_array( $id, $privileged, true ) ) {
			return null;
		}
		$user = get_userdata( $id );
		return $user instanceof WP_User ? $user : null;
	}

	/**
	 * The body, when it is a JSON object with exactly remove (1 to 50
	 * distinct positive integers) and reassign_to (a positive integer), or
	 * null. Decoded without the assoc flag, so a list and an object stay
	 * apart; a number in quotes or with a fraction is not an integer.
	 *
	 * @param string $raw The raw body.
	 * @return array{remove: int[], reassign_to: int}|null
	 */
	private static function body( $raw ) {
		$decoded = json_decode( $raw );
		if ( ! $decoded instanceof stdClass ) {
			return null;
		}
		$members = get_object_vars( $decoded );
		if ( 2 !== count( $members ) || ! isset( $members['remove'], $members['reassign_to'] ) ) {
			return null;
		}
		$remove      = $members['remove'];
		$reassign_to = $members['reassign_to'];
		if ( ! is_array( $remove ) || array() === $remove || count( $remove ) > self::MAX_REMOVED || ! is_int( $reassign_to ) || $reassign_to <= 0 ) {
			return null;
		}
		$ids = array();
		foreach ( $remove as $id ) {
			if ( ! is_int( $id ) || $id <= 0 || in_array( $id, $ids, true ) ) {
				return null;
			}
			$ids[] = $id;
		}
		return array(
			'remove'      => $ids,
			'reassign_to' => $reassign_to,
		);
	}

	/**
	 * How many rows of the posts table each account authors, of any post
	 * type and status except revisions and auto-drafts: what would pass to
	 * the inheritor. One grouped count for all of them.
	 *
	 * @param int[] $ids User IDs.
	 * @return array<int, int> Count by user ID; an account with none is absent.
	 */
	private static function post_counts( $ids ) {
		global $wpdb;
		$counts = array();
		if ( array() === $ids || ! $wpdb instanceof wpdb ) {
			return $counts;
		}
		$ids  = array_values( array_map( 'intval', $ids ) );
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$args = array_merge( array( $wpdb->posts ), $ids, array( 'revision', 'auto-draft' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %d for each ID, built above; nothing is cached because nothing from this route is kept.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT post_author, COUNT(*) AS n FROM %i WHERE post_author IN (' . $in . ') AND post_type <> %s AND post_status <> %s GROUP BY post_author', $args ) );
		foreach ( (array) $rows as $row ) {
			if ( is_object( $row ) && isset( $row->post_author, $row->n ) && is_numeric( $row->post_author ) && is_numeric( $row->n ) ) {
				$counts[ (int) $row->post_author ] = (int) $row->n;
			}
		}
		return $counts;
	}

	/**
	 * An account's creation time, which WordPress stores in UTC, as
	 * YYYY-MM-DDTHH:MM:SSZ. Empty when WordPress holds none.
	 *
	 * @param string $stored The user_registered column.
	 * @return string
	 */
	private static function registered( $stored ) {
		if ( '' === $stored || 0 === strpos( $stored, '0000-00-00' ) ) {
			return '';
		}
		$time = strtotime( $stored . ' UTC' );
		return false === $time ? '' : gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}

	/**
	 * An error in the P47 envelope, with only status in its data.
	 *
	 * @param string $code    Stable code (P48).
	 * @param string $message A message that names nobody.
	 * @param int    $status  HTTP status.
	 * @return WP_Error
	 */
	private static function fail( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
