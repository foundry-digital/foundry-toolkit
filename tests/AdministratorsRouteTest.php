<?php
/**
 * GET /administrators and POST /administrators/remove (P69, P70, S15, ADR
 * 0046 in the Site Manager repository, ticket 119): the site's
 * administrator-level accounts by name, and removing the ones that never set
 * up an authenticator app.
 *
 * @package FoundryToolkit
 */

declare(strict_types=1);

use Brain\Monkey\Functions;

require_once __DIR__ . '/UpdateSupport.php';

/**
 * In separate processes, as TwoFactorTest is: the Two Factor plugin's
 * stand-ins, once loaded, would be active for every later test.
 *
 * @covers Foundry_Toolkit_Administrators
 * @covers SiteManager_Agent
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class AdministratorsRouteTest extends UpdateSupport {

	private const LIST_ROUTE   = '/sitemanager/v1/administrators';
	private const REMOVE_ROUTE = '/sitemanager/v1/administrators/remove';

	/** @var array<int, WP_User> */
	private $users = array();

	/** @var array<int, array{0: int, 1: mixed}> Calls to wp_delete_user. */
	private $deleted = array();

	/** @var int[] IDs wp_delete_user answers false for. */
	private $undeletable = array();

	/** @var bool */
	private $multisite = false;

	protected function setUp(): void {
		parent::setUp();
		require_once __DIR__ . '/TwoFactorFakes.php';
		$this->users = array();
		$this->user( 1, 'zz-jo-login', 'administrator', '2019-03-04 05:06:07' );
		$this->user( 2, 'zz-sam-login', 'administrator', '2021-11-30 23:59:59' );
		$this->user( 3, 'zz-ed-login', 'editor', '2022-01-01 00:00:00' );
		$this->user( 4, 'zz-shona-login', 'shop_manager', '2022-01-01 00:00:00' );
		$this->user( 5, 'zz-kim-login', 'administrator', '0000-00-00 00:00:00' );
		$this->user( 6, 'zz-bo-login', 'site_boss', '2024-02-29 12:00:00' );
		$this->user( 7, 'zz-lee-login', 'administrator', '2025-06-30 14:00:00' );
		// Sam and Lee have an authenticator app; Kim has email codes only;
		// Ed the editor has an app too, and is still not administrator-level.
		Two_Factor_Core::$enabled = array(
			2 => array( 'Two_Factor_Totp', 'Two_Factor_Backup_Codes' ),
			3 => array( 'Two_Factor_Totp' ),
			5 => array( 'Two_Factor_Email' ),
			7 => array( 'Two_Factor_Totp' ),
		);
		Two_Factor_Totp::$keys    = array(
			2 => Two_Factor_Totp::KEY,
			3 => Two_Factor_Totp::KEY,
			7 => Two_Factor_Totp::KEY,
		);
		Foundry_Toolkit_Two_Factor::boot();

		$caps = sm_test_role_caps();
		Functions\when( 'get_users' )->alias(
			function ( array $args ) use ( $caps ): array {
				$ids = array();
				foreach ( $this->users as $user ) {
					foreach ( $user->roles as $role ) {
						if ( array() !== array_intersect( (array) $args['capability__in'], array_keys( array_filter( $caps[ $role ] ) ) ) ) {
							$ids[] = (string) $user->ID;
						}
					}
				}
				return $ids;
			}
		);
		Functions\when( 'user_can' )->alias(
			static function ( $user, string $cap ) use ( $caps ): bool {
				foreach ( (array) $user->roles as $role ) {
					if ( ! empty( $caps[ $role ][ $cap ] ) ) {
						return true;
					}
				}
				return false;
			}
		);
		Functions\when( 'get_userdata' )->alias( fn( $id ) => $this->users[ (int) $id ] ?? false );
		$this->multisite = false;
		Functions\when( 'is_multisite' )->alias( fn() => $this->multisite );
		$this->deleted     = array();
		$this->undeletable = array();
		Functions\when( 'wp_delete_user' )->alias(
			function ( $id, $reassign = null ): bool {
				$this->deleted[] = array( $id, $reassign );
				if ( in_array( $id, $this->undeletable, true ) ) {
					return false;
				}
				unset( $this->users[ (int) $id ] );
				return true;
			}
		);
		$GLOBALS['wpdb'] = new wpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the test double.
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		Foundry_Toolkit_Two_Factor::$booted = false;
		parent::tearDown();
	}

	private function user( int $id, string $login, string $role, string $registered ): void {
		$user                  = new WP_User( $id, $login, $login . '@mail.example.test', array( $role ) );
		$user->display_name    = 'Zz ' . $login . ' Name';
		$user->user_registered = $registered;
		$this->users[ $id ]    = $user;
	}

	/**
	 * A request signed with the fixture key, as Site Manager signs one.
	 *
	 * @param string $method GET or POST.
	 * @param string $route  The full route.
	 * @param string $body   The raw body.
	 * @param string $nonce  The nonce, empty for a GET.
	 */
	private function signed( string $method, string $route, string $body = '', string $nonce = '' ): WP_REST_Request {
		SiteManager_Agent::$clock = static fn(): int => 1790000000;
		$pair                     = sodium_crypto_sign_seed_keypair( (string) hex2bin( SM_VECTORS['keys']['seed_hex'] ) );
		$canonical                = implode( "\n", array( $method, $route, '1790000000', $nonce, 'https://example.test', hash( 'sha256', $body ) ) );
		$headers                  = array(
			'X-SM-Timestamp' => '1790000000',
			'X-SM-Signature' => base64_encode( sodium_crypto_sign_detached( $canonical, sodium_crypto_sign_secretkey( $pair ) ) ),
		);
		if ( '' !== $nonce ) {
			$headers['X-SM-Nonce'] = $nonce;
		}
		return new WP_REST_Request( $method, $route, $headers, $body );
	}

	/**
	 * @param mixed $result What the permission callback answered.
	 */
	private function assert_no_route( $result ): void {
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_no_route', $result->get_error_code() );
		$this->assertSame( 'No route was found matching the URL and request method.', $result->get_error_message() );
		$this->assertSame( array( 'status' => 404 ), $result->get_error_data() );
	}

	/** @return array<string, mixed> */
	private function listing(): array {
		$res = Foundry_Toolkit_Administrators::list_route();
		$this->assertInstanceOf( WP_REST_Response::class, $res );
		return $res->get_data();
	}

	/**
	 * @param mixed $body Body, encoded as JSON unless a string.
	 * @return WP_REST_Response|WP_Error
	 */
	private function remove( $body ) {
		return Foundry_Toolkit_Administrators::remove_route( $this->post( 'administrators/remove', $body ) );
	}

	/**
	 * A refusal in the P47 envelope, with nobody removed.
	 *
	 * @param string $code   The error code.
	 * @param int    $status The HTTP status.
	 * @param mixed  $res    The route's answer.
	 */
	private function assert_refused( string $code, int $status, $res ): void {
		$this->assertSame( $code, $this->code( $res ) );
		$this->assertSame( array( 'status' => $status ), $res->get_error_data(), 'data carries only status' );
		$this->assertSame( array(), $this->deleted, 'wp_delete_user was never called' );
		$this->assertCount( 7, $this->users );
	}

	/** P32, S2: both routes exist on every site with the Toolkit, like /update. */
	public function test_routes_need_no_opt_in(): void {
		$this->assertFalse( defined( 'SM_ALLOW_UPDATES' ) );
		$routes = array();
		Functions\when( 'register_rest_route' )->alias(
			function ( string $ns, string $route, array $args ) use ( &$routes ): bool {
				$routes[ $route ] = $args;
				return true;
			}
		);
		SiteManager_Agent::register_routes();
		$this->assertSame( 'GET', $routes['/administrators']['methods'] ?? '' );
		$this->assertSame( 'POST', $routes['/administrators/remove']['methods'] ?? '' );
		foreach ( array( '/administrators', '/administrators/remove' ) as $route ) {
			$this->assertSame( array( 'SiteManager_Agent', 'permission' ), $routes[ $route ]['permission_callback'], 'verified as /update is' );
			$this->assertIsCallable( $routes[ $route ]['callback'] );
		}
	}

	/** P69: every administrator-level account, by capability, with exactly these members. */
	public function test_lists_every_administrator_level_account(): void {
		$GLOBALS['wpdb']->results['GROUP BY post_author'] = array(
			(object) array(
				'post_author' => '2',
				'n'           => '14',
			),
			(object) array(
				'post_author' => '5',
				'n'           => '3',
			),
		);
		$res = Foundry_Toolkit_Administrators::list_route();
		$this->assertSame( 'no-store', $res->headers['Cache-Control'] ?? '' );
		$data = $res->get_data();
		$this->assertSame( array( 'ok', 'two_factor_required', 'multisite', 'administrators' ), array_keys( $data ) );
		$this->assertTrue( $data['ok'] );
		$this->assertTrue( $data['two_factor_required'] );
		$this->assertFalse( $data['multisite'] );
		$this->assertSame( array( 1, 2, 5, 6, 7 ), array_column( $data['administrators'], 'id' ), 'the editor (3) and the shop manager (4) are not listed' );
		$this->assertSame(
			array(
				'id'           => 2,
				'login'        => 'zz-sam-login',
				'display_name' => 'Zz zz-sam-login Name',
				'email'        => 'zz-sam-login@mail.example.test',
				'registered'   => '2021-11-30T23:59:59Z',
				'posts'        => 14,
				'two_factor'   => true,
			),
			$data['administrators'][1]
		);
		$this->assertSame( array( 0, 14, 3, 0, 0 ), array_column( $data['administrators'], 'posts' ) );
		$this->assertSame( '', $data['administrators'][2]['registered'], 'no date held' );
		// One grouped count for all of them, not one query each.
		$this->assertCount( 1, $GLOBALS['wpdb']->queries );
		$query = $GLOBALS['wpdb']->queries[0];
		$this->assertStringContainsString( 'post_author IN (1,2,5,6,7)', $query );
		$this->assertStringContainsString( "post_type <> 'revision'", $query );
		$this->assertStringContainsString( "post_status <> 'auto-draft'", $query );
	}

	/** P69: two_factor is the wizard's test, so email codes alone are false. */
	public function test_two_factor_is_true_only_with_an_authenticator_app(): void {
		$by_id = array_column( $this->listing()['administrators'], 'two_factor', 'id' );
		$this->assertSame(
			array(
				1 => false, // None.
				2 => true,  // TOTP and backup codes.
				5 => false, // Email codes only.
				6 => false,
				7 => true,
			),
			$by_id
		);
		// The same answer the wizard gives when it decides whom to hold.
		foreach ( $by_id as $id => $has ) {
			$this->assertSame( ! $has, Foundry_Toolkit_Two_Factor::is_held( $this->users[ $id ] ) );
		}
	}

	/** P69: the list says when the site does not require 2FA, and then nobody counts as enrolled or not. */
	public function test_list_says_when_two_factor_is_not_required(): void {
		Foundry_Toolkit_Two_Factor::$booted = false;
		$this->assertFalse( $this->listing()['two_factor_required'] );
		$this->multisite = true;
		Functions\when( 'get_super_admins' )->justReturn( array() );
		$this->assertTrue( $this->listing()['multisite'] );
	}

	/** P22: a bad signature gets the body WordPress gives for no route; a good one is let in. */
	public function test_list_with_a_bad_signature_gets_no_route(): void {
		$good = $this->signed( 'GET', self::LIST_ROUTE );
		$this->assertTrue( SiteManager_Agent::permission( $good ) );
		$bad = new WP_REST_Request(
			'GET',
			self::LIST_ROUTE,
			array(
				'X-SM-Timestamp' => '1790000000',
				'X-SM-Signature' => base64_encode( str_repeat( 'x', 64 ) ),
			),
			''
		);
		$this->assert_no_route( SiteManager_Agent::permission( $bad ) );
		// Signed for another route: the signature covers the route.
		$other = $this->signed( 'GET', '/sitemanager/v1/report' );
		$moved = new WP_REST_Request(
			'GET',
			self::LIST_ROUTE,
			array(
				'X-SM-Timestamp' => '1790000000',
				'X-SM-Signature' => (string) $other->get_header( 'x_sm_signature' ),
			),
			''
		);
		$this->assert_no_route( SiteManager_Agent::permission( $moved ) );
	}

	/**
	 * P70 step 1: the body is exactly remove and reassign_to, of those shapes.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function bad_bodies(): array {
		return array(
			'empty'                 => array( '' ),
			'not json'              => array( 'remove' ),
			'list'                  => array( '[1,2]' ),
			'empty object'          => array( '{}' ),
			'no reassign_to'        => array( '{"remove":[1]}' ),
			'no remove'             => array( '{"reassign_to":2}' ),
			'extra member'          => array( '{"remove":[1],"reassign_to":2,"force":true}' ),
			'empty remove'          => array( '{"remove":[],"reassign_to":2}' ),
			'remove not a list'     => array( '{"remove":1,"reassign_to":2}' ),
			'remove an object'      => array( '{"remove":{"0":1},"reassign_to":2}' ),
			'duplicate IDs'         => array( '{"remove":[1,5,1],"reassign_to":2}' ),
			'zero'                  => array( '{"remove":[0],"reassign_to":2}' ),
			'negative'              => array( '{"remove":[-1],"reassign_to":2}' ),
			'string ID'             => array( '{"remove":["1"],"reassign_to":2}' ),
			'float ID'              => array( '{"remove":[1.5],"reassign_to":2}' ),
			'null ID'               => array( '{"remove":[null],"reassign_to":2}' ),
			'more than 50'          => array( '{"remove":[' . implode( ',', range( 100, 150 ) ) . '],"reassign_to":2}' ),
			'reassign_to zero'      => array( '{"remove":[1],"reassign_to":0}' ),
			'reassign_to negative'  => array( '{"remove":[1],"reassign_to":-2}' ),
			'reassign_to a string'  => array( '{"remove":[1],"reassign_to":"2"}' ),
			'reassign_to a list'    => array( '{"remove":[1],"reassign_to":[2]}' ),
			'reassign_to null'      => array( '{"remove":[1],"reassign_to":null}' ),
			'reassign_to a boolean' => array( '{"remove":[1],"reassign_to":true}' ),
		);
	}

	/**
	 * P70 row 1.
	 *
	 * @dataProvider bad_bodies
	 */
	public function test_row_1_a_bad_body_is_sm_bad_request( string $body ): void {
		// Checked first: even on a multisite that does not require 2FA.
		$this->multisite                    = true;
		Foundry_Toolkit_Two_Factor::$booted = false;
		$this->assert_refused( 'sm_bad_request', 400, $this->remove( $body ) );
	}

	/** P70 row 2, before row 3: a network is refused whatever it requires. */
	public function test_row_2_a_multisite_is_sm_unsupported(): void {
		$this->multisite                    = true;
		Foundry_Toolkit_Two_Factor::$booted = false;
		$this->assert_refused(
			'sm_unsupported',
			409,
			$this->remove(
				array(
					'remove'      => array( 1 ),
					'reassign_to' => 2,
				)
			)
		);
	}

	/** P70 row 3, before row 4: without the requirement every administrator would look removable. */
	public function test_row_3_a_site_that_does_not_require_two_factor_is_refused(): void {
		Foundry_Toolkit_Two_Factor::$booted = false;
		$this->assert_refused(
			'sm_two_factor_not_required',
			409,
			$this->remove(
				array(
					'remove'      => array( 3 ),
					'reassign_to' => 2,
				)
			)
		);
	}

	/** P70 row 4, before row 5: one ID that may not go refuses them all. */
	public function test_row_4_an_account_that_may_not_be_removed_is_sm_not_removable(): void {
		$cases = array(
			'an editor'                 => array( 1, 3 ),
			'a shop manager'            => array( 4 ),
			'no such account'           => array( 1, 999 ),
			'has an authenticator app'  => array( 7 ),
			'removable ones beside one' => array( 1, 5, 6, 2 ),
		);
		foreach ( $cases as $name => $ids ) {
			$res = $this->remove(
				array(
					'remove'      => $ids,
					'reassign_to' => 1, // A bad inheritor too: row 4 answers first.
				)
			);
			$this->assert_refused( 'sm_not_removable', 409, $res );
			$this->assertArrayNotHasKey( 'sm_update_lock', $this->transients, $name );
		}
	}

	/** P70 row 5, before row 6: the inheritor is an administrator with an app, and stays. */
	public function test_row_5_a_bad_inheritor_is_sm_bad_inheritor(): void {
		$this->transients['sm_update_lock'] = 'other';
		$cases                              = array(
			'is being removed'            => array( array( 1, 5 ), 5 ),
			'no such account'             => array( array( 1 ), 999 ),
			'an editor with an app'       => array( array( 1 ), 3 ),
			'a shop manager'              => array( array( 1 ), 4 ),
			'an administrator, no app'    => array( array( 1 ), 6 ),
			'an administrator, email 2FA' => array( array( 1 ), 5 ),
		);
		foreach ( $cases as $name => $case ) {
			$res = $this->remove(
				array(
					'remove'      => $case[0],
					'reassign_to' => $case[1],
				)
			);
			$this->assert_refused( 'sm_bad_inheritor', 409, $res );
			$this->assertSame( 'other', $this->transients['sm_update_lock'], $name );
		}
	}

	/** P70 row 6, P38: an update holds the lock, keeps it, and nobody is removed. */
	public function test_row_6_a_held_lock_is_sm_busy(): void {
		$this->transients['sm_update_lock'] = 'other';
		$res                                = $this->remove(
			array(
				'remove'      => array( 1, 5 ),
				'reassign_to' => 2,
			)
		);
		$this->assert_refused( 'sm_busy', 409, $res );
		$this->assertSame( 'other', $this->transients['sm_update_lock'], 'the update keeps its lock' );
	}

	/** P70: each account goes with wp_delete_user, its content to the inheritor, under the lock. */
	public function test_removes_the_accounts_and_hands_their_content_to_the_inheritor(): void {
		// No wp-config line: the lock of ADR 0036 covers logged-in users only.
		$this->assertFalse( defined( 'FOUNDRY_ALLOW_ADMIN_CHANGES' ) );
		$locked = array();
		Functions\when( 'wp_delete_user' )->alias(
			function ( $id, $reassign = null ) use ( &$locked ): bool {
				$this->deleted[] = array( $id, $reassign );
				$locked[]        = $this->transients['sm_update_lock'] ?? null;
				return true;
			}
		);
		$res = $this->remove(
			array(
				'remove'      => array( 5, 1 ),
				'reassign_to' => 7,
			)
		);
		$this->assertInstanceOf( WP_REST_Response::class, $res, $this->code( $res ) );
		$this->assertSame( array( array( 5, 7 ), array( 1, 7 ) ), $this->deleted, 'in the order given, each to the inheritor' );
		$this->assertSame( array( str_repeat( 'a', 32 ), str_repeat( 'a', 32 ) ), $locked, 'held under the lock, by this request' );
		$this->assertArrayNotHasKey( 'sm_update_lock', $this->transients, 'and let go afterwards' );
		$data = $res->get_data();
		$this->assertSame( array( 'ok', 'results', 'duration_ms' ), array_keys( $data ) );
		$this->assertTrue( $data['ok'] );
		$this->assertIsInt( $data['duration_ms'] );
		$this->assertSame(
			array(
				array(
					'id'     => 5,
					'status' => 'removed',
				),
				array(
					'id'     => 1,
					'status' => 'removed',
				),
			),
			$data['results']
		);
		$this->assertSame( 'no-store', $res->headers['Cache-Control'] ?? '' );
	}

	/** S15: an enrolled account anywhere in remove refuses the whole request. */
	public function test_an_account_with_two_factor_is_never_removed(): void {
		foreach ( array( array( 2 ), array( 2, 1 ), array( 1, 5, 6, 2 ), array( 1, 7, 5 ) ) as $ids ) {
			foreach ( array( 2, 7, 1 ) as $inheritor ) {
				$res = $this->remove(
					array(
						'remove'      => $ids,
						'reassign_to' => $inheritor,
					)
				);
				$this->assert_refused( 'sm_not_removable', 409, $res );
			}
		}
	}

	/** S15: with one enrolled administrator, nothing removes them: they cannot inherit from themselves. */
	public function test_the_only_administrator_with_two_factor_cannot_be_removed(): void {
		unset( $this->users[7], $this->users[3] );
		foreach ( array( 2, 1, 5, 6 ) as $inheritor ) {
			$res = $this->remove(
				array(
					'remove'      => array( 2 ),
					'reassign_to' => $inheritor,
				)
			);
			$this->assertSame( 'sm_not_removable', $this->code( $res ) );
		}
		// And with nobody enrolled there is no inheritor, so nobody goes.
		Two_Factor_Core::$enabled = array();
		$res                      = $this->remove(
			array(
				'remove'      => array( 1 ),
				'reassign_to' => 2,
			)
		);
		$this->assertSame( 'sm_bad_inheritor', $this->code( $res ) );
		$this->assertSame( array(), $this->deleted );
	}

	/** P23, S5: the nonce is single use, so a captured removal cannot be sent again. */
	public function test_a_replayed_nonce_is_refused(): void {
		$body  = '{"remove":[1],"reassign_to":2}';
		$nonce = str_repeat( 'b', 32 );
		$first = $this->signed( 'POST', self::REMOVE_ROUTE, $body, $nonce );
		$this->assertTrue( SiteManager_Agent::permission( $first ) );
		$this->assert_no_route( SiteManager_Agent::permission( $this->signed( 'POST', self::REMOVE_ROUTE, $body, $nonce ) ) );
		// Unsigned, or with no nonce, it never reaches the route either.
		$this->assert_no_route( SiteManager_Agent::permission( $this->post( 'administrators/remove', $body ) ) );
		$this->assert_no_route( SiteManager_Agent::permission( $this->signed( 'POST', self::REMOVE_ROUTE, $body ) ) );
	}

	/** P70, S6: an error names nobody, in its message or its data. */
	public function test_no_error_names_anybody(): void {
		$bodies                             = array(
			'{"remove":["zz-jo-login"],"reassign_to":2}',
			array(
				'remove'      => array( 1, 3 ),
				'reassign_to' => 2,
			),
			array(
				'remove'      => array( 2 ),
				'reassign_to' => 7,
			),
			array(
				'remove'      => array( 1 ),
				'reassign_to' => 5,
			),
		);
		$errors                             = array_map( array( $this, 'remove' ), $bodies );
		$this->transients['sm_update_lock'] = 'other';
		$errors[]                           = $this->remove( $bodies[3] );
		$errors[]                           = $this->remove(
			array(
				'remove'      => array( 1 ),
				'reassign_to' => 2,
			)
		);
		unset( $this->transients['sm_update_lock'] );
		$this->multisite                    = true;
		$errors[]                           = $this->remove( $bodies[1] );
		$this->multisite                    = false;
		Foundry_Toolkit_Two_Factor::$booted = false;
		$errors[]                           = $this->remove( $bodies[1] );
		$this->assertSame(
			array( 'sm_bad_request', 'sm_not_removable', 'sm_not_removable', 'sm_bad_inheritor', 'sm_bad_inheritor', 'sm_busy', 'sm_unsupported', 'sm_two_factor_not_required' ),
			array_map( array( $this, 'code' ), $errors )
		);
		foreach ( $errors as $error ) {
			$text = strtolower( (string) json_encode( array( $error->get_error_code(), $error->get_error_message(), $error->get_error_data() ) ) );
			$this->assertNotSame( '', $error->get_error_message() );
			$this->assertStringNotContainsString( 'zz', $text, 'every fixture login, name and email has zz in it' );
			$this->assertStringNotContainsString( '@', $text );
		}
		$this->assertSame( array(), $this->deleted );
	}

	/** P70: WordPress refusing one account fails that one; the others are still attempted. */
	public function test_a_failed_delete_is_reported_and_the_others_still_go(): void {
		$this->undeletable = array( 5 );
		$res               = $this->remove(
			array(
				'remove'      => array( 1, 5, 6 ),
				'reassign_to' => 2,
			)
		);
		$this->assertInstanceOf( WP_REST_Response::class, $res, $this->code( $res ) );
		$data = $res->get_data();
		$this->assertFalse( $data['ok'] );
		$this->assertSame( array( 'removed', 'failed', 'removed' ), array_column( $data['results'], 'status' ) );
		$this->assertSame( array( 1, 5, 6 ), array_column( $data['results'], 'id' ) );
		$this->assertSame( array( array( 1, 2 ), array( 5, 2 ), array( 6, 2 ) ), $this->deleted );
		$this->assertArrayNotHasKey( 'sm_update_lock', $this->transients );
	}
}
