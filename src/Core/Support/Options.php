<?php
/**
 * Option names.
 *
 * @package Wareferry\Quivo
 */

namespace Wareferry\Quivo\Core\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Single place for every option the plugin stores, so uninstall can find them all.
 */
final class Options {

	/**
	 * Installed plugin version, used for upgrade routines.
	 */
	public const VERSION = 'wfquivo_version';

	/**
	 * General settings (autoloaded: needed on admin order screens).
	 */
	public const SETTINGS = 'wfquivo_settings';

	/**
	 * API secrets. Stored separately and never autoloaded.
	 */
	public const SECRETS = 'wfquivo_secrets';

	/**
	 * Orders of the simulated warehouse (development only, never autoloaded).
	 */
	public const MOCK_ORDERS = 'wfquivo_mock_orders';

	/**
	 * Every option name the plugin owns.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array( self::VERSION, self::SETTINGS, self::SECRETS, self::MOCK_ORDERS );
	}
}
