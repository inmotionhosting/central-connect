<?php
/**
 * Signed Optimize route integration coverage.
 *
 * @package Central_Connect
 */

use Central\Connect\Plugin\Optimize;

require_once __DIR__ . '/launch-grant-fixture.php';

/** Verify the route with real WordPress REST dispatch and fixture grants. */
class Test_Optimize extends Central_Connect_Test_Case {

	/**
	 * Only the corresponding signed scope can authorize each fixed operation.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_optimize_uses_one_time_action_grants_without_creating_a_session(): void {
		$fixture = new Central_Connect_Launch_Grant_Fixture();
		$dir     = Central_Connect_Launch_Grant_Fixture::replay_dir();
		$path    = $dir . '.json';
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$viewer  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$config  = $fixture->config( $dir, $admin );
		define( 'CENTRAL_LAUNCH_CONFIG', $path );
		file_put_contents( $path, wp_json_encode( $config ) );
		$_SERVER['HTTPS'] = 'on';
		$status           = $fixture->grant( array( 'scope' => 'w3tc-status' ) );
		$this->assertTrue( class_exists( Optimize::class ), 'The plugin must autoload the Optimize REST controller.' );

		try {
			$this->assertSame(
				401,
				$this->optimize(
					array(
						'action' => 'status',
						'grant'  => $fixture->grant(),
					)
				)->get_status()
			);
			$this->assertSame(
				401,
				$this->optimize(
					array(
						'action' => 'remove',
						'grant'  => $status,
					)
				)->get_status()
			);
			$this->assertSame(
				400,
				$this->optimize(
					array(
						'action' => 'status',
						'grant'  => $status,
						'plugin' => 'other',
					)
				)->get_status()
			);
			$_SERVER['HTTPS'] = 'off';
			$this->assertSame(
				401,
				$this->optimize(
					array(
						'action' => 'status',
						'grant'  => $status,
					)
				)->get_status()
			);
			$_SERVER['HTTPS'] = 'on';
			file_put_contents( $path, wp_json_encode( array( 'wp_user_id' => $viewer ) + $config ) );
			$this->assertSame(
				401,
				$this->optimize(
					array(
						'action' => 'status',
						'grant'  => $status,
					)
				)->get_status()
			);
			file_put_contents( $path, wp_json_encode( $config ) );

			$result = $this->optimize(
				array(
					'action' => 'status',
					'grant'  => $status,
				)
			);
			$this->assertSame( 200, $result->get_status() );
			$this->assertSame(
				array(
					'installed' => false,
					'active'    => false,
				),
				$result->get_data()
			);
			$this->assertSame( 'no-store', $result->get_headers()['Cache-Control'] );
			$this->assertSame(
				401,
				$this->optimize(
					array(
						'action' => 'status',
						'grant'  => $status,
					)
				)->get_status()
			);
			$this->assertSame( 0, get_current_user_id() );

			$remove = $fixture->grant( array( 'scope' => 'w3tc-remove' ) );
			$result = $this->optimize(
				array(
					'action' => 'remove',
					'grant'  => $remove,
				)
			);
			$this->assertSame( 200, $result->get_status() );
			$this->assertSame(
				array(
					'installed' => false,
					'active'    => false,
				),
				$result->get_data()
			);
			$this->assertSame( 0, get_current_user_id(), 'Plugin operations must not leave a logged-in user.' );
			$this->assertCount( 0, $this->http_requests, 'Signed status and an absent-plugin removal use no remote callback.' );
		} finally {
			unlink( $path );
			Central_Connect_Launch_Grant_Fixture::remove_replay_dir( $dir );
		}
	}

	/**
	 * Dispatch the request using the same JSON contract as the browser.
	 *
	 * @param array $payload Action and signed grant.
	 * @return WP_REST_Response
	 */
	private function optimize( array $payload ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/bgc/v1/optimize' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $payload ) );
		return rest_do_request( $request );
	}
}
