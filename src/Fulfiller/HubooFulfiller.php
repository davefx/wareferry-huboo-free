<?php
/**
 * Huboo fulfiller adapter.
 *
 * @package Wareferry\Huboo
 */

namespace Wareferry\Huboo\Fulfiller;

use Wareferry\Huboo\Core\Fulfilment\FulfilmentClientInterface;
use Wareferry\Huboo\Core\Fulfiller\FulfillerInterface;
use Wareferry\Huboo\Core\Http\LoggingHttpClient;
use Wareferry\Huboo\Core\Http\WpHttpClient;
use Wareferry\Huboo\Core\Support\Logger;
use Wareferry\Huboo\Fulfiller\Api\HubooTransport;
use Wareferry\Huboo\Fulfiller\Auth\Credentials;

defined( 'ABSPATH' ) || exit;

/**
 * Plugs Huboo into the shared core.
 */
final class HubooFulfiller implements FulfillerInterface {

	/**
	 * Fulfiller id.
	 */
	public function id(): string {
		return 'huboo';
	}

	/**
	 * Fulfiller brand name.
	 */
	public function name(): string {
		return 'Huboo';
	}

	/**
	 * Plugin name.
	 */
	public function plugin_name(): string {
		return 'Wareferry for Huboo';
	}

	/**
	 * Huboo's client_order_id takes up to 190 characters.
	 */
	public function reference_max_length(): int {
		return HubooClient::MAX_REFERENCE_LENGTH;
	}

	/**
	 * Environment, API token and the optional contact details.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function settings_fields(): array {
		return array(
			'huboo_title' => array(
				'title'       => __( 'Huboo account', 'wareferry-for-huboo' ),
				'type'        => 'title',
				'description' => __( 'Create the API token in your Huboo dashboard (client.huboo.uk): click your account name, open Account details and, under API keys, give the key a name and click Create. For the sandbox, sign up at client-portal.sandbox.huboo.io and create the key in its settings. Huboo shows the token only once, and it expires one year after you create it. For the delivery service below, enter "default" to use the default shipping service of your Huboo account, or the exact name of another Huboo shipping service.', 'wareferry-for-huboo' ),
			),
			'environment' => array(
				'title'   => __( 'Environment', 'wareferry-for-huboo' ),
				'type'    => 'select',
				'default' => Credentials::ENV_SANDBOX,
				'options' => array(
					Credentials::ENV_SANDBOX    => __( 'Sandbox (testing)', 'wareferry-for-huboo' ),
					Credentials::ENV_PRODUCTION => __( 'Production', 'wareferry-for-huboo' ),
				),
			),
			'token'       => array(
				'title'       => __( 'API token', 'wareferry-for-huboo' ),
				'type'        => 'password',
				'description' => __( 'It expires one year after you create it: set yourself a reminder to create a new one in Huboo and paste it here.', 'wareferry-for-huboo' ),
			),
			'send_email'  => array(
				'title'       => __( 'Customer email', 'wareferry-for-huboo' ),
				'type'        => 'checkbox',
				'label'       => __( 'Send it to Huboo with each order', 'wareferry-for-huboo' ),
				'default'     => 'no',
				'description' => __( 'Huboo does not need it: without it, Huboo uses your account\'s email. Turn it on only if you want carriers to email your customers.', 'wareferry-for-huboo' ),
			),
			'send_phone'  => array(
				'title'       => __( 'Customer phone', 'wareferry-for-huboo' ),
				'type'        => 'checkbox',
				'label'       => __( 'Send it to Huboo with each order', 'wareferry-for-huboo' ),
				'default'     => 'no',
				'description' => __( 'Huboo does not need it. Turn it on if your carriers ask for a phone number, which some do for international parcels.', 'wareferry-for-huboo' ),
			),
		);
	}

	/**
	 * Secret keys.
	 *
	 * @return string[]
	 */
	public function secret_fields(): array {
		return array( 'token' );
	}

	/**
	 * Builds the real client from the stored settings.
	 *
	 * @param array<string, string> $settings Stored settings and secrets.
	 * @param Logger                $logger   Logger for API traffic.
	 */
	public function create_client( array $settings, Logger $logger ): FulfilmentClientInterface {
		$environment = Credentials::ENV_PRODUCTION === ( $settings['environment'] ?? '' ) ? Credentials::ENV_PRODUCTION : Credentials::ENV_SANDBOX;
		$http        = new LoggingHttpClient( new WpHttpClient( 'wareferry-for-huboo/' . WFHUBOO_VERSION ), $logger );

		return new HubooClient(
			new HubooTransport( new Credentials( $environment, $settings['token'] ?? '' ), $http ),
			'yes' === ( $settings['send_email'] ?? 'no' ),
			'yes' === ( $settings['send_phone'] ?? 'no' )
		);
	}

	/**
	 * Words that identify Huboo's own connector in a REST key description.
	 *
	 * @return string[]
	 */
	public function pull_connector_hints(): array {
		return array( 'huboo' );
	}

	/**
	 * Where order data goes, for the privacy policy text.
	 */
	public function privacy_destination(): string {
		return __( 'Huboo\'s API servers (api.huboo.uk)', 'wareferry-for-huboo' );
	}
}
