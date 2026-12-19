<?php
/**
 * Locally generated, non-production launch-grant fixtures.
 *
 * @package Central_Connect
 */

/**
 * Builds valid fixtures with selective claim and header overrides.
 */
final class Central_Connect_Launch_Grant_Fixture {

	/**
	 * Ephemeral RSA signing key.
	 *
	 * @var resource|OpenSSLAsymmetricKey
	 */
	private $key;

	/**
	 * Build a fresh 2048-bit RSA key pair.
	 */
	public function __construct() {
		$this->key = openssl_pkey_new(
			array(
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
				'private_key_bits' => 2048,
			)
		);
	}

	/**
	 * Make a site configuration.
	 *
	 * @param string $replay_dir Replay fixture directory.
	 * @param int    $wp_user_id Local mapped administrator ID.
	 * @return array
	 */
	public function config( string $replay_dir, int $wp_user_id = 1 ): array {
		return array(
			'issuer'         => 'https://issuer.example',
			'audience'       => 'https://example.org/install',
			'environment_id' => 'env-1',
			'account_id'     => '10042',
			'keys'           => array( 'test-key' => openssl_pkey_get_details( $this->key )['key'] ),
			'replay_dir'     => $replay_dir,
			'wp_user_id'     => $wp_user_id,
		);
	}

	/**
	 * Sign a grant with the fixture key.
	 *
	 * @param array $claims Claim overrides.
	 * @param array $headers JOSE header overrides.
	 * @return string
	 */
	public function grant( array $claims = array(), array $headers = array() ): string {
		$iat   = $claims['iat'] ?? time();
		$input = self::encode(
			json_encode(
				$headers + array(
					'typ' => 'central-launch+jwt',
					'alg' => 'RS256',
					'kid' => 'test-key',
				)
			)
		) . '.' . self::encode(
			json_encode(
				$claims + array(
					'iss'            => 'https://issuer.example',
					'aud'            => 'https://example.org/install',
					'sub'            => '10042',
					'environment_id' => 'env-1',
					'scope'          => 'wp-admin',
					'jti'            => self::encode( random_bytes( 32 ) ),
					'iat'            => $iat,
					'exp'            => $iat + 60,
				)
			)
		);
		openssl_sign( $input, $sig, $this->key, OPENSSL_ALGO_SHA256 );

		return $input . '.' . self::encode( $sig );
	}

	/**
	 * Encode bytes as unpadded base64url.
	 *
	 * @param string $data Bytes to encode.
	 * @return string
	 */
	public static function encode( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	/**
	 * Create a protected directory to test replay storage.
	 *
	 * @return string
	 */
	public static function replay_dir(): string {
		$dir = realpath( sys_get_temp_dir() ) . '/cc-grants-' . bin2hex( random_bytes( 8 ) );
		mkdir( $dir, 0700 );
		return $dir;
	}

	/**
	 * Delete an isolated test replay directory and its entries.
	 *
	 * @param string $dir Fixture directory.
	 */
	public static function remove_replay_dir( string $dir ): void {
		foreach ( new FilesystemIterator( $dir ) as $entry ) {
			if ( $entry->isDir() ) {
				rmdir( $entry->getPathname() );
			} else {
				unlink( $entry->getPathname() );
			}
		}
		rmdir( $dir );
	}
}
