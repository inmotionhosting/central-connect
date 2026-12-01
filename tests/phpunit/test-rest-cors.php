<?php
/**
 * Tests for the REST CORS policy as wired into a real WordPress REST response.
 *
 * The PHPUnit process uses the CLI SAPI, which drops headers and has already
 * printed the WordPress bootstrap banner. These tests ask a PHP built-in
 * server, where header_remove() is visible in headers_list(), to serve /bgc/v1.
 *
 * @package Central_Connect
 */

/**
 * Class: Test_Rest_Cors
 */
class Test_Rest_Cors extends Central_Connect_Test_Case {

	/**
	 * Built-in production portal origin that is always allowlisted.
	 */
	const BUILTIN_ORIGIN = 'https://v2.central.inmotionhosting.com';

	/**
	 * Origin that is not allowlisted.
	 */
	const EVIL_ORIGIN = 'https://evil.example';

	/**
	 * Built-in server process.
	 *
	 * @var resource|null
	 */
	private static $server = null;

	/**
	 * Port the built-in server is listening on.
	 *
	 * @var int
	 */
	private static $port = 0;

	/**
	 * Path of the built-in server's stdout and stderr.
	 *
	 * @var string
	 */
	private static $log = '';

	/**
	 * Start the header-capable server before the CORS tests run.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		self::start_server();
	}

	/**
	 * Stop the built-in server.
	 */
	public static function tear_down_after_class() {
		self::stop_server();
		parent::tear_down_after_class();
	}

	/**
	 * An unlisted Origin must end up with neither ACAO nor credentials, although core added both first.
	 */
	public function test_unlisted_origin_has_no_acao_or_credentials_after_core_added_them() {
		$report  = $this->scenario( 'unlisted' );
		$headers = $report['headers'];
		$before  = $report['before'];

		$this->assertIsArray( $before, 'The probe on rest_pre_serve_request must have run.' );
		$this->assertSame(
			array( self::EVIL_ORIGIN ),
			$this->header_values( $before, 'Access-Control-Allow-Origin' ),
			'Core rest_send_cors_headers() should have reflected the Origin before the plugin ran.'
		);
		$this->assertSame(
			array( 'true' ),
			$this->header_values( $before, 'Access-Control-Allow-Credentials' ),
			'Core should have added Access-Control-Allow-Credentials before the plugin ran.'
		);

		$this->assertSame( array(), $this->header_values( $headers, 'Access-Control-Allow-Origin' ), 'ACAO must be removed for an unlisted Origin: ' . implode( '; ', $headers ) );
		$this->assertSame( array(), $this->header_values( $headers, 'Access-Control-Allow-Credentials' ), 'ACAC must be removed: ' . implode( '; ', $headers ) );
	}

	/**
	 * An allowlisted Origin gets an exact ACAO and never credentials.
	 */
	public function test_allowlisted_origin_gets_exact_acao_and_no_credentials() {
		$headers = $this->scenario( 'allowlisted' )['headers'];

		$this->assertSame(
			array( self::BUILTIN_ORIGIN ),
			$this->header_values( $headers, 'Access-Control-Allow-Origin' ),
			'ACAO must equal the allowlisted Origin exactly: ' . implode( '; ', $headers )
		);
		$this->assertSame( array(), $this->header_values( $headers, 'Access-Control-Allow-Credentials' ), 'ACAC must not be sent: ' . implode( '; ', $headers ) );
	}

	/**
	 * The final response carries exactly one Vary header and it names Origin.
	 */
	public function test_final_headers_have_a_single_vary_header_with_origin() {
		$headers = $this->scenario( 'vary_unlisted' )['headers'];
		$vary    = $this->header_values( $headers, 'Vary' );

		$this->assertCount( 1, $vary, 'Expected exactly one Vary header, got: ' . implode( '; ', $headers ) );
		$this->assertContains( 'origin', $this->tokens( $vary[0] ), 'Vary must include Origin: ' . $vary[0] );
	}

	/**
	 * A single Vary header is also kept for an allowlisted Origin.
	 */
	public function test_allowlisted_origin_response_has_a_single_vary_header_with_origin() {
		$headers = $this->scenario( 'vary_allowlisted' )['headers'];
		$vary    = $this->header_values( $headers, 'Vary' );

		$this->assertCount( 1, $vary, 'Expected exactly one Vary header, got: ' . implode( '; ', $headers ) );
		$this->assertContains( 'origin', $this->tokens( $vary[0] ), 'Vary must include Origin: ' . $vary[0] );
	}

	/**
	 * A stored bg_connect_configs option must not widen the CORS allowlist.
	 */
	public function test_stored_option_urls_do_not_widen_cors() {
		$report     = $this->scenario( 'stored' );
		$not_portal = 'https://not-a-central-portal.example';
		$brand      = 'https://brand-not-central.example';

		$this->assertSame( $not_portal, $report['central_url'], 'Precondition: configs central_url must come from the stored option.' );
		$this->assertSame( $brand, $report['brand_url'], 'Precondition: configs branding central_url must come from the stored option.' );

		foreach (
			array(
				'not_portal' => $not_portal,
				'brand'      => $brand,
			) as $key => $origin
		) {
			$headers = $report[ $key ]['headers'];
			$this->assertSame(
				array(),
				$this->header_values( $headers, 'Access-Control-Allow-Origin' ),
				'Origin ' . $origin . ' from a stored option must not receive ACAO: ' . implode( '; ', $headers )
			);
			$this->assertSame( array(), $this->header_values( $headers, 'Access-Control-Allow-Credentials' ), 'ACAC must not be sent for ' . $origin );
		}

		$headers = $report['builtin']['headers'];
		$this->assertSame(
			array( self::BUILTIN_ORIGIN ),
			$this->header_values( $headers, 'Access-Control-Allow-Origin' ),
			'The built-in origin must still be allowlisted: ' . implode( '; ', $headers )
		);
	}

	/**
	 * Start php -S and wait until WordPress has booted inside it.
	 *
	 * @throws RuntimeException When the server cannot be started or booted.
	 */
	private static function start_server() {
		$socket = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $errstr );
		if ( false === $socket ) {
			throw new RuntimeException( 'Could not reserve a port: ' . $errstr );
		}
		$address = stream_socket_get_name( $socket, false );
		fclose( $socket );
		self::$port = (int) substr( strrchr( $address, ':' ), 1 );

		$script    = __DIR__ . '/rest-cors-probe.php';
		self::$log = rtrim( sys_get_temp_dir(), '/\\' ) . '/central-connect-cors-server.log';
		$handle    = fopen( self::$log, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			throw new RuntimeException( 'Could not open the CORS server log.' );
		}

		$pipes        = array();
		self::$server = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Starts the local CORS probe server.
			array( PHP_BINARY, '-S', '127.0.0.1:' . self::$port, $script ),
			array(
				0 => array( 'pipe', 'r' ),
				1 => $handle,
				2 => $handle,
			),
			$pipes
		);
		if ( isset( $pipes[0] ) && is_resource( $pipes[0] ) ) {
			fclose( $pipes[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		if ( ! is_resource( self::$server ) ) {
			throw new RuntimeException( 'Could not start the CORS probe server.' );
		}

		$deadline = time() + 120;
		$last     = '';
		do {
			$last = self::http_get( '/?scenario=ping' );
			$data = json_decode( $last, true );
			if ( is_array( $data ) && ! empty( $data['ok'] ) ) {
				return;
			}
			usleep( 200000 );
		} while ( time() < $deadline );

		$log = self::server_log();
		self::stop_server();
		throw new RuntimeException( 'CORS probe server did not boot. Last response: ' . $last . ' Log: ' . $log );
	}

	/**
	 * Stop the built-in server process.
	 */
	private static function stop_server() {
		if ( is_resource( self::$server ) ) {
			proc_terminate( self::$server );
			proc_close( self::$server );
			self::$server = null;
		}
	}

	/**
	 * Last chunk of the built-in server log.
	 *
	 * @return string
	 */
	private static function server_log() {
		if ( '' === self::$log || ! is_readable( self::$log ) ) {
			return '';
		}
		$log = file_get_contents( self::$log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_string( $log ) ) {
			return '';
		}
		if ( strlen( $log ) > 4000 ) {
			$log = substr( $log, -4000 );
		}

		return $log;
	}

	/**
	 * Fetch one scenario report from the probe server.
	 *
	 * @param string $name Scenario slug.
	 * @return array
	 */
	private function scenario( $name ) {
		$body = self::http_get( '/?scenario=' . rawurlencode( $name ) );
		$data = json_decode( $body, true );
		$this->assertIsArray( $data, 'Probe did not return JSON: ' . $body );
		$this->assertArrayNotHasKey( 'error', $data, isset( $data['error'] ) ? $data['error'] : '' );

		return $data;
	}

	/**
	 * GET a path from the probe server.
	 *
	 * @param string $path Request path and query.
	 * @return string
	 */
	private static function http_get( $path ) {
		$context = stream_context_create(
			array(
				'http' => array(
					'timeout'       => 60,
					'ignore_errors' => true,
				),
			)
		);
		set_error_handler( '__return_true' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		$body = file_get_contents( 'http://127.0.0.1:' . self::$port . $path, false, $context ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		restore_error_handler();
		if ( false === $body ) {
			return '';
		}

		return $body;
	}

	/**
	 * Values of a header, matched case-insensitively.
	 *
	 * @param string[] $lines Header lines.
	 * @param string   $name  Header name.
	 * @return string[]
	 */
	private function header_values( array $lines, $name ) {
		$values = array();
		foreach ( $lines as $line ) {
			$parts = explode( ':', $line, 2 );
			if ( 2 === count( $parts ) && 0 === strcasecmp( trim( $parts[0] ), $name ) ) {
				$values[] = trim( $parts[1] );
			}
		}

		return $values;
	}

	/**
	 * Lowercase comma-separated tokens of a header value.
	 *
	 * @param string $value Header value.
	 * @return string[]
	 */
	private function tokens( $value ) {
		return array_values( array_filter( array_map( 'trim', explode( ',', strtolower( $value ) ) ) ) );
	}
}
