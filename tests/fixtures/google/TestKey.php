<?php
/**
 * Test key material (SPEC §12): a service-account JSON built at run time from a key made per run. Dev only; tests/ never ships.
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use Performant\ContentDecayAlerts\Google\Credentials;

/**
 * Builds the JSON of a service-account key file, so no complete key is committed.
 */
final class TestKey {

	const CLIENT_EMAIL = 'decay-lab@decay-lab.iam.gserviceaccount.com';

	/**
	 * The service-account JSON, with fields replaced by $override; a null value removes the field.
	 *
	 * @param array $override Field name => value, or null to remove it.
	 * @return string
	 */
	public static function json( array $override = array() ): string {
		$fields = array_merge( self::fields(), $override );
		return wp_json_encode( array_filter( $fields, static fn( $value ) => null !== $value ) );
	}

	/**
	 * An RSA private key made once per test run, as PEM text. Nothing is committed, so the repo holds no key material.
	 *
	 * @return string
	 */
	public static function private_key(): string {
		static $pem = null;
		if ( null === $pem ) {
			$key = openssl_pkey_new( array( 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048 ) );
			if ( false === $key || ! openssl_pkey_export( $key, $pem ) ) {
				throw new \RuntimeException( 'openssl could not make a test key.' );
			}
		}
		return (string) $pem;
	}

	/**
	 * Every field of a service-account key file.
	 *
	 * @return array
	 */
	private static function fields(): array {
		return array(
			'type'                        => 'service_account',
			'project_id'                  => 'decay-lab',
			'private_key_id'              => 'decay-lab-test-key',
			'private_key'                 => self::private_key(),
			'client_email'                => self::CLIENT_EMAIL,
			'client_id'                   => '100000000000000000000',
			'auth_uri'                    => 'https://accounts.google.com/o/oauth2/auth',
			'token_uri'                   => Credentials::TOKEN_URI,
			'auth_provider_x509_cert_url' => 'https://www.googleapis.com/oauth2/v1/certs',
			'client_x509_cert_url'        => 'https://www.googleapis.com/robot/v1/metadata/x509/decay-lab%40decay-lab.iam.gserviceaccount.com',
			'universe_domain'             => 'googleapis.com',
		);
	}
}
