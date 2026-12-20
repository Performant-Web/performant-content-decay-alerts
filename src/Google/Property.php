<?php
/**
 * The Search Console property for this site: list, match, store, check (SPEC F2 step 4).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Google;

use WP_Error;

/**
 * Lists the properties a key can see and picks the one that covers the home URL.
 */
final class Property {

	const SITES_URL = 'https://www.googleapis.com/webmasters/v3/sites';

	/**
	 * The stored property, or '' when none.
	 *
	 * @return string
	 */
	public static function get(): string {
		return (string) get_option( Credentials::PROPERTY_OPTION, '' );
	}

	/**
	 * Store the chosen property (autoload off).
	 *
	 * @param string $site_url Property URL.
	 */
	public static function store( string $site_url ): void {
		update_option( Credentials::PROPERTY_OPTION, $site_url, false );
	}

	/**
	 * List the properties the key can see, without unverified-user entries.
	 *
	 * @param string $access_token The access token.
	 * @param string $client_email The key's client_email.
	 * @return array<int, array<string, string>>|WP_Error
	 */
	public static function fetch( string $access_token, string $client_email ): array|WP_Error {
		$response = wp_safe_remote_get(
			self::SITES_URL,
			array(
				'timeout'             => 15,
				'limit_response_size' => 2 * MB_IN_BYTES,
				'headers'             => array( 'Authorization' => 'Bearer ' . $access_token ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::unreachable( $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 403 === $status ) {
			return self::api_disabled( $body ) ? self::disabled() : self::cant_see( $client_email );
		}
		if ( 200 !== $status || ! is_array( $body ) ) {
			return self::unreachable( 200 !== $status ? 'HTTP ' . $status : 'an answer that is not JSON' );
		}

		$entries = array();
		foreach ( (array) ( $body['siteEntry'] ?? array() ) as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['siteUrl'] ?? null ) && 'siteUnverifiedUser' !== ( $entry['permissionLevel'] ?? '' ) ) {
				$entries[] = array(
					'siteUrl'         => $entry['siteUrl'],
					'permissionLevel' => (string) ( $entry['permissionLevel'] ?? '' ),
				);
			}
		}
		return $entries;
	}

	/**
	 * Pick the property for a home URL.
	 *
	 * @param array<int, array<string, string>> $entries  Entries from fetch().
	 * @param string                            $home_url The home URL.
	 * @return array{choice: ?string, candidates: string[]}
	 */
	public static function match( array $entries, string $home_url ): array {
		$host     = strtolower( (string) wp_parse_url( $home_url, PHP_URL_HOST ) );
		$home     = trailingslashit( $home_url );
		$domain   = null;
		$longest  = -1;
		$prefixes = array();

		foreach ( $entries as $entry ) {
			$url = $entry['siteUrl'];
			if ( str_starts_with( $url, 'sc-domain:' ) ) {
				$d = strtolower( substr( $url, 10 ) );
				if ( '' !== $d && ( $host === $d || str_ends_with( $host, '.' . $d ) ) && strlen( $d ) > $longest ) {
					$domain  = $url;
					$longest = strlen( $d );
				}
			} elseif ( str_starts_with( $home, $url ) ) {
				$prefixes[] = $url;
			}
		}

		if ( null !== $domain ) {
			return array(
				'choice'     => $domain,
				'candidates' => array( $domain ),
			);
		}
		return array(
			'choice'     => 1 === count( $prefixes ) ? $prefixes[0] : null,
			'candidates' => $prefixes,
		);
	}

	/**
	 * Fetch, match and store a single choice.
	 *
	 * @param string $access_token The access token.
	 * @param string $client_email The key's client_email.
	 * @return array{state: string, property: ?string, candidates: string[], message: string}|WP_Error
	 */
	public static function resolve( string $access_token, string $client_email ): array|WP_Error {
		$entries = self::fetch( $access_token, $client_email );
		if ( is_wp_error( $entries ) ) {
			return $entries;
		}

		$found = self::match( $entries, home_url() );
		if ( null !== $found['choice'] ) {
			self::store( $found['choice'] );
			return array(
				'state'      => 'connected',
				'property'   => $found['choice'],
				'candidates' => $found['candidates'],
				'message'    => '',
			);
		}

		$message = $found['candidates']
			? 'Choose the Search Console property for this site.'
			: self::cant_see( $client_email )->get_error_message();
		return array(
			'state'      => 'key',
			'property'   => null,
			'candidates' => $found['candidates'],
			'message'    => $message,
		);
	}

	/**
	 * Store the owner's pick, only when it is still one of the candidates.
	 *
	 * @param string $access_token The access token.
	 * @param string $client_email The key's client_email.
	 * @param string $site_url     The chosen property.
	 * @return true|WP_Error
	 */
	public static function choose( string $access_token, string $client_email, string $site_url ): bool|WP_Error {
		$entries = self::fetch( $access_token, $client_email );
		if ( is_wp_error( $entries ) ) {
			return $entries;
		}

		$found = self::match( $entries, home_url() );
		if ( ! in_array( $site_url, $found['candidates'], true ) ) {
			return new WP_Error(
				'perfdecay_bad_property',
				sprintf( "That property isn't one this key can use for %s.", home_url() ),
				array( 'status' => 400 )
			);
		}
		self::store( $site_url );
		return true;
	}

	/**
	 * Does a 403 body say the API is switched off?
	 *
	 * @param mixed $body Decoded body.
	 * @return bool
	 */
	private static function api_disabled( $body ): bool {
		$error = is_array( $body ) && is_array( $body['error'] ?? null ) ? $body['error'] : array();
		foreach ( array( 'errors', 'details' ) as $list ) {
			foreach ( (array) ( $error[ $list ] ?? array() ) as $item ) {
				if ( is_array( $item ) && in_array( $item['reason'] ?? '', array( 'SERVICE_DISABLED', 'accessNotConfigured' ), true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * The Search Console API is off.
	 *
	 * @return WP_Error
	 */
	private static function disabled(): WP_Error {
		return new WP_Error( 'perfdecay_api_disabled', 'The Search Console API is not switched on in your Google project', array( 'status' => 502 ) );
	}

	/**
	 * The key sees no property for this site.
	 *
	 * @param string $client_email The key's client_email.
	 * @return WP_Error
	 */
	private static function cant_see( string $client_email ): WP_Error {
		return new WP_Error(
			'perfdecay_cant_see',
			sprintf(
				"This key can't see a Search Console property for %1\$s. In Search Console → Settings → Users and permissions, add %2\$s.",
				home_url(),
				$client_email
			),
			array( 'status' => 502 )
		);
	}

	/**
	 * Google could not be reached or answered something unusable.
	 *
	 * @param string $reason What went wrong.
	 * @return WP_Error
	 */
	private static function unreachable( string $reason ): WP_Error {
		return new WP_Error( 'perfdecay_unreachable', 'Could not reach Google: ' . $reason, array( 'status' => 502 ) );
	}
}
