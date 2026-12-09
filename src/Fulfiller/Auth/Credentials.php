<?php
/**
 * Quivo credentials.
 *
 * @package Wareferry\Quivo
 */

namespace Wareferry\Quivo\Fulfiller\Auth;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text; every place that shows one escapes it there.

/**
 * The merchant's own API credential (client ID and client secret, created by an Account Admin
 * in The Connector), the environment it belongs to and, optionally, the seller to work for.
 * A credential works only in the environment where it was created.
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
	 * Client ID (starts with qak_).
	 *
	 * @var string
	 */
	private string $client_id;

	/**
	 * Client secret.
	 *
	 * @var string
	 */
	private string $client_secret;

	/**
	 * Seller id, or 0 to use the only seller the credential sees.
	 *
	 * @var int
	 */
	private int $seller_id;

	/**
	 * Constructor.
	 *
	 * @param string $environment   One of the ENV_* constants.
	 * @param string $client_id     Client ID.
	 * @param string $client_secret Client secret.
	 * @param int    $seller_id     Seller id, or 0.
	 * @throws InvalidArgumentException On an unknown environment.
	 */
	public function __construct( string $environment, string $client_id, string $client_secret, int $seller_id = 0 ) {
		if ( ! in_array( $environment, array( self::ENV_SANDBOX, self::ENV_PRODUCTION ), true ) ) {
			throw new InvalidArgumentException( 'Unknown Quivo environment.' );
		}

		$this->environment   = $environment;
		$this->client_id     = trim( $client_id );
		$this->client_secret = trim( $client_secret );
		$this->seller_id     = max( 0, $seller_id );
	}

	/**
	 * Environment.
	 */
	public function get_environment(): string {
		return $this->environment;
	}

	/**
	 * Client ID.
	 */
	public function get_client_id(): string {
		return $this->client_id;
	}

	/**
	 * Client secret.
	 */
	public function get_client_secret(): string {
		return $this->client_secret;
	}

	/**
	 * Seller id, or 0.
	 */
	public function get_seller_id(): int {
		return $this->seller_id;
	}

	/**
	 * Whether both halves of the credential are set.
	 */
	public function is_complete(): bool {
		return '' !== $this->client_id && '' !== $this->client_secret;
	}
}
