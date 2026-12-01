<?php
/**
 * File: class-central-connect-config.php
 *
 * Defines configuration properties of the plugin.
 *
 * @link       https://www.inmotionhosting.com
 * @since      1.0.0
 *
 * @package    Central_Connect
 * @subpackage Central_Connect/includes
 * @copyright  InMotionHosting.com
 * @version    $Id$
 * @author     InMotion Hosting <central-dev@inmotionhosting.com>
 */

/**
 * Class: Central_Connect_Config.
 *
 * @since 1.0.0
 */
class Central_Connect_Config {
	/**
	 * File-based configs, without the stored bg_connect_configs option.
	 *
	 * The setup_configs() method applies boldgrid_connect_config_setup_configs, and that
	 * filter copies central_url out of the writable option. CORS must not use
	 * that copy. This method reads only the shipped file and config.local.php.
	 *
	 * @since 2.1.0
	 *
	 * @return array
	 */
	public static function default_configs() {
		if ( ! defined( 'WPINC' ) || ! defined( 'CENTRAL_CONNECT_PATH' ) ) {
			return array();
		}

		$configs = include CENTRAL_CONNECT_PATH . '/includes/config/config.plugin.php';
		if ( ! is_array( $configs ) ) {
			$configs = array();
		}

		$local_config_path = CENTRAL_CONNECT_PATH . '/includes/config/config.local.php';
		if ( is_readable( $local_config_path ) ) {
			$configs_local = include $local_config_path;
			if ( is_array( $configs_local ) ) {
				$configs = array_merge( $configs, $configs_local );
			}
		}

		return $configs;
	}

	/**
	 * Setup the configuration.
	 *
	 * @since 1.0.0
	 *
	 * @see Central_Connect_Service::register()
	 *
	 * @global $wp_filesystem.
	 */
	public function setup_configs() {
		require_once ABSPATH . '/wp-admin/includes/file.php';
		WP_Filesystem();
		global $wp_filesystem;

		// Set the initial configs for those who can't wait.
		$configs = include CENTRAL_CONNECT_PATH . '/includes/config/config.plugin.php';

		// If there are local config overrides, then merge them in.
		$local_config_path = CENTRAL_CONNECT_PATH . '/includes/config/config.local.php';

		if ( $wp_filesystem->exists( $local_config_path ) ) {
			$configs_local = include $local_config_path;

			$configs = array_merge( $configs, $configs_local );
		}

		/**
		 * Allow users to filter the configuration.
		 *
		 * @since 1.0.0
		 *
		 * @param array $configs Configuration array.
		 */
		$configs = apply_filters( 'boldgrid_connect_config_setup_configs', $configs );

		Central_Connect_Service::register( 'configs', $configs );
	}
}
