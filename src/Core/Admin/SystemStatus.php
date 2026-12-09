<?php
/**
 * Section in WooCommerce → Status.
 *
 * @package Wareferry\Quivo
 */

namespace Wareferry\Quivo\Core\Admin;

use Wareferry\Quivo\Core\Fulfiller\FulfillerInterface;
use Wareferry\Quivo\Core\Order\Scheduler;
use Wareferry\Quivo\Core\Plugin;
use Wareferry\Quivo\Core\Settings\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * What support asks for first: mode, settings present (never their values) and pending checks.
 */
final class SystemStatus {

	/**
	 * The fulfiller.
	 *
	 * @var FulfillerInterface
	 */
	private FulfillerInterface $fulfiller;

	/**
	 * Settings.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

	/**
	 * Constructor.
	 *
	 * @param FulfillerInterface $fulfiller The fulfiller.
	 * @param SettingsStore      $settings  Settings.
	 */
	public function __construct( FulfillerInterface $fulfiller, SettingsStore $settings ) {
		$this->fulfiller = $fulfiller;
		$this->settings  = $settings;
	}

	/**
	 * Hooks the report.
	 */
	public function register(): void {
		add_action( 'woocommerce_system_status_report', array( $this, 'render' ) );
	}

	/**
	 * Rows: label => value.
	 *
	 * @return array<string, string>
	 */
	public function rows(): array {
		$all     = $this->settings->all();
		$present = array();

		foreach ( array_keys( $this->fulfiller->settings_fields() ) as $key ) {
			if ( '' !== ( $all[ $key ] ?? '' ) ) {
				$present[] = $key;
			}
		}

		$pending = function_exists( 'as_get_scheduled_actions' )
			? count(
				(array) as_get_scheduled_actions(
					array(
						'group'    => Scheduler::GROUP,
						'status'   => 'pending',
						'per_page' => 100,
					),
					'ids'
				)
			)
			: 0;

		$rows = array();

		// Assigned one by one: an aligned array would depend on the text domain's length.
		$rows[ __( 'Version', 'wareferry-for-quivo' ) ]              = WFQUIVO_VERSION;
		$rows[ __( 'API', 'wareferry-for-quivo' ) ]                  = Plugin::use_mock_api() ? __( 'Simulated warehouse', 'wareferry-for-quivo' ) : __( 'Real API', 'wareferry-for-quivo' );
		$rows[ __( 'Settings present', 'wareferry-for-quivo' ) ]     = implode( ', ', $present );
		$rows[ __( 'Debug log', 'wareferry-for-quivo' ) ]            = 'yes' === ( $all['debug'] ?? 'no' ) ? __( 'On', 'wareferry-for-quivo' ) : __( 'Off', 'wareferry-for-quivo' );
		$rows[ __( 'Pending order checks', 'wareferry-for-quivo' ) ] = (string) $pending;

		return $rows;
	}

	/**
	 * Prints the section.
	 */
	public function render(): void {
		echo '<table class="wc_status_table widefat" cellspacing="0"><thead><tr><th colspan="2" data-export-label="' . esc_attr( $this->fulfiller->plugin_name() ) . '"><h2>' . esc_html( $this->fulfiller->plugin_name() ) . '</h2></th></tr></thead><tbody>';

		foreach ( $this->rows() as $label => $value ) {
			echo '<tr><td data-export-label="' . esc_attr( $label ) . '">' . esc_html( $label ) . ':</td><td>' . esc_html( $value ) . '</td></tr>';
		}

		echo '</tbody></table>';
	}
}
