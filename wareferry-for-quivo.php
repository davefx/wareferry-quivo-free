<?php

/**
 * Plugin Name:          Wareferry for Quivo
 * Plugin URI:           https://davefx.com/
 * Description:          Send WooCommerce orders to your Quivo fulfilment warehouse and track them until delivery. Not affiliated with or endorsed by Quivo.
 * Version:              0.1.2
 * Requires at least:    7.0
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 10.0
 * WC tested up to:      11.3
 * Author:               David Marín Carreño
 * Author URI:           https://davefx.com
 * License:              GPLv3 or later
 * License URI:          https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:          wareferry-for-quivo
 * Domain Path:          /languages
 *
 * @package Wareferry\Quivo
 *
 * The free build carries no compiled translations: WordPress.org serves them from
 * translate.wordpress.org and asks that plugins not ship them. The premium build is not hosted
 * there and needs the ones it carries, so the compiled files are premium-only. The .pot
 * template stays, so the Domain Path keeps pointing at an existing folder. Comma-separated.
 *
 */
defined( 'ABSPATH' ) || exit;
/*
 * Freemius, and the wrapper that lets the free and premium builds coexist.
 *
 * The whole plugin lives inside the `else` below. When both builds are
 * installed, the premium one loads first and defines wfquivo_fs(); the free one
 * then takes the `if` branch, hands over its basename and runs none of its own
 * logic. Without the wrapper both would boot.
 *
 * `is_premium` is true because this repository *is* the premium build. When
 * Freemius generates the free zip it removes the paths the header above lists as
 * premium, and every block gated on one of the SDK's premium helpers, and sets
 * the flags that build needs. There is deliberately no `wp_org_gatekeeper` or
 * `is_org_compliant` here: Freemius injects those into the generated free
 * version. AGENTS.md has the rules for writing premium code.
 */
if ( function_exists( 'wfquivo_fs' ) ) {
    wfquivo_fs()->set_basename( false, __FILE__ );
} else {
    define( 'WFQUIVO_VERSION', '0.1.2' );
    define( 'WFQUIVO_PLUGIN_FILE', __FILE__ );
    define( 'WFQUIVO_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
    define( 'WFQUIVO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
    define( 'WFQUIVO_MIN_PHP', '7.4' );
    define( 'WFQUIVO_MIN_WC', '10.0' );
    if ( !function_exists( 'wfquivo_fs' ) ) {
        /**
         * The Freemius instance for this plugin.
         *
         * @return Freemius
         */
        function wfquivo_fs() {
            global $wfquivo_fs;
            if ( !isset( $wfquivo_fs ) ) {
                require_once __DIR__ . '/vendor/freemius/start.php';
                $wfquivo_fs = fs_dynamic_init( array(
                    'id'               => '45912',
                    'slug'             => 'wareferry-for-quivo',
                    'premium_slug'     => 'wareferry-for-quivo-premium',
                    'type'             => 'plugin',
                    'public_key'       => 'pk_6cf1b459351a4a875f726faf3892f',
                    'is_premium'       => false,
                    'premium_suffix'   => 'Premium',
                    'has_addons'       => false,
                    'has_paid_plans'   => true,
                    'menu'             => array(
                        'first-path' => 'admin.php?page=wc-settings&tab=integration&section=wfquivo',
                        'contact'    => false,
                        'support'    => false,
                    ),
                    'is_live'          => true,
                    'is_org_compliant' => true,
                ) );
            }
            return $wfquivo_fs;
        }

        wfquivo_fs();
        /**
         * Fires once the Freemius SDK has been initialised for this plugin.
         *
         * Anything that needs the licence state must wait for this rather than calling
         * wfquivo_fs() at file scope.
         *
         * @since 0.1.0
         */
        do_action( 'wfquivo_fs_loaded' );
    }
    /**
     * Removes the plugin's data when it is deleted.
     *
     * On Freemius' `after_uninstall` rather than in an uninstall.php: WordPress runs
     * uninstall.php *instead of* the uninstall hooks, so shipping both would stop
     * Freemius hearing about the uninstall, and Freemius refuses packages that contain
     * one. The autoloader is required here because, during uninstall, WordPress has
     * included this file on its own and the rest of the bootstrap has not run.
     *
     * @return void
     */
    function wfquivo_uninstall() {
        $autoload = __DIR__ . '/vendor/autoload.php';
        if ( !file_exists( $autoload ) ) {
            return;
        }
        require_once $autoload;
        \Wareferry\Quivo\Core\Lifecycle::uninstall();
    }

    wfquivo_fs()->add_action( 'after_uninstall', 'wfquivo_uninstall' );
    if ( !is_readable( WFQUIVO_PLUGIN_DIR . 'vendor/autoload.php' ) ) {
        add_action( 'admin_notices', static function () {
            echo '<div class="notice notice-error"><p>';
            echo esc_html__( 'Wareferry for Quivo is missing its autoloader. Please reinstall the plugin from a release package.', 'wareferry-for-quivo' );
            echo '</p></div>';
        } );
        return;
    }
    require_once WFQUIVO_PLUGIN_DIR . 'vendor/autoload.php';
    // The "More plugins" section shared by every DaveFX plugin (free code; newest copy wins).
    require_once WFQUIVO_PLUGIN_DIR . 'libraries/dfx-plugin-showcase/load.php';
    // Feature compatibility must be declared before WooCommerce initialises, so it cannot wait for plugins_loaded.
    add_action( 'before_woocommerce_init', array(\Wareferry\Quivo\Core\Compat\FeaturesCompat::class, 'declare_compatibility') );
    register_activation_hook( __FILE__, array(\Wareferry\Quivo\Core\Lifecycle::class, 'activate') );
    register_deactivation_hook( __FILE__, array(\Wareferry\Quivo\Core\Lifecycle::class, 'deactivate') );
    // The only line that ties the shared core to this plugin's fulfiller.
    add_action( 'plugins_loaded', array(\Wareferry\Quivo\Core\Plugin::instance( new \Wareferry\Quivo\Fulfiller\QuivoFulfiller() ), 'boot'), 20 );
}