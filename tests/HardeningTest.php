<?php
/**
 * Hardening, and the promise that it never breaks a WooCommerce or Gravity
 * Forms payment (James, 2026-09-24).
 *
 * @package FoundryToolkit
 */

declare(strict_types=1);

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

/**
 * @covers Foundry_Toolkit_Hardening
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class HardeningTest extends TestCase {

	/** @var array<string, mixed> */
	private $options = array();

	/** @var array<int, string> Post type by post ID. */
	private $types = array(
		1 => 'post',
		2 => 'product',
		3 => 'page',
	);

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options = array( 'woocommerce_enable_reviews' => 'yes' );
		Functions\when( 'home_url' )->justReturn( 'https://example.test' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_option' )->alias(
			function ( string $name, $default = false ) {
				return $this->options[ $name ] ?? $default;
			}
		);
		Functions\when( 'get_post_type' )->alias(
			function ( $post = null ) {
				return $this->types[ (int) $post ] ?? false;
			}
		);
		Functions\when( '__' )->returnArg( 1 );
		if ( 'test_default_role_guard_is_on_with_the_registration_lock_off' === $this->getName( false ) ) {
			define( 'FOUNDRY_ALLOW_REGISTRATION', true ); // Before define_toggles(), as wp-config.php would.
		}
		if ( 'test_random_content_redirect_stays_with_its_switch_on' === $this->getName( false ) ) {
			define( 'FOUNDRY_ALLOW_RANDOM_CONTENT', true );
		}
		Foundry_Toolkit_Hardening::define_toggles();
	}

	protected function tearDown(): void {
		Foundry_Toolkit_Hardening::$jetpack_override = null;
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_products_keep_reviews_while_woocommerce_reviews_are_on(): void {
		$this->assertSame( array( 'product' ), Foundry_Toolkit_Hardening::kept_comment_post_types() );
		$this->options['woocommerce_enable_reviews'] = 'no';
		$this->assertSame( array(), Foundry_Toolkit_Hardening::kept_comment_post_types() );
	}

	public function test_comment_support_removed_from_everything_but_products(): void {
		Functions\when( 'get_post_types' )->justReturn( array( 'post', 'page', 'product' ) );
		Functions\when( 'post_type_supports' )->justReturn( true );
		$removed = array();
		Functions\when( 'remove_post_type_support' )->alias(
			function ( string $type, string $feature ) use ( &$removed ) {
				$removed[] = $type . ':' . $feature;
			}
		);
		Foundry_Toolkit_Hardening::remove_comment_support();
		$this->assertSame( array( 'post:comments', 'post:trackbacks', 'page:comments', 'page:trackbacks' ), $removed );
	}

	public function test_comment_filters_leave_product_reviews_alone(): void {
		$this->assertTrue( Foundry_Toolkit_Hardening::comments_open( true, 2 ), 'product review form stays open' );
		$this->assertFalse( Foundry_Toolkit_Hardening::comments_open( true, 1 ), 'post comments closed' );
		$this->assertSame( array( 'r' ), Foundry_Toolkit_Hardening::comments_array( array( 'r' ), 2 ) );
		$this->assertSame( array(), Foundry_Toolkit_Hardening::comments_array( array( 'c' ), 1 ) );
		$this->assertSame( 4, Foundry_Toolkit_Hardening::comments_number( 4, 2 ), 'star rating count kept' );
		$this->assertSame( 0, Foundry_Toolkit_Hardening::comments_number( 4, 1 ) );
		$this->assertSame( array( 'comment_post_ID' => 2 ), Foundry_Toolkit_Hardening::refuse_rest_comment( array( 'comment_post_ID' => 2 ) ) );
		$this->assertInstanceOf( WP_Error::class, Foundry_Toolkit_Hardening::refuse_rest_comment( array( 'comment_post_ID' => 1 ) ) );
	}

	public function test_xmlrpc_without_jetpack_is_off_and_has_no_pingbacks(): void {
		Foundry_Toolkit_Hardening::$jetpack_override = false;
		$this->assertFalse( Foundry_Toolkit_Hardening::xmlrpc_enabled() );
		$methods = Foundry_Toolkit_Hardening::xmlrpc_methods(
			array(
				'pingback.ping' => 'x',
				'wp.getPosts'   => 'x',
			)
		);
		$this->assertSame( array( 'wp.getPosts' ), array_keys( $methods ) );
	}

	public function test_xmlrpc_with_jetpack_keeps_only_jetpack_methods(): void {
		Foundry_Toolkit_Hardening::$jetpack_override = true;
		$this->assertTrue( Foundry_Toolkit_Hardening::xmlrpc_enabled(), 'WooPayments runs on the Jetpack connection' );
		$methods = Foundry_Toolkit_Hardening::xmlrpc_methods(
			array(
				'pingback.ping'           => 'x',
				'wp.getUsersBlogs'        => 'x',
				'jetpack.testConnection'  => 'x',
				'jetpack.remoteAuthorize' => 'x',
			)
		);
		$this->assertSame( array( 'jetpack.testConnection', 'jetpack.remoteAuthorize' ), array_keys( $methods ) );
		$_SERVER['REQUEST_URI'] = '/xmlrpc.php';
		Foundry_Toolkit_Hardening::block_xmlrpc_request(); // Returns rather than exiting with 403.
		$this->addToAssertionCount( 1 );
	}

	public function test_permissions_policy_never_blocks_payments(): void {
		Functions\when( 'home_url' )->justReturn( 'https://shop.test' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'is_ssl' )->justReturn( true );
		$headers = Foundry_Toolkit_Hardening::security_headers();
		$this->assertArrayHasKey( 'Permissions-Policy', $headers );
		$this->assertStringNotContainsString( 'payment', $headers['Permissions-Policy'], 'Apple Pay and Google Pay run on the Payment Request API' );
		$this->assertStringNotContainsString( 'fullscreen', $headers['Permissions-Policy'] );
		$this->assertSame( 'SAMEORIGIN', $headers['X-Frame-Options'], 'only our own pages are kept out of frames' );
		$this->assertSame( 'max-age=31536000', $headers['Strict-Transport-Security'] );
		$this->assertArrayNotHasKey( 'Content-Security-Policy', $headers, 'no CSP by default: it would block gateway scripts' );
	}

	public function test_anonymous_rest_block_never_touches_plugin_routes(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$routes = array(
			'/wp/v2/users'                          => 1,
			'/wp/v2/users/(?P<id>[\\d]+)'           => 1,
			'/wp/v2/users/me'                       => 1,
			'/wp/v2/search'                         => 1,
			'/wp/v2/posts'                          => 1,
			'/oembed/1.0/embed'                     => 1,
			'/wc/store/v1/checkout'                 => 1,
			'/wc/store/v1/cart'                     => 1,
			'/wc/v3/orders'                         => 1,
			'/wc-stripe/v1/webhook'                 => 1,
			'/wc/v3/payments/webhook'               => 1,
			'/gf/v2/forms'                          => 1,
			'/gravityformsstripe/v1/payment-intent' => 1,
			'/sitemanager/v1/report'                => 1,
			'/jetpack/v4/connection'                => 1,
		);
		$left   = array_keys( Foundry_Toolkit_Hardening::hide_anon_rest_routes( $routes ) );
		$this->assertSame(
			array(
				'/wp/v2/users/me',
				'/wp/v2/posts',
				'/wc/store/v1/checkout',
				'/wc/store/v1/cart',
				'/wc/v3/orders',
				'/wc-stripe/v1/webhook',
				'/wc/v3/payments/webhook',
				'/gf/v2/forms',
				'/gravityformsstripe/v1/payment-intent',
				'/sitemanager/v1/report',
				'/jetpack/v4/connection',
			),
			$left
		);
		foreach ( Foundry_Toolkit_Hardening::ANON_BLOCKED_ROUTES as $route ) {
			$this->assertMatchesRegularExpression( '#^/(wp/v2|oembed)/#', $route, 'only core routes may be blocked' );
		}

		Functions\when( 'is_user_logged_in' )->justReturn( true );
		$this->assertSame( $routes, Foundry_Toolkit_Hardening::hide_anon_rest_routes( $routes ), 'logged in: untouched' );
	}

	public function test_comment_routes_stay_while_products_keep_reviews(): void {
		$routes = array(
			'/wp/v2/comments' => 1,
			'/wp/v2/posts'    => 1,
		);
		$this->assertSame( $routes, Foundry_Toolkit_Hardening::remove_comment_routes( $routes ) );
		$this->options['woocommerce_enable_reviews'] = 'no';
		$this->assertSame( array( '/wp/v2/posts' ), array_keys( Foundry_Toolkit_Hardening::remove_comment_routes( $routes ) ) );
	}

	public function test_login_errors_are_generic_only_for_enumeration(): void {
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\when( 'is_wp_error' )->alias(
			function ( $e ) {
				return $e instanceof WP_Error;
			}
		);
		Foundry_Toolkit_Hardening::$login_error_codes = array();
		Foundry_Toolkit_Hardening::capture_login_errors( new WP_Error( 'incorrect_password', 'The password you entered for alice is incorrect.' ) );
		$this->assertSame( '<p>Login failed.</p>', Foundry_Toolkit_Hardening::generic_login_error( 'The password you entered for alice is incorrect.' ) );

		Foundry_Toolkit_Hardening::$login_error_codes = array();
		Foundry_Toolkit_Hardening::capture_login_errors( new WP_Error( 'account_suspended', 'Your account is suspended.' ) );
		$this->assertSame( 'Your account is suspended.', Foundry_Toolkit_Hardening::generic_login_error( 'Your account is suspended.' ) );
	}

	/** @return array<string, array{0: mixed, 1: mixed}> */
	public function default_roles(): array {
		return array(
			'administrator'                   => array( 'administrator', 'subscriber' ),
			'editor'                          => array( 'editor', 'subscriber' ),
			'shop manager'                    => array( 'shop_manager', 'subscriber' ),
			'custom role with manage_options' => array( 'site_boss', 'subscriber' ),
			'subscriber'                      => array( 'subscriber', 'subscriber' ),
			'author'                          => array( 'author', 'author' ),
			'shop customer'                   => array( 'customer', 'customer' ),
			'AMA gallery'                     => array( 'gallery', 'gallery' ),
			'AMA exhibitor'                   => array( 'exhibitor', 'exhibitor' ),
			'a role that does not exist'      => array( 'nonsense', 'nonsense' ),
		);
	}

	/**
	 * Ticket 071: with the registration lock off, so visitors can register,
	 * the default role can still never be one that is held.
	 *
	 * @dataProvider default_roles
	 * @param mixed $stored What the option holds.
	 * @param mixed $read   What WordPress gets back.
	 */
	public function test_default_role_is_never_a_held_role( $stored, $read ): void {
		$caps = sm_test_role_caps();
		Functions\when( 'get_role' )->alias(
			static function ( string $role ) use ( $caps ) {
				return isset( $caps[ $role ] ) ? new WP_Role( $role, $caps[ $role ] ) : null;
			}
		);
		$this->assertSame( $read, Foundry_Toolkit_Hardening::safe_default_role( $stored ) );
	}

	public function test_default_role_guard_is_on_with_the_registration_lock_off(): void {
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'remove_action' )->justReturn( true );
		Functions\when( 'plugin_basename' )->justReturn( 'foundry-toolkit/foundry-toolkit.php' );
		$filters = array();
		Functions\when( 'add_filter' )->alias(
			static function ( string $hook, $callback ) use ( &$filters ): bool {
				$filters[ $hook ][] = $callback;
				return true;
			}
		);
		Foundry_Toolkit_Hardening::boot();
		$this->assertContains( array( 'Foundry_Toolkit_Hardening', 'safe_default_role' ), $filters['option_default_role'] ?? array() );
		$this->assertArrayNotHasKey( 'pre_option_default_role', $filters );
	}

	/**
	 * Boot with every hook recorded instead of registered.
	 *
	 * @return array<string, array<int, mixed>> Callbacks by filter name.
	 */
	private function boot_and_record_filters(): array {
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'remove_action' )->justReturn( true );
		Functions\when( 'plugin_basename' )->justReturn( 'foundry-toolkit/foundry-toolkit.php' );
		$filters = array();
		Functions\when( 'add_filter' )->alias(
			static function ( string $hook, $callback ) use ( &$filters ): bool {
				$filters[ $hook ][] = $callback;
				return true;
			}
		);
		Foundry_Toolkit_Hardening::boot();
		return $filters;
	}

	/**
	 * WordPress 7.2's /random/ redirect (make.wordpress.org/core, 2026-11-05)
	 * is off on every site: no rewrite rules, no permalinks field, and the
	 * random query variable ignored.
	 */
	public function test_random_content_redirect_is_off_by_default(): void {
		$filters = $this->boot_and_record_filters();
		$this->assertContains( '__return_false', $filters['wp_enable_random_content_redirect'] ?? array() );
	}

	public function test_random_content_redirect_stays_with_its_switch_on(): void {
		$filters = $this->boot_and_record_filters();
		$this->assertArrayNotHasKey( 'wp_enable_random_content_redirect', $filters );
	}

	/**
	 * WordPress's own /wp-sitemap-users-1.xml lists /author/<slug>/ for every
	 * author, and the slug is the login more often than not. Every other
	 * sitemap (posts, pages, products, taxonomies) stays.
	 */
	public function test_users_sitemap_is_dropped_and_the_others_stay(): void {
		$filters = $this->boot_and_record_filters();
		$this->assertContains( array( 'Foundry_Toolkit_Hardening', 'drop_users_sitemap' ), $filters['wp_sitemaps_add_provider'] ?? array() );

		$provider = new stdClass();
		$this->assertFalse( Foundry_Toolkit_Hardening::drop_users_sitemap( $provider, 'users' ) );
		$this->assertSame( $provider, Foundry_Toolkit_Hardening::drop_users_sitemap( $provider, 'posts' ) );
		$this->assertSame( $provider, Foundry_Toolkit_Hardening::drop_users_sitemap( $provider, 'taxonomies' ) );
	}

	/**
	 * WordPress strips everything but digits, commas and hyphens from
	 * ?author= before using it, so 1x, x1 and 1,2 all load author 1's
	 * archive, whose body class names the login. Anything with a digit in it
	 * is enumeration; a value WordPress would ignore is not.
	 *
	 * @return array<string, array{0: mixed, 1: bool}>
	 */
	public function author_values(): array {
		return array(
			'a number'            => array( '1', true ),
			'digits then letters' => array( '1x', true ),
			'letters then digits' => array( 'x1', true ),
			'a list'              => array( '1,2', true ),
			'an exclusion'        => array( '-1', true ),
			'padded'              => array( ' 7 ', true ),
			'an integer'          => array( 3, true ),
			'a name'              => array( 'jane', false ),
			'empty'               => array( '', false ),
			'only punctuation'    => array( ',-', false ),
			'an array'            => array( array( '1' ), false ),
			'absent'              => array( null, false ),
		);
	}

	/**
	 * @dataProvider author_values
	 * @param mixed $value  The ?author= value.
	 * @param bool  $blocks Whether it is enumeration.
	 */
	public function test_author_enumeration_is_anything_wordpress_reads_as_an_id( $value, bool $blocks ): void {
		$this->assertSame( $blocks, Foundry_Toolkit_Hardening::is_author_enumeration( $value ) );
	}
}
