<?php
/**
 * The REST routes (SPEC §8 F7, §9, CORE C4). This file holds the Google connection routes.
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts;

use Performant\ContentDecayAlerts\Google\Credentials;
use Performant\ContentDecayAlerts\Google\Property;
use Performant\ContentDecayAlerts\Google\Token;
use Performant\ContentDecayAlerts\Import\CsvReader;
use Performant\ContentDecayAlerts\Jobs\CheckJob;
use Performant\ContentDecayAlerts\Jobs\ImportJob;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Registers `performant-decay/v1`. Every route needs the owner's capability; WordPress's cookie nonce
 * (X-WP-Nonce) is what makes a request count as logged in. Errors are WP_Error with a status.
 */
final class Rest {

	public const NAMESPACE = 'performant-decay/v1';

	/**
	 * Hook the routes. Nothing else runs until a REST request arrives.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Register the routes.
	 */
	public static function routes(): void {
		self::route(
			'/google/key',
			WP_REST_Server::CREATABLE,
			'save_key',
			array(
				'key' => array(
					'type'      => 'string',
					'required'  => true,
					'maxLength' => Credentials::MAX_BYTES,
				),
			)
		);
		self::route( '/google/key', WP_REST_Server::DELETABLE, 'disconnect' );
		self::route( '/google/properties', WP_REST_Server::READABLE, 'properties' );
		self::route(
			'/google/property',
			WP_REST_Server::CREATABLE,
			'choose_property',
			array(
				'siteUrl' => array(
					'type'     => 'string',
					'required' => true,
				),
			)
		);
		self::route( '/check', WP_REST_Server::CREATABLE, 'check' );
		self::route(
			'/import',
			WP_REST_Server::CREATABLE,
			'import',
			array(
				'compared_with' => array(
					'type'     => 'string',
					'required' => true,
					'enum'     => array( 'previous', 'year' ),
				),
			)
		);
		self::route( '/check/cancel', WP_REST_Server::CREATABLE, 'cancel' );
		self::route( '/status', WP_REST_Server::READABLE, 'status' );
		self::route(
			'/settings',
			WP_REST_Server::CREATABLE,
			'settings',
			array(
				'weekly'    => array( 'type' => 'boolean' ),
				'email'     => array( 'type' => 'boolean' ),
				'keep_data' => array( 'type' => 'boolean' ),
			)
		);
		self::route(
			'/pages/ignore',
			WP_REST_Server::CREATABLE,
			'ignore',
			array(
				'ids'     => array(
					'type'     => 'array',
					'required' => true,
					'minItems' => 1,
					'maxItems' => 50,
					'items'    => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				'ignored' => array(
					'type'     => 'boolean',
					'required' => true,
				),
			)
		);
	}

	/**
	 * POST /google/key: check the key, test it with Google, store it, look for the property.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_key( WP_REST_Request $request ) {
		if ( 'none' !== Status::connection() ) {
			return self::error( 'perfdecay_has_key', __( 'Disconnect first to change keys.', 'performant-content-decay-alerts' ), 409 );
		}
		$key = Credentials::parse( (string) $request['key'] );
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		$token = Token::get( $key, true );
		if ( is_wp_error( $token ) ) {
			Token::forget();
			return self::with_status( $token, 'perfdecay_token_refused' === $token->get_error_code() ? 400 : 502 );
		}
		Credentials::store( $key );

		$found = Property::resolve( $token, $key['client_email'] );
		if ( is_wp_error( $found ) ) {
			$found = array(
				'state'      => 'key',
				'property'   => null,
				'candidates' => array(),
				'message'    => $found->get_error_message(),
			);
		}
		$found['client_email'] = $key['client_email'];
		return new WP_REST_Response( $found );
	}

	/**
	 * GET /google/properties: Retry.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function properties() {
		$key = Credentials::get();
		if ( null === $key ) {
			return self::no_key();
		}
		$token = Token::get( $key );
		if ( is_wp_error( $token ) ) {
			return self::with_status( $token, 502 );
		}
		$found = Property::resolve( $token, $key['client_email'] );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$found['client_email'] = $key['client_email'];
		return new WP_REST_Response( $found );
	}

	/**
	 * POST /google/property: the owner's pick.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function choose_property( WP_REST_Request $request ) {
		$key = Credentials::get();
		if ( null === $key ) {
			return self::no_key();
		}
		$token = Token::get( $key );
		if ( is_wp_error( $token ) ) {
			return self::with_status( $token, 502 );
		}
		$site_url = (string) $request['siteUrl'];
		$result   = Property::choose( $token, $key['client_email'], $site_url );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new WP_REST_Response(
			array(
				'state'    => 'connected',
				'property' => $site_url,
			)
		);
	}

	/**
	 * DELETE /google/key: Disconnect. Keeps the report and the table.
	 *
	 * @return WP_REST_Response
	 */
	public static function disconnect(): WP_REST_Response {
		Core\Jobs::cancel();
		Credentials::forget();
		update_option( 'perfdecay_weekly', 0, false );
		update_option( 'perfdecay_email', 0, false );
		wp_unschedule_hook( Lifecycle::CRON_HOOK );
		Status::update_state(
			array(
				'failure'        => null,
				'cant_read_sent' => false,
				'email_failed'   => false,
			)
		);
		return new WP_REST_Response( array( 'state' => 'none' ) );
	}

	/**
	 * POST /check: Check now.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function check() {
		$id = CheckJob::start( 'now' );
		return is_wp_error( $id ) ? $id : new WP_REST_Response( array( 'job' => $id ), 202 );
	}

	/**
	 * POST /import: refuse cheapest first, store the upload, start the job (SPEC F6).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function import( WP_REST_Request $request ) {
		if ( 'none' !== Status::connection() ) {
			return self::error( 'perfdecay_has_key', __( 'Disconnect Google first to import a file.', 'performant-content-decay-alerts' ), 409 );
		}
		if ( null !== Core\Jobs::status() ) {
			return self::error( 'perfdecay_busy', __( 'A job is already running.', 'performant-content-decay-alerts' ), 409 );
		}
		$file  = $request->get_file_params()['file'] ?? array();
		$error = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );
		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
			return self::error( 'perfdecay_too_large', __( 'This file is larger than 2 MB.', 'performant-content-decay-alerts' ), 400 );
		}
		$tmp     = UPLOAD_ERR_OK === $error && is_string( $file['tmp_name'] ?? null ) ? $file['tmp_name'] : '';
		$checked = CsvReader::check( $tmp );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		$stored = Lifecycle::store_import( $tmp, true );
		if ( is_wp_error( $stored ) ) {
			return self::with_status( $stored, 500 );
		}
		$id = ImportJob::start( $stored, (string) $request['compared_with'] );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$response = self::status();
		$response->set_status( 202 );
		return $response;
	}

	/**
	 * POST /check/cancel: stop the running check or import; 200 even when none runs.
	 */
	public static function cancel(): WP_REST_Response {
		return new WP_REST_Response( array( 'cancelling' => Core\Jobs::cancel() ) );
	}

	/**
	 * GET /status: the running job, the status header and the connection.
	 */
	public static function status(): WP_REST_Response {
		$job = Core\Jobs::status();
		if ( null !== $job ) {
			unset( $job['id'], $job['args'] );
		}
		return new WP_REST_Response(
			array(
				'job'        => $job,
				'header'     => Status::header( Lifecycle::ensure() ),
				'connection' => Status::connection(),
			)
		);
	}

	/**
	 * POST /settings: the weekly and email switches and Keep data. Checks first; nothing is written when one fails.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function settings( WP_REST_Request $request ) {
		$given = array_intersect( array( 'weekly', 'email', 'keep_data' ), array_keys( $request->get_params() ) );
		if ( ! $given ) {
			return self::error( 'rest_missing_callback_param', __( 'Send at least one of weekly, email or keep_data.', 'performant-content-decay-alerts' ), 400 );
		}
		$weekly = $request->has_param( 'weekly' ) ? (bool) $request['weekly'] : null;
		$email  = $request->has_param( 'email' ) ? (bool) $request['email'] : null;
		$keep   = $request->has_param( 'keep_data' ) ? (bool) $request['keep_data'] : null;

		if ( ( $weekly || $email ) && 'connected' !== Status::connection() ) {
			return self::error( 'perfdecay_not_connected', __( 'Connect Search Console first.', 'performant-content-decay-alerts' ), 409 );
		}
		if ( $email && ! ( null === $weekly ? (bool) get_option( 'perfdecay_weekly' ) : $weekly ) ) {
			return self::error( 'perfdecay_email_needs_weekly', __( 'Switch on the weekly check first.', 'performant-content-decay-alerts' ), 400 );
		}

		if ( false === $weekly ) {
			Schedule::switch_off();
		} elseif ( $weekly && ! get_option( 'perfdecay_weekly' ) ) {
			Schedule::switch_on();
		}
		if ( null !== $email && false !== $weekly ) {
			update_option( 'perfdecay_email', $email ? 1 : 0, false );
		}
		if ( false === $email || false === $weekly ) {
			Status::update_state( array( 'email_failed' => false ) );
		}
		if ( null !== $keep ) {
			update_option( 'perfdecay_keep_data', $keep ? 1 : 0, false );
		}
		return new WP_REST_Response(
			array(
				'weekly'    => (bool) get_option( 'perfdecay_weekly' ),
				'email'     => (bool) get_option( 'perfdecay_email' ),
				'keep_data' => (bool) get_option( 'perfdecay_keep_data' ),
			)
		);
	}

	/**
	 * POST /pages/ignore: Ignore or Stop ignoring; refused while a job runs so no Ignore is lost at the swap.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function ignore( WP_REST_Request $request ) {
		if ( null !== Core\Jobs::status() ) {
			return self::error( 'perfdecay_busy', __( 'A check is running. Try again when it has finished.', 'performant-content-decay-alerts' ), 409 );
		}
		$done = Pages::set_ignored( (array) $request['ids'], (bool) $request['ignored'], (string) wp_date( 'Y-m-d' ) );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		return new WP_REST_Response( array( 'counts' => Pages::count_by_status() ) );
	}

	/**
	 * Register one route with the mandatory capability check and an args schema.
	 *
	 * @param non-falsy-string    $path     Route path.
	 * @param string              $methods  HTTP methods.
	 * @param string              $callback Method of this class.
	 * @param array<string,mixed> $args     Argument schema.
	 */
	private static function route( string $path, string $methods, string $callback, array $args = array() ): void {
		register_rest_route(
			self::NAMESPACE,
			$path,
			array(
				'methods'             => $methods,
				'callback'            => array( self::class, $callback ),
				'permission_callback' => static fn(): bool => current_user_can( Admin\Screen::capability() ),
				'args'                => $args,
			)
		);
	}

	/**
	 * The 409 for a route that needs a key.
	 */
	private static function no_key(): WP_Error {
		return self::error( 'perfdecay_no_key', __( 'No Google key is saved.', 'performant-content-decay-alerts' ), 409 );
	}

	/**
	 * An error in CORE C4's shape.
	 *
	 * @param string $code    Error code.
	 * @param string $message Text for the owner.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * The same error with an HTTP status.
	 *
	 * @param WP_Error $error  The error.
	 * @param int      $status HTTP status.
	 */
	private static function with_status( WP_Error $error, int $status ): WP_Error {
		return self::error( (string) $error->get_error_code(), $error->get_error_message(), $status );
	}
}
