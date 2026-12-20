<?php
/**
 * The owner's Google service-account key: check it, store it, describe it without the secret, forget it (SPEC F2 steps 1 and 3).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Google;

use WP_Error;

/**
 * Holds only the two fields the plugin needs. The key is never printed, logged or sent anywhere but Google.
 */
final class Credentials {

	const TOKEN_URI = 'https://oauth2.googleapis.com/token';
	const SCOPE     = 'https://www.googleapis.com/auth/webmasters.readonly';

	const OPTION          = 'perfdecay_google_key';
	const PROPERTY_OPTION = 'perfdecay_google_property';
	const TOKEN_TRANSIENT = 'perfdecay_google_token';

	const MAX_BYTES = 16384;

	/**
	 * Set by tests to pretend openssl is missing; null means the real check.
	 *
	 * @internal
	 * @var bool|null
	 */
	private static $openssl_override = null;

	/**
	 * Test seam for the missing-openssl case. Pass null to restore the real check.
	 *
	 * @internal
	 * @param bool|null $available Whether openssl should count as available.
	 */
	public static function assume_openssl( ?bool $available ): void {
		self::$openssl_override = $available;
	}

	/**
	 * Whether PHP can sign the token request (the openssl extension is loaded).
	 *
	 * @return bool
	 */
	public static function openssl_available(): bool {
		if ( null !== self::$openssl_override ) {
			return self::$openssl_override;
		}
		return function_exists( 'openssl_sign' ) && function_exists( 'openssl_pkey_get_private' );
	}

	/**
	 * Check a key file's contents. The first failing check gives the reason; nothing is stored here.
	 *
	 * @param string $json The file's contents.
	 * @return array{client_email: string, private_key: string}|WP_Error
	 */
	public static function parse( string $json ): array|WP_Error {
		if ( ! self::openssl_available() ) {
			return self::refuse( "PHP's openssl extension is missing on this server, so the Google key can't be used. Ask your host to enable it.", 'perfdecay_no_openssl' );
		}
		if ( strlen( $json ) > self::MAX_BYTES ) {
			return self::refuse( 'This file is larger than 16 KB.' );
		}

		$key = json_decode( $json, true );
		if ( ! is_array( $key ) || ( $key['type'] ?? null ) !== 'service_account' ) {
			return self::refuse( 'This isn\'t a Google service-account key: the file\'s "type" must be "service_account".' );
		}

		return self::check_fields( $key );
	}

	/**
	 * Save the two fields, with autoload off (the key is a secret, STANDARDS §3.6).
	 *
	 * @param array{client_email: string, private_key: string} $key The result of parse().
	 */
	public static function store( array $key ): void {
		update_option( self::OPTION, $key, false );
	}

	/**
	 * The stored key, or null when none is saved or the saved value is malformed.
	 *
	 * @return array{client_email: string, private_key: string}|null
	 */
	public static function get(): ?array {
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) || ! is_string( $stored['client_email'] ?? null ) || ! is_string( $stored['private_key'] ?? null ) ) {
			return null;
		}
		return array(
			'client_email' => $stored['client_email'],
			'private_key'  => $stored['private_key'],
		);
	}

	/**
	 * The service account's address, or an empty string when no key is saved.
	 *
	 * @return string
	 */
	public static function client_email(): string {
		$key = self::get();
		return null === $key ? '' : $key['client_email'];
	}

	/**
	 * What REST, the screen, diagnostics and WP-CLI may show: whether a key is saved, and its address. Never the secret.
	 *
	 * @return array{connected_key: bool, client_email: string}
	 */
	public static function describe(): array {
		return array(
			'connected_key' => null !== self::get(),
			'client_email'  => self::client_email(),
		);
	}

	/**
	 * Delete the key, the chosen property and the cached token (Disconnect's data part, and uninstall).
	 */
	public static function forget(): void {
		delete_option( self::OPTION );
		delete_option( self::PROPERTY_OPTION );
		delete_transient( self::TOKEN_TRANSIENT );
	}

	/**
	 * Check the fields of a decoded key file, in the order of SPEC F2 step 1.
	 *
	 * @param array<string, mixed> $key The decoded file.
	 * @return array{client_email: string, private_key: string}|WP_Error
	 */
	private static function check_fields( array $key ): array|WP_Error {
		$client_email = $key['client_email'] ?? '';
		if ( ! is_string( $client_email ) || '' === $client_email ) {
			return self::refuse( 'This key file has no client_email.' );
		}

		$private_key = $key['private_key'] ?? '';
		if ( ! is_string( $private_key ) || '' === $private_key ) {
			return self::refuse( 'This key file has no private_key.' );
		}

		if ( ( $key['token_uri'] ?? null ) !== self::TOKEN_URI ) {
			return self::refuse( 'This key file names another token address. Only https://oauth2.googleapis.com/token is used.' );
		}

		if ( false === openssl_pkey_get_private( $private_key ) ) {
			return self::refuse( 'The private key in this file can\'t be read' );
		}

		return array(
			'client_email' => $client_email,
			'private_key'  => $private_key,
		);
	}

	/**
	 * A refusal the owner can read. Never carries any part of the file.
	 *
	 * @param string $message The text shown to the owner.
	 * @param string $code    The error code.
	 * @return WP_Error
	 */
	private static function refuse( string $message, string $code = 'perfdecay_bad_key' ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => 400 ) );
	}
}
