<?php
/**
 * Huboo REST transport.
 *
 * @package Wareferry\Huboo
 */

namespace Wareferry\Huboo\Fulfiller\Api;

use Wareferry\Huboo\Core\Fulfilment\ApiException;
use Wareferry\Huboo\Core\Fulfilment\Dto\ApiError;
use Wareferry\Huboo\Core\Http\HttpClientInterface;
use Wareferry\Huboo\Core\Http\HttpResponse;
use Wareferry\Huboo\Fulfiller\Auth\Credentials;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text; every place that shows one escapes it there.

/**
 * Sends one request to Huboo (Bearer token, `Accept: application/json` on every request, JSON
 * bodies) and turns HTTP errors into ApiError codes. It never retries: creating an order twice
 * is worse than failing once, and the core reschedules retryable failures.
 */
final class HubooTransport {

	private const TIMEOUT = 30;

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
	 * Constructor.
	 *
	 * @param Credentials         $credentials Credentials.
	 * @param HttpClientInterface $http        HTTP client.
	 */
	public function __construct( Credentials $credentials, HttpClientInterface $http ) {
		$this->credentials = $credentials;
		$this->http        = $http;
	}

	/**
	 * Base URL of the configured environment, version segment included.
	 */
	public function base(): string {
		return Credentials::ENV_PRODUCTION === $this->credentials->get_environment() ? Endpoints::BASE_PRODUCTION : Endpoints::BASE_SANDBOX;
	}

	/**
	 * Calls one endpoint.
	 *
	 * @param string                    $method HTTP method.
	 * @param string                    $path   Path after the base URL, e.g. Endpoints::PATH_ORDER.
	 * @param array<string, scalar>     $query  Query parameters.
	 * @param array<string, mixed>|null $body   JSON body, or null.
	 * @return array<mixed> Decoded JSON, or an empty array for an empty answer (204).
	 * @throws ApiException On a transport, HTTP or decoding error.
	 */
	public function call( string $method, string $path, array $query = array(), ?array $body = null ): array {
		$url = $this->base() . $path;

		if ( array() !== $query ) {
			$url .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}

		return $this->fetch( $method, $url, $body );
	}

	/**
	 * Follows a `links.next` page URL Huboo returned. Only URLs under this environment's base
	 * are followed, so a response cannot send the token elsewhere.
	 *
	 * @param string $url Absolute URL.
	 * @return array<mixed>
	 * @throws ApiException On a foreign host or a failed call.
	 */
	public function follow( string $url ): array {
		if ( 0 !== strpos( $url, $this->base() . '/' ) ) {
			throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, 'Huboo returned a page link to another host.' ) );
		}

		return $this->fetch( 'GET', $url, null );
	}

	/**
	 * Sends the request and decodes the answer.
	 *
	 * @param string                    $method HTTP method.
	 * @param string                    $url    Full URL.
	 * @param array<string, mixed>|null $body   JSON body, or null.
	 * @return array<mixed>
	 * @throws ApiException On a transport, HTTP or decoding error.
	 */
	private function fetch( string $method, string $url, ?array $body ): array {
		if ( ! $this->credentials->is_complete() ) {
			throw new ApiException( new ApiError( ApiError::CODE_AUTHENTICATION, 'Enter your Huboo API token first.' ) );
		}

		$headers = array(
			'Authorization' => 'Bearer ' . $this->credentials->get_token(),
			'Accept'        => 'application/json',
		);

		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}

		$response = $this->http->request( $method, $url, $headers, null !== $body ? (string) wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '', self::TIMEOUT );

		if ( $response->is_transport_failure() ) {
			throw new ApiException( new ApiError( ApiError::CODE_TRANSPORT, sprintf( 'Huboo could not be reached: %s', $response->get_error() ) ) );
		}

		$status = $response->get_status();

		if ( $status >= 400 ) {
			throw new ApiException( self::error( $response ) );
		}

		if ( '' === trim( $response->get_body() ) ) {
			return array();
		}

		$decoded = json_decode( $response->get_body(), true );

		if ( ! is_array( $decoded ) ) {
			throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, 'Huboo returned a response that is not JSON.', $status ) );
		}

		return $decoded;
	}

	/**
	 * Error for a 4xx or 5xx response. Huboo answers {message, code?, context?} for business
	 * errors and {message, errors: {field: [messages]}} for validation errors (422).
	 *
	 * @param HttpResponse $response Response.
	 */
	private static function error( HttpResponse $response ): ApiError {
		$status  = $response->get_status();
		$decoded = json_decode( $response->get_body(), true );
		$decoded = is_array( $decoded ) ? $decoded : array();
		$message = isset( $decoded['message'] ) && is_scalar( $decoded['message'] ) ? trim( (string) $decoded['message'] ) : '';
		$code    = isset( $decoded['code'] ) && is_scalar( $decoded['code'] ) ? (string) $decoded['code'] : '';
		$fields  = array();

		if ( isset( $decoded['errors'] ) && is_array( $decoded['errors'] ) ) {
			foreach ( $decoded['errors'] as $field => $messages ) {
				$messages = is_array( $messages ) ? $messages : array( $messages );
				$text     = implode( ' ', array_filter( array_map( 'strval', array_filter( $messages, 'is_scalar' ) ) ) );

				if ( is_string( $field ) && '' !== $text ) {
					$fields[ $field ] = $text;
				}
			}
		}

		if ( array() !== $fields ) {
			$message = implode( ' ', $fields );
		}

		$context = self::context( $decoded['context'] ?? null );

		if ( '' !== $context ) {
			$message = trim( $message . ' (' . $context . ')' );
		}

		if ( '' === $message && '' === $code && '' !== trim( $response->get_body() ) && strlen( $response->get_body() ) < 500 ) {
			$message = trim( $response->get_body() );
		}

		$message = '' !== $message ? $message : sprintf( 'Huboo answered HTTP %d.', $status );

		if ( 401 === $status ) {
			return new ApiError( ApiError::CODE_AUTHENTICATION, 'Huboo rejected the API token. Check that it belongs to this environment (sandbox or production) and has not expired: Huboo tokens last one year.', $status, $code );
		}

		if ( 403 === $status ) {
			return new ApiError( ApiError::CODE_CONFIGURATION, $message, $status, $code );
		}

		if ( 404 === $status ) {
			return new ApiError( ApiError::CODE_NOT_FOUND, $message, $status, $code );
		}

		if ( 406 === $status ) {
			return new ApiError( ApiError::CODE_CONFIGURATION, 'Huboo refused the request format (Accept header). Update the plugin.', $status, $code );
		}

		if ( 409 === $status ) {
			// Concurrent write: nothing was saved and the request can be sent again.
			return new ApiError( ApiError::CODE_SERVER, $message, $status, $code );
		}

		if ( 429 === $status ) {
			return new ApiError( ApiError::CODE_RATE_LIMITED, $message, $status, $code );
		}

		if ( $status >= 500 ) {
			return new ApiError( ApiError::CODE_SERVER, $message, $status, $code );
		}

		return new ApiError( ApiError::CODE_VALIDATION, $message, $status, $code, $fields );
	}

	/**
	 * The values a business error names (SKUs, identifiers, bundle SKUs), as text.
	 *
	 * @param mixed $context The error's `context`.
	 */
	private static function context( $context ): string {
		if ( ! is_array( $context ) ) {
			return '';
		}

		$values = array();

		array_walk_recursive(
			$context,
			static function ( $value ) use ( &$values ): void {
				if ( is_scalar( $value ) && '' !== (string) $value ) {
					$values[] = (string) $value;
				}
			}
		);

		return implode( ', ', array_unique( $values ) );
	}
}
