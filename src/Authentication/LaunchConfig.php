<?php
/**
 * Site-owned configuration for signed Central operations.
 *
 * @package Central_Connect
 */

namespace Central\Connect\Authentication;

/** Load the trust file from the local WordPress configuration, never the request. */
final class LaunchConfig {

	/**
	 * Read a bounded JSON object from the trusted, local wp-config.php setting.
	 *
	 * @return array
	 */
	public static function load(): array {
		$path = defined( 'CENTRAL_LAUNCH_CONFIG' ) ? CENTRAL_LAUNCH_CONFIG : null;
		if ( ! is_string( $path ) || '' === $path || '/' !== $path[0] || false !== strpos( $path, "\0" ) ) {
			return array();
		}

		$local = realpath( $path );
		if ( false === $local || ! is_file( $local ) ) {
			return array();
		}

		// Read one extra byte so oversized files fail closed rather than using a truncated prefix.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors
		$json = @file_get_contents( $local, false, null, 0, 65537 );
		if ( false === $json || strlen( $json ) > 65536 ) {
			return array();
		}

		$config = json_decode( $json, false, 8 );
		if ( ! ( $config instanceof \stdClass ) || ! ( ( $config->keys ?? null ) instanceof \stdClass ) ) {
			return array();
		}

		$config->keys = (array) $config->keys;
		return (array) $config;
	}
}
