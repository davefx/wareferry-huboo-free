<?php
/**
 * Huboo credentials.
 *
 * @package Wareferry\Huboo
 */

namespace Wareferry\Huboo\Fulfiller\Auth;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text; every place that shows one escapes it there.

/**
 * The merchant's own API token and the environment it belongs to. Huboo issues the token in
 * its dashboard (sandbox and production are separate accounts) and it expires after one year.
 */
final class Credentials {

	public const ENV_SANDBOX    = 'sandbox';
	public const ENV_PRODUCTION = 'production';

	/**
	 * Environment.
	 *
	 * @var string
	 */
	private string $environment;

	/**
	 * API token.
	 *
	 * @var string
	 */
	private string $token;

	/**
	 * Constructor.
	 *
	 * @param string $environment One of the ENV_* constants.
	 * @param string $token       API token.
	 * @throws InvalidArgumentException On an unknown environment.
	 */
	public function __construct( string $environment, string $token ) {
		if ( ! in_array( $environment, array( self::ENV_SANDBOX, self::ENV_PRODUCTION ), true ) ) {
			throw new InvalidArgumentException( 'Unknown Huboo environment.' );
		}

		$this->environment = $environment;
		$this->token       = trim( $token );
	}

	/**
	 * Environment.
	 */
	public function get_environment(): string {
		return $this->environment;
	}

	/**
	 * Token.
	 */
	public function get_token(): string {
		return $this->token;
	}

	/**
	 * Whether a token is set.
	 */
	public function is_complete(): bool {
		return '' !== $this->token;
	}
}
