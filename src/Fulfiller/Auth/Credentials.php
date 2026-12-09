<?php
/**
 * 4PX credentials.
 *
 * @package Wareferry\FourPx
 */

namespace Wareferry\FourPx\Fulfiller\Auth;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text; every place that shows one escapes it there.

/**
 * The AppKey and AppSecret of the merchant's own app on 4PX's open platform ("4PX商家" mode, no
 * access token), and the environment they belong to. 4PX's user agreement forbids lending the
 * keys to anyone, so they stay in the merchant's store.
 */
final class Credentials {

	public const ENV_TEST       = 'test';
	public const ENV_PRODUCTION = 'production';

	/**
	 * Environment.
	 *
	 * @var string
	 */
	private string $environment;

	/**
	 * AppKey.
	 *
	 * @var string
	 */
	private string $app_key;

	/**
	 * AppSecret.
	 *
	 * @var string
	 */
	private string $app_secret;

	/**
	 * Constructor.
	 *
	 * @param string $environment One of the ENV_* constants.
	 * @param string $app_key     AppKey.
	 * @param string $app_secret  AppSecret.
	 * @throws InvalidArgumentException On an unknown environment.
	 */
	public function __construct( string $environment, string $app_key, string $app_secret ) {
		if ( ! in_array( $environment, array( self::ENV_TEST, self::ENV_PRODUCTION ), true ) ) {
			throw new InvalidArgumentException( 'Unknown 4PX environment.' );
		}

		$this->environment = $environment;
		$this->app_key     = trim( $app_key );
		$this->app_secret  = trim( $app_secret );
	}

	/**
	 * Environment.
	 */
	public function get_environment(): string {
		return $this->environment;
	}

	/**
	 * AppKey.
	 */
	public function get_app_key(): string {
		return $this->app_key;
	}

	/**
	 * AppSecret.
	 */
	public function get_app_secret(): string {
		return $this->app_secret;
	}

	/**
	 * Whether both keys are set.
	 */
	public function is_complete(): bool {
		return '' !== $this->app_key && '' !== $this->app_secret;
	}
}
