<?php
/**
 * File: class-central-connect-service.php
 *
 * Handle services.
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
 * Class: Central_Connect_Service
 *
 * Handle services.
 *
 * @since      1.0.0
 */
abstract class Central_Connect_Service {
	/**
	 * Array of service objects.
	 *
	 * @since  1.0.0
	 * @access protected
	 *
	 * @var    array
	 */
	protected static $services;

	/**
	 * Register a service.
	 *
	 * Stores instance into an array.
	 *
	 * @since  1.0.0
	 *
	 * @param  string $name      Name of service.
	 * @param  mixed  $instance  Instance of service.
	 */
	public static function register( $name, $instance ) {
		self::$services[ $name ] = $instance;
	}

	/**
	 * Whether a service has been registered.
	 *
	 * The get() method indexes the service array and warns when the name is absent.
	 * Callers that can run before register() must use has() first.
	 *
	 * @since 2.1.0
	 *
	 * @param  string $name Name of Service.
	 * @return bool
	 */
	public static function has( $name ) {
		return is_array( self::$services ) && array_key_exists( $name, self::$services );
	}

	/**
	 * Get a service by name.
	 *
	 * @since  1.0.0
	 *
	 * @param  string $name Name of Service.
	 * @return mixed        Service Instance.
	 */
	public static function get( $name ) {
		return self::$services[ $name ];
	}
}
