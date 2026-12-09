<?php
/**
 * 4PX fulfiller adapter.
 *
 * @package Wareferry\FourPx
 */

namespace Wareferry\FourPx\Fulfiller;

use Wareferry\FourPx\Core\Fulfilment\FulfilmentClientInterface;
use Wareferry\FourPx\Core\Fulfiller\FulfillerInterface;
use Wareferry\FourPx\Core\Http\LoggingHttpClient;
use Wareferry\FourPx\Core\Http\WpHttpClient;
use Wareferry\FourPx\Core\Support\Logger;
use Wareferry\FourPx\Fulfiller\Api\FourPxTransport;
use Wareferry\FourPx\Fulfiller\Auth\Credentials;

defined( 'ABSPATH' ) || exit;

/**
 * Plugs 4PX into the shared core.
 */
final class FourPxFulfiller implements FulfillerInterface {

	/**
	 * Fulfiller id.
	 */
	public function id(): string {
		return '4px';
	}

	/**
	 * Fulfiller brand name.
	 */
	public function name(): string {
		return '4PX';
	}

	/**
	 * Plugin name.
	 */
	public function plugin_name(): string {
		return 'Wareferry for 4PX';
	}

	/**
	 * 4PX's ref_no takes up to 50 characters.
	 */
	public function reference_max_length(): int {
		return FourPxClient::MAX_REFERENCE_LENGTH;
	}

	/**
	 * AppKey, AppSecret, environment and contact data.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function settings_fields(): array {
		return array(
			'fourpx_title' => array(
				'title'       => __( '4PX account', 'wareferry-for-4px' ),
				'type'        => 'title',
				'description' => __( 'On 4PX\'s open platform (open.4px.com), signed in as a 4PX merchant, create an app with the overseas warehouse service (海外仓服务) and copy its AppKey and AppSecret. If calls are refused as not authorised, ask 4PX support to enable the overseas warehouse service for your app.', 'wareferry-for-4px' ),
			),
			'environment'  => array(
				'title'   => __( 'Environment', 'wareferry-for-4px' ),
				'type'    => 'select',
				'default' => Credentials::ENV_TEST,
				'options' => array(
					Credentials::ENV_TEST       => __( 'Test (open-test.4px.com)', 'wareferry-for-4px' ),
					Credentials::ENV_PRODUCTION => __( 'Production', 'wareferry-for-4px' ),
				),
			),
			'app_key'      => array(
				'title' => __( 'AppKey', 'wareferry-for-4px' ),
				'type'  => 'text',
			),
			'app_secret'   => array(
				'title' => __( 'AppSecret', 'wareferry-for-4px' ),
				'type'  => 'password',
			),
			'send_phone'   => array(
				'title'       => __( 'Customer phone', 'wareferry-for-4px' ),
				'type'        => 'checkbox',
				'label'       => __( 'Send it to 4PX with each order', 'wareferry-for-4px' ),
				'default'     => 'yes',
				'description' => __( '4PX\'s terms ask for the recipient\'s phone number, and many carriers need it.', 'wareferry-for-4px' ),
			),
			'send_email'   => array(
				'title'   => __( 'Customer email', 'wareferry-for-4px' ),
				'type'    => 'checkbox',
				'label'   => __( 'Send it to 4PX with each order', 'wareferry-for-4px' ),
				'default' => 'no',
			),
		);
	}

	/**
	 * Secret keys.
	 *
	 * @return string[]
	 */
	public function secret_fields(): array {
		return array( 'app_secret' );
	}

	/**
	 * Builds the real client from the stored settings.
	 *
	 * @param array<string, string> $settings Stored settings and secrets.
	 * @param Logger                $logger   Logger for API traffic.
	 */
	public function create_client( array $settings, Logger $logger ): FulfilmentClientInterface {
		$environment = Credentials::ENV_PRODUCTION === ( $settings['environment'] ?? '' ) ? Credentials::ENV_PRODUCTION : Credentials::ENV_TEST;
		$http        = new LoggingHttpClient( new WpHttpClient( 'wareferry-for-4px/' . WF4PX_VERSION ), $logger );

		$phone       = 'no' !== ( $settings['send_phone'] ?? 'yes' );
		$email       = 'yes' === ( $settings['send_email'] ?? 'no' );
		$credentials = new Credentials( $environment, $settings['app_key'] ?? '', $settings['app_secret'] ?? '' );

		return new FourPxClient( new FourPxTransport( $credentials, $http ), $settings['warehouse_code'] ?? '', $phone, $email );
	}

	/**
	 * Words that identify 4PX's own connector in a REST key description.
	 *
	 * @return string[]
	 */
	public function pull_connector_hints(): array {
		return array( '4px', '递四方' );
	}

	/**
	 * Where order data goes, for the privacy policy text.
	 */
	public function privacy_destination(): string {
		return __( '4PX\'s open platform servers (open.4px.com)', 'wareferry-for-4px' );
	}
}
