<?php
/**
 * The access token for Google: a signed JWT exchanged for a token, cached for 55 minutes (SPEC F2 step 2 and 3, F3).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Google;

use WP_Error;

/**
 * Service-account flow of https://developers.google.com/identity/protocols/oauth2/service-account
 * No Google library: the JWT is built in PHP and signed with openssl_sign (SHA-256).
 * Only the fixed token address is contacted, and no message ever carries the key, the JWT or the token.
 */
final class Token {

	const GRANT_TYPE = 'urn:ietf:params:oauth:grant-type:jwt-bearer';

	/**
	 * Build and sign the JWT. No request is made.
	 *
	 * @param array{client_email: string, private_key: string} $key The stored key.
	 * @param int                                              $now Unix time of issue.
	 * @return string|WP_Error
	 */
	public static function jwt( array $key, int $now ): string|WP_Error {
		if ( ! Credentials::openssl_available() ) {
			return self::no_openssl();
		}

		$header = array(
			'alg' => 'RS256',
			'typ' => 'JWT',
		);
		$claims = array(
			'iss'   => $key['client_email'],
			'scope' => Credentials::SCOPE,
			'aud'   => Credentials::TOKEN_URI,
			'iat'   => $now,
			'exp'   => $now + 3600,
		);

		$unsigned  = self::encode( (string) wp_json_encode( $header ) ) . '.' . self::encode( (string) wp_json_encode( $claims ) );
		$signature = '';
		$private   = openssl_pkey_get_private( $key['private_key'] );
		if ( false === $private || ! openssl_sign( $unsigned, $signature, $private, OPENSSL_ALGO_SHA256 ) ) {
			return self::refused();
		}

		return $unsigned . '.' . self::encode( $signature );
	}

	/**
	 * The access token: from the cache, or a new one from Google.
	 *
	 * @param array{client_email: string, private_key: string} $key   The stored key.
	 * @param bool                                             $renew Ignore the cache.
	 * @return string|WP_Error
	 */
	public static function get( array $key, bool $renew = false ): string|WP_Error {
		if ( ! $renew ) {
			$cached = get_transient( Credentials::TOKEN_TRANSIENT );
			if ( is_array( $cached )
				&& is_string( $cached['token'] ?? null ) && '' !== $cached['token']
				&& ( $cached['for'] ?? null ) === $key['client_email'] ) {
				return $cached['token'];
			}
		}

		$jwt = self::jwt( $key, time() );
		if ( is_wp_error( $jwt ) ) {
			return $jwt;
		}

		$response = wp_safe_remote_post(
			Credentials::TOKEN_URI,
			array(
				'timeout'             => 15,
				'limit_response_size' => 2 * MB_IN_BYTES,
				'body'                => array(
					'grant_type' => self::GRANT_TYPE,
					'assertion'  => $jwt,
				),
			)
		);

		return self::read_answer( $response, $key['client_email'] );
	}

	/**
	 * Discard the cached token (after a 401, on Disconnect).
	 */
	public static function forget(): void {
		delete_transient( Credentials::TOKEN_TRANSIENT );
	}

	/**
	 * Turn Google's answer into a token (cached) or an error.
	 *
	 * @param array<string, mixed>|WP_Error $response The HTTP result.
	 * @param string                        $email    The key's client_email.
	 * @return string|WP_Error
	 */
	private static function read_answer( array|WP_Error $response, string $email ): string|WP_Error {
		if ( is_wp_error( $response ) ) {
			return self::unreachable( $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( in_array( $status, array( 400, 401, 403 ), true ) ) {
			return self::refused();
		}
		if ( 200 !== $status ) {
			return self::unreachable( 'HTTP ' . $status );
		}

		$body  = json_decode( wp_remote_retrieve_body( $response ), true );
		$token = is_array( $body ) ? ( $body['access_token'] ?? null ) : null;
		if ( ! is_string( $token ) || '' === $token ) {
			return self::unreachable( 'an answer without a token' );
		}

		set_transient(
			Credentials::TOKEN_TRANSIENT,
			array(
				'token' => $token,
				'for'   => $email,
			),
			55 * MINUTE_IN_SECONDS
		);
		return $token;
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $data Raw bytes.
	 * @return string
	 */
	private static function encode( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JWT encoding, not obfuscation.
	}

	/**
	 * Google refused the assertion or the key can't sign.
	 *
	 * @return WP_Error
	 */
	private static function refused(): WP_Error {
		return new WP_Error( 'perfdecay_token_refused', 'Google rejected this key (it may have been deleted or disabled)' );
	}

	/**
	 * Google could not be reached or answered something unusable.
	 *
	 * @param string $reason What went wrong, never secret.
	 * @return WP_Error
	 */
	private static function unreachable( string $reason ): WP_Error {
		return new WP_Error( 'perfdecay_token_unreachable', 'Could not reach Google: ' . $reason );
	}

	/**
	 * PHP can't sign without openssl.
	 *
	 * @return WP_Error
	 */
	private static function no_openssl(): WP_Error {
		return new WP_Error( 'perfdecay_no_openssl', "PHP's openssl extension is missing on this server, so the Google key can't be used. Ask your host to enable it." );
	}
}
