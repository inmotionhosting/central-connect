<?php
/**
 * File: class-central-connect-login.php
 *
 * Login support functionality.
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
 * Class: Central_Connect_Login
 *
 * Login support functionality.
 *
 * @since      1.0.0
 * @package    Central_Connect
 * @author     InMotion Hosting <central-dev@inmotionhosting.com>
 *
 * phpcs:disable WordPress.VIP
 */
class Central_Connect_Login {
	/**
	 * Run hooks for login support.
	 *
	 * @since 1.0.0
	 *
	 * @see Boldgrid_Connect_Login::authenticate()
	 *
	 * @global $pagenow The current page/script filename, according to WordPress.
	 */
	public function setup() {
		$login = $this;

		add_action(
			'init',
			function () use ( $login ) {
				global $pagenow;

				if ( 'wp-login.php' === $pagenow && ( defined( 'CENTRAL_LAUNCH_CONFIG' ) || get_option( 'boldgrid_api_key' ) ) ) {
					$login->authenticate();
				}
			},
			20
		);
	}

	/**
	 * Get the user to login.
	 *
	 * @since 1.0.0
	 *
	 * @see get_users()
	 * @see is_wp_error()
	 *
	 * @return WP_User|false
	 */
	public function get_user() {
		$args = array(
			'role'   => 'administrator',
			'order'  => 'DESC',
			'number' => 2,
		);

		$users = get_users( $args );

		return ! empty( $users ) && ! is_wp_error( $users ) ? $users[0] : false;
	}

	/**
	 * Login to the users WordPress based on remote authentication.
	 *
	 * @since 1.0.0
	 *
	 * @see user_admin_url()
	 * @see is_user_logged_in()
	 * @see wp_safe_redirect()
	 * @see Boldgrid_Connect_Login::get_user()
	 * @see Boldgrid_Connect_Login::remote_validate()
	 * @see Boldgrid_Connect_Login::login()
	 * @see wp_redirect()
	 */
	public function authenticate() {
		// Presence enables signed mode, even when provisioning is broken. Never downgrade to browser tokens.
		if ( defined( 'CENTRAL_LAUNCH_CONFIG' ) ) {
			$this->authenticate_launch_grant();
			return;
		}

		/**
		 * This wp-login.php flow is authenticated by the Central token
		 * (validated below), not by a WordPress nonce.
		 */
		// phpcs:disable WordPress.Security.NonceVerification.Recommended

		// Authentication parameters.
		$token        = ! empty( $_REQUEST['token'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['token'] ) ) : null;
		$redirect_url = ! empty( $_REQUEST['redirect_url'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_url'] ) ) : user_admin_url();

		if ( is_user_logged_in() && $token ) {
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$valid = false;

		if ( $token ) {
			$user = $this->get_user();
			if ( ! empty( $_REQUEST['environment_id'] ) ) {
				$environment_id = sanitize_text_field( wp_unslash( $_REQUEST['environment_id'] ) );
				$tokenValidator = new \Central\Connect\Authentication\Token();
				if ( ! empty( $_REQUEST['has_access_token'] ) ) {
					// Same per-client failure limit as the X-BGC-Auth REST header.
					$user  = $tokenValidator->authenticateAccessToken( $token );
					$valid = $user instanceof \WP_User && ! empty( $user->ID );

					// Validate an environment auth code remotely.
				} else {
					$valid = $user && $tokenValidator->remoteValidate( $token, $environment_id );

					/**
					 * Remember the environment Central just confirmed, exactly as
					 * the REST auth route does, so a site that only ever signs in
					 * through the browser is not left on a stale environment id.
					 */
					if ( $valid ) {
						\Central\Connect\Option\Connect::update( 'environment_id', $environment_id );
					}
				}

				// Verify the site token.
			} else {
				$valid = $user && $this->remote_validate( $token );
			}

			// Log the user in.
			if ( $valid ) {
				$this->login( $user, $redirect_url );
			}
		}

		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! $valid && $token ) {
			wp_redirect( 'wp-login.php' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- fixed same-site path.
			exit;
		}
	}

	/**
	 * Redeem a signed grant posted to wp-login.php. Other requests continue through stock WordPress.
	 */
	private function authenticate_launch_grant() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The signed, single-use grant authenticates this cross-site POST.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compare the request method exactly; never use it elsewhere.
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! array_key_exists( 'central_launch_grant', $_POST ) ) {
			return;
		}

		// Do not sanitize/normalize credential bytes. The verifier checks the strict wire format.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$grant = is_string( $_POST['central_launch_grant'] ) ? wp_unslash( $_POST['central_launch_grant'] ) : null;
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only literal selectors are recognized, never redirect to input.
		$destination = $_POST['destination'] ?? null;
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		nocache_headers();

		$config = is_ssl() && null !== $grant ? $this->load_launch_config() : array();
		$id     = $config['wp_user_id'] ?? null;
		$user   = is_int( $id ) && $id > 0 ? get_user_by( 'id', $id ) : false;
		if ( ! ( $user instanceof \WP_User ) || ! user_can( $user, 'manage_options' )
			|| ( is_multisite() && ! is_user_member_of_blog( $user->ID ) )
			|| ! \Central\Connect\Authentication\LaunchGrant::redeem( $grant, $config, 'wp-admin' ) ) {
			wp_die( esc_html__( 'Central sign-in could not be completed.', 'central-connect' ), '', array( 'response' => 401 ) );
			return;
		}

		$this->login( $user, $config['audience'] . $this->launch_admin_path( $destination, $user ), true );
	}

	/**
	 * Resolve Optimize to a native WordPress screen without requiring the legacy REST exchange.
	 *
	 * @param mixed    $destination WordPress screen selector from the launch form.
	 * @param \WP_User $user        Administrator bound to the signed grant.
	 * @return string Fixed path relative to the configured site.
	 */
	private function launch_admin_path( $destination, $user ) {
		if ( ! in_array( $destination, array( 'w3tc-setup', 'w3tc-manage' ), true ) || ! user_can( $user, 'activate_plugins' ) ) {
			return '/wp-admin/';
		}

		$manage_path = '/wp-admin/plugins.php?s=W3%20Total%20Cache';
		if ( 'w3tc-manage' === $destination ) {
			return $manage_path;
		}

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$plugin = 'w3-total-cache/w3-total-cache.php';
		if ( array_key_exists( $plugin, get_plugins() ) ) {
			return is_plugin_active( $plugin ) ? '/wp-admin/admin.php?page=w3tc_setup_guide' : $manage_path;
		}

		return user_can( $user, 'install_plugins' )
			? '/wp-admin/plugin-install.php?tab=search&type=term&s=w3-total-cache'
			: $manage_path;
	}

	/**
	 * Read a bounded JSON object from the trusted, local wp-config.php setting.
	 *
	 * @return array
	 */
	private function load_launch_config() {
		$path = CENTRAL_LAUNCH_CONFIG;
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

	/**
	 * Log the user in.
	 *
	 * @since 1.0.0
	 *
	 * @see wp_clear_auth_cookie()
	 * @see wp_set_current_user()
	 * @see wp_set_auth_cookie()
	 * @see wp_safe_redirect()
	 *
	 * @param Wp_User $user          WordPress user object.
	 * @param string  $redirect_url  URL address for redirection.
	 * @param bool    $signed_launch Whether to issue a short, HTTPS-only browser session.
	 */
	protected function login( $user, $redirect_url, $signed_launch = false ) {
		wp_clear_auth_cookie();
		wp_set_current_user( $user->ID );
		if ( $signed_launch ) {
			$limit  = static function ( $duration ) {
				return min( (int) $duration, 30 * MINUTE_IN_SECONDS );
			};
			$secure = static function () {
				return true;
			};
			add_filter( 'auth_cookie_expiration', $limit, PHP_INT_MAX );
			add_filter( 'secure_auth_cookie', $secure, PHP_INT_MAX );
			add_filter( 'secure_logged_in_cookie', $secure, PHP_INT_MAX );
			try {
				wp_set_auth_cookie( $user->ID, false, true );
			} finally {
				remove_filter( 'auth_cookie_expiration', $limit, PHP_INT_MAX );
				remove_filter( 'secure_auth_cookie', $secure, PHP_INT_MAX );
				remove_filter( 'secure_logged_in_cookie', $secure, PHP_INT_MAX );
			}
		} else {
			wp_set_auth_cookie( $user->ID, true );
		}
		wp_safe_redirect( $redirect_url, $signed_launch ? 303 : 302 );
		exit;
	}

	/**
	 * Make API call to validate.
	 *
	 * @since 1.0.0
	 *
	 * @see Boldgrid_Connect_Service::get()
	 * @see wp_remote_post()
	 * @see wp_remote_retrieve_response_code()
	 * @see wp_remote_retrieve_body()
	 *
	 * @param  string $token Login token.
	 * @return bool
	 */
	public function remote_validate( $token ) {
		if ( defined( 'CENTRAL_LAUNCH_CONFIG' ) ) {
			return false;
		}

		/**
		 * Same guard as the environment-token path: this is reachable by any
		 * visitor through wp-login.php, so never contact Central for a site
		 * that has no API key, for a malformed token, for a caller outside the
		 * `central_connect_auth_allowed_ips` allowlist, or past the rate limit.
		 */
		$siteKey = get_option( 'boldgrid_api_key' );
		if ( ! is_string( $siteKey ) || '' === trim( $siteKey, " \n\r\t\v\0" ) ) {
			return false;
		}

		if ( ! \Central\Connect\Authentication\Token::isWellFormedToken( $token ) ) {
			return false;
		}

		$tokenHelper = new \Central\Connect\Authentication\Token();
		if ( is_wp_error( $tokenHelper->checkAllowedCaller() ) ) {
			return false;
		}

		if ( is_wp_error( $tokenHelper->throttleRemoteValidation() ) ) {
			return false;
		}

		\Central\Connect\Authentication\Token::doRemoteValidateAction();

		$configs = \Central_Connect_Service::get( 'configs' );
		$url     = $configs['asset_server'] . $configs['ajax_calls']['verify_site_token'];
		$args    = array(
			'method'  => 'POST',
			'body'    => array(
				'key'   => $siteKey,
				'token' => $token,
			),
			'timeout' => 10,
		);

		$response  = wp_remote_post( $url, $args );
		$http_code = wp_remote_retrieve_response_code( $response );
		$body      = json_decode( wp_remote_retrieve_body( $response ), true );

		$valid = 200 === $http_code && ! empty( $body['validated'] );
		if ( $valid ) {
			$tokenHelper->releaseRemoteValidation();
		}

		return $valid;
	}
}
