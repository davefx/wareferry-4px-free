<?php
/**
 * 4PX open platform transport.
 *
 * @package Wareferry\FourPx
 */

namespace Wareferry\FourPx\Fulfiller\Api;

use Wareferry\FourPx\Core\Fulfilment\ApiException;
use Wareferry\FourPx\Core\Fulfilment\Dto\ApiError;
use Wareferry\FourPx\Core\Http\HttpClientInterface;
use Wareferry\FourPx\Fulfiller\Auth\Credentials;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text; every place that shows one escapes it there.

/**
 * Signs and sends one call to the 4PX gateway and unwraps the envelope
 * (`result`, `msg`, `data`, `errors`).
 *
 * Signature (docs/4PX-API-SPEC.md §4): MD5, lowercase hex, of
 * `app_key{k}format{json}method{m}timestamp{ms}v{v}` + the exact JSON body + AppSecret. The
 * body is encoded once and the same bytes are signed and sent. The AppSecret is never sent.
 */
final class FourPxTransport {

	private const TIMEOUT = 30;

	/**
	 * Error codes (gateway and method level) => core error code.
	 */
	private const ERRORS = array(
		'000004'                   => ApiError::CODE_VALIDATION,
		'000012'                   => ApiError::CODE_AUTHENTICATION,
		'000013'                   => ApiError::CODE_AUTHENTICATION,
		'000014'                   => ApiError::CODE_AUTHENTICATION,
		'000018'                   => ApiError::CODE_AUTHENTICATION,
		'000021'                   => ApiError::CODE_AUTHENTICATION,
		'000011'                   => ApiError::CODE_CONFIGURATION,
		'000015'                   => ApiError::CODE_CONFIGURATION,
		'000016'                   => ApiError::CODE_CONFIGURATION,
		'000019'                   => ApiError::CODE_CONFIGURATION,
		'000022'                   => ApiError::CODE_CONFIGURATION,
		'000023'                   => ApiError::CODE_CONFIGURATION,
		'000025'                   => ApiError::CODE_CONFIGURATION,
		'000017'                   => ApiError::CODE_RATE_LIMITED,
		'err_request_too_frequent' => ApiError::CODE_RATE_LIMITED,
		'000020'                   => ApiError::CODE_SERVER,
		'000024'                   => ApiError::CODE_SERVER,
		'in progress'              => ApiError::CODE_SERVER,
		'in processing'            => ApiError::CODE_SERVER,
	);

	/**
	 * Credentials.
	 *
	 * @var Credentials
	 */
	private Credentials $credentials;

	/**
	 * HTTP client.
	 *
	 * @var HttpClientInterface
	 */
	private HttpClientInterface $http;

	/**
	 * Clock, in milliseconds.
	 *
	 * @var callable(): int
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param Credentials          $credentials Credentials.
	 * @param HttpClientInterface  $http        HTTP client.
	 * @param callable(): int|null $clock       Milliseconds since the epoch; defaults to now.
	 */
	public function __construct( Credentials $credentials, HttpClientInterface $http, ?callable $clock = null ) {
		$this->credentials = $credentials;
		$this->http        = $http;
		$this->clock       = $clock ?? static function (): int {
			return (int) round( microtime( true ) * 1000 );
		};
	}

	/**
	 * Current time in milliseconds.
	 */
	public function now_ms(): int {
		return (int) ( $this->clock )();
	}

	/**
	 * The signature.
	 *
	 * @param string $app_key   AppKey.
	 * @param string $method    Method.
	 * @param int    $timestamp Milliseconds.
	 * @param string $version   Version.
	 * @param string $body      Exact JSON body.
	 * @param string $secret    AppSecret.
	 */
	public static function sign( string $app_key, string $method, int $timestamp, string $version, string $body, string $secret ): string {
		return strtolower( md5( 'app_key' . $app_key . 'formatjsonmethod' . $method . 'timestamp' . $timestamp . 'v' . $version . $body . $secret ) );
	}

	/**
	 * Calls one method.
	 *
	 * @param string               $method Method name (Endpoints).
	 * @param array<string, mixed> $body   Business parameters.
	 * @return array<mixed> The `data` part (an object or a list).
	 * @throws ApiException On a transport, gateway or business error.
	 */
	public function call( string $method, array $body ): array {
		return $this->call_data( $method, $body ) ?? array();
	}

	/**
	 * Calls a method like call(), but tells a missing or null `data` (null) apart from an
	 * empty one (array()), for answers where only the empty one means "nothing found".
	 *
	 * @param string               $method Method name (Endpoints).
	 * @param array<string, mixed> $body   Business parameters.
	 * @return array<mixed>|null The `data` part, or null when the answer has none.
	 * @throws ApiException On a transport, gateway or business error.
	 */
	public function call_data( string $method, array $body ): ?array {
		if ( ! $this->credentials->is_complete() ) {
			throw new ApiException( new ApiError( ApiError::CODE_AUTHENTICATION, 'Enter your 4PX AppKey and AppSecret first.' ) );
		}

		$version   = Endpoints::VERSIONS[ $method ] ?? '1.0.0';
		$json      = array() === $body ? '{}' : (string) wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$timestamp = $this->now_ms();
		$query     = array(
			'method'    => $method,
			'app_key'   => $this->credentials->get_app_key(),
			'v'         => $version,
			'timestamp' => (string) $timestamp,
			'format'    => 'json',
			'sign'      => self::sign( $this->credentials->get_app_key(), $method, $timestamp, $version, $json, $this->credentials->get_app_secret() ),
			'language'  => 'en',
		);
		$base      = Credentials::ENV_PRODUCTION === $this->credentials->get_environment() ? Endpoints::URL_PRODUCTION : Endpoints::URL_TEST;
		$response  = $this->http->post( $base . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ), array( 'Content-Type' => 'application/json' ), $json, self::TIMEOUT );

		if ( $response->is_transport_failure() ) {
			throw new ApiException( new ApiError( ApiError::CODE_TRANSPORT, sprintf( '4PX could not be reached: %s', $response->get_error() ) ) );
		}

		$decoded = json_decode( $response->get_body(), true );

		if ( ! is_array( $decoded ) || ! array_key_exists( 'result', $decoded ) ) {
			throw new ApiException( self::gateway_error( $response->get_status(), is_array( $decoded ) ? $decoded : array() ) );
		}

		if ( ! in_array( (string) $decoded['result'], array( '1', '2' ), true ) ) {
			throw new ApiException( self::business_error( $decoded, $response->get_status() ) );
		}

		return isset( $decoded['data'] ) && is_array( $decoded['data'] ) ? $decoded['data'] : null;
	}

	/**
	 * Error for a body outside the envelope (seen: HTTP 500 with a Spring error, "APP不存在").
	 *
	 * @param int          $status  HTTP status.
	 * @param array<mixed> $decoded Decoded body, if any.
	 */
	private static function gateway_error( int $status, array $decoded ): ApiError {
		$message = isset( $decoded['message'] ) && is_string( $decoded['message'] ) ? $decoded['message'] : '';

		if ( false !== strpos( $message, 'APP不存在' ) ) {
			return new ApiError( ApiError::CODE_AUTHENTICATION, '4PX does not know this AppKey. Check it, and that it belongs to this environment (test or production).', $status );
		}

		if ( $status >= 500 ) {
			return new ApiError( ApiError::CODE_SERVER, '' !== $message ? $message : sprintf( '4PX answered HTTP %d.', $status ), $status );
		}

		return new ApiError( ApiError::CODE_UNKNOWN, '' !== $message ? $message : '4PX returned a response that is not in its documented format.', $status );
	}

	/**
	 * Error for `result` 0: the first error code decides the kind; every message is kept.
	 *
	 * @param array<mixed> $decoded Envelope.
	 * @param int          $status  HTTP status.
	 */
	private static function business_error( array $decoded, int $status ): ApiError {
		$codes    = array();
		$messages = array();

		foreach ( is_array( $decoded['errors'] ?? null ) ? $decoded['errors'] : array() as $error ) {
			if ( ! is_array( $error ) ) {
				continue;
			}

			$code = isset( $error['error_code'] ) && is_scalar( $error['error_code'] ) ? trim( (string) $error['error_code'] ) : '';
			$text = isset( $error['error_msg'] ) && is_scalar( $error['error_msg'] ) ? trim( (string) $error['error_msg'] ) : '';

			if ( '' !== $code ) {
				$codes[] = $code;
			}

			if ( '' !== $text ) {
				$messages[] = $text;
			}
		}

		$first   = $codes[0] ?? '';
		$message = array() !== $messages ? implode( '; ', $messages ) : ( isset( $decoded['msg'] ) && is_scalar( $decoded['msg'] ) ? (string) $decoded['msg'] : '4PX refused the request.' );
		$kind    = self::ERRORS[ strtolower( $first ) ] ?? self::ERRORS[ $first ] ?? ApiError::CODE_VALIDATION;

		if ( in_array( $first, array( '000016', '000022' ), true ) ) {
			$message = '4PX has not enabled this service for your account (overseas warehouse, FB4). Ask 4PX support to authorise it. ' . $message;
		}

		return new ApiError( $kind, $message, $status, $first );
	}
}
