<?php
/**
 * The admin-specific functionality of the plugin.
 *
 * Defines the settings options pages, enqueues scripts, and handles
 * the secure AJAX endpoints for batch processing.
 *
 * @package    PrestaWoo_Migration
 * @subpackage PrestaWoo_Migration/includes
 */

// Secure file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PrestaWoo_Migration_Admin {

	/**
	 * The ID of this plugin.
	 *
	 * @var string
	 */
	private $plugin_name;

	/**
	 * The version of this plugin.
	 *
	 * @var string
	 */
	private $version;

	/**
	 * Initialize the class and set its properties.
	 */
	public function __construct( $plugin_name, $version ) {
		$this->plugin_name = $plugin_name;
		$this->version     = $version;
	}

	/**
	 * Register the stylesheets for the admin area.
	 *
	 * Enqueued only on our specific dashboard page using page query parameter.
	 */
	public function enqueue_styles() {
		if ( ! isset( $_GET['page'] ) || $_GET['page'] !== 'prestashowoo-migration' ) {
			return;
		}

		// Use dynamic version to force browser cache bypass in development and testing.
		wp_enqueue_style(
			'prestashowoo-migration-admin-css',
			PRESTAWOO_MIGRATION_URL . 'admin/css/admin-style.css',
			array(),
			time(),
			'all'
		);
	}

	/**
	 * Register the JavaScript for the admin area.
	 *
	 * Enqueued only on our specific dashboard page. Loads in the footer.
	 */
	public function enqueue_scripts() {
		if ( ! isset( $_GET['page'] ) || $_GET['page'] !== 'prestashowoo-migration' ) {
			return;
		}

		// Load in footer (true) to ensure DOM elements are fully rendered.
		wp_enqueue_script(
			'prestashowoo-migration-admin-js',
			PRESTAWOO_MIGRATION_URL . 'admin/js/admin-script.js',
			array( 'jquery' ),
			time(),
			true
		);

		wp_localize_script(
			'prestashowoo-migration-admin-js',
			'prestashowoo_ajax',
			array(
				'ajax_url'   => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'prestashowoo_migration_nonce' ),
				'checkpoint' => get_option( 'prestashowoo_sync_checkpoint', null ),
			)
		);
	}

	/**
	 * Register the migration admin settings page under the dashboard menu.
	 *
	 * Uses dashicons-update (circular sync arrow) as menu icon.
	 */
	public function add_migration_admin_menu() {
		add_menu_page(
			__( 'PrestaWoo Migration PRO', 'prestashowoo-migration' ),
			'PrestaWoo',
			'manage_options',
			'prestashowoo-migration',
			array( $this, 'display_migration_page' ),
			'dashicons-update',
			80
		);
	}

	/**
	 * Register WordPress settings.
	 */
	public function register_settings() {
		register_setting( 'prestashowoo_migration_options_group', 'prestashowoo_migration_settings' );
	}

	/**
	 * Display the admin dashboard partial page.
	 */
	public function display_migration_page() {
		require_once PRESTAWOO_MIGRATION_PATH . 'admin/partials/admin-display.php';
	}

	/**
	 * AJAX: Validate database connection.
	 */
	public function ajax_test_connection() {
		check_ajax_referer( 'prestashowoo_migration_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden: Insufficient privileges.', 'prestashowoo-migration' ) ) );
		}

		$db_host   = sanitize_text_field( $_POST['db_host'] );
		$db_user   = sanitize_text_field( $_POST['db_user'] );
		$db_pass   = sanitize_text_field( $_POST['db_pass'] );
		$db_name   = sanitize_text_field( $_POST['db_name'] );
		$db_port   = ! empty( $_POST['db_port'] ) ? (int) $_POST['db_port'] : 3306;
		$db_prefix = sanitize_text_field( $_POST['db_prefix'] );

		try {
			$db = new PrestaWoo_Migration_DB( $db_host, $db_user, $db_pass, $db_name, $db_prefix, $db_port );
			$db->test_connection();
			
			wp_send_json_success( array( 'message' => __( 'Success! Connection verified. PrestaShop database is reachable.', 'prestashowoo-migration' ) ) );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * AJAX: Retrieve list of active languages from PrestaShop database.
	 */
	public function ajax_get_languages() {
		check_ajax_referer( 'prestashowoo_migration_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden.', 'prestashowoo-migration' ) ) );
		}

		$db_host   = sanitize_text_field( $_POST['db_host'] );
		$db_user   = sanitize_text_field( $_POST['db_user'] );
		$db_pass   = sanitize_text_field( $_POST['db_pass'] );
		$db_name   = sanitize_text_field( $_POST['db_name'] );
		$db_port   = ! empty( $_POST['db_port'] ) ? (int) $_POST['db_port'] : 3306;
		$db_prefix = sanitize_text_field( $_POST['db_prefix'] );

		try {
			$db = new PrestaWoo_Migration_DB( $db_host, $db_user, $db_pass, $db_name, $db_prefix, $db_port );
			$languages = $db->get_languages();
			wp_send_json_success( array( 'languages' => $languages ) );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * AJAX: Fetch catalog stats dynamically for Products, Categories, Customers, Orders, and Brands.
	 */
	public function ajax_get_stats() {
		check_ajax_referer( 'prestashowoo_migration_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden.', 'prestashowoo-migration' ) ) );
		}

		$settings = get_option( 'prestashowoo_migration_settings', array() );
		if ( empty( $settings ) ) {
			wp_send_json_error( array( 'message' => __( 'No configurations saved.', 'prestashowoo-migration' ) ) );
		}

		$date_from_val = ! empty( $_POST['date_from'] ) ? sanitize_text_field( $_POST['date_from'] ) : '';
		$date_to_val   = ! empty( $_POST['date_to'] ) ? sanitize_text_field( $_POST['date_to'] ) : '';
		$active_only   = isset( $_POST['active_only'] ) ? (int) $_POST['active_only'] === 1 : false;

		$date_from = ! empty( $date_from_val ) ? $date_from_val . ' 00:00:00' : '1970-01-01 00:00:00';
		$date_to   = ! empty( $date_to_val ) ? $date_to_val . ' 23:59:59' : '2099-12-31 23:59:59';

		try {
			$db = new PrestaWoo_Migration_DB(
				$settings['db_host'],
				$settings['db_user'],
				$settings['db_pass'],
				$settings['db_name'],
				$settings['db_prefix'],
				$settings['db_port']
			);

			$id_lang = ! empty( $settings['id_lang'] ) ? (int) $settings['id_lang'] : 1;

			// Fetch stats.
			$total_products     = $db->get_total_products( $id_lang, $date_from, $date_to, $active_only );
			$total_categories   = count( $db->get_categories( $id_lang ) );
			$total_brands       = $db->get_total_manufacturers();
			$total_customers    = $db->get_total_customers( $date_from, $date_to );
			$total_orders       = $db->get_total_orders( $date_from, $date_to );

			wp_send_json_success( array(
				'products'   => $total_products,
				'categories' => $total_categories,
				'brands'     => $total_brands,
				'customers'  => $total_customers,
				'orders'     => $total_orders,
			) );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * Completely suppress and disable all outgoing emails during migration.
	 *
	 * Prevents WooCommerce and WordPress from emailing customers when historical orders
	 * are imported/completed, or when customer accounts are created.
	 */
	public static function disable_all_emails() {
		// 1. Universal WordPress mail blocker - absolute failsafe
		add_filter( 'pre_wp_mail', '__return_false', 999999 );

		// 2. Disable WooCommerce email notification triggers
		add_filter( 'woocommerce_email_enabled_new_order', '__return_false', 999999 );
		add_filter( 'woocommerce_email_enabled_customer_completed_order', '__return_false', 999999 );
		add_filter( 'woocommerce_email_enabled_customer_processing_order', '__return_false', 999999 );
		add_filter( 'woocommerce_email_enabled_customer_on_hold_order', '__return_false', 999999 );
		add_filter( 'woocommerce_email_enabled_customer_new_account', '__return_false', 999999 );
		add_filter( 'woocommerce_email_enabled_customer_invoice', '__return_false', 999999 );
		add_filter( 'woocommerce_email_enabled_customer_note', '__return_false', 999999 );
		add_filter( 'woocommerce_email_enabled_customer_reset_password', '__return_false', 999999 );

		// 3. Remove all transactional email notifications attached to order transitions
		remove_all_actions( 'woocommerce_order_status_pending_to_completed_notification' );
		remove_all_actions( 'woocommerce_order_status_completed_notification' );
		remove_all_actions( 'woocommerce_order_status_pending_to_processing_notification' );
		remove_all_actions( 'woocommerce_order_status_processing_notification' );
		remove_all_actions( 'woocommerce_order_status_pending_to_on-hold_notification' );
		remove_all_actions( 'woocommerce_order_status_on-hold_notification' );
		remove_all_actions( 'woocommerce_order_status_failed_notification' );
		remove_all_actions( 'woocommerce_order_status_cancelled_notification' );
		remove_all_actions( 'woocommerce_created_customer_notification' );

		// 4. Disable WooCommerce email classes
		add_filter( 'woocommerce_email_classes', '__return_empty_array', 999999 );

		// 5. If WooCommerce mailer is initialized, disable each individual email object
		if ( function_exists( 'WC' ) && WC()->mailer() ) {
			$emails = WC()->mailer()->get_emails();
			if ( is_array( $emails ) ) {
				foreach ( $emails as $email ) {
					if ( is_object( $email ) && isset( $email->enabled ) ) {
						$email->enabled = 'no';
					}
				}
			}
		}
	}

	/**
	 * AJAX: Batch migration execution based on selected entity.
	 */
	public function ajax_import_batch() {
		check_ajax_referer( 'prestashowoo_migration_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden: Insufficient privileges.', 'prestashowoo-migration' ) ) );
		}

		// Silence all email systems immediately before processing any records
		self::disable_all_emails();

		$offset        = isset( $_POST['offset'] ) ? (int) $_POST['offset'] : 0;
		$limit         = isset( $_POST['limit'] ) ? (int) $_POST['limit'] : 10;
		$entity        = isset( $_POST['entity'] ) ? sanitize_key( $_POST['entity'] ) : 'products';
		$settings = get_option( 'prestashowoo_migration_settings', array() );
		if ( empty( $settings ) ) {
			wp_send_json_error( array( 'message' => __( 'Configurations not loaded.', 'prestashowoo-migration' ) ) );
		}

		$import_images = true;
		if ( isset( $settings['import_images'] ) ) {
			$import_images = (int) $settings['import_images'] === 1;
		}
		if ( isset( $_POST['import_images'] ) ) {
			$val = $_POST['import_images'];
			if ( $val === '0' || $val === 'false' || $val === 0 || $val === false || $val === 'no' ) {
				$import_images = false;
			} else {
				$import_images = true;
			}
		}

		$active_only = false;
		if ( isset( $settings['sync_active_only'] ) ) {
			$active_only = (int) $settings['sync_active_only'] === 1;
		}
		if ( isset( $_POST['active_only'] ) ) {
			$val = $_POST['active_only'];
			if ( $val === '1' || $val === 'true' || $val === 1 || $val === true || $val === 'yes' ) {
				$active_only = true;
			} else {
				$active_only = false;
			}
		}

		$date_from_val = ! empty( $_POST['date_from'] ) ? sanitize_text_field( $_POST['date_from'] ) : '';
		$date_to_val   = ! empty( $_POST['date_to'] ) ? sanitize_text_field( $_POST['date_to'] ) : '';

		$date_from = ! empty( $date_from_val ) ? $date_from_val . ' 00:00:00' : '1970-01-01 00:00:00';
		$date_to   = ! empty( $date_to_val ) ? $date_to_val . ' 23:59:59' : '2099-12-31 23:59:59';

		try {
			$db = new PrestaWoo_Migration_DB(
				$settings['db_host'],
				$settings['db_user'],
				$settings['db_pass'],
				$settings['db_name'],
				$settings['db_prefix'],
				$settings['db_port']
			);

			$id_lang  = ! empty( $settings['id_lang'] ) ? (int) $settings['id_lang'] : 1;
			$shop_url = ! empty( $settings['shop_url'] ) ? $settings['shop_url'] : '';

			$migrator  = new PrestaWoo_Migration_Migrator( $db, $shop_url, $import_images );
			$processed = 0;
			$logs      = array();
			$logs[] = '[Debug] PHP $_POST[\'import_images\'] value is: ' . ( isset( $_POST['import_images'] ) ? $_POST['import_images'] : 'not set' );
			$logs[] = '[Debug] PHP parsed $import_images value is: ' . ( $import_images ? 'true' : 'false' );
			$done      = false;

			switch ( $entity ) {
				case 'brands':
					$brands_batch = $db->get_manufacturers_batch( $id_lang, $limit, $offset );
					if ( empty( $brands_batch ) ) {
						$done = true;
					} else {
						foreach ( $brands_batch as $brand ) {
							try {
								$res = $migrator->import_brand( $brand );
								$processed++;
								$logs = array_merge( $logs, $res['logs'] );
							} catch ( Exception $e ) {
								$logs[] = sprintf( __( 'Error Brand ID %d: %s', 'prestashowoo-migration' ), $brand['id_manufacturer'], $e->getMessage() );
							}
						}
					}
					break;

				case 'categories':
					$categories = $db->get_categories( $id_lang );
					$slice = array_slice( $categories, $offset, $limit );
					if ( empty( $slice ) ) {
						$done = true;
					} else {
						foreach ( $slice as $cat ) {
							try {
								$res = $migrator->import_category( $cat );
								$processed++;
								$logs = array_merge( $logs, $res['logs'] );
							} catch ( Exception $e ) {
								$logs[] = sprintf( __( 'Error Category ID %d: %s', 'prestashowoo-migration' ), $cat['id_category'], $e->getMessage() );
							}
						}
					}
					break;

				case 'products':
					$products_batch = $db->get_products_batch( $id_lang, $limit, $offset, $date_from, $date_to, $active_only );
					if ( empty( $products_batch ) ) {
						$done = true;
					} else {
						foreach ( $products_batch as $prod ) {
							try {
								$res = $migrator->import_product( $prod, $id_lang );
								$processed++;
								$logs = array_merge( $logs, $res['logs'] );
							} catch ( Exception $e ) {
								$logs[] = sprintf( __( 'Error Product ID %d: %s', 'prestashowoo-migration' ), $prod['id_product'], $e->getMessage() );
							}
						}
					}
					break;

				case 'customers':
					$customers_batch = $db->get_customers_batch( $date_from, $date_to, $limit, $offset );
					if ( empty( $customers_batch ) ) {
						$done = true;
					} else {
						foreach ( $customers_batch as $cust ) {
							try {
								$res = $migrator->import_customer( $cust );
								$processed++;
								$logs = array_merge( $logs, $res['logs'] );
							} catch ( Exception $e ) {
								$logs[] = sprintf( __( 'Error Customer ID %d: %s', 'prestashowoo-migration' ), $cust['id_customer'], $e->getMessage() );
							}
						}
					}
					break;

				case 'orders':
					$orders_batch = $db->get_orders_batch( $date_from, $date_to, $limit, $offset );
					if ( empty( $orders_batch ) ) {
						$done = true;
					} else {
						foreach ( $orders_batch as $order ) {
							try {
								$res = $migrator->import_order( $order );
								$processed++;
								$logs = array_merge( $logs, $res['logs'] );
							} catch ( Exception $e ) {
								$logs[] = sprintf( __( 'Error Order ID %d: %s', 'prestashowoo-migration' ), $order['id_order'], $e->getMessage() );
							}
						}
					}
					break;
			}

			wp_send_json_success( array(
				'done'            => $done,
				'processed_count' => $processed,
				'logs'            => $logs,
			) );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * AJAX: Maintenance utility to delete migrated data by type in batches.
	 */
	public function ajax_clear_data() {
		check_ajax_referer( 'prestashowoo_migration_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden: Insufficient privileges.', 'prestashowoo-migration' ) ) );
		}

		$entity = isset( $_POST['entity'] ) ? sanitize_key( $_POST['entity'] ) : '';
		if ( ! in_array( $entity, array( 'products', 'categories', 'brands', 'customers', 'orders' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid entity choice.', 'prestashowoo-migration' ) ) );
		}

		$init = isset( $_POST['init'] ) ? (int) $_POST['init'] === 1 : false;

		try {
			$db = new PrestaWoo_Migration_DB( '', '', '', '' );
			$migrator = new PrestaWoo_Migration_Migrator( $db, '' );
			
			if ( $init ) {
				$total = $migrator->get_clean_count( $entity );
				wp_send_json_success( array(
					'total' => $total,
				) );
			} else {
				$res = $migrator->clean_database_batch( $entity, 50 );
				wp_send_json_success( array(
					'deleted'   => $res['deleted'],
					'remaining' => $res['remaining'],
					'done'      => (int) $res['remaining'] === 0,
				) );
			}
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * AJAX: Reset store database utility to forcefully purge WooCommerce data by type in batches.
	 */
	public function ajax_reset_store_data() {
		check_ajax_referer( 'prestashowoo_migration_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden: Insufficient privileges.', 'prestashowoo-migration' ) ) );
		}

		$entity = isset( $_POST['entity'] ) ? sanitize_key( $_POST['entity'] ) : '';
		if ( ! in_array( $entity, array( 'products', 'categories', 'brands', 'customers', 'orders' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid entity choice.', 'prestashowoo-migration' ) ) );
		}

		$init = isset( $_POST['init'] ) ? (int) $_POST['init'] === 1 : false;

		try {
			$db = new PrestaWoo_Migration_DB( '', '', '', '' );
			$migrator = new PrestaWoo_Migration_Migrator( $db, '' );
			
			if ( $init ) {
				$total = $migrator->get_reset_count( $entity );
				wp_send_json_success( array(
					'total' => $total,
				) );
			} else {
				$res = $migrator->reset_entire_store_batch( $entity, 50 );
				wp_send_json_success( array(
					'deleted'   => $res['deleted'],
					'remaining' => $res['remaining'],
					'done'      => (int) $res['remaining'] === 0,
				) );
			}
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * AJAX: Diagnostic utility to test brand image URLs.
	 */
	public function ajax_diagnostic_brands() {
		check_ajax_referer( 'prestashowoo_migration_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden: Insufficient privileges.', 'prestashowoo-migration' ) ) );
		}

		$settings = get_option( 'prestashowoo_migration_settings', array() );
		if ( empty( $settings ) ) {
			wp_send_json_error( array( 'message' => __( 'Configurations not loaded.', 'prestashowoo-migration' ) ) );
		}

		try {
			$db = new PrestaWoo_Migration_DB(
				$settings['db_host'],
				$settings['db_user'],
				$settings['db_pass'],
				$settings['db_name'],
				$settings['db_prefix'],
				$settings['db_port']
			);

			$id_lang = ! empty( $settings['id_lang'] ) ? (int) $settings['id_lang'] : 1;
			$shop_url = ! empty( $settings['shop_url'] ) ? rtrim( $settings['shop_url'], '/' ) : '';

			if ( empty( $shop_url ) ) {
				wp_send_json_error( array( 'message' => __( 'Source Shop Base URL is empty.', 'prestashowoo-migration' ) ) );
			}

			// Get first 5 brands.
			$brands = $db->get_manufacturers_batch( $id_lang, 5, 0 );
			if ( empty( $brands ) ) {
				wp_send_json_success( array(
					'logs' => array( '[Diagnostic] No brands found in the PrestaShop database to test.' ),
				) );
				return;
			}

			$logs = array();
			$logs[] = sprintf( '[Diagnostic] Starting brand image URL probe. Target Shop URL: %s', $shop_url );

			foreach ( $brands as $brand ) {
				$id_brand = (int) $brand['id_manufacturer'];
				$name = $brand['name'];
				$logs[] = sprintf( '--- Probing Brand: %s (ID: %d) ---', $name, $id_brand );

				$candidate_paths = array(
					$id_brand . '.jpg',
					$id_brand . '.png',
					$id_brand . '-medium_default.jpg',
					$id_brand . '-brand_default.jpg',
					$id_brand . '-manufacturer_default.jpg',
					$id_brand . '-medium_default.png',
					$id_brand . '-brand_default.png',
					$id_brand . '-manufacturer_default.png',
				);

				$found_any = false;

				foreach ( $candidate_paths as $path ) {
					$remote_url = $shop_url . '/img/m/' . $path;
					
					// Make request using WordPress HTTP API.
					$args = array(
						'sslverify' => false,
						'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
						'headers' => array(
							'Referer' => $shop_url,
						),
						'timeout' => 5,
					);

					add_filter( 'http_request_host_is_external', '__return_true' );
					$response = wp_remote_get( $remote_url, $args );
					remove_filter( 'http_request_host_is_external', '__return_true' );

					if ( is_wp_error( $response ) ) {
						$logs[] = sprintf( '[Debug] URL: %s | ERROR: %s', $path, $response->get_error_message() );
					} else {
						$code = wp_remote_retrieve_response_code( $response );
						$content_type = wp_remote_retrieve_header( $response, 'content-type' );
						$body = wp_remote_retrieve_body( $response );
						$body_len = strlen( $body );

						$is_html = ( stripos( $content_type, 'text/html' ) !== false );
						$is_image = ( stripos( $content_type, 'image/' ) !== false );

						$logs[] = sprintf(
							'[Debug] URL: %s | HTTP: %d | Type: %s | Body: %d bytes | Status: %s',
							$path,
							$code,
							$content_type ? $content_type : 'N/A',
							$body_len,
							$is_image ? 'VALID IMAGE' : ( $is_html ? 'HTML PAGE (JUNK)' : 'UNKNOWN' )
						);

						if ( $code === 200 && $is_image ) {
							$found_any = true;
							$logs[] = sprintf( '[Diagnostic] -> Success! Valid image found at URL: %s', $remote_url );
							
							// Test download_url and media_handle_sideload in real environment.
							$logs[] = '[Diagnostic] -> Testing WP download_url and media_handle_sideload...';
							
							require_once ABSPATH . 'wp-admin/includes/image.php';
							require_once ABSPATH . 'wp-admin/includes/file.php';
							require_once ABSPATH . 'wp-admin/includes/media.php';

							$migrator = new PrestaWoo_Migration_Migrator( $db, $shop_url );

							add_filter( 'http_request_args', array( $migrator, 'adjust_download_request_args' ) );
							add_filter( 'http_request_host_is_external', '__return_true' );
							$tmp = download_url( $remote_url );
							remove_filter( 'http_request_args', array( $migrator, 'adjust_download_request_args' ) );
							remove_filter( 'http_request_host_is_external', '__return_true' );

							if ( is_wp_error( $tmp ) ) {
								$logs[] = sprintf( '[Error] WP download_url failed: %s', $tmp->get_error_message() );
							} else {
								$logs[] = sprintf( '[Diagnostic] download_url succeeded! Temp file path: %s', $tmp );
								
								// Verify image signature.
								$img_info = @getimagesize( $tmp );
								if ( ! is_array( $img_info ) ) {
									$logs[] = '[Error] Downloaded temp file is not recognized as a valid image by PHP getimagesize().';
									@unlink( $tmp );
								} else {
									$file_array = array(
										'name'     => basename( $remote_url ),
										'tmp_name' => $tmp,
									);
									// Sideload attachment with post_id = 0.
									$attachment_id = media_handle_sideload( $file_array, 0, 'Diagnostic Test: ' . $name );
									if ( is_wp_error( $attachment_id ) ) {
										$logs[] = sprintf( '[Error] media_handle_sideload failed: %s', $attachment_id->get_error_message() );
										@unlink( $tmp );
									} else {
										$logs[] = sprintf( '[Diagnostic] media_handle_sideload succeeded! Attachment ID: %d', $attachment_id );
										// Delete test attachment to avoid cluttering media library.
										wp_delete_attachment( $attachment_id, true );
										$logs[] = '[Diagnostic] Test attachment deleted successfully from media library.';
									}
								}
							}
							break;
						}
					}
				}

				if ( ! $found_any ) {
					$logs[] = sprintf( '[Warning] -> Could not find any valid image URL for Brand %s.', $name );
				}
			}

			wp_send_json_success( array(
				'logs' => $logs,
			) );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	public function add_brand_columns( $columns ) {
		// If there is already an image/thumbnail column from another plugin, do not add ours.
		$has_existing_image_column = false;
		foreach ( $columns as $key => $val ) {
			$key_lower = strtolower( $key );
			$val_lower = strtolower( html_entity_decode( strip_tags( $val ) ) );
			if ( 
				in_array( $key_lower, array( 'image', 'thumbnail', 'logo', 'brand_image', 'pwb_brand_image' ), true ) ||
				strpos( $key_lower, 'image' ) !== false ||
				strpos( $key_lower, 'thumbnail' ) !== false ||
				strpos( $key_lower, 'logo' ) !== false ||
				$val_lower === 'imagen' ||
				$val_lower === 'image' ||
				$val_lower === 'logo' ||
				$val_lower === 'miniatura'
			) {
				$has_existing_image_column = true;
				break;
			}
		}

		if ( $has_existing_image_column ) {
			return $columns;
		}

		$new_columns = array();
		if ( isset( $columns['cb'] ) ) {
			$new_columns['cb'] = $columns['cb'];
		}
		$new_columns['brand_logo'] = __( 'Logo', 'prestashowoo-migration' );
		foreach ( $columns as $key => $val ) {
			if ( $key !== 'cb' ) {
				$new_columns[ $key ] = $val;
			}
		}
		return $new_columns;
	}

	/**
	 * Display custom column content for product_brand taxonomy.
	 */
	public function display_brand_column_content( $content, $column_name, $term_id ) {
		if ( $column_name === 'brand_logo' ) {
			$attachment_id = get_term_meta( $term_id, 'thumbnail_id', true );
			if ( empty( $attachment_id ) ) {
				$attachment_id = get_term_meta( $term_id, 'pwb_brand_image', true );
			}
			
			if ( $attachment_id ) {
				$img_url = wp_get_attachment_image_url( $attachment_id, 'thumbnail' );
				if ( $img_url ) {
					$content = sprintf( '<img src="%s" style="width:40px; height:auto; border-radius:4px; border:1px solid #e2e8f0; max-height:40px; display:block;" />', esc_url( $img_url ) );
				} else {
					$content = '<span class="description">—</span>';
				}
			} else {
				$content = '<span class="description">—</span>';
			}
		}
		return $content;
	}

	/**
	 * AJAX: Import selected global configuration settings.
	 */
	public function ajax_import_global_config() {
		check_ajax_referer( 'prestashowoo_migration_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden: Insufficient privileges.', 'prestashowoo-migration' ) ) );
		}

		$options = array(
			'store_info' => isset( $_POST['store_info'] ) ? (int) $_POST['store_info'] === 1 : false,
			'taxes'      => isset( $_POST['taxes'] ) ? (int) $_POST['taxes'] === 1 : false,
			'cms'        => isset( $_POST['cms'] ) ? (int) $_POST['cms'] === 1 : false,
			'carriers'   => isset( $_POST['carriers'] ) ? (int) $_POST['carriers'] === 1 : false,
		);

		$settings = get_option( 'prestashowoo_migration_settings', array() );
		if ( empty( $settings ) ) {
			wp_send_json_error( array( 'message' => __( 'Configurations not loaded.', 'prestashowoo-migration' ) ) );
		}

		try {
			$db = new PrestaWoo_Migration_DB(
				$settings['db_host'],
				$settings['db_user'],
				$settings['db_pass'],
				$settings['db_name'],
				$settings['db_prefix'],
				$settings['db_port']
			);

			$id_lang = ! empty( $settings['id_lang'] ) ? (int) $settings['id_lang'] : 1;
			$shop_url = ! empty( $settings['shop_url'] ) ? $settings['shop_url'] : '';

			$migrator = new PrestaWoo_Migration_Migrator( $db, $shop_url );
			$logs = $migrator->import_global_configuration( $options, $id_lang );

			wp_send_json_success( array(
				'logs' => $logs,
			) );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * AJAX: Save sync checkpoint for recovery.
	 */
	public function ajax_save_checkpoint() {
		check_ajax_referer( 'prestashowoo_migration_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden: Insufficient privileges.', 'prestashowoo-migration' ) ) );
		}

		$checkpoint = array();
		if ( isset( $_POST['checkpoint_json'] ) ) {
			$checkpoint = json_decode( wp_unslash( $_POST['checkpoint_json'] ), true );
		} elseif ( isset( $_POST['checkpoint'] ) && is_array( $_POST['checkpoint'] ) ) {
			$checkpoint = wp_unslash( $_POST['checkpoint'] );
		}

		if ( ! empty( $checkpoint ) && is_array( $checkpoint ) ) {
			update_option( 'prestashowoo_sync_checkpoint', $checkpoint, false );
			wp_send_json_success( array( 'saved' => true ) );
		}

		wp_send_json_error( array( 'message' => __( 'Empty checkpoint payload.', 'prestashowoo-migration' ) ) );
	}

	/**
	 * AJAX: Clear sync checkpoint upon finish or manual discard.
	 */
	public function ajax_clear_checkpoint() {
		check_ajax_referer( 'prestashowoo_migration_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden: Insufficient privileges.', 'prestashowoo-migration' ) ) );
		}

		delete_option( 'prestashowoo_sync_checkpoint' );
		wp_send_json_success( array( 'cleared' => true ) );
	}

	/**
	 * Handle direct CSV export of customer loyalty points and vouchers for CRM.
	 */
	public function handle_export_loyalty_csv() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden: Insufficient privileges.', 'prestashowoo-migration' ) );
		}

		check_admin_referer( 'prestashowoo_export_loyalty_csv_nonce' );

		$settings = get_option( 'prestashowoo_migration_settings', array() );
		if ( empty( $settings ) || empty( $settings['db_host'] ) ) {
			wp_die( esc_html__( 'Database configuration settings are missing. Please configure credentials first.', 'prestashowoo-migration' ) );
		}

		try {
			$db = new PrestaWoo_Migration_DB(
				$settings['db_host'],
				$settings['db_user'],
				$settings['db_pass'],
				$settings['db_name'],
				$settings['db_prefix'],
				$settings['db_port']
			);

			$data = $db->get_all_loyalty_points_and_bonos();

			$filename = 'crm_fidelidad_export_' . gmdate( 'Y-m-d_H-i-s' ) . '.csv';

			// Clean output buffer to ensure no PHP warnings or stray output corrupt the CSV
			if ( ob_get_level() ) {
				ob_end_clean();
			}

			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
			header( 'Pragma: no-cache' );
			header( 'Expires: 0' );

			$output = fopen( 'php://output', 'w' );
			if ( ! $output ) {
				wp_die( esc_html__( 'Failed to open output stream.', 'prestashowoo-migration' ) );
			}

			// Prepend UTF-8 BOM for clean encoding in Excel and CRM importers
			fputs( $output, "\xEF\xBB\xBF" );

			// Header exactly as specified by CRM importer:
			// tipo, woocommerce_id, email, puntos, codigo, valor, compra_minima, caducidad, referencia_externa
			fputcsv( $output, array(
				'tipo',
				'woocommerce_id',
				'email',
				'puntos',
				'codigo',
				'valor',
				'compra_minima',
				'caducidad',
				'referencia_externa',
			) );

			// 1. Export Points Balances
			if ( ! empty( $data['points'] ) ) {
				foreach ( $data['points'] as $p_row ) {
					$id_cust = (int) $p_row['id_customer'];
					$email   = sanitize_email( $p_row['email'] );
					$pts     = (int) $p_row['total_points'];

					// Resolve WooCommerce Customer ID
					$wc_id = '';
					$users = get_users( array(
						'meta_key'   => '_prestashop_customer_id',
						'meta_value' => $id_cust,
						'number'     => 1,
						'fields'     => 'ID',
					) );
					if ( ! empty( $users ) ) {
						$wc_id = (int) $users[0];
					} elseif ( ! empty( $email ) ) {
						$user_obj = get_user_by( 'email', $email );
						if ( $user_obj ) {
							$wc_id = (int) $user_obj->ID;
						}
					}

					fputcsv( $output, array(
						'puntos',                        // tipo
						$wc_id ? $wc_id : '',            // woocommerce_id
						$email,                          // email
						$pts,                            // puntos
						'',                              // codigo (vacio para saldo de puntos)
						'',                              // valor
						'',                              // compra_minima
						'',                              // caducidad
						'PS-LOYALTY-PTS-' . $id_cust,    // referencia_externa
					) );
				}
			}

			// 2. Export Active Loyalty Vouchers (Bonos)
			if ( ! empty( $data['bonos'] ) ) {
				foreach ( $data['bonos'] as $b_row ) {
					$id_cust  = (int) $b_row['id_customer'];
					$id_rule  = (int) $b_row['id_cart_rule'];
					$email    = sanitize_email( $b_row['email'] );
					$code     = sanitize_text_field( $b_row['code'] );
					$valor    = (float) $b_row['valor'];
					$min_comp = (float) $b_row['compra_minima'];
					$caduc    = sanitize_text_field( $b_row['caducidad'] );

					// Resolve WooCommerce Customer ID
					$wc_id = '';
					$users = get_users( array(
						'meta_key'   => '_prestashop_customer_id',
						'meta_value' => $id_cust,
						'number'     => 1,
						'fields'     => 'ID',
					) );
					if ( ! empty( $users ) ) {
						$wc_id = (int) $users[0];
					} elseif ( ! empty( $email ) ) {
						$user_obj = get_user_by( 'email', $email );
						if ( $user_obj ) {
							$wc_id = (int) $user_obj->ID;
						}
					}

					fputcsv( $output, array(
						'bono',                                                      // tipo
						$wc_id ? $wc_id : '',                                        // woocommerce_id
						$email,                                                      // email
						'',                                                          // puntos
						$code,                                                       // codigo
						$valor > 0 ? number_format( $valor, 2, '.', '' ) : '',       // valor
						$min_comp > 0 ? number_format( $min_comp, 2, '.', '' ) : '', // compra_minima
						$caduc,                                                      // caducidad
						'PS-LOYALTY-BONO-' . $id_rule,                               // referencia_externa
					) );
				}
			}

			fclose( $output );
			exit;

		} catch ( Exception $e ) {
			wp_die( sprintf( esc_html__( 'Error exporting loyalty CSV: %s', 'prestashowoo-migration' ), esc_html( $e->getMessage() ) ) );
		}
	}

	/**
	 * AJAX: Count invoices and calculate financial totals in a given date range.
	 */
	public function ajax_count_invoices() {
		check_ajax_referer( 'prestashowoo_migration_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden: Insufficient privileges.', 'prestashowoo-migration' ) ) );
		}

		$settings = get_option( 'prestashowoo_migration_settings', array() );
		if ( empty( $settings ) || empty( $settings['db_host'] ) ) {
			wp_send_json_error( array( 'message' => __( 'No configurations saved.', 'prestashowoo-migration' ) ) );
		}

		$date_from_val = ! empty( $_POST['date_from'] ) ? sanitize_text_field( $_POST['date_from'] ) : '';
		$date_to_val   = ! empty( $_POST['date_to'] ) ? sanitize_text_field( $_POST['date_to'] ) : '';

		$date_from = ! empty( $date_from_val ) ? $date_from_val . ' 00:00:00' : '1970-01-01 00:00:00';
		$date_to   = ! empty( $date_to_val ) ? $date_to_val . ' 23:59:59' : '2099-12-31 23:59:59';

		try {
			$db = new PrestaWoo_Migration_DB(
				$settings['db_host'],
				$settings['db_user'],
				$settings['db_pass'],
				$settings['db_name'],
				$settings['db_prefix'],
				$settings['db_port']
			);

			$summary = $db->get_invoices_summary( $date_from, $date_to );

			wp_send_json_success( array(
				'total'                 => $summary['total'],
				'base_total_formatted'  => number_format( $summary['base_total'], 2, ',', '.' ) . ' €',
				'iva_total_formatted'   => number_format( $summary['iva_total'], 2, ',', '.' ) . ' €',
				'grand_total_formatted' => number_format( $summary['grand_total'], 2, ',', '.' ) . ' €',
				'min_date'              => $summary['min_date'],
				'max_date'              => $summary['max_date'],
				'global_total'          => $summary['global_total'],
				'global_min_date'       => $summary['global_min_date'],
				'global_max_date'       => $summary['global_max_date'],
				'source'                => isset( $summary['source'] ) ? $summary['source'] : 'order_invoice',
			) );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * Direct CSV export endpoint for PrestaShop Invoices (Contabilidad y Fiscalidad).
	 */
	public function handle_export_invoices_csv() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden: Insufficient privileges.', 'prestashowoo-migration' ) );
		}

		check_admin_referer( 'prestashowoo_export_invoices_csv_nonce' );

		$settings = get_option( 'prestashowoo_migration_settings', array() );
		if ( empty( $settings ) || empty( $settings['db_host'] ) ) {
			wp_die( esc_html__( 'Database configuration settings are missing. Please configure credentials first.', 'prestashowoo-migration' ) );
		}

		$date_from_val = ! empty( $_REQUEST['date_from'] ) ? sanitize_text_field( $_REQUEST['date_from'] ) : '';
		$date_to_val   = ! empty( $_REQUEST['date_to'] ) ? sanitize_text_field( $_REQUEST['date_to'] ) : '';

		$date_from = ! empty( $date_from_val ) ? $date_from_val . ' 00:00:00' : '1970-01-01 00:00:00';
		$date_to   = ! empty( $date_to_val ) ? $date_to_val . ' 23:59:59' : '2099-12-31 23:59:59';
		$id_lang   = ! empty( $settings['id_lang'] ) ? (int) $settings['id_lang'] : 1;

		try {
			$db = new PrestaWoo_Migration_DB(
				$settings['db_host'],
				$settings['db_user'],
				$settings['db_pass'],
				$settings['db_name'],
				$settings['db_prefix'],
				$settings['db_port']
			);

			$invoices = $db->get_invoices_for_export( $date_from, $date_to, $id_lang );

			if ( empty( $invoices ) ) {
				$summary = $db->get_invoices_summary( '1970-01-01 00:00:00', '2099-12-31 23:59:59' );
				$msg = '<h3>' . esc_html__( 'No se encontraron facturas en el rango seleccionado', 'prestashowoo-migration' ) . '</h3>';
				$msg .= '<p>' . esc_html__( 'La consulta no devolvió ninguna factura para las fechas indicadas.', 'prestashowoo-migration' ) . '</p>';
				if ( ! empty( $summary['global_total'] ) && $summary['global_total'] > 0 ) {
					$msg .= '<p>' . sprintf(
						esc_html__( 'En la base de datos de PrestaShop hay un total de %1$s facturas registradas entre el %2$s y el %3$s.', 'prestashowoo-migration' ),
						'<strong>' . intval( $summary['global_total'] ) . '</strong>',
						'<strong>' . esc_html( substr( $summary['global_min_date'], 0, 10 ) ) . '</strong>',
						'<strong>' . esc_html( substr( $summary['global_max_date'], 0, 10 ) ) . '</strong>'
					) . '</p>';
					$msg .= '<p style="margin-top:12px;"><strong>' . esc_html__( 'Sugerencia:', 'prestashowoo-migration' ) . '</strong> ' . esc_html__( 'Regrese y deje las fechas "Desde" y "Hasta" en blanco o pulse "Todo el Histórico" para descargar todas las facturas.', 'prestashowoo-migration' ) . '</p>';
				} else {
					$msg .= '<p>' . esc_html__( 'Tampoco se detectaron facturas en todo el histórico de su tienda PrestaShop.', 'prestashowoo-migration' ) . '</p>';
				}
				$msg .= '<p style="margin-top:20px;"><a href="javascript:history.back()" class="button button-primary">' . esc_html__( '« Volver atrás', 'prestashowoo-migration' ) . '</a></p>';
				wp_die( $msg, esc_html__( 'Sin facturas para exportar', 'prestashowoo-migration' ), array( 'back_link' => true ) );
			}

			$filename_dates = ( ! empty( $date_from_val ) || ! empty( $date_to_val ) ) 
				? ( ( $date_from_val ? $date_from_val : 'inicio' ) . '_a_' . ( $date_to_val ? $date_to_val : 'hoy' ) )
				: 'completo';
			$filename = 'facturas_prestashop_' . $filename_dates . '_' . gmdate( 'Y-m-d_H-i-s' ) . '.csv';

			// Clean output buffer to ensure no stray output corrupts the CSV
			while ( ob_get_level() ) {
				ob_end_clean();
			}

			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
			header( 'Pragma: no-cache' );
			header( 'Expires: 0' );

			$output = fopen( 'php://output', 'w' );
			if ( ! $output ) {
				wp_die( esc_html__( 'Failed to open output stream.', 'prestashowoo-migration' ) );
			}

			// Prepend UTF-8 BOM for clean encoding in Excel and accounting software
			fputs( $output, "\xEF\xBB\xBF" );

			// Semicolon separator for European Excel compatibility
			$delimiter = ';';

			// CSV Headers
			fputcsv( $output, array(
				'ID Factura PS',
				'Numero Factura Completo',
				'Numero Correlativo',
				'Prefijo Factura',
				'Fecha Emision Factura',
				'ID Pedido PS',
				'Referencia Pedido',
				'Estado Pedido',
				'Metodo de Pago',
				'CIF / NIF / DNI',
				'NIF Intracomunitario (VAT)',
				'Empresa / Razon Social',
				'Nombre Titular Facturacion',
				'Apellidos Titular Facturacion',
				'Titular o Razon Social',
				'Email Cliente',
				'Telefono Contacto',
				'Direccion Facturacion',
				'Direccion Linea 2',
				'Codigo Postal',
				'Ciudad',
				'Provincia',
				'Pais',
				'Codigo ISO Pais',
				'Base Imponible Productos',
				'Descuentos Sin IVA',
				'Envio Sin IVA',
				'Base Imponible Total',
				'Cuota IVA Total',
				'Desglose Impuestos',
				'Total Factura Con IVA',
				'Moneda',
			), $delimiter );

			foreach ( $invoices as $inv ) {
				$company   = trim( $inv['company'] );
				$firstname = trim( $inv['firstname'] );
				$lastname  = trim( $inv['lastname'] );
				$fullname  = trim( $firstname . ' ' . $lastname );
				$titular   = ! empty( $company ) ? $company : $fullname;

				fputcsv( $output, array(
					$inv['id_order_invoice'],
					$inv['formatted_invoice_number'],
					$inv['invoice_number'],
					$inv['invoice_prefix'],
					$inv['invoice_date'],
					$inv['id_order'],
					$inv['order_reference'],
					$inv['order_status'],
					$inv['payment_method'],
					$inv['cif_nif'],
					$inv['vat_number'],
					$company,
					$firstname,
					$lastname,
					$titular,
					$inv['email'],
					$inv['phone'],
					$inv['address1'],
					$inv['address2'],
					$inv['postcode'],
					$inv['city'],
					$inv['state_name'],
					$inv['country_name'],
					$inv['country_iso'],
					number_format( (float) $inv['products_tax_excl'], 2, '.', '' ),
					number_format( (float) $inv['discounts_tax_excl'], 2, '.', '' ),
					number_format( (float) $inv['shipping_tax_excl'], 2, '.', '' ),
					number_format( (float) $inv['total_tax_excl'], 2, '.', '' ),
					number_format( (float) $inv['total_tax'], 2, '.', '' ),
					$inv['tax_breakdown'],
					number_format( (float) $inv['total_tax_incl'], 2, '.', '' ),
					$inv['currency_iso'],
				), $delimiter );
			}

			fclose( $output );
			exit;

		} catch ( Exception $e ) {
			wp_die( sprintf( esc_html__( 'Error exporting invoices CSV: %s', 'prestashowoo-migration' ), esc_html( $e->getMessage() ) ) );
		}
	}

	/**
	 * AJAX: Count products and inventory statistics for export.
	 */
	public function ajax_count_products_export() {
		check_ajax_referer( 'prestashowoo_migration_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden: Insufficient privileges.', 'prestashowoo-migration' ) ) );
		}

		$settings = get_option( 'prestashowoo_migration_settings', array() );
		if ( empty( $settings ) || empty( $settings['db_host'] ) ) {
			wp_send_json_error( array( 'message' => __( 'No configurations saved.', 'prestashowoo-migration' ) ) );
		}

		try {
			$db = new PrestaWoo_Migration_DB(
				$settings['db_host'],
				$settings['db_user'],
				$settings['db_pass'],
				$settings['db_name'],
				$settings['db_prefix'],
				$settings['db_port']
			);

			$summary = $db->get_products_export_summary();

			wp_send_json_success( array(
				'total_products'     => $summary['total_products'],
				'active_products'    => $summary['active_products'],
				'total_combinations' => $summary['total_combinations'],
				'total_stock'        => $summary['total_stock'],
			) );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * Direct CSV export endpoint for PrestaShop Products with cost prices, stock, margins, and combinations.
	 */
	public function handle_export_products_csv() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden: Insufficient privileges.', 'prestashowoo-migration' ) );
		}

		check_admin_referer( 'prestashowoo_export_products_csv_nonce' );

		$settings = get_option( 'prestashowoo_migration_settings', array() );
		if ( empty( $settings ) || empty( $settings['db_host'] ) ) {
			wp_die( esc_html__( 'Database configuration settings are missing. Please configure credentials first.', 'prestashowoo-migration' ) );
		}

		$id_lang              = ! empty( $settings['id_lang'] ) ? (int) $settings['id_lang'] : 1;
		$active_only          = ! empty( $_REQUEST['active_only'] ) && (int) $_REQUEST['active_only'] === 1;
		$include_combinations = ! isset( $_REQUEST['include_combinations'] ) || (int) $_REQUEST['include_combinations'] === 1;

		try {
			$db = new PrestaWoo_Migration_DB(
				$settings['db_host'],
				$settings['db_user'],
				$settings['db_pass'],
				$settings['db_name'],
				$settings['db_prefix'],
				$settings['db_port']
			);

			$products = $db->get_products_for_export( $id_lang, $active_only, $include_combinations );

			if ( empty( $products ) ) {
				$msg = '<h3>' . esc_html__( 'No se encontraron productos para exportar', 'prestashowoo-migration' ) . '</h3>';
				$msg .= '<p>' . esc_html__( 'La consulta no devolvió ningún producto en la base de datos de PrestaShop.', 'prestashowoo-migration' ) . '</p>';
				$msg .= '<p style="margin-top:20px;"><a href="javascript:history.back()" class="button button-primary">' . esc_html__( '« Volver atrás', 'prestashowoo-migration' ) . '</a></p>';
				wp_die( $msg, esc_html__( 'Sin productos para exportar', 'prestashowoo-migration' ), array( 'back_link' => true ) );
			}

			$filter_tag = $active_only ? 'solo_activos' : 'todos';
			$filename = 'productos_prestashop_' . $filter_tag . '_' . gmdate( 'Y-m-d_H-i-s' ) . '.csv';

			while ( ob_get_level() ) {
				ob_end_clean();
			}

			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
			header( 'Pragma: no-cache' );
			header( 'Expires: 0' );

			$output = fopen( 'php://output', 'w' );
			if ( ! $output ) {
				wp_die( esc_html__( 'Failed to open output stream.', 'prestashowoo-migration' ) );
			}

			// UTF-8 BOM
			fputs( $output, "\xEF\xBB\xBF" );
			$delimiter = ';';

			// CSV Headers
			fputcsv( $output, array(
				'ID Producto',
				'ID Variacion',
				'Tipo',
				'Nombre Producto',
				'Variacion / Atributos',
				'Referencia',
				'Referencia Proveedor',
				'Codigo EAN13',
				'Codigo UPC',
				'Marca / Fabricante',
				'Categoria Principal',
				'Estado',
				'Precio Coste Sin IVA',
				'PVP Venta Sin IVA',
				'% IVA',
				'PVP Venta Con IVA',
				'Margen Comercial (€)',
				'Margen Comercial (%)',
				'Stock Disponible',
				'Peso (kg)',
				'Fecha Creacion',
				'Fecha Modificacion',
			), $delimiter );

			foreach ( $products as $p ) {
				fputcsv( $output, array(
					$p['id_product'],
					$p['id_product_attribute'],
					$p['type'],
					$p['product_name'],
					$p['combination_name'],
					$p['reference'],
					$p['supplier_reference'],
					$p['ean13'],
					$p['upc'],
					$p['manufacturer_name'],
					$p['category_name'],
					$p['status'],
					number_format( (float) $p['wholesale_price'], 2, '.', '' ),
					number_format( (float) $p['price_tax_excl'], 2, '.', '' ),
					number_format( (float) $p['tax_rate'], 1, '.', '' ) . '%',
					number_format( (float) $p['price_tax_incl'], 2, '.', '' ),
					number_format( (float) $p['margin_amount'], 2, '.', '' ),
					number_format( (float) $p['margin_percent'], 1, '.', '' ) . '%',
					$p['stock'],
					number_format( (float) $p['weight'], 2, '.', '' ),
					$p['date_add'],
					$p['date_upd'],
				), $delimiter );
			}

			fclose( $output );
			exit;

		} catch ( Exception $e ) {
			wp_die( sprintf( esc_html__( 'Error exporting products CSV: %s', 'prestashowoo-migration' ), esc_html( $e->getMessage() ) ) );
		}
	}

	/**
	 * AJAX: Count orders and turnover in a given date range.
	 */
	public function ajax_count_orders_export() {
		check_ajax_referer( 'prestashowoo_migration_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden: Insufficient privileges.', 'prestashowoo-migration' ) ) );
		}

		$settings = get_option( 'prestashowoo_migration_settings', array() );
		if ( empty( $settings ) || empty( $settings['db_host'] ) ) {
			wp_send_json_error( array( 'message' => __( 'No configurations saved.', 'prestashowoo-migration' ) ) );
		}

		$date_from_val = ! empty( $_POST['date_from'] ) ? sanitize_text_field( $_POST['date_from'] ) : '';
		$date_to_val   = ! empty( $_POST['date_to'] ) ? sanitize_text_field( $_POST['date_to'] ) : '';

		$date_from = ! empty( $date_from_val ) ? $date_from_val . ' 00:00:00' : '1970-01-01 00:00:00';
		$date_to   = ! empty( $date_to_val ) ? $date_to_val . ' 23:59:59' : '2099-12-31 23:59:59';

		try {
			$db = new PrestaWoo_Migration_DB(
				$settings['db_host'],
				$settings['db_user'],
				$settings['db_pass'],
				$settings['db_name'],
				$settings['db_prefix'],
				$settings['db_port']
			);

			$summary = $db->get_orders_export_summary( $date_from, $date_to );

			wp_send_json_success( array(
				'total'                     => $summary['total'],
				'total_sales_formatted'     => number_format( $summary['total_sales'], 2, ',', '.' ) . ' €',
				'total_shipping_formatted'  => number_format( $summary['total_shipping'], 2, ',', '.' ) . ' €',
				'total_discounts_formatted' => number_format( $summary['total_discounts'], 2, ',', '.' ) . ' €',
				'min_date'                  => $summary['min_date'],
				'max_date'                  => $summary['max_date'],
				'global_total'              => $summary['global_total'],
				'global_min_date'           => $summary['global_min_date'],
				'global_max_date'           => $summary['global_max_date'],
			) );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * Direct CSV export endpoint for PrestaShop Orders (Histórico de Pedidos).
	 */
	public function handle_export_orders_csv() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden: Insufficient privileges.', 'prestashowoo-migration' ) );
		}

		check_admin_referer( 'prestashowoo_export_orders_csv_nonce' );

		$settings = get_option( 'prestashowoo_migration_settings', array() );
		if ( empty( $settings ) || empty( $settings['db_host'] ) ) {
			wp_die( esc_html__( 'Database configuration settings are missing. Please configure credentials first.', 'prestashowoo-migration' ) );
		}

		$date_from_val = ! empty( $_REQUEST['date_from'] ) ? sanitize_text_field( $_REQUEST['date_from'] ) : '';
		$date_to_val   = ! empty( $_REQUEST['date_to'] ) ? sanitize_text_field( $_REQUEST['date_to'] ) : '';

		$date_from = ! empty( $date_from_val ) ? $date_from_val . ' 00:00:00' : '1970-01-01 00:00:00';
		$date_to   = ! empty( $date_to_val ) ? $date_to_val . ' 23:59:59' : '2099-12-31 23:59:59';
		$id_lang   = ! empty( $settings['id_lang'] ) ? (int) $settings['id_lang'] : 1;

		try {
			$db = new PrestaWoo_Migration_DB(
				$settings['db_host'],
				$settings['db_user'],
				$settings['db_pass'],
				$settings['db_name'],
				$settings['db_prefix'],
				$settings['db_port']
			);

			$orders = $db->get_orders_for_export( $date_from, $date_to, $id_lang );

			if ( empty( $orders ) ) {
				$summary = $db->get_orders_export_summary( '1970-01-01 00:00:00', '2099-12-31 23:59:59' );
				$msg = '<h3>' . esc_html__( 'No se encontraron pedidos en el rango seleccionado', 'prestashowoo-migration' ) . '</h3>';
				$msg .= '<p>' . esc_html__( 'La consulta no devolvió ningún pedido para las fechas indicadas.', 'prestashowoo-migration' ) . '</p>';
				if ( ! empty( $summary['global_total'] ) && $summary['global_total'] > 0 ) {
					$msg .= '<p>' . sprintf(
						esc_html__( 'En la base de datos de PrestaShop hay un total de %1$s pedidos registrados entre el %2$s y el %3$s.', 'prestashowoo-migration' ),
						'<strong>' . intval( $summary['global_total'] ) . '</strong>',
						'<strong>' . esc_html( substr( $summary['global_min_date'], 0, 10 ) ) . '</strong>',
						'<strong>' . esc_html( substr( $summary['global_max_date'], 0, 10 ) ) . '</strong>'
					) . '</p>';
					$msg .= '<p style="margin-top:12px;"><strong>' . esc_html__( 'Sugerencia:', 'prestashowoo-migration' ) . '</strong> ' . esc_html__( 'Regrese y deje las fechas vacías o pulse "Todo el Histórico" para descargar todos los pedidos.', 'prestashowoo-migration' ) . '</p>';
				}
				$msg .= '<p style="margin-top:20px;"><a href="javascript:history.back()" class="button button-primary">' . esc_html__( '« Volver atrás', 'prestashowoo-migration' ) . '</a></p>';
				wp_die( $msg, esc_html__( 'Sin pedidos para exportar', 'prestashowoo-migration' ), array( 'back_link' => true ) );
			}

			$filename_dates = ( ! empty( $date_from_val ) || ! empty( $date_to_val ) ) 
				? ( ( $date_from_val ? $date_from_val : 'inicio' ) . '_a_' . ( $date_to_val ? $date_to_val : 'hoy' ) )
				: 'completo';
			$filename = 'pedidos_prestashop_' . $filename_dates . '_' . gmdate( 'Y-m-d_H-i-s' ) . '.csv';

			while ( ob_get_level() ) {
				ob_end_clean();
			}

			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
			header( 'Pragma: no-cache' );
			header( 'Expires: 0' );

			$output = fopen( 'php://output', 'w' );
			if ( ! $output ) {
				wp_die( esc_html__( 'Failed to open output stream.', 'prestashowoo-migration' ) );
			}

			// UTF-8 BOM
			fputs( $output, "\xEF\xBB\xBF" );
			$delimiter = ';';

			// CSV Headers
			fputcsv( $output, array(
				'ID Pedido',
				'Referencia Pedido',
				'Fecha Pedido',
				'Estado Pedido',
				'Metodo de Pago',
				'ID Cliente',
				'Nombre Cliente',
				'Apellidos Cliente',
				'Email Cliente',
				'Empresa / Razon Social',
				'CIF / NIF',
				'Telefono Contacto',
				'Direccion de Envio',
				'Direccion de Facturacion',
				'Numero Factura',
				'Fecha Factura',
				'Total Productos Sin IVA',
				'Total Productos Con IVA',
				'Total Descuentos Con IVA',
				'Envio Sin IVA',
				'Envio Con IVA',
				'Base Imponible Total Sin IVA',
				'Total Impuestos',
				'Total Pedido Con IVA',
				'Moneda',
			), $delimiter );

			foreach ( $orders as $ord ) {
				fputcsv( $output, array(
					$ord['id_order'],
					$ord['order_reference'],
					$ord['order_date'],
					$ord['order_status'],
					$ord['payment_method'],
					$ord['id_customer'],
					$ord['firstname'],
					$ord['lastname'],
					$ord['email'],
					$ord['company'],
					$ord['cif_nif'],
					$ord['phone'],
					$ord['shipping_address'],
					$ord['invoice_address'],
					$ord['formatted_invoice_number'],
					$ord['invoice_date'],
					number_format( (float) $ord['products_tax_excl'], 2, '.', '' ),
					number_format( (float) $ord['products_tax_incl'], 2, '.', '' ),
					number_format( (float) $ord['discounts_tax_incl'], 2, '.', '' ),
					number_format( (float) $ord['shipping_tax_excl'], 2, '.', '' ),
					number_format( (float) $ord['shipping_tax_incl'], 2, '.', '' ),
					number_format( (float) $ord['total_paid_tax_excl'], 2, '.', '' ),
					number_format( (float) $ord['total_tax'], 2, '.', '' ),
					number_format( (float) $ord['total_paid_tax_incl'], 2, '.', '' ),
					$ord['currency_iso'],
				), $delimiter );
			}

			fclose( $output );
			exit;

		} catch ( Exception $e ) {
			wp_die( sprintf( esc_html__( 'Error exporting orders CSV: %s', 'prestashowoo-migration' ), esc_html( $e->getMessage() ) ) );
		}
	}

	/**
	 * Add Loyalty Points column to Users list table.
	 */
	public function add_loyalty_points_user_column( $columns ) {
		$columns['loyalty_points'] = __( 'Puntos Fidelidad', 'prestashowoo-migration' );
		return $columns;
	}

	/**
	 * Display Loyalty Points column value in Users list table.
	 */
	public function display_loyalty_points_user_column( $value, $column_name, $user_id ) {
		if ( $column_name === 'loyalty_points' ) {
			$points = get_user_meta( $user_id, 'loyalty_points', true );
			if ( $points !== '' && $points !== false && (int) $points > 0 ) {
				return sprintf( '<strong>%d</strong> pts', (int) $points );
			}
			return '<span class="description">—</span>';
		}
		return $value;
	}

	/**
	 * Display loyalty points fields on user edit profile page.
	 */
	public function display_user_loyalty_fields( $user ) {
		$points = get_user_meta( $user->ID, 'loyalty_points', true );
		?>
		<h3><span class="dashicons dashicons-awards" style="vertical-align: middle;"></span> <?php esc_html_e( 'Puntos de Fidelidad PrestaWoo', 'prestashowoo-migration' ); ?></h3>
		<table class="form-table">
			<tr>
				<th><label for="prestashowoo_loyalty_points"><?php esc_html_e( 'Saldo de Puntos', 'prestashowoo-migration' ); ?></label></th>
				<td>
					<input type="number" name="prestashowoo_loyalty_points" id="prestashowoo_loyalty_points" value="<?php echo esc_attr( $points !== '' ? (int) $points : 0 ); ?>" class="regular-text" style="width: 120px;" />
					<p class="description"><?php esc_html_e( 'Saldo de puntos de fidelización migrado desde PrestaShop o gestionado por el CRM.', 'prestashowoo-migration' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Save loyalty points field on user profile update.
	 */
	public function save_user_loyalty_fields( $user_id ) {
		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return false;
		}
		if ( isset( $_POST['prestashowoo_loyalty_points'] ) ) {
			$points = (int) $_POST['prestashowoo_loyalty_points'];
			update_user_meta( $user_id, 'loyalty_points', $points );
			update_user_meta( $user_id, '_loyalty_points', $points );
		}
	}

	/**
	 * Handle manual GET fallback request to force GitHub update check.
	 */
	public function handle_force_update_check() {
		if ( ! isset( $_GET['prestashowoo_force_update_check'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'No tienes permisos suficientes.', 'prestashowoo-migration' ) );
		}

		delete_transient( 'prestawoo_github_update_check' );
		delete_site_transient( 'update_plugins' );

		if ( class_exists( 'PrestaWoo_Updater' ) ) {
			PrestaWoo_Updater::get_instance()->get_latest_github_release( true );
		}

		$redirect_url = add_query_arg(
			array(
				'page'                       => 'prestashowoo-migration',
				'prestashowoo_update_checked' => '1',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * AJAX: Fuerza la comprobación de actualizaciones desde GitHub y devuelve el estado actual.
	 */
	public function ajax_force_update_check() {
		check_ajax_referer( 'prestashowoo_migration_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'No tienes permisos suficientes.', 'prestashowoo-migration' ) ) );
		}

		delete_transient( 'prestawoo_github_update_check' );
		delete_site_transient( 'update_plugins' );

		$new_version = '';
		$release     = false;
		$error_msg   = '';
		$plugin_slug = defined( 'PRESTAWOO_MIGRATION_BASENAME' ) ? PRESTAWOO_MIGRATION_BASENAME : 'prestawoo/prestashowoo-migration.php';

		if ( class_exists( 'PrestaWoo_Updater' ) ) {
			$updater     = PrestaWoo_Updater::get_instance();
			$plugin_slug = $updater->get_plugin_slug();
			$release     = $updater->get_latest_github_release( true );
			if ( $release && ! empty( $release['version'] ) ) {
				$new_version = $release['version'];
			} else {
				$error_msg = $updater->get_last_error();
			}
		}

		if ( ! $release ) {
			wp_send_json_error( array(
				'current_version' => PRESTAWOO_MIGRATION_VERSION,
				'message'         => ! empty( $error_msg ) ? $error_msg : __( 'No se pudo obtener la última versión desde GitHub.', 'prestashowoo-migration' ),
			) );
		}

		$has_update = ! empty( $new_version ) && version_compare( PRESTAWOO_MIGRATION_VERSION, $new_version, '<' );
		$update_url = wp_nonce_url(
			self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $plugin_slug ) ),
			'upgrade-plugin_' . $plugin_slug
		);

		wp_send_json_success( array(
			'has_update'      => $has_update,
			'current_version' => PRESTAWOO_MIGRATION_VERSION,
			'new_version'     => $new_version,
			'update_url'      => $update_url,
		) );
	}
}
