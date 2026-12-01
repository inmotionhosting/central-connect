<?php
/**
 * Tests for the REST CORS policy as wired into a real WordPress REST response.
 *
 * WordPress core's rest_send_cors_headers() runs on rest_pre_serve_request and
 * reflects any Origin together with Access-Control-Allow-Credentials. The
 * plugin hooks the same filter at PHP_INT_MAX and must leave only allowlisted
 * origins, without credentials, and a single Vary header.
 *
 * @package Central_Connect
 */

/**
 * Class: Test_Rest_Cors
 */
class Test_Rest_Cors extends Central_Connect_Test_Case {

	/**
	 * Route used to drive the response; the namespace index needs no auth.
	 */
	const ROUTE = '/bgc/v1';

	/**
	 * Built-in production portal origin that is always allowlisted.
	 */
	const BUILTIN_ORIGIN = 'https://v2.central.inmotionhosting.com';

	/**
	 * Origin that is not allowlisted.
	 */
	const EVIL_ORIGIN = 'https://evil.example';

	/**
	 * Headers that core had already sent when the plugin's filter was reached.
	 *
	 * @var string[]|null
	 */
	private $headers_before_plugin = null;

	/**
	 * Start every test with no leftover headers and a request that carries no Origin.
	 */
	public function set_up() {
		parent::set_up();

		header_remove();
		$this->headers_before_plugin = null;

		$_SERVER['REQUEST_METHOD'] = 'GET';
		unset( $_SERVER['HTTP_ORIGIN'] );

		$this->require_header_recording();
	}

	/**
	 * Remove headers, request globals and any rebuilt configs service.
	 */
	public function tear_down() {
		header_remove();
		unset( $_SERVER['HTTP_ORIGIN'] );
		$_SERVER['REQUEST_METHOD'] = 'GET';

		// Put the configs service back to what the plugin registers without test overrides.
		remove_all_filters( 'boldgrid_connect_config_setup_configs', 20 );
		$config = new Central_Connect_Config();
		$config->setup_configs();

		parent::tear_down();
	}

	/**
	 * An unlisted Origin must end up with neither ACAO nor credentials, although core added both first.
	 */
	public function test_unlisted_origin_has_no_acao_or_credentials_after_core_added_them() {
		$this->snapshot_headers_before_plugin();

		$headers = $this->serve_with_origin( self::EVIL_ORIGIN );

		$this->assertNotNull( $this->headers_before_plugin, 'The probe on rest_pre_serve_request must have run.' );
		$before = $this->header_values( $this->headers_before_plugin, 'Access-Control-Allow-Origin' );
		$this->assertSame(
			array( self::EVIL_ORIGIN ),
			$before,
			'Core rest_send_cors_headers() should have reflected the Origin before the plugin ran.'
		);
		$this->assertSame(
			array( 'true' ),
			$this->header_values( $this->headers_before_plugin, 'Access-Control-Allow-Credentials' ),
			'Core should have added Access-Control-Allow-Credentials before the plugin ran.'
		);

		$this->assertSame( array(), $this->header_values( $headers, 'Access-Control-Allow-Origin' ), 'ACAO must be removed for an unlisted Origin: ' . implode( '; ', $headers ) );
		$this->assertSame( array(), $this->header_values( $headers, 'Access-Control-Allow-Credentials' ), 'ACAC must be removed: ' . implode( '; ', $headers ) );
	}

	/**
	 * An allowlisted Origin gets an exact ACAO and never credentials.
	 */
	public function test_allowlisted_origin_gets_exact_acao_and_no_credentials() {
		$headers = $this->serve_with_origin( self::BUILTIN_ORIGIN );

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
		$headers = $this->serve_with_origin( self::EVIL_ORIGIN );

		$vary = $this->header_values( $headers, 'Vary' );
		$this->assertCount( 1, $vary, 'Expected exactly one Vary header, got: ' . implode( '; ', $headers ) );
		$this->assertContains( 'origin', $this->tokens( $vary[0] ), 'Vary must include Origin: ' . $vary[0] );
	}

	/**
	 * A single Vary header is also kept for an allowlisted Origin.
	 */
	public function test_allowlisted_origin_response_has_a_single_vary_header_with_origin() {
		$headers = $this->serve_with_origin( self::BUILTIN_ORIGIN );

		$vary = $this->header_values( $headers, 'Vary' );
		$this->assertCount( 1, $vary, 'Expected exactly one Vary header, got: ' . implode( '; ', $headers ) );
		$this->assertContains( 'origin', $this->tokens( $vary[0] ), 'Vary must include Origin: ' . $vary[0] );
	}

	/**
	 * A stored bg_connect_configs option must not widen the CORS allowlist.
	 *
	 * The plugin snapshots the option when constructed, so the next request is
	 * reproduced by rebuilding the configs service from the stored option.
	 */
	public function test_stored_option_urls_do_not_widen_cors() {
		$not_portal = 'https://not-a-central-portal.example';
		$brand      = 'https://brand-not-central.example';

		$stored = array(
			'central_url' => $not_portal,
			'branding'    => array(
				'Test Brand' => array(
					'central_url' => $brand,
				),
			),
		);
		update_option( 'bg_connect_configs', $stored );
		$this->rebuild_configs_from_stored_option( $stored );

		// The precondition: the configs service the Cors class reads now carries both URLs.
		$configs = Central_Connect_Service::get( 'configs' );
		$this->assertSame( $not_portal, $configs['central_url'], 'Precondition: configs central_url must come from the stored option.' );
		$this->assertSame( $brand, $configs['branding']['Test Brand']['central_url'], 'Precondition: configs branding central_url must come from the stored option.' );

		foreach ( array( $not_portal, $brand ) as $origin ) {
			header_remove();
			$headers = $this->serve_with_origin( $origin );

			$this->assertSame(
				array(),
				$this->header_values( $headers, 'Access-Control-Allow-Origin' ),
				'Origin ' . $origin . ' from a stored option must not receive ACAO: ' . implode( '; ', $headers )
			);
			$this->assertSame( array(), $this->header_values( $headers, 'Access-Control-Allow-Credentials' ), 'ACAC must not be sent for ' . $origin );
		}

		header_remove();
		$headers = $this->serve_with_origin( self::BUILTIN_ORIGIN );
		$this->assertSame(
			array( self::BUILTIN_ORIGIN ),
			$this->header_values( $headers, 'Access-Control-Allow-Origin' ),
			'The built-in origin must still be allowlisted: ' . implode( '; ', $headers )
		);
	}

	/**
	 * Re-register the configs service as a later request would, with the stored option applied.
	 *
	 * Mirrors the plugin's boldgrid_connect_config_setup_configs override, which
	 * applies the stored central_url, and also carries the stored branding so the
	 * option's branding central_url is present in the registered configs array.
	 * The stored value is passed in rather than read with get_option() because
	 * that filter would re-enter setup_configs().
	 *
	 * @param array $stored Value stored in bg_connect_configs.
	 */
	private function rebuild_configs_from_stored_option( array $stored ) {
		add_filter(
			'boldgrid_connect_config_setup_configs',
			function ( $configs ) use ( $stored ) {
				if ( ! empty( $stored['central_url'] ) ) {
					$configs['central_url'] = $stored['central_url'];
				}
				if ( ! empty( $stored['branding'] ) ) {
					$existing            = ! empty( $configs['branding'] ) && is_array( $configs['branding'] ) ? $configs['branding'] : array();
					$configs['branding'] = array_merge( $existing, $stored['branding'] );
				}

				return $configs;
			},
			20
		);

		$config = new Central_Connect_Config();
		$config->setup_configs();
	}

	/**
	 * Record the headers present when the plugin's callback is about to run.
	 */
	private function snapshot_headers_before_plugin() {
		add_filter(
			'rest_pre_serve_request',
			function ( $served ) {
				$this->headers_before_plugin = $this->current_headers();

				return $served;
			},
			PHP_INT_MAX - 1
		);
	}

	/**
	 * Serve a real REST response through the server and return the final header lines.
	 *
	 * @param string $origin Origin request header.
	 * @return string[] Header lines, e.g. "Vary: Origin".
	 */
	private function serve_with_origin( $origin ) {
		$_SERVER['HTTP_ORIGIN']    = $origin;
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$server = rest_get_server();

		ob_start();
		$server->serve_request( self::ROUTE );
		ob_end_clean();

		return $this->current_headers();
	}

	/**
	 * Header lines currently queued for the response.
	 *
	 * @return string[]
	 */
	private function current_headers() {
		if ( function_exists( 'xdebug_get_headers' ) ) {
			return xdebug_get_headers();
		}

		return headers_list();
	}

	/**
	 * Skip when this PHP SAPI cannot report headers set with header().
	 *
	 * The CLI SAPI ignores header() unless Xdebug (xdebug_get_headers) records it.
	 */
	private function require_header_recording() {
		header( 'X-Central-Connect-Probe: 1' );
		$recorded = in_array( 'X-Central-Connect-Probe: 1', $this->current_headers(), true );
		header_remove( 'X-Central-Connect-Probe' );

		if ( ! $recorded ) {
			$this->markTestSkipped( 'Response headers are not observable here; enable Xdebug (develop mode) so xdebug_get_headers() records header().' );
		}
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
