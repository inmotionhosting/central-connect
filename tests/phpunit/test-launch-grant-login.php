<?php
/**
 * WordPress signed login integration tests.
 *
 * @package Central_Connect
 */

use Central\Connect\Authentication\Token;

require_once __DIR__ . '/launch-grant-fixture.php';

/**
 * Thrown to capture a redirect without exiting the test process.
 */
class Central_Connect_Test_Launch_Redirect extends RuntimeException {}

/**
 * Exercise the real wp-login.php hook and cookie/session creation.
 */
class Test_Launch_Grant_Login extends Central_Connect_Test_Case {

	/**
	 * Test a site's complete signed login lifecycle in an isolated PHP process,
	 * since the mode constant cannot be unset for the existing legacy tests.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_signed_mode_is_post_only_and_has_no_legacy_browser_fallback(): void {
		$fixture = new Central_Connect_Launch_Grant_Fixture();
		$dir     = Central_Connect_Launch_Grant_Fixture::replay_dir();
		$path    = $dir . '.json';
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$other   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$viewer  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$config  = $fixture->config( $dir, $admin );
		$issued  = ( new Token() )->create( get_user_by( 'id', $other ) );
		$grant   = $fixture->grant();
		$cookie  = array();

		update_option( 'home', $config['audience'] );
		update_option( 'siteurl', $config['audience'] );
		update_option( 'boldgrid_api_key', 'site-key' );
		$this->http_response = $this->central_response(
			array(
				'is_valid'  => true,
				'validated' => true,
			)
		);
		define( 'CENTRAL_LAUNCH_CONFIG', $path );

		add_filter( 'send_auth_cookies', '__return_false' );
		add_filter(
			'wp_redirect',
			static function ( $location, $status ) {
				throw new Central_Connect_Test_Launch_Redirect( $location, $status );
			},
			10,
			2
		);
		add_action(
			'set_auth_cookie',
			static function ( ...$args ) use ( &$cookie ) {
				$cookie = $args;
			},
			10,
			6
		);

		try {
			$login = new Central_Connect_Login();
			// A site token, environment token, and even a valid REST access token
			// cannot establish a browser session when config is missing/invalid.
			foreach ( array( null, '{malformed', wp_json_encode( $config ) ) as $json ) {
				if ( null !== $json ) {
					file_put_contents( $path, $json );
				}
				foreach (
					array(
						array( 'token' => 'site-token' ),
						array(
							'token'          => 'env-token',
							'environment_id' => 'env-1',
						),
						array(
							'token'            => $issued['access_token'],
							'environment_id'   => 'env-1',
							'has_access_token' => '1',
						),
					) as $legacy
				) {
					$_REQUEST = $legacy;
					$login->authenticate();
				}
				$this->assertCount( 0, $this->http_requests );
				$this->assertSame( 0, get_current_user_id() );
			}

			// The same REST credential still works in REST, but a launch grant does not.
			rest_get_server();
			$legacy_exchange = $this->rest(
				'POST',
				'/bgc/v1/auth',
				array(
					'token'          => 'legacy-token',
					'environment_id' => 'env-1',
				)
			);
			$this->assertSame( 403, $legacy_exchange->get_status() );
			$this->assertFalse( $login->remote_validate( 'legacy-token' ) );
			$exchange = $this->rest(
				'POST',
				'/bgc/v1/auth',
				array(
					'token'          => $grant,
					'environment_id' => 'env-1',
				)
			);
			$this->assertSame( 400, $exchange->get_status() );
			$this->assertCount( 0, $this->http_requests );
			$_SERVER['HTTP_X_BGC_AUTH'] = 'Bearer ' . $grant;
			apply_filters( 'rest_authentication_errors', null );
			$this->assertSame( 0, get_current_user_id() );
			$_SERVER['HTTP_X_BGC_AUTH'] = 'Bearer ' . $issued['access_token'];
			$this->assertTrue( apply_filters( 'rest_authentication_errors', null ) );
			$this->assertSame( $other, get_current_user_id() );
			$this->assertEmpty( $cookie );
			unset( $_SERVER['HTTP_X_BGC_AUTH'] );
			wp_set_current_user( 0 );

			$_SERVER['REQUEST_METHOD'] = 'GET';
			$_SERVER['HTTPS']          = 'on';
			$_GET                      = array( 'central_launch_grant' => $grant );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Set synthetic request data for the test.
			$_REQUEST = $_GET;
			$login->authenticate();
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$login->authenticate(); // POST with the grant only in the query.
			$this->assertSame( 0, get_current_user_id() );

			$_GET  = array();
			$_POST = array( 'central_launch_grant' => array( $grant ) );
			$this->assert_denied( $login );
			$_POST['central_launch_grant'] = $grant;
			$_SERVER['HTTPS']              = 'off';
			$this->assert_denied( $login );
			$_SERVER['HTTPS'] = 'on';

			file_put_contents( $path, '{malformed' );
			$this->assert_denied( $login );
			file_put_contents( $path, wp_json_encode( array( 'wp_user_id' => PHP_INT_MAX ) + $config ) );
			$this->assert_denied( $login );
			file_put_contents( $path, wp_json_encode( array( 'wp_user_id' => $viewer ) + $config ) );
			$this->assert_denied( $login );
			file_put_contents( $path, wp_json_encode( $config ) );

			delete_option( 'boldgrid_api_key' ); // No Central/API or legacy configuration is needed.
			$_SERVER['HTTP_HOST']  = 'untrusted.example';
			$_POST['user_id']      = (string) $other;
			$_POST['redirect_url'] = 'https://untrusted.example';
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Set synthetic request data for the test.
			$_REQUEST = $_POST;
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Exercise the wp-login.php hook.
			$GLOBALS['pagenow'] = 'wp-login.php';
			$now                = time();
			// WordPress has already fired init during bootstrap. Re-run only the login hook.
			$init = $GLOBALS['wp_filter']['init'] ?? null;
			unset( $GLOBALS['wp_filter']['init'] );
			$login->setup();
			try {
				do_action( 'init' );
				$this->fail( 'Expected the signed login to redirect.' );
			} catch ( Central_Connect_Test_Launch_Redirect $e ) {
				$this->assertSame( $config['audience'] . '/wp-admin/', $e->getMessage() );
				$this->assertSame( 303, $e->getCode() );
			} finally {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the original hook after the isolated test.
				$GLOBALS['wp_filter']['init'] = $init;
			}
			$this->assertSame( $admin, get_current_user_id() );
			$this->assertSame( 0, $cookie[1], 'The browser cookie is non-remembered.' );
			$this->assertGreaterThan( $now, $cookie[2] );
			$this->assertLessThanOrEqual( time() + 1800, $cookie[2] );
			$this->assertSame( $admin, $cookie[3] );
			$this->assertSame( 'secure_auth', $cookie[4] );
			$this->assertSame( $cookie[2], WP_Session_Tokens::get_instance( $admin )->get( $cookie[5] )['expiration'] );
			$this->assertSame( $admin, wp_validate_auth_cookie( $cookie[0], 'secure_auth' ) );

			wp_set_current_user( 0 );
			$this->assert_denied( $login );

			$plugin = 'w3-total-cache/w3-total-cache.php';
			$manage = '/wp-admin/plugins.php?s=W3%20Total%20Cache';
			$cases  = array(
				array( 'w3tc-setup', false, false, '/wp-admin/plugin-install.php?tab=search&type=term&s=w3-total-cache' ),
				array( 'w3tc-setup', true, false, $manage ),
				array( 'w3tc-setup', true, true, '/wp-admin/admin.php?page=w3tc_setup_guide' ),
				array( 'w3tc-manage', true, true, $manage ),
				array( 'https://untrusted.example/', true, true, '/wp-admin/' ),
			);
			$active = get_option( 'active_plugins' );
			try {
				foreach ( $cases as list( $destination, $installed, $activated, $expected ) ) {
					// Seed core's plugin cache without writing a plugin to the test filesystem.
					wp_cache_set( 'plugins', array( '' => $installed ? array( $plugin => array( 'Name' => 'W3 Total Cache' ) ) : array() ), 'plugins' );
					update_option( 'active_plugins', $activated ? array_merge( $active, array( $plugin ) ) : $active );
					$_POST['central_launch_grant'] = $fixture->grant();
					$_POST['destination']          = $destination;
					try {
						$login->authenticate();
						$this->fail( 'Expected the signed Optimize launch to redirect.' );
					} catch ( Central_Connect_Test_Launch_Redirect $e ) {
						$this->assertSame( $config['audience'] . $expected, $e->getMessage() );
						$this->assertSame( 303, $e->getCode() );
					}
				}
			} finally {
				wp_cache_delete( 'plugins', 'plugins' );
				update_option( 'active_plugins', $active );
			}
			$this->assertCount( 0, $this->http_requests );

			// Nothing intercepted the stock password auth filters.
			$password_user = self::factory()->user->create_and_get( array( 'user_pass' => 'local-password' ) );
			$verified      = wp_authenticate( $password_user->user_login, 'local-password' );
			$this->assertInstanceOf( WP_User::class, $verified );
			$this->assertSame( $password_user->ID, $verified->ID );
		} finally {
			if ( file_exists( $path ) ) {
				unlink( $path );
			}
			Central_Connect_Launch_Grant_Fixture::remove_replay_dir( $dir );
		}
	}

	/**
	 * Verify generic failure without establishing a WordPress session.
	 *
	 * @param Central_Connect_Login $login Login handler under test.
	 */
	private function assert_denied( Central_Connect_Login $login ): void {
		try {
			$login->authenticate();
			$this->fail( 'Expected denied launch redemption.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 401, $e->getCode() );
			$this->assertSame( 0, get_current_user_id() );
		}
	}
}
