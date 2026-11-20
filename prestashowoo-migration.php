<?php
/**
 * Plugin Name: PrestaWoo Migration PRO
 * Plugin URI:  https://github.com/your-repo/prestashowoo-migration
 * Description: Professional and modular migrator to import PrestaShop catalogs (1.6 to 8.x) into WooCommerce, optimized for CRM sync with unique SKUs and original source IDs.
 * Version:     1.0.1
 * Author:      Senior Software Architect
 * Author URI:  https://your-portfolio.com
 * License:     GPL2
 * Text Domain: prestashowoo-migration
 * Domain Path: /languages
 *
 * @package    PrestaWoo_Migration
 */

// Secure file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// Define core constants.
define( 'PRESTAWOO_MIGRATION_VERSION', '1.0.0' );
define( 'PRESTAWOO_MIGRATION_PATH', plugin_dir_path( __FILE__ ) );
define( 'PRESTAWOO_MIGRATION_URL', plugin_dir_url( __FILE__ ) );
define( 'PRESTAWOO_MIGRATION_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Activation checks.
 */
function activate_prestashowoo_migration() {
	// Check if WooCommerce is active.
	if ( ! in_array( 'woocommerce/woocommerce.php', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ), true ) ) {
		deactivate_plugins( PRESTAWOO_MIGRATION_BASENAME );
		wp_die(
			esc_html__( 'PrestaWoo Migration PRO requires WooCommerce to be installed and active.', 'prestashowoo-migration' ),
			esc_html__( 'Plugin Activation Error', 'prestashowoo-migration' ),
			array( 'back_link' => true )
		);
	}
}
register_activation_hook( __FILE__, 'activate_prestashowoo_migration' );

/**
 * Core plugin class loading.
 */
require_once PRESTAWOO_MIGRATION_PATH . 'includes/class-prestashowoo-migration.php';

/**
 * Begins execution of the plugin.
 */
function run_prestashowoo_migration() {
	$plugin = new PrestaWoo_Migration();
	$plugin->run();
}
run_prestashowoo_migration();
