<?php
/**
 * The core plugin class.
 *
 * This is used to define internationalization, admin-specific hooks, and
 * public-facing site hooks.
 *
 * @package    PrestaWoo_Migration
 * @subpackage PrestaWoo_Migration/includes
 */

// Secure file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PrestaWoo_Migration {

	/**
	 * The unique identifier of this plugin.
	 *
	 * @var string
	 */
	protected $plugin_name;

	/**
	 * The current version of the plugin.
	 *
	 * @var string
	 */
	protected $version;

	/**
	 * Define the core functionality of the plugin.
	 */
	public function __construct() {
		$this->plugin_name = 'prestashowoo-migration';
		$this->version     = PRESTAWOO_MIGRATION_VERSION;

		$this->load_dependencies();
		$this->set_locale();
		$this->define_admin_hooks();
		$this->define_public_hooks();
		$this->define_taxonomy_hooks();

		if ( class_exists( 'PrestaWoo_Updater' ) ) {
			PrestaWoo_Updater::get_instance();
		}
	}

	/**
	 * Load the required dependencies for this plugin.
	 */
	private function load_dependencies() {
		require_once PRESTAWOO_MIGRATION_PATH . 'includes/class-prestashowoo-db.php';
		require_once PRESTAWOO_MIGRATION_PATH . 'includes/class-prestashowoo-migrator.php';
		require_once PRESTAWOO_MIGRATION_PATH . 'includes/class-prestashowoo-admin.php';
		require_once PRESTAWOO_MIGRATION_PATH . 'includes/class-prestashowoo-updater.php';
	}

	/**
	 * Define the locale for this plugin for internationalization.
	 */
	private function set_locale() {
		add_action( 'plugins_loaded', array( $this, 'load_plugin_textdomain' ) );
	}

	/**
	 * Load the plugin text domain for translation.
	 */
	public function load_plugin_textdomain() {
		load_plugin_textdomain(
			'prestashowoo-migration',
			false,
			dirname( PRESTAWOO_MIGRATION_BASENAME ) . '/languages/'
		);
	}

	/**
	 * Register all of the hooks related to the admin area functionality
	 * of the plugin.
	 */
	private function define_admin_hooks() {
		$plugin_admin = new PrestaWoo_Migration_Admin( $this->get_plugin_name(), $this->get_version() );

		// Enqueue admin styles and scripts.
		add_action( 'admin_enqueue_scripts', array( $plugin_admin, 'enqueue_styles' ) );
		add_action( 'admin_enqueue_scripts', array( $plugin_admin, 'enqueue_scripts' ) );

		// Options Page menu registration.
		add_action( 'admin_menu', array( $plugin_admin, 'add_migration_admin_menu' ) );

		// Register Options settings field definitions.
		add_action( 'admin_init', array( $plugin_admin, 'register_settings' ) );
		add_action( 'admin_init', array( $plugin_admin, 'handle_force_update_check' ) );

		// AJAX Endpoints for UI flow.
		add_action( 'wp_ajax_prestashowoo_force_update_check', array( $plugin_admin, 'ajax_force_update_check' ) );
		add_action( 'wp_ajax_prestashowoo_test_connection', array( $plugin_admin, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_prestashowoo_get_stats', array( $plugin_admin, 'ajax_get_stats' ) );
		add_action( 'wp_ajax_prestashowoo_import_batch', array( $plugin_admin, 'ajax_import_batch' ) );
		add_action( 'wp_ajax_prestashowoo_get_languages', array( $plugin_admin, 'ajax_get_languages' ) );
		add_action( 'wp_ajax_prestashowoo_clear_data', array( $plugin_admin, 'ajax_clear_data' ) );
		add_action( 'wp_ajax_prestashowoo_reset_store_data', array( $plugin_admin, 'ajax_reset_store_data' ) );
		add_action( 'wp_ajax_prestashowoo_diagnostic_brands', array( $plugin_admin, 'ajax_diagnostic_brands' ) );
		add_action( 'wp_ajax_prestashowoo_import_global_config', array( $plugin_admin, 'ajax_import_global_config' ) );
		add_action( 'wp_ajax_prestashowoo_save_checkpoint', array( $plugin_admin, 'ajax_save_checkpoint' ) );
		add_action( 'wp_ajax_prestashowoo_clear_checkpoint', array( $plugin_admin, 'ajax_clear_checkpoint' ) );
		add_action( 'wp_ajax_prestashowoo_count_invoices', array( $plugin_admin, 'ajax_count_invoices' ) );
		add_action( 'wp_ajax_prestashowoo_count_products_export', array( $plugin_admin, 'ajax_count_products_export' ) );
		add_action( 'wp_ajax_prestashowoo_count_orders_export', array( $plugin_admin, 'ajax_count_orders_export' ) );

		// Admin brand list taxonomy column filters.
		add_filter( 'manage_edit-product_brand_columns', array( $plugin_admin, 'add_brand_columns' ) );
		add_action( 'manage_product_brand_custom_column', array( $plugin_admin, 'display_brand_column_content' ), 10, 3 );

		// Direct CSV export endpoint for Loyalty Points (CRM Migration).
		add_action( 'admin_post_prestashowoo_export_loyalty_csv', array( $plugin_admin, 'handle_export_loyalty_csv' ) );

		// Direct CSV export endpoint for PrestaShop Invoices (Contabilidad y Fiscalidad).
		add_action( 'admin_post_prestashowoo_export_invoices_csv', array( $plugin_admin, 'handle_export_invoices_csv' ) );

		// Direct CSV export endpoint for Products (Precios Coste, PVP, Stock, Márgenes).
		add_action( 'admin_post_prestashowoo_export_products_csv', array( $plugin_admin, 'handle_export_products_csv' ) );

		// Direct CSV export endpoint for Orders (Histórico de Pedidos).
		add_action( 'admin_post_prestashowoo_export_orders_csv', array( $plugin_admin, 'handle_export_orders_csv' ) );

		// User profile & list table columns for Loyalty Points.
		add_filter( 'manage_users_columns', array( $plugin_admin, 'add_loyalty_points_user_column' ) );
		add_filter( 'manage_users_custom_column', array( $plugin_admin, 'display_loyalty_points_user_column' ), 10, 3 );
		add_action( 'show_user_profile', array( $plugin_admin, 'display_user_loyalty_fields' ) );
		add_action( 'edit_user_profile', array( $plugin_admin, 'display_user_loyalty_fields' ) );
		add_action( 'personal_options_update', array( $plugin_admin, 'save_user_loyalty_fields' ) );
		add_action( 'edit_user_profile_update', array( $plugin_admin, 'save_user_loyalty_fields' ) );
	}

	/**
	 * Register public-facing SEO hooks.
	 */
	private function define_public_hooks() {
		$settings = get_option( 'prestashowoo_migration_settings', array() );
		if ( ! empty( $settings['enable_redirects'] ) && (int) $settings['enable_redirects'] === 1 ) {
			add_action( 'template_redirect', array( $this, 'run_seo_redirects' ) );
		}
	}

	/**
	 * Run the 301 redirection check on template_redirect.
	 */
	public function run_seo_redirects() {
		$settings = get_option( 'prestashowoo_migration_settings', array() );
		$shop_url = ! empty( $settings['shop_url'] ) ? $settings['shop_url'] : '';
		
		// Dummy connection params since redirects only execute internal WP metadata queries.
		$db = new PrestaWoo_Migration_DB( '', '', '', '' );
		$migrator = new PrestaWoo_Migration_Migrator( $db, $shop_url );
		$migrator->handle_301_redirects();
	}

	/**
	 * Register taxonomy hooks.
	 */
	private function define_taxonomy_hooks() {
		add_action( 'init', array( $this, 'register_brands_taxonomy' ) );
	}

	/**
	 * Register custom Marcas (product_brand) WooCommerce taxonomy.
	 */
	public function register_brands_taxonomy() {
		$labels = array(
			'name'              => _x( 'Marcas', 'taxonomy general name', 'prestashowoo-migration' ),
			'singular_name'     => _x( 'Marca', 'taxonomy singular name', 'prestashowoo-migration' ),
			'search_items'      => __( 'Buscar Marcas', 'prestashowoo-migration' ),
			'all_items'         => __( 'Todas las Marcas', 'prestashowoo-migration' ),
			'parent_item'       => __( 'Marca Padre', 'prestashowoo-migration' ),
			'parent_item_colon' => __( 'Marca Padre:', 'prestashowoo-migration' ),
			'edit_item'         => __( 'Editar Marca', 'prestashowoo-migration' ),
			'update_item'       => __( 'Actualizar Marca', 'prestashowoo-migration' ),
			'add_new_item'      => __( 'Añadir Nueva Marca', 'prestashowoo-migration' ),
			'new_item_name'     => __( 'Nombre de Nueva Marca', 'prestashowoo-migration' ),
			'menu_name'         => __( 'Marcas', 'prestashowoo-migration' ),
		);

		register_taxonomy( 'product_brand', array( 'product' ), array(
			'hierarchical'      => true,
			'labels'            => $labels,
			'show_ui'           => true,
			'show_admin_column' => true,
			'query_var'         => true,
			'rewrite'           => array( 'slug' => 'marca' ),
		) );
	}

	/**
	 * Run the loader to execute all of the hooks with WordPress.
	 */
	public function run() {
		// Additional run hooks can go here if needed.
	}

	/**
	 * The name of the plugin used to uniquely identify it within the context of
	 * WordPress and to define internationalization functionality.
	 *
	 * @return string The name of the plugin.
	 */
	public function get_plugin_name() {
		return $this->plugin_name;
	}

	/**
	 * Retrieve the version number of the plugin.
	 *
	 * @return string The version number of the plugin.
	 */
	public function get_version() {
		return $this->version;
	}
}
