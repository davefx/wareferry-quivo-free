<?php
/**
 * Quivo REST transport.
 *
 * @package Wareferry\Quivo
 */

namespace Wareferry\Quivo\Fulfiller\Api;

use Wareferry\Quivo\Core\Fulfilment\ApiException;
use Wareferry\Quivo\Core\Fulfilment\Dto\ApiError;
use Wareferry\Quivo\Core\Http\HttpClientInterface;
use Wareferry\Quivo\Core\Http\HttpResponse;
use Wareferry\Quivo\Fulfiller\Auth\Credentials;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text; every place that shows one escapes it there.

/**
 * Sends one request to Quivo and turns HTTP errors into ApiError codes.
 *
 * Authentication is OAuth 2.0 client credentials: the client ID and secret are exchanged at
 * POST /v2/oauth2/token for a one-hour access token, with no refresh token. The token is kept
 * in memory for this PHP request only and renewed a minute before it expires; nothing is
 * written to the database, because one token request per request cycle is cheap (well under
 * the rate limit) and a stored token would be one more secret at rest.
 *
 * Quivo says to request a new token and retry once when a call answers 401, and to wait the
 * Retry-After second and retry after a 429. Both are done here for reads and idempotent calls.
 * Order creation is never retried (call with $retry = false): an order sent twice is worse than
 * a failure the core reschedules and reconciles through the status call.
 */
final class QuivoTransport {

	private const TIMEOUT = 30;

	/**
	 * Seconds before the documented expiry at which the token is renewed.
	 */
	private const TOKEN_MARGIN = 60;

	/**
	 * Most waits after a 429 on one read (Quivo answers Retry-After: 1).
	 */
	private const MAX_RATE_WAITS = 2;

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
	 * Returns the current Unix time.
	 *
	 * @var callable(): int
	 */
	private $clock;

	/**
	 * Waits a number of seconds.
	 *
	 * @var callable(int): void
	 */
	private $sleep;

	/**
	 * Access token, or ''.
	 *
	 * @var string
	 */
	private string $token = '';

	/**
	 * Unix time after which the token is renewed.
	 *
	 * @var int
	 */
	private int $token_renew_at = 0;

	/**
	 * Constructor.
	 *
	 * @param Credentials              $credentials Credentials.
	 * @param HttpClientInterface      $http        HTTP client.
	 * @param callable(): int|null     $clock       Current Unix time; time() by default.
	 * @param callable(int): void|null $sleep       Waits seconds; sleep() by default.
	 */
	public function __construct( Credentials $credentials, HttpClientInterface $http, ?callable $clock = null, ?callable $sleep = null ) {
		$this->credentials = $credentials;
		$this->http        = $http;
		$this->clock       = $clock ?? static function (): int {
			return time();
		};
		$this->sleep       = $sleep ?? static function ( int $seconds ): void {
			sleep( $seconds );
		};
	}

	/**
	 * Credentials.
	 */
	public function credentials(): Credentials {
		return $this->credentials;
	}

	/**
	 * Host of the configured environment.
	 */
	public function host(): string {
		return Credentials::ENV_PRODUCTION === $this->credentials->get_environment() ? Endpoints::HOST_PRODUCTION : Endpoints::HOST_SANDBOX;
	}

	/**
	 * Calls one endpoint.
	 *
	 * @param string                    $method HTTP method.
	 * @param string                    $path   Path after /v2, e.g. Endpoints::PATH_ORDERS.
	 * @param array<string, scalar>     $query  Query parameters.
	 * @param array<string, mixed>|null $body   JSON body, or null.
	 * @param bool                      $retry  Whether a 401 (new token) or 429 (wait) may repeat the call.
	 * @return array<mixed> Decoded JSON (an object or a list), or an empty array for an empty body to a write (an empty GET answer is an error).
	 * @throws ApiException On a transport, HTTP or decoding error.
	 */
	public function call( string $method, string $path, array $query = array(), ?array $body = null, bool $retry = true ): array {
		$url = $this->host() . Endpoints::BASE_PATH . $path;

		if ( array() !== $query ) {
			$url .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}

		$encoded  = null !== $body ? (string) wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '';
		$response = $this->send( $method, $url, $encoded );

		if ( $retry && 401 === $response->get_status() ) {
			$this->forget_token();
			$response = $this->send( $method, $url, $encoded );
		}

		$waits = 0;

		while ( $retry && $waits < self::MAX_RATE_WAITS && 429 === $response->get_status() ) {
			( $this->sleep )( 1 );
			$response = $this->send( $method, $url, $encoded );
			++$waits;
		}

		if ( 401 === $response->get_status() ) {
			$this->forget_token();
		}

		return self::decode( $response, $method );
	}

	/**
	 * Drops the cached token, so the next call requests a new one.
	 */
	public function forget_token(): void {
		$this->token          = '';
		$this->token_renew_at = 0;
	}

	/**
	 * One authorised request.
	 *
	 * @param string $method HTTP method.
	 * @param string $url    Full URL.
	 * @param string $body   JSON body, or ''.
	 * @throws ApiException When no token can be obtained.
	 */
	private function send( string $method, string $url, string $body ): HttpResponse {
		$headers = array(
			'Authorization' => Endpoints::TOKEN_TYPE . ' ' . $this->token(),
			'Accept'        => 'application/json',
		);

		if ( '' !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}

		return $this->http->request( $method, $url, $headers, $body, self::TIMEOUT );
	}

	/**
	 * A valid access token: the cached one, or a new one from the token endpoint.
	 *
	 * @throws ApiException When the credential is missing or refused.
	 */
	public function token(): string {
		if ( '' !== $this->token && ( $this->clock )() < $this->token_renew_at ) {
			return $this->token;
		}

		if ( ! $this->credentials->is_complete() ) {
			throw new ApiException( new ApiError( ApiError::CODE_AUTHENTICATION, 'Enter your Quivo client ID and client secret first.' ) );
		}

		$response = $this->http->request(
			'POST',
			$this->host() . Endpoints::BASE_PATH . Endpoints::PATH_TOKEN,
			array(
				'Authorization' => 'Basic ' . base64_encode( $this->credentials->get_client_id() . ':' . $this->credentials->get_client_secret() ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication, as Quivo's token endpoint requires.
				'Content-Type'  => 'application/x-www-form-urlencoded',
				'Accept'        => 'application/json',
			),
			'grant_type=' . Endpoints::GRANT_TYPE,
			self::TIMEOUT
		);

		if ( $response->is_transport_failure() ) {
			throw new ApiException( new ApiError( ApiError::CODE_TRANSPORT, sprintf( 'Quivo could not be reached: %s', $response->get_error() ) ) );
		}

		$status  = $response->get_status();
		$decoded = json_decode( $response->get_body(), true );
		$decoded = is_array( $decoded ) ? $decoded : array();

		if ( $status >= 400 ) {
			throw new ApiException( self::token_error( $status, isset( $decoded['error'] ) && is_scalar( $decoded['error'] ) ? (string) $decoded['error'] : '' ) );
		}

		$token = isset( $decoded['access_token'] ) && is_string( $decoded['access_token'] ) ? trim( $decoded['access_token'] ) : '';

		if ( '' === $token ) {
			throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, 'Quivo returned no access token.', $status ) );
		}

		$ttl = isset( $decoded['expires_in'] ) && is_numeric( $decoded['expires_in'] ) && (int) $decoded['expires_in'] > 0 ? (int) $decoded['expires_in'] : Endpoints::DEFAULT_TTL;

		$this->token          = $token;
		$this->token_renew_at = ( $this->clock )() + max( 0, $ttl - self::TOKEN_MARGIN );

		return $token;
	}

	/**
	 * Error for a failed token request ({"error": "..."}, as documented).
	 *
	 * @param int    $status HTTP status.
	 * @param string $code   OAuth error code.
	 */
	private static function token_error( int $status, string $code ): ApiError {
		if ( 401 === $status ) {
			return new ApiError( ApiError::CODE_AUTHENTICATION, 'Quivo rejected the client ID or secret: the credential is unknown, revoked or expired, or belongs to the other environment (sandbox or production). Check it in The Connector under Admin > API Credentials.', $status, $code );
		}

		if ( 429 === $status ) {
			return new ApiError( ApiError::CODE_RATE_LIMITED, 'Quivo asked to slow down (too many requests).', $status, $code );
		}

		if ( $status >= 500 ) {
			return new ApiError( ApiError::CODE_SERVER, 'The Quivo token service is unavailable. It will be tried again later.', $status, $code );
		}

		return new ApiError( ApiError::CODE_CONFIGURATION, sprintf( 'Quivo refused the token request (%s).', '' !== $code ? $code : 'HTTP ' . $status ), $status, $code );
	}

	/**
	 * Decodes a response, or throws its error.
	 *
	 * An empty body is a valid answer only to writes (spec 5.2: cancel, some PUT/PATCH/DELETE); a
	 * GET always answers a list or an object, so an empty one is an error, not an empty list.
	 *
	 * @param HttpResponse $response Response.
	 * @param string       $method   HTTP method of the request.
	 * @return array<mixed>
	 * @throws ApiException On a transport, HTTP or decoding error.
	 */
	private static function decode( HttpResponse $response, string $method ): array {
		if ( $response->is_transport_failure() ) {
			throw new ApiException( new ApiError( ApiError::CODE_TRANSPORT, sprintf( 'Quivo could not be reached: %s', $response->get_error() ) ) );
		}

		$status = $response->get_status();

		if ( $status >= 400 ) {
			throw new ApiException( self::error( $response ) );
		}

		if ( '' === trim( $response->get_body() ) ) {
			if ( 'GET' === strtoupper( $method ) ) {
				throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, 'Quivo returned an empty response.', $status ) );
			}

			return array();
		}

		$decoded = json_decode( $response->get_body(), true );

		if ( ! is_array( $decoded ) ) {
			throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, 'Quivo returned a response that is not JSON.', $status ) );
		}

		return $decoded;
	}

	/**
	 * Error for a 4xx or 5xx API response. The backend answers plain text ("positions: must not
	 * be null"), the gateway JSON with `message` or `Message`; a JSON body may also carry the
	 * OrderPostResult `field` and `message`.
	 *
	 * @param HttpResponse $response Response.
	 */
	private static function error( HttpResponse $response ): ApiError {
		$status  = $response->get_status();
		$body    = trim( $response->get_body() );
		$decoded = json_decode( $body, true );
		$message = '';
		$fields  = array();

		if ( is_array( $decoded ) ) {
			foreach ( array( 'message', 'Message', 'error' ) as $key ) {
				if ( isset( $decoded[ $key ] ) && is_string( $decoded[ $key ] ) && '' !== trim( $decoded[ $key ] ) ) {
					$message = trim( $decoded[ $key ] );
					break;
				}
			}

			if ( isset( $decoded['field'] ) && is_string( $decoded['field'] ) && '' !== $decoded['field'] && '' !== $message ) {
				$fields[ $decoded['field'] ] = $message;
			}
		} elseif ( is_string( $decoded ) ) {
			$message = trim( $decoded );
		} elseif ( '' !== $body && strlen( $body ) < 1000 ) {
			$message = $body;
		}

		if ( array() === $fields && '' !== $message ) {
			$lines = preg_split( '/\r\n|\r|\n/', $message );

			foreach ( is_array( $lines ) ? $lines : array() as $line ) {
				if ( preg_match( '/^([A-Za-z][A-Za-z0-9_.\[\]]*):\s+(.+)$/', trim( $line ), $match ) ) {
					$fields[ $match[1] ] = $match[2];
				}
			}
		}

		$message = '' !== $message ? $message : sprintf( 'Quivo answered HTTP %d.', $status );

		if ( 401 === $status ) {
			return new ApiError( ApiError::CODE_AUTHENTICATION, 'Quivo did not accept the access token. Check the API credential in The Connector.', $status );
		}

		if ( 403 === $status ) {
			return new ApiError( ApiError::CODE_AUTHENTICATION, sprintf( 'Quivo refused access: %s. Check that the credential has access to this seller.', $message ), $status );
		}

		if ( 404 === $status ) {
			return new ApiError( ApiError::CODE_NOT_FOUND, $message, $status );
		}

		if ( 429 === $status ) {
			return new ApiError( ApiError::CODE_RATE_LIMITED, 'Quivo asked to slow down (2 requests per second per credential).', $status );
		}

		if ( in_array( $status, array( 405, 415, 501 ), true ) ) {
			return new ApiError( ApiError::CODE_CONFIGURATION, sprintf( 'Quivo does not support this call (HTTP %d). Update the plugin.', $status ), $status );
		}

		if ( $status >= 500 ) {
			return new ApiError( ApiError::CODE_SERVER, $message, $status );
		}

		return new ApiError( ApiError::CODE_VALIDATION, $message, $status, '', $fields );
	}
}
