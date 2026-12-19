<?php
/**
 * Offline verification and one-time redemption of Central launch grants.
 *
 * @package Central_Connect
 */

namespace Central\Connect\Authentication;

/**
 * Shared verifier for WordPress and Cloud Apps. No WordPress bootstrap required.
 */
final class LaunchGrant {

	private const MAX_GRANT_BYTES = 8192;
	private const LIFETIME        = 60;
	private const CLOCK_SKEW      = 5;
	private const REPLAY_BUFFER   = 120;
	private const REPLAY_CAPACITY = 4096;
	private const SCOPES          = array( 'wp-admin', 'files', 'database', 'goaccess', 'w3tc-status', 'w3tc-enable', 'w3tc-remove' );
	private const TYPE            = 'central-launch+jwt';

	/**
	 * Identify a launch credential for rejection by a legacy token consumer.
	 * This only classifies the wire type; it does not authenticate the credential.
	 *
	 * @param string $grant Potential compact JWS.
	 * @return bool
	 */
	public static function isLaunchCredential( string $grant ): bool {
		if ( strlen( $grant ) > self::MAX_GRANT_BYTES ) {
			return false;
		}
		$segments = explode( '.', $grant, 4 );
		return 3 === count( $segments ) && self::TYPE === ( self::decodeObject( $segments[0] )['typ'] ?? null );
	}

	/**
	 * Verify the signed grant against trusted site configuration and consume it once.
	 *
	 * @param string $grant Compact RS256 JWS.
	 * @param array  $config Trusted site configuration, never request-derived.
	 * @param string $scope Scope selected by the local handler, not the caller.
	 * @return bool Whether the grant was verified and atomically consumed.
	 */
	public static function redeem( string $grant, array $config, string $scope ): bool {
		if ( ! in_array( $scope, self::SCOPES, true ) || strlen( $grant ) > self::MAX_GRANT_BYTES
			|| ! function_exists( 'openssl_verify' ) ) {
			return false;
		}

		$segments = explode( '.', $grant, 4 );
		if ( 3 !== count( $segments ) ) {
			return false;
		}

		list( $protected, $payload, $signature ) = $segments;

		$header = self::decodeObject( $protected );
		$kid    = $header['kid'] ?? null;
		if ( 3 !== count( $header ) || self::TYPE !== ( $header['typ'] ?? null )
			|| 'RS256' !== ( $header['alg'] ?? null ) || ! is_string( $kid ) || '' === $kid ) {
			return false;
		}

		$keys = $config['keys'] ?? null;
		$pem  = is_array( $keys ) ? ( $keys[ $kid ] ?? null ) : null;
		$sig  = self::decodeBase64Url( $signature );
		if ( ! is_string( $pem ) || false === $sig
			|| ! preg_match( '/\A-----BEGIN (?:RSA )?PUBLIC KEY-----\r?\n/', $pem ) ) {
			return false;
		}

		$key     = openssl_pkey_get_public( $pem );
		$details = false !== $key ? openssl_pkey_get_details( $key ) : false;
		if ( false === $details || OPENSSL_KEYTYPE_RSA !== $details['type'] || $details['bits'] < 2048
			|| 1 !== openssl_verify( $protected . '.' . $payload, $sig, $key, OPENSSL_ALGO_SHA256 ) ) {
			return false;
		}

		$claims   = self::decodeObject( $payload );
		$audience = $config['audience'] ?? null;
		if ( 8 !== count( $claims ) || ( $claims['scope'] ?? null ) !== $scope || ! self::isHttpsBase( $audience ) ) {
			return false;
		}

		$bindings = array(
			'iss'            => 'issuer',
			'aud'            => 'audience',
			'environment_id' => 'environment_id',
			'sub'            => 'account_id',
		);
		foreach ( $bindings as $claim => $setting ) {
			$expected = $config[ $setting ] ?? null;
			$actual   = $claims[ $claim ] ?? null;
			if ( ! is_string( $expected ) || '' === $expected || ! is_string( $actual ) || ! hash_equals( $expected, $actual ) ) {
				return false;
			}
		}

		$iat = $claims['iat'] ?? null;
		$exp = $claims['exp'] ?? null;
		$jti = $claims['jti'] ?? null;
		$id  = is_string( $jti ) && 43 === strlen( $jti ) ? self::decodeBase64Url( $jti ) : false;
		if ( ! is_int( $iat ) || ! is_int( $exp ) || false === $id || 32 !== strlen( $id )
			|| ! self::isCurrent( $iat, $exp ) ) {
			return false;
		}

		return self::consume( $config['replay_dir'] ?? null, hash( 'sha256', $id ), $iat, $exp );
	}

	/**
	 * Check the configured base URL. Compare its original bytes; do not normalize it.
	 *
	 * @param mixed $url Configured WordPress base URL.
	 * @return bool
	 */
	private static function isHttpsBase( $url ): bool {
		if ( ! is_string( $url ) || 0 !== strpos( $url, 'https://' ) || '/' === substr( $url, -1 )
			|| false === filter_var( $url, FILTER_VALIDATE_URL ) || false !== strpos( $url, '\\' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Shared verifier runs independently of WordPress.
		$parts = parse_url( $url );

		return ! empty( $parts['host'] ) && strtolower( $parts['host'] ) === $parts['host']
			&& ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) && ! isset( $parts['query'] ) && ! isset( $parts['fragment'] );
	}

	/**
	 * Decode a JSON object in an unpadded, canonical base64url JWS segment.
	 *
	 * @param string $segment Encoded segment.
	 * @return array
	 */
	private static function decodeObject( string $segment ): array {
		$json   = self::decodeBase64Url( $segment );
		$object = false === $json ? null : json_decode( $json, false, 4 );
		return $object instanceof \stdClass ? (array) $object : array();
	}

	/**
	 * Decode without allowing alternate encodings of the same bytes.
	 *
	 * @param string $segment Encoded segment.
	 * @return string|false
	 */
	private static function decodeBase64Url( string $segment ) {
		if ( ! preg_match( '/\A[A-Za-z0-9_-]+\z/', $segment ) ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Fixed JWS wire encoding.
		$decoded = base64_decode( strtr( $segment, '-_', '+/' ), true );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Check canonical JWS encoding.
		return false !== $decoded && rtrim( strtr( base64_encode( $decoded ), '+/', '-_' ), '=' ) === $segment ? $decoded : false;
	}

	/**
	 * Check the exact lifetime, with five seconds of clock tolerance at either end.
	 *
	 * @param int $iat Issued-at timestamp.
	 * @param int $exp Expiration timestamp.
	 * @return bool
	 */
	private static function isCurrent( int $iat, int $exp ): bool {
		$now = time();
		return $iat > 0 && $iat <= $now + self::CLOCK_SKEW
			&& $exp === $iat + self::LIFETIME && $exp > $now - self::CLOCK_SKEW;
	}

	/**
	 * Serialize cleanup and redemption across PHP workers on a shared filesystem.
	 *
	 * @param mixed  $directory Trusted, pre-provisioned replay directory.
	 * @param string $digest Fixed-size lowercase hex digest of the decoded JTI.
	 * @param int    $iat Issued-at timestamp.
	 * @param int    $exp Expiration timestamp.
	 * @return bool
	 */
	private static function consume( $directory, string $digest, int $iat, int $exp ): bool {
		if ( ! is_string( $directory ) || '' === $directory || '/' !== $directory[0] || false !== strpos( $directory, "\0" ) ) {
			return false;
		}
		// These are local POSIX filesystem operations, not WordPress filesystem transports.
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		$dir  = realpath( $directory );
		$mode = false !== $dir ? @fileperms( $dir ) : false;
		if ( rtrim( $directory, '/' ) !== $dir || false === $mode || ! is_dir( $dir ) || 0 !== ( $mode & 0007 ) ) {
			return false;
		}

		$lockPath = $dir . '/.central-launch-v1.lock';
		if ( is_link( $lockPath ) || ( file_exists( $lockPath ) && ! is_file( $lockPath ) ) ) {
			return false;
		}
		$lock = @fopen( $lockPath, 'c' );
		if ( false === $lock ) {
			return false;
		}

		try {
			if ( ! @flock( $lock, LOCK_EX ) || ! self::isCurrent( $iat, $exp ) ) {
				return false;
			}
			$entries = @opendir( $dir );
			if ( false === $entries ) {
				return false;
			}

			$now     = time();
			$seen    = 0;
			$expired = array();
			try {
				// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Iterate until readdir reports end of directory.
				while ( false !== ( $name = readdir( $entries ) ) ) {
					if ( in_array( $name, array( '.', '..', '.central-launch-v1.lock' ), true ) ) {
						continue;
					}
					if ( ++$seen > self::REPLAY_CAPACITY
						|| ! preg_match( '/\Acentral-launch-v1-([1-9][0-9]{0,11})-([a-f0-9]{64})\z/', $name, $match ) ) {
						return false;
					}
					if ( (int) $match[1] < $now ) {
						$expired[] = $name;
					} elseif ( hash_equals( $digest, $match[2] ) ) {
						return false;
					}
				}
			} finally {
				closedir( $entries );
			}

			// Remove only expired markers, after enumeration, while retaining the lock.
			foreach ( $expired as $name ) {
				if ( ! @rmdir( $dir . '/' . $name ) ) {
					return false;
				}
				--$seen;
			}

			return $seen < self::REPLAY_CAPACITY && self::isCurrent( $iat, $exp )
				&& @mkdir( $dir . '/central-launch-v1-' . ( $exp + self::CLOCK_SKEW + self::REPLAY_BUFFER ) . '-' . $digest, 0700 );
		} finally {
			// Closing releases the lock; the lock file must not be deleted or replaced.
			fclose( $lock );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
	}
}
