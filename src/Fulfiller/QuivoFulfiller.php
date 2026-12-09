<?php
/**
 * Quivo fulfiller adapter.
 *
 * @package Wareferry\Quivo
 */

namespace Wareferry\Quivo\Fulfiller;

use Wareferry\Quivo\Core\Fulfilment\FulfilmentClientInterface;
use Wareferry\Quivo\Core\Fulfiller\FulfillerInterface;
use Wareferry\Quivo\Core\Http\LoggingHttpClient;
use Wareferry\Quivo\Core\Http\WpHttpClient;
use Wareferry\Quivo\Core\Support\Logger;
use Wareferry\Quivo\Fulfiller\Api\Endpoints;
use Wareferry\Quivo\Fulfiller\Api\QuivoTransport;
use Wareferry\Quivo\Fulfiller\Auth\Credentials;

defined( 'ABSPATH' ) || exit;

/**
 * Plugs Quivo into the shared core.
 */
final class QuivoFulfiller implements FulfillerInterface {

	/**
	 * Fulfiller id.
	 */
	public function id(): string {
		return 'quivo';
	}

	/**
	 * Fulfiller brand name.
	 */
	public function name(): string {
		return 'Quivo';
	}

	/**
	 * Plugin name.
	 */
	public function plugin_name(): string {
		return 'Wareferry for Quivo';
	}

	/**
	 * Quivo's orderIdentifier and orderReference take up to 40 characters.
	 */
	public function reference_max_length(): int {
		return Endpoints::MAX_ORDER_IDENTIFIER;
	}

	/**
	 * API credential, environment, seller and contact opt-ins.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function settings_fields(): array {
		return array(
			'quivo_title'   => array(
				'title'       => __( 'Quivo account', 'wareferry-for-quivo' ),
				'type'        => 'title',
				'description' => __( 'In The Connector, signed in as an Account Admin, open Admin → API Credentials and click New Credential. Give it a name such as "WooCommerce", choose the User role and copy the client ID and the client secret. A credential works only in the environment where you created it: use app-sandbox.quivo.co for the sandbox and app.quivo.co for production.', 'wareferry-for-quivo' ),
			),
			'environment'   => array(
				'title'   => __( 'Environment', 'wareferry-for-quivo' ),
				'type'    => 'select',
				'default' => Credentials::ENV_SANDBOX,
				'options' => array(
					Credentials::ENV_SANDBOX    => __( 'Sandbox (testing)', 'wareferry-for-quivo' ),
					Credentials::ENV_PRODUCTION => __( 'Production', 'wareferry-for-quivo' ),
				),
			),
			'client_id'     => array(
				'title'       => __( 'Client ID', 'wareferry-for-quivo' ),
				'type'        => 'text',
				'description' => __( 'It starts with qak_.', 'wareferry-for-quivo' ),
			),
			'client_secret' => array(
				'title'       => __( 'Client secret', 'wareferry-for-quivo' ),
				'type'        => 'password',
				'description' => __( 'The Connector shows it only once. Credentials expire after one year: rotate the credential before then and paste the new ID and secret here.', 'wareferry-for-quivo' ),
			),
			'seller_id'     => array(
				'title'       => __( 'Seller ID (optional)', 'wareferry-for-quivo' ),
				'type'        => 'text',
				'description' => __( 'Leave it empty: the plugin uses the seller the credential belongs to. Fill it in only if the connection test asks you to choose one.', 'wareferry-for-quivo' ),
			),
			'send_email'    => array(
				'title'       => __( 'Customer email', 'wareferry-for-quivo' ),
				'type'        => 'checkbox',
				'label'       => __( 'Send it to Quivo with each order', 'wareferry-for-quivo' ),
				'default'     => 'no',
				'description' => __( 'Quivo does not require it to ship. Turn it on only if Quivo or your carriers ask for it.', 'wareferry-for-quivo' ),
			),
			'send_phone'    => array(
				'title'       => __( 'Customer phone', 'wareferry-for-quivo' ),
				'type'        => 'checkbox',
				'label'       => __( 'Send it to Quivo with each order', 'wareferry-for-quivo' ),
				'default'     => 'no',
				'description' => __( 'Quivo does not require it to ship. Turn it on only if Quivo or your carriers ask for it.', 'wareferry-for-quivo' ),
			),
		);
	}

	/**
	 * Secret keys.
	 *
	 * @return string[]
	 */
	public function secret_fields(): array {
		return array( 'client_secret' );
	}

	/**
	 * Builds the real client from the stored settings.
	 *
	 * @param array<string, string> $settings Stored settings and secrets.
	 * @param Logger                $logger   Logger for API traffic.
	 */
	public function create_client( array $settings, Logger $logger ): FulfilmentClientInterface {
		$environment = Credentials::ENV_PRODUCTION === ( $settings['environment'] ?? '' ) ? Credentials::ENV_PRODUCTION : Credentials::ENV_SANDBOX;
		$seller      = (int) preg_replace( '/\D/', '', (string) ( $settings['seller_id'] ?? '' ) );
		$http        = new LoggingHttpClient( new WpHttpClient( 'wareferry-for-quivo/' . WFQUIVO_VERSION ), $logger );

		return new QuivoClient(
			new QuivoTransport( new Credentials( $environment, $settings['client_id'] ?? '', $settings['client_secret'] ?? '', $seller ), $http ),
			'yes' === ( $settings['send_email'] ?? 'no' ),
			'yes' === ( $settings['send_phone'] ?? 'no' ),
			self::language( function_exists( 'get_locale' ) ? (string) get_locale() : '' )
		);
	}

	/**
	 * Language Quivo accepts for article names, from a WordPress locale (en_US → EN); EN when
	 * the site's language is not one of them.
	 *
	 * @param string $locale WordPress locale.
	 */
	public static function language( string $locale ): string {
		$code = strtoupper( substr( $locale, 0, 2 ) );

		return in_array( $code, Endpoints::ARTICLE_LANGUAGES, true ) ? $code : 'EN';
	}

	/**
	 * Words that identify Quivo's own connector in a REST key description.
	 *
	 * @return string[]
	 */
	public function pull_connector_hints(): array {
		return array( 'quivo' );
	}

	/**
	 * Where order data goes, for the privacy policy text.
	 */
	public function privacy_destination(): string {
		return __( 'Quivo\'s API servers (api.quivo.co)', 'wareferry-for-quivo' );
	}
}
