<?php
/**
 * Standalone launch-grant verifier tests; no WordPress runtime is needed.
 *
 * @package Central_Connect
 */

use Central\Connect\Authentication\LaunchGrant;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Authentication/LaunchGrant.php';
require_once __DIR__ . '/launch-grant-fixture.php';

/**
 * Verify the signed grant profile and replay store.
 */
class Test_Launch_Grant extends TestCase {

	/**
	 * Test signing fixture reused across data rows.
	 *
	 * @var Central_Connect_Launch_Grant_Fixture
	 */
	private static $fixture;

	/**
	 * Test replay directory.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Create a protected directory.
	 */
	protected function setUp(): void {
		self::$fixture = self::$fixture ?? new Central_Connect_Launch_Grant_Fixture();
		$this->dir     = Central_Connect_Launch_Grant_Fixture::replay_dir();
	}

	/**
	 * Remove test replay state.
	 */
	protected function tearDown(): void {
		Central_Connect_Launch_Grant_Fixture::remove_replay_dir( $this->dir );
	}

	/**
	 * One-time use is bound to the JTI, not to the expiry or the compact bytes.
	 */
	public function test_redeems_only_once(): void {
		$config = self::$fixture->config( $this->dir );
		$jti    = Central_Connect_Launch_Grant_Fixture::encode( random_bytes( 32 ) );
		$grant  = self::$fixture->grant( array( 'jti' => $jti ) );
		$this->assertTrue( LaunchGrant::redeem( $grant, $config, 'wp-admin' ) );
		$this->assertFalse( LaunchGrant::redeem( $grant, $config, 'wp-admin' ) );
		$this->assertFalse(
			LaunchGrant::redeem(
				self::$fixture->grant(
					array(
						'jti' => $jti,
						'iat' => time() - 3,
					)
				),
				$config,
				'wp-admin'
			)
		);
	}

	/**
	 * Each Cloud Apps handler can redeem only its own scope.
	 */
	public function test_cloud_apps_scopes_are_distinct(): void {
		$config = self::$fixture->config( $this->dir );
		foreach ( array( 'files', 'database', 'goaccess' ) as $scope ) {
			$grant = self::$fixture->grant( array( 'scope' => $scope ) );
			$this->assertFalse( LaunchGrant::redeem( $grant, $config, 'wp-admin' ) );
			$this->assertTrue( LaunchGrant::redeem( $grant, $config, $scope ) );
		}
	}

	/**
	 * Reject malformed or mismatched grants without reaching replay storage.
	 *
	 * @dataProvider rejected_grants
	 *
	 * @param array $claims Claim overrides.
	 * @param array $header Header overrides.
	 */
	public function test_rejects_mismatches( array $claims, array $header = array() ): void {
		$this->assertFalse( LaunchGrant::redeem( self::$fixture->grant( $claims, $header ), self::$fixture->config( $this->dir ), 'wp-admin' ) );
		$this->assertCount( 0, iterator_to_array( new FilesystemIterator( $this->dir ) ) );
	}

	/**
	 * Invalid bindings, time windows, or credential types.
	 *
	 * @return array[]
	 */
	public static function rejected_grants(): array {
		return array(
			'issuer'             => array( array( 'iss' => 'https://other.example' ) ),
			'account'            => array( array( 'sub' => '99999' ) ),
			'numeric account'    => array( array( 'sub' => 10042 ) ),
			'site'               => array( array( 'aud' => 'https://other.example/install' ) ),
			'root vs subdir'     => array( array( 'aud' => 'https://example.org' ) ),
			'site slash'         => array( array( 'aud' => 'https://example.org/install/' ) ),
			'audience array'     => array( array( 'aud' => array( 'https://example.org/install' ) ) ),
			'environment'        => array( array( 'environment_id' => 'env-2' ) ),
			'scope'              => array( array( 'scope' => 'files' ) ),
			'unknown scope'      => array( array( 'scope' => 'rest' ) ),
			'unknown kid'        => array( array(), array( 'kid' => 'unknown' ) ),
			'wrong type'         => array( array(), array( 'typ' => 'JWT' ) ),
			'wrong algorithm'    => array( array(), array( 'alg' => 'HS256' ) ),
			'extra header'       => array( array(), array( 'crit' => array( 'b64' ) ) ),
			'past grace'         => array( array( 'iat' => time() - 66 ) ),
			'future beyond skew' => array( array( 'iat' => time() + 3600 ) ),
			'wrong lifetime'     => array( array( 'exp' => time() + 90 ) ),
			'wrong time type'    => array( array( 'iat' => (string) time() ) ),
			'invalid jti'        => array( array( 'jti' => str_repeat( 'q', 43 ) ) ),
			'short jti'          => array( array( 'jti' => str_repeat( 'A', 42 ) ) ),
		);
	}

	/**
	 * A different key with the same kid cannot verify.
	 */
	public function test_rejects_signature_from_unpinned_key(): void {
		$other = new Central_Connect_Launch_Grant_Fixture();
		$this->assertFalse( LaunchGrant::redeem( self::$fixture->grant(), $other->config( $this->dir ), 'wp-admin' ) );
	}

	/**
	 * Reject unsupported compact encodings and insecure site settings.
	 */
	public function test_rejects_bad_wire_format_and_configuration(): void {
		$grant  = self::$fixture->grant();
		$config = self::$fixture->config( $this->dir );
		$this->assertFalse( LaunchGrant::redeem( $grant . '=', $config, 'wp-admin' ) );
		$this->assertFalse( LaunchGrant::redeem( $grant . '.additional', $config, 'wp-admin' ) );
		$this->assertFalse( LaunchGrant::redeem( str_repeat( 'A', 8193 ), $config, 'wp-admin' ) );
		$this->assertFalse( LaunchGrant::redeem( $grant, array( 'replay_dir' => $this->dir . '/missing' ) + $config, 'wp-admin' ) );
		$this->assertFalse( LaunchGrant::redeem( $grant, array( 'replay_dir' => 'relative' ) + $config, 'wp-admin' ) );
		$this->assertFalse( LaunchGrant::redeem( $grant, array( 'keys' => array( 'test-key' => 'invalid PEM' ) ) + $config, 'wp-admin' ) );

		foreach ( array( 'http://example.org/install', 'https://example.org/install/', 'https://example.org/install?x=y' ) as $url ) {
			$this->assertFalse(
				LaunchGrant::redeem( self::$fixture->grant( array( 'aud' => $url ) ), array( 'audience' => $url ) + $config, 'wp-admin' )
			);
		}
	}

	/**
	 * Expired replay markers are pruned and valid ones survive unrelated grants.
	 */
	public function test_cleanup_preserves_live_markers(): void {
		$config  = self::$fixture->config( $this->dir );
		$expired = $this->dir . '/central-launch-v1-' . ( time() - 10 ) . '-' . str_repeat( '0', 64 );
		mkdir( $expired, 0700 );
		$first = self::$fixture->grant();
		$this->assertTrue( LaunchGrant::redeem( $first, $config, 'wp-admin' ) );
		$this->assertDirectoryDoesNotExist( $expired );
		$this->assertTrue( LaunchGrant::redeem( self::$fixture->grant(), $config, 'wp-admin' ) );
		$this->assertFalse( LaunchGrant::redeem( $first, $config, 'wp-admin' ) );
	}

	/**
	 * A full store refuses a new redemption without evicting any live marker.
	 */
	public function test_replay_capacity_fails_closed(): void {
		$config = self::$fixture->config( $this->dir );
		$prefix = $this->dir . '/central-launch-v1-' . ( time() + 180 ) . '-';
		for ( $i = 0; $i < 4096; ++$i ) {
			mkdir( $prefix . sprintf( '%064x', $i ), 0700 );
		}

		$grant = self::$fixture->grant();
		$this->assertFalse( LaunchGrant::redeem( $grant, $config, 'wp-admin' ) );
		$this->assertCount( 4097, iterator_to_array( new FilesystemIterator( $this->dir ) ) );
		rmdir( $prefix . str_repeat( '0', 64 ) );
		$this->assertTrue( LaunchGrant::redeem( $grant, $config, 'wp-admin' ) );
	}

	/**
	 * Independent PHP processes racing on one grant cannot both consume it.
	 */
	public function test_only_one_worker_wins(): void {
		if ( ! function_exists( 'proc_open' ) ) {
			$this->markTestSkipped( 'PHP process support is not available.' );
		}

		$code = 'require $argv[1]; $data = json_decode(stream_get_contents(STDIN), true); '
			. 'echo (int) \Central\Connect\Authentication\LaunchGrant::redeem($data[0], $data[1], "wp-admin");';
		$cmd  = array( PHP_BINARY, '-r', $code, dirname( __DIR__, 2 ) . '/src/Authentication/LaunchGrant.php' );
		$data = json_encode( array( self::$fixture->grant(), self::$fixture->config( $this->dir ) ) );

		$workers = array();
		for ( $i = 0; $i < 6; ++$i ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Exercise independent PHP verifier processes.
			$worker = proc_open( $cmd, array( array( 'pipe', 'r' ), array( 'pipe', 'w' ) ), $pipes );
			$this->assertIsResource( $worker );
			$workers[] = array( $worker, $pipes );
		}

		foreach ( $workers as list( , $pipes ) ) {
			fwrite( $pipes[0], $data );
			fclose( $pipes[0] );
		}

		$results = array();
		foreach ( $workers as list( $worker, $pipes ) ) {
			$results[] = stream_get_contents( $pipes[1] );
			fclose( $pipes[1] );
			$this->assertSame( 0, proc_close( $worker ) );
		}
		$this->assertEqualsCanonicalizing( array( '1', '0', '0', '0', '0', '0' ), $results );
	}
}
