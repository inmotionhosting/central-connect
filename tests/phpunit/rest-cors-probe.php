<?php
/**
 * Serve one REST CORS scenario on the PHP built-in server.
 *
 * PHPUnit runs under the CLI SAPI, which does not keep headers and has already
 * printed the WordPress test bootstrap banner. This process is the cli-server
 * SAPI, so headers_list() shows the headers that remain after header_remove().
 *
 * @package Central_Connect
 */

if ( ! function_exists( 'cc_rest_cors_probe_boot' ) ) {
	/**
	 * Load Central Connect before WordPress finishes booting.
	 *
	 * @return void
	 */
	function cc_rest_cors_probe_load_plugin() {
		require dirname( dirname( __DIR__ ) ) . '/central-connect.php';
	}

	/**
	 * Copy the WordPress test config onto its own table prefix.
	 *
	 * The test installer drops every table that uses the config prefix. A
	 * second process must not use wptests_ or it will wipe the database the
	 * PHPUnit process is in the middle of.
	 *
	 * @param string $tests_dir WordPress test library directory.
	 * @return string Path to the copied config.
	 * @throws Exception When the shared config cannot be isolated.
	 */
	function cc_rest_cors_probe_config( $tests_dir ) {
		$source = $tests_dir . '/wp-tests-config.php';
		$copied = file_get_contents( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_string( $copied ) ) {
			throw new Exception( 'Could not read wp-tests-config.php.' );
		}

		$isolated = preg_replace( "/\\\$table_prefix\\s*=\\s*'wptests_'\\s*;/", "\$table_prefix = 'wpcors_';", $copied, 1, $count );
		if ( 1 !== $count || ! is_string( $isolated ) ) {
			throw new Exception( 'Could not isolate the CORS probe table prefix.' );
		}

		$path = rtrim( sys_get_temp_dir(), '/\\' ) . '/central-connect-wpcors-config.php';
		if ( false === file_put_contents( $path, $isolated ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			throw new Exception( 'Could not write the isolated CORS probe config.' );
		}

		return $path;
	}

	/**
	 * Boot the WordPress test library and the plugin once per server process.
	 *
	 * @return void
	 * @throws Exception When the test config cannot be isolated.
	 */
	function cc_rest_cors_probe_boot() {
		ob_start();

		// php -S leaves argv unset. WordPress 7.2 test bootstrap reads it.
		if ( empty( $_SERVER['argv'] ) || ! is_array( $_SERVER['argv'] ) ) {
			$_SERVER['argv'] = array( 'rest-cors-probe.php' );
		}

		$_tests_dir = getenv( 'WP_TESTS_DIR' );
		if ( ! $_tests_dir ) {
			$_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
		}

		$plugin_root = dirname( dirname( __DIR__ ) );
		$autoload    = $plugin_root . '/vendor/autoload.php';
		if ( ! is_readable( $autoload ) ) {
			throw new Exception( 'Composer autoload is required to boot the CORS probe.' );
		}
		require_once $autoload;

		// php -S does not load PHPUnit. WordPress tests refuse to boot without it.
		if ( ! class_exists( 'PHPUnit\Framework\TestCase' ) ) {
			throw new Exception( 'PHPUnit is required to boot the WordPress test library.' );
		}

		if ( ! defined( 'WP_TESTS_CONFIG_FILE_PATH' ) ) {
			define( 'WP_TESTS_CONFIG_FILE_PATH', cc_rest_cors_probe_config( $_tests_dir ) );
		}
		if ( ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) ) {
			define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $plugin_root . '/vendor/yoast/phpunit-polyfills' );
		}

		require $_tests_dir . '/includes/functions.php';

		tests_add_filter( 'muplugins_loaded', 'cc_rest_cors_probe_load_plugin' );

		require $_tests_dir . '/includes/bootstrap.php';

		// The test suite swaps in Spy_REST_Server, whose send_header() never
		// reaches PHP. WordPress 7.2 core CORS uses that method, so the probe
		// must serve through the real WP_REST_Server to observe those headers.
		remove_filter( 'wp_rest_server_class', '_wp_rest_server_class_filter' );
		$GLOBALS['wp_rest_server'] = null;
	}

	/**
	 * Run the requested scenario and print JSON.
	 *
	 * @return void
	 */
	function cc_rest_cors_probe_dispatch() {
		$scenario = '';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Local test probe, not a form.
		if ( isset( $_GET['scenario'] ) ) {
			$scenario = sanitize_key( wp_unslash( $_GET['scenario'] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		try {
			$report = cc_rest_cors_probe_scenario( $scenario );
		} catch ( Exception $e ) {
			$report = array( 'error' => $e->getMessage() );
		}

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		header( 'Content-Type: application/json' );
		echo wp_json_encode( $report ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON body for the local test client.
	}

	/**
	 * Build the report for one scenario name.
	 *
	 * @param string $scenario Scenario slug.
	 * @return array
	 * @throws Exception When the scenario name is unknown.
	 */
	function cc_rest_cors_probe_scenario( $scenario ) {
		$evil    = 'https://evil.example';
		$builtin = 'https://v2.central.inmotionhosting.com';

		if ( 'ping' === $scenario ) {
			return array( 'ok' => true );
		}
		if ( 'unlisted' === $scenario ) {
			return cc_rest_cors_probe_serve( $evil, true );
		}
		if ( 'allowlisted' === $scenario || 'vary_allowlisted' === $scenario ) {
			return cc_rest_cors_probe_serve( $builtin, false );
		}
		if ( 'vary_unlisted' === $scenario ) {
			return cc_rest_cors_probe_serve( $evil, false );
		}
		if ( 'stored' === $scenario ) {
			return cc_rest_cors_probe_stored();
		}

		throw new Exception( 'Unknown CORS probe scenario.' );
	}

	/**
	 * Serve /bgc/v1 for an Origin and return the header lines.
	 *
	 * @param string $origin   Origin header value.
	 * @param bool   $snapshot Whether to record headers just before the plugin runs.
	 * @return array
	 */
	function cc_rest_cors_probe_serve( $origin, $snapshot ) {
		header_remove();
		$_SERVER['HTTP_ORIGIN']    = $origin;
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$before = null;
		if ( $snapshot ) {
			add_filter(
				'rest_pre_serve_request',
				function ( $served ) use ( &$before ) {
					$before = headers_list();
					return $served;
				},
				PHP_INT_MAX - 1
			);
		}

		ob_start();
		rest_get_server()->serve_request( '/bgc/v1' );
		ob_end_clean();

		$headers = headers_list();
		if ( $snapshot ) {
			remove_all_filters( 'rest_pre_serve_request', PHP_INT_MAX - 1 );
		}

		return array(
			'headers' => $headers,
			'before'  => $before,
		);
	}

	/**
	 * Rebuild configs from a stored option, then report CORS for those origins.
	 *
	 * @return array
	 */
	function cc_rest_cors_probe_stored() {
		$not_portal = 'https://not-a-central-portal.example';
		$brand      = 'https://brand-not-central.example';
		$stored     = array(
			'central_url' => $not_portal,
			'branding'    => array(
				'Test Brand' => array(
					'central_url' => $brand,
				),
			),
		);

		update_option( 'bg_connect_configs', $stored );
		add_filter(
			'boldgrid_connect_config_setup_configs',
			function ( $configs ) use ( $stored ) {
				if ( ! empty( $stored['central_url'] ) ) {
					$configs['central_url'] = $stored['central_url'];
				}
				if ( ! empty( $stored['branding'] ) && is_array( $stored['branding'] ) ) {
					$existing            = ( ! empty( $configs['branding'] ) && is_array( $configs['branding'] ) ) ? $configs['branding'] : array();
					$configs['branding'] = array_merge( $existing, $stored['branding'] );
				}
				return $configs;
			},
			20
		);

		$config = new Central_Connect_Config();
		$config->setup_configs();
		$configs = Central_Connect_Service::get( 'configs' );

		$report = array(
			'central_url' => isset( $configs['central_url'] ) ? $configs['central_url'] : '',
			'brand_url'   => '',
			'not_portal'  => cc_rest_cors_probe_serve( $not_portal, false ),
			'brand'       => cc_rest_cors_probe_serve( $brand, false ),
			'builtin'     => cc_rest_cors_probe_serve( 'https://v2.central.inmotionhosting.com', false ),
		);
		if ( ! empty( $configs['branding']['Test Brand']['central_url'] ) ) {
			$report['brand_url'] = $configs['branding']['Test Brand']['central_url'];
		}

		remove_all_filters( 'boldgrid_connect_config_setup_configs', 20 );
		delete_option( 'bg_connect_configs' );
		$config->setup_configs();

		return $report;
	}
}

if ( ! defined( 'ABSPATH' ) ) {
	cc_rest_cors_probe_boot();
}

cc_rest_cors_probe_dispatch();
