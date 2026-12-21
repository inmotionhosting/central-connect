<?php
/**
 * Signed, site-local W3 Total Cache management.
 *
 * @package Central_Connect
 */

namespace Central\Connect\Plugin;

use Central\Connect\Authentication\LaunchConfig;
use Central\Connect\Authentication\LaunchGrant;

/** Allows only the fixed Optimize operations, without creating a WordPress session. */
final class Optimize {

	private const PLUGIN      = 'w3-total-cache/w3-total-cache.php';
	private const PACKAGE_URL = 'https://downloads.wordpress.org/plugin/w3-total-cache.latest-stable.zip';
	private const ACTIONS     = array(
		'status' => 'w3tc-status',
		'enable' => 'w3tc-enable',
		'remove' => 'w3tc-remove',
	);

	/** Register only on managed sites with locally provisioned trust. */
	public function register(): void {
		add_action(
			'rest_api_init',
			function () {
				if ( defined( 'CENTRAL_LAUNCH_CONFIG' ) ) {
					register_rest_route(
						'bgc/v1',
						'/optimize',
						array(
							'methods'             => 'POST',
							'permission_callback' => array( $this, 'authorize' ),
							'callback'            => array( $this, 'run' ),
						)
					);
				}
			}
		);
	}

	/**
	 * Bind the signed grant to this action and the site-owned plugin administrator.
	 *
	 * @param \WP_REST_Request $request WordPress REST request.
	 * @return true|\WP_Error
	 */
	public function authorize( \WP_REST_Request $request ) {
		$body   = $request->get_json_params();
		$action = $body['action'] ?? null;
		$grant  = $body['grant'] ?? null;
		if ( ! is_array( $body ) || 2 !== count( $body ) || ! is_string( $action )
			|| ! isset( self::ACTIONS[ $action ] ) || ! is_string( $grant ) ) {
			return $this->error( 'invalid_optimize_request', 'A signed Optimize action is required.', 400 );
		}

		$config = is_ssl() ? LaunchConfig::load() : array();
		$id     = $config['wp_user_id'] ?? null;
		$user   = is_int( $id ) && $id > 0 ? get_user_by( 'id', $id ) : false;
		if ( ! ( $user instanceof \WP_User ) || ! user_can( $user, 'manage_options' )
			|| ! user_can( $user, 'activate_plugins' )
			|| ( is_multisite() && ! is_user_member_of_blog( $user->ID ) )
			|| ! LaunchGrant::redeem( $grant, $config, self::ACTIONS[ $action ] ) ) {
			return $this->error( 'optimize_unauthorized', 'Central Optimize authorization failed.', 401 );
		}

		// Attributes are supplied by the REST server, not by request parameters.
		$request->set_attributes( array_merge( $request->get_attributes(), array( 'central_optimize_user' => $user ) ) );
		return true;
	}

	/**
	 * Apply one authorized operation without minting a general REST token or cookie.
	 *
	 * @param \WP_REST_Request $request Request authorized by the permission callback.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function run( \WP_REST_Request $request ) {
		$user = $request->get_attributes()['central_optimize_user'] ?? null;
		if ( ! ( $user instanceof \WP_User ) ) {
			return $this->error( 'optimize_unauthorized', 'Central Optimize authorization failed.', 401 );
		}

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$action = $request->get_json_params()['action'];
		if ( 'status' !== $action ) {
			if ( is_multisite() ) {
				return $this->error( 'optimize_multisite', 'Manage plugins in WordPress Network Admin.', 403 );
			}

			$previous = get_current_user_id();
			wp_set_current_user( $user->ID );
			try {
				$result = $this->mutate( $action );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			} finally {
				wp_set_current_user( $previous );
			}
		}

		$response = new \WP_REST_Response( $this->status() );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Return only the state the Portal needs.
	 *
	 * @return array{installed: bool, active: bool}
	 */
	private function status(): array {
		wp_cache_delete( 'plugins', 'plugins' );
		$installed = array_key_exists( self::PLUGIN, get_plugins() );
		return array(
			'installed' => $installed,
			'active'    => $installed && is_plugin_active( self::PLUGIN ),
		);
	}

	/**
	 * Serialize Central mutations and never accept a plugin file or package URL from the caller.
	 *
	 * @param string $action Verified operation.
	 * @return true|\WP_Error
	 */
	private function mutate( string $action ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		if ( ! \WP_Upgrader::create_lock( 'central_w3tc', 300 ) ) {
			return $this->error( 'optimize_busy', 'A W3 Total Cache change is already running.', 409 );
		}
		try {
			$state = $this->status();
			if ( 'enable' === $action && ! $state['active'] ) {
				if ( ! $state['installed'] ) {
					if ( ! current_user_can( 'install_plugins' ) || 'direct' !== get_filesystem_method() ) {
						return $this->error( 'optimize_permissions', 'Install W3 Total Cache in WordPress Admin.', 403 );
					}

					$upgrader = new \Plugin_Upgrader( new \WP_Ajax_Upgrader_Skin() );
					if ( true !== $upgrader->install( self::PACKAGE_URL ) || self::PLUGIN !== $upgrader->plugin_info() ) {
						return $this->error( 'optimize_install_failed', 'WordPress could not install W3 Total Cache.', 502 );
					}
				}

				if ( is_wp_error( activate_plugin( self::PLUGIN ) ) || ! is_plugin_active( self::PLUGIN ) ) {
					return $this->error( 'optimize_activate_failed', 'WordPress could not activate W3 Total Cache.', 502 );
				}
			} elseif ( 'remove' === $action && $state['installed'] ) {
				if ( ! current_user_can( 'delete_plugins' ) || 'direct' !== get_filesystem_method() ) {
					return $this->error( 'optimize_permissions', 'Remove W3 Total Cache in WordPress Admin.', 403 );
				}
				if ( $state['active'] ) {
					deactivate_plugins( self::PLUGIN );
				}
				if ( is_plugin_active( self::PLUGIN ) || true !== delete_plugins( array( self::PLUGIN ) ) || $this->status()['installed'] ) {
					return $this->error( 'optimize_remove_failed', 'WordPress could not remove W3 Total Cache.', 502 );
				}
			}

			return true;
		} finally {
			\WP_Upgrader::release_lock( 'central_w3tc' );
		}
	}

	/**
	 * Return a bounded error without leaking filesystem, installer, or grant data.
	 *
	 * @param string $code    Public error code.
	 * @param string $message Public message.
	 * @param int    $status  HTTP status.
	 * @return \WP_Error
	 */
	private function error( string $code, string $message, int $status ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
