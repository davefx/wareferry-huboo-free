<?php
/**
 * Section in WooCommerce → Status.
 *
 * @package Wareferry\Huboo
 */

namespace Wareferry\Huboo\Core\Admin;

use Wareferry\Huboo\Core\Fulfiller\FulfillerInterface;
use Wareferry\Huboo\Core\Order\Scheduler;
use Wareferry\Huboo\Core\Plugin;
use Wareferry\Huboo\Core\Settings\SettingsStore;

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
		$rows[ __( 'Version', 'wareferry-for-huboo' ) ]              = WFHUBOO_VERSION;
		$rows[ __( 'API', 'wareferry-for-huboo' ) ]                  = Plugin::use_mock_api() ? __( 'Simulated warehouse', 'wareferry-for-huboo' ) : __( 'Real API', 'wareferry-for-huboo' );
		$rows[ __( 'Settings present', 'wareferry-for-huboo' ) ]     = implode( ', ', $present );
		$rows[ __( 'Debug log', 'wareferry-for-huboo' ) ]            = 'yes' === ( $all['debug'] ?? 'no' ) ? __( 'On', 'wareferry-for-huboo' ) : __( 'Off', 'wareferry-for-huboo' );
		$rows[ __( 'Pending order checks', 'wareferry-for-huboo' ) ] = (string) $pending;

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
