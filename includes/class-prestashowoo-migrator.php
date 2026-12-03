<?php
/**
 * Handles processing, transforming, and loading into WooCommerce.
 *
 * @package    PrestaWoo_Migration
 * @subpackage PrestaWoo_Migration/includes
 */

// Secure file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PrestaWoo_Migration_Migrator {

	/**
	 * Database instance.
	 *
	 * @var PrestaWoo_Migration_DB
	 */
	private $db;

	/**
	 * Source shop base URL.
	 *
	 * @var string
	 */
	private $shop_url;

	/**
	 * Whether to import images or bypass.
	 *
	 * @var bool
	 */
	private $import_images;

	/**
	 * Constructor.
	 */
	public function __construct( PrestaWoo_Migration_DB $db, $shop_url, $import_images = true ) {
		$this->db            = $db;
		$this->shop_url      = rtrim( $shop_url, '/' );
		$this->import_images = (bool) $import_images;

		// Guarantee that all email dispatches remain completely suppressed during migration
		if ( class_exists( 'PrestaWoo_Migration_Admin' ) ) {
			PrestaWoo_Migration_Admin::disable_all_emails();
		}
	}

	/**
	 * Imports or updates a single product.
	 */
	public function import_product( $ps_product, $id_lang ) {
		$id_product      = (int) $ps_product['id_product'];
		$id_manufacturer = (int) $ps_product['id_manufacturer'];
		$sku             = sanitize_text_field( $ps_product['reference'] );
		$name            = sanitize_text_field( $ps_product['name'] );
		$description     = wp_kses_post( $ps_product['description'] );
		$desc_short      = wp_kses_post( $ps_product['description_short'] );
		$active          = (int) $ps_product['active'] === 1;

		// Validation check: Skip products with empty names (junk data).
		if ( empty( $name ) || trim( $name ) === '' ) {
			return array(
				'success' => true,
				'id'      => 0,
				'logs'    => array( sprintf( __( 'Skipped product ID %d: empty or invalid name (junk record).', 'prestashowoo-migration' ), $id_product ) ),
			);
		}

		$logs = array();

		if ( empty( $sku ) ) {
			$sku = 'PS-' . $id_product;
			$logs[] = sprintf( __( 'Product %d had no reference. Generated SKU: %s', 'prestashowoo-migration' ), $id_product, $sku );
		}

		$existing_id = $this->find_product_by_prestashop_id( $id_product );
		
		if ( ! $existing_id && ! empty( $sku ) ) {
			$existing_id = wc_get_product_id_by_sku( $sku );
			if ( $existing_id ) {
				$logs[] = sprintf( __( 'Found existing product by SKU match: %s', 'prestashowoo-migration' ), $sku );
			}
		}

		$combinations = $this->db->get_product_combinations( $id_product, $id_lang );
		$is_variable  = ! empty( $combinations );

		if ( $is_variable ) {
			$product = new WC_Product_Variable( $existing_id );
		} else {
			$product = new WC_Product_Simple( $existing_id );
		}

		$product->set_name( $name );
		$product->set_description( $description );
		$product->set_short_description( $desc_short );
		
		$status = $active ? 'publish' : 'draft';
		$product->set_status( $status );
		$product->set_sku( $sku );

		// Set original creation & modification dates from PrestaShop
		$date_add = ! empty( $ps_product['date_add'] ) ? $ps_product['date_add'] : '';
		$date_upd = ! empty( $ps_product['date_upd'] ) ? $ps_product['date_upd'] : $date_add;

		if ( ! empty( $date_add ) ) {
			$product->set_date_created( strtotime( $date_add ) );
		}
		if ( ! empty( $date_upd ) ) {
			$product->set_date_modified( strtotime( $date_upd ) );
		}

		// Set dimensions and weight.
		$weight = isset( $ps_product['weight'] ) ? (float) $ps_product['weight'] : 0.0;
		$width  = isset( $ps_product['width'] )  ? (float) $ps_product['width']  : 0.0;
		$height = isset( $ps_product['height'] ) ? (float) $ps_product['height'] : 0.0;
		$depth  = isset( $ps_product['depth'] )  ? (float) $ps_product['depth']  : 0.0;

		if ( $weight > 0 ) {
			$product->set_weight( $weight );
		}
		if ( $width > 0 ) {
			$product->set_width( $width );
		}
		if ( $height > 0 ) {
			$product->set_height( $height );
		}
		if ( $depth > 0 ) {
			$product->set_length( $depth ); // depth in PrestaShop maps to length in WooCommerce
		}

		// Retrieve and map taxes.
		$rate = 0.0;
		$id_tax_rules_group = isset( $ps_product['id_tax_rules_group'] ) ? (int) $ps_product['id_tax_rules_group'] : 0;
		if ( $id_tax_rules_group > 0 ) {
			$tax_info = $this->db->get_tax_rule_rate( $id_tax_rules_group );
			if ( $tax_info ) {
				$rate = (float) $tax_info['rate'];
				$tax_name = sanitize_text_field( $tax_info['name'] );

				$product->set_tax_status( 'taxable' );
				
				// Map rate percentage to WooCommerce standard classes
				if ( $rate === 0.0 ) {
					$product->set_tax_class( 'zero-rate' );
				} elseif ( $rate > 0.0 && $rate <= 10.0 ) {
					$product->set_tax_class( 'reduced-rate' );
				} else {
					$product->set_tax_class( '' ); // Default / Standard
				}

				$product->update_meta_data( '_prestashop_tax_rules_group_id', $id_tax_rules_group );
				$product->update_meta_data( '_prestashop_tax_rate', $rate );
				$product->update_meta_data( '_prestashop_tax_name', $tax_name );
				
				$logs[] = sprintf( __( 'Mapped tax rule: %s (%.2f%%)', 'prestashowoo-migration' ), $tax_name, $rate );
			}
		} else {
			$product->set_tax_status( 'none' );
		}

		// Calculate price based on WooCommerce tax settings (PrestaShop stores prices tax-excluded)
		$price_excluded = isset( $ps_product['price'] ) ? (float) $ps_product['price'] : 0.0;
		$final_price = $price_excluded;
		$wc_prices_include_tax = get_option( 'woocommerce_prices_include_tax' ) === 'yes';
		if ( $wc_prices_include_tax && $rate > 0 ) {
			$final_price = $price_excluded * ( 1 + ( $rate / 100 ) );
		}

		if ( ! $is_variable ) {
			$product->set_regular_price( $final_price );
			$product->set_price( $final_price );

			// Retrieve and map Simple Product stock quantity
			$stock = $this->db->get_product_stock( $id_product, 0 );
			$product->set_manage_stock( true );
			$product->set_stock_quantity( $stock );
			$product->set_stock_status( $stock > 0 ? 'instock' : 'outofstock' );
		}

		// Retrieve and map categories
		$ps_category_ids = $this->db->get_product_categories( $id_product );
		$wc_category_ids = array();
		foreach ( $ps_category_ids as $ps_cat_id ) {
			$cat_term = $this->find_category_by_prestashop_id( $ps_cat_id );
			
			if ( ! $cat_term ) {
				// Fallback: Query PrestaShop for the category name/slug and match in WooCommerce to prevent mapping failure.
				$ps_cat_info = $this->db->get_category_name( $ps_cat_id, $id_lang );
				if ( $ps_cat_info ) {
					$cat_name = sanitize_text_field( $ps_cat_info['name'] );
					$cat_slug = sanitize_title( $ps_cat_info['link_rewrite'] );
					
					// Find by slug first.
					$term_by_slug = get_term_by( 'slug', $cat_slug, 'product_cat' );
					if ( $term_by_slug && ! is_wp_error( $term_by_slug ) ) {
						$cat_term = $term_by_slug;
						update_term_meta( $cat_term->term_id, '_prestashop_category_id', $ps_cat_id );
					} else {
						// Find by name.
						$term_by_name = get_term_by( 'name', $cat_name, 'product_cat' );
						if ( $term_by_name && ! is_wp_error( $term_by_name ) ) {
							$cat_term = $term_by_name;
							update_term_meta( $cat_term->term_id, '_prestashop_category_id', $ps_cat_id );
						}
					}
				}
			}

			if ( $cat_term ) {
				$wc_category_ids[] = (int) $cat_term->term_id;
			}
		}
		if ( ! empty( $wc_category_ids ) ) {
			$product->set_category_ids( $wc_category_ids );
			$logs[] = sprintf( __( 'Associated categories count: %d', 'prestashowoo-migration' ), count( $wc_category_ids ) );
		}

		$product->update_meta_data( '_prestashop_product_id', $id_product );
		$product_id = $product->save();
		
		if ( ! $product_id ) {
			throw new Exception( sprintf( __( 'Failed to save product %s (%d)', 'prestashowoo-migration' ), $name, $id_product ) );
		}

		// Enforce historical dates and status directly in database so WordPress doesn't overwrite them with current time
		if ( ! empty( $date_add ) || ! empty( $date_upd ) ) {
			global $wpdb;
			$p_date     = ! empty( $date_add ) ? $date_add : current_time( 'mysql' );
			$p_date_gmt = get_gmt_from_date( $p_date );
			$p_mod      = ! empty( $date_upd ) ? $date_upd : $p_date;
			$p_mod_gmt  = get_gmt_from_date( $p_mod );

			$wpdb->update(
				$wpdb->posts,
				array(
					'post_status'       => $status,
					'post_date'         => $p_date,
					'post_date_gmt'     => $p_date_gmt,
					'post_modified'     => $p_mod,
					'post_modified_gmt' => $p_mod_gmt,
				),
				array( 'ID' => $product_id )
			);
			clean_post_cache( $product_id );
		}

		$is_new = empty( $existing_id );
		$logs[] = $is_new 
			? sprintf( __( 'Successfully created product: %s (ID: %d)', 'prestashowoo-migration' ), $name, $product_id )
			: sprintf( __( 'Successfully updated product: %s (ID: %d)', 'prestashowoo-migration' ), $name, $product_id );

		// Bind custom Brands taxonomy (product_brand).
		if ( $id_manufacturer > 0 ) {
			$brand_term = $this->find_brand_by_prestashop_id( $id_manufacturer );
			if ( $brand_term ) {
				wp_set_object_terms( $product_id, (int) $brand_term->term_id, 'product_brand' );
				$logs[] = sprintf( __( 'Associated brand: %s', 'prestashowoo-migration' ), $brand_term->name );
			}
		}

		if ( $is_variable ) {
			$this->process_variable_attributes( $product, $combinations, $price_excluded, $rate, $id_lang, $logs );
		}

		// Download images if enabled.
		if ( $this->import_images ) {
			$this->process_product_images( $product_id, $id_product, $name, $combinations, $logs );
		} else {
			$logs[] = __( 'Image import skipped by user settings.', 'prestashowoo-migration' );
		}

		return array(
			'success' => true,
			'id'      => $product_id,
			'logs'    => $logs,
		);
	}

	/**
	 * Imports a single brand.
	 */
	public function import_brand( $ps_brand ) {
		$id_brand    = (int) $ps_brand['id_manufacturer'];
		$name        = sanitize_text_field( $ps_brand['name'] );
		$description = wp_kses_post( $ps_brand['description'] );

		$logs = array();
		$logs[] = sprintf( '[Debug] Procesando marca "%s" (ID PrestaShop: %d). Importación de imágenes activa: %s', $name, $id_brand, $this->import_images ? 'SÍ' : 'NO' );

		// Check if brand already exists.
		$existing_term = $this->find_brand_by_prestashop_id( $id_brand );

		if ( $existing_term ) {
			$updated = wp_update_term( $existing_term->term_id, 'product_brand', array(
				'name'        => $name,
				'description' => $description,
			) );
			if ( ! is_wp_error( $updated ) ) {
				$logs[] = sprintf( __( 'Updated brand: %s (ID: %d)', 'prestashowoo-migration' ), $name, $existing_term->term_id );
				$term_id = $existing_term->term_id;
			} else {
				throw new Exception( $updated->get_error_message() );
			}
		} else {
			$inserted = wp_insert_term( $name, 'product_brand', array(
				'description' => $description,
				'slug'        => sanitize_title( $name ),
			) );

			if ( ! is_wp_error( $inserted ) ) {
				$term_id = $inserted['term_id'];
				update_term_meta( $term_id, '_prestashop_manufacturer_id', $id_brand );
				$logs[] = sprintf( __( 'Created brand: %s (ID: %d)', 'prestashowoo-migration' ), $name, $term_id );
			} else {
				if ( $inserted->get_error_code() === 'term_exists' ) {
					$term_id = (int) $inserted->get_error_data();
					update_term_meta( $term_id, '_prestashop_manufacturer_id', $id_brand );
					$logs[] = sprintf( __( 'Associated existing brand by name: %s (ID: %d)', 'prestashowoo-migration' ), $name, $term_id );
				} else {
					// Fallback.
					$inserted_fallback = wp_insert_term( $name, 'product_brand', array(
						'description' => $description,
					) );
					if ( ! is_wp_error( $inserted_fallback ) ) {
						$term_id = $inserted_fallback['term_id'];
						update_term_meta( $term_id, '_prestashop_manufacturer_id', $id_brand );
						$logs[] = sprintf( __( 'Created brand (fallback): %s (ID: %d)', 'prestashowoo-migration' ), $name, $term_id );
					} else {
						if ( $inserted_fallback->get_error_code() === 'term_exists' ) {
							$term_id = (int) $inserted_fallback->get_error_data();
							update_term_meta( $term_id, '_prestashop_manufacturer_id', $id_brand );
							$logs[] = sprintf( __( 'Associated existing brand by name (fallback): %s (ID: %d)', 'prestashowoo-migration' ), $name, $term_id );
						} else {
							throw new Exception( $inserted_fallback->get_error_message() );
						}
					}
				}
			}
		}

		// Download brand images if enabled.
		if ( $this->import_images && ! empty( $term_id ) ) {
			$this->download_and_attach_brand_image( $term_id, $id_brand, $name, $logs );
		}

		return array(
			'success' => true,
			'id'      => $term_id,
			'logs'    => $logs,
		);
	}

	/**
	 * Imports a single category.
	 */
	public function import_category( $ps_category ) {
		$id_category = (int) $ps_category['id_category'];
		$id_parent   = (int) $ps_category['id_parent'];
		$name        = sanitize_text_field( $ps_category['name'] );
		$description = wp_kses_post( $ps_category['description'] );

		$logs = array();

		// Try to find the category by PrestaShop ID mapping first.
		$existing_term = $this->find_category_by_prestashop_id( $id_category );
		
		// Fallback: If not found by PrestaShop ID mapping, check if a category with the same slug/name already exists.
		if ( ! $existing_term ) {
			$slug = sanitize_title( $ps_category['link_rewrite'] );
			$term_by_slug = get_term_by( 'slug', $slug, 'product_cat' );
			if ( $term_by_slug && ! is_wp_error( $term_by_slug ) ) {
				$existing_term = $term_by_slug;
				update_term_meta( $existing_term->term_id, '_prestashop_category_id', $id_category );
				$logs[] = sprintf( __( 'Associated existing category by slug: %s (ID: %d)', 'prestashowoo-migration' ), $name, $existing_term->term_id );
			} else {
				$term_by_name = get_term_by( 'name', $name, 'product_cat' );
				if ( $term_by_name && ! is_wp_error( $term_by_name ) ) {
					$existing_term = $term_by_name;
					update_term_meta( $existing_term->term_id, '_prestashop_category_id', $id_category );
					$logs[] = sprintf( __( 'Associated existing category by name: %s (ID: %d)', 'prestashowoo-migration' ), $name, $existing_term->term_id );
				}
			}
		}
		
		// Resolve parent category with fallbacks.
		$parent_term_id = 0;
		if ( $id_parent > 2 ) {
			$parent_term = $this->find_category_by_prestashop_id( $id_parent );
			if ( ! $parent_term ) {
				// Query PrestaShop for the parent's info to search in WooCommerce.
				$settings = get_option( 'prestashowoo_migration_settings', array() );
				$id_lang = ! empty( $settings['id_lang'] ) ? (int) $settings['id_lang'] : 1;
				
				$ps_parent_info = $this->db->get_category_name( $id_parent, $id_lang );
				if ( $ps_parent_info ) {
					$parent_name = sanitize_text_field( $ps_parent_info['name'] );
					$parent_slug = sanitize_title( $ps_parent_info['link_rewrite'] );
					
					$parent_by_slug = get_term_by( 'slug', $parent_slug, 'product_cat' );
					if ( $parent_by_slug && ! is_wp_error( $parent_by_slug ) ) {
						$parent_term = $parent_by_slug;
						update_term_meta( $parent_term->term_id, '_prestashop_category_id', $id_parent );
					} else {
						$parent_by_name = get_term_by( 'name', $parent_name, 'product_cat' );
						if ( $parent_by_name && ! is_wp_error( $parent_by_name ) ) {
							$parent_term = $parent_by_name;
							update_term_meta( $parent_term->term_id, '_prestashop_category_id', $id_parent );
						}
					}
				}
			}

			if ( $parent_term ) {
				$parent_term_id = (int) $parent_term->term_id;
			}
		}

		if ( $existing_term ) {
			$updated = wp_update_term( $existing_term->term_id, 'product_cat', array(
				'name'        => $name,
				'description' => $description,
				'parent'      => $parent_term_id,
			) );
			if ( ! is_wp_error( $updated ) ) {
				$logs[] = sprintf( __( 'Updated category: %s (ID: %d)', 'prestashowoo-migration' ), $name, $existing_term->term_id );
				$term_id = $existing_term->term_id;
			} else {
				// Revert to reusing ID on minor naming update collision errors.
				$term_id = $existing_term->term_id;
				$logs[] = sprintf( __( 'Reused existing category: %s (ID: %d)', 'prestashowoo-migration' ), $name, $term_id );
			}
		} else {
			$slug = sanitize_title( $ps_category['link_rewrite'] );
			$inserted = wp_insert_term( $name, 'product_cat', array(
				'description' => $description,
				'slug'        => $slug,
				'parent'      => $parent_term_id,
			) );

			if ( ! is_wp_error( $inserted ) ) {
				$term_id = $inserted['term_id'];
				update_term_meta( $term_id, '_prestashop_category_id', $id_category );
				$logs[] = sprintf( __( 'Created category: %s (ID: %d)', 'prestashowoo-migration' ), $name, $term_id );
			} else {
				if ( is_wp_error( $inserted ) && $inserted->get_error_code() === 'term_exists' ) {
					$term_id = (int) $inserted->get_error_data();
					update_term_meta( $term_id, '_prestashop_category_id', $id_category );
					$logs[] = sprintf( __( 'Associated existing category by slug match: %s (ID: %d)', 'prestashowoo-migration' ), $name, $term_id );
				} else {
					$inserted_fallback = wp_insert_term( $name, 'product_cat', array(
						'description' => $description,
						'parent'      => $parent_term_id,
					) );
					if ( ! is_wp_error( $inserted_fallback ) ) {
						$term_id = $inserted_fallback['term_id'];
						update_term_meta( $term_id, '_prestashop_category_id', $id_category );
						$logs[] = sprintf( __( 'Created category (fallback): %s (ID: %d)', 'prestashowoo-migration' ), $name, $term_id );
					} else {
						if ( is_wp_error( $inserted_fallback ) && $inserted_fallback->get_error_code() === 'term_exists' ) {
							$term_id = (int) $inserted_fallback->get_error_data();
							update_term_meta( $term_id, '_prestashop_category_id', $id_category );
							$logs[] = sprintf( __( 'Associated existing category by fallback name match: %s (ID: %d)', 'prestashowoo-migration' ), $name, $term_id );
						} else {
							throw new Exception( $inserted_fallback->get_error_message() );
						}
					}
				}
			}
		}

		return array(
			'success' => true,
			'id'      => $term_id,
			'logs'    => $logs,
		);
	}

	/**
	 * Imports a single customer.
	 */
	public function import_customer( $ps_customer ) {
		if ( class_exists( 'PrestaWoo_Migration_Admin' ) ) {
			PrestaWoo_Migration_Admin::disable_all_emails();
		}

		$id_customer = (int) $ps_customer['id_customer'];
		$email       = sanitize_email( $ps_customer['email'] );
		$firstname   = sanitize_text_field( $ps_customer['firstname'] );
		$lastname    = sanitize_text_field( $ps_customer['lastname'] );
		$active      = (int) $ps_customer['active'] === 1;

		$logs = array();

		if ( empty( $email ) ) {
			throw new Exception( sprintf( __( 'Customer ID %d has empty email address.', 'prestashowoo-migration' ), $id_customer ) );
		}

		$user_id = false;
		$user = get_user_by( 'email', $email );
		if ( $user ) {
			$user_id = $user->ID;
		} else {
			$args = array(
				'meta_key'   => '_prestashop_customer_id',
				'meta_value' => $id_customer,
				'number'     => 1,
				'fields'     => 'ID',
			);
			$users_query = get_users( $args );
			if ( ! empty( $users_query ) ) {
				$user_id = $users_query[0];
			}
		}

		if ( $user_id ) {
			wp_update_user( array(
				'ID'         => $user_id,
				'first_name' => $firstname,
				'last_name'  => $lastname,
			) );
			$logs[] = sprintf( __( 'Updated customer: %s %s (ID: %d)', 'prestashowoo-migration' ), $firstname, $lastname, $user_id );
		} else {
			$username = sanitize_user( $email );
			$password = wp_generate_password();
			$user_id  = wp_create_user( $username, $password, $email );

			if ( ! is_wp_error( $user_id ) ) {
				$user_obj = new WP_User( $user_id );
				$user_obj->set_role( 'customer' );

				wp_update_user( array(
					'ID'         => $user_id,
					'first_name' => $firstname,
					'last_name'  => $lastname,
				) );

				update_user_meta( $user_id, '_prestashop_customer_id', $id_customer );
				update_user_meta( $user_id, 'billing_first_name', $firstname );
				update_user_meta( $user_id, 'billing_last_name', $lastname );

				$logs[] = sprintf( __( 'Created customer: %s %s (ID: %d)', 'prestashowoo-migration' ), $firstname, $lastname, $user_id );
			} else {
				throw new Exception( $user_id->get_error_message() );
			}
		}

		if ( $user_id && ! is_wp_error( $user_id ) ) {
			// Ensure connection to _prestashop_customer_id is set
			update_user_meta( $user_id, '_prestashop_customer_id', $id_customer );

			// Fetch customer address details from remote PrestaShop DB
			$address = $this->db->get_customer_address( $id_customer );
			if ( $address ) {
				$addr_firstname = ! empty( $address['address_firstname'] ) ? sanitize_text_field( $address['address_firstname'] ) : $firstname;
				$addr_lastname  = ! empty( $address['address_lastname'] ) ? sanitize_text_field( $address['address_lastname'] ) : $lastname;
				$company        = sanitize_text_field( $address['company'] );
				$address1       = sanitize_text_field( $address['address1'] );
				$address2       = sanitize_text_field( $address['address2'] );
				$postcode       = sanitize_text_field( $address['postcode'] );
				$city           = sanitize_text_field( $address['city'] );
				$phone          = sanitize_text_field( ! empty( $address['phone_mobile'] ) ? $address['phone_mobile'] : $address['phone'] );
				$country        = sanitize_text_field( strtoupper( $address['country_iso'] ) );
				$state          = self::resolve_state_code( $country, ! empty( $address['state_iso'] ) ? $address['state_iso'] : '', ! empty( $address['state_name'] ) ? $address['state_name'] : '' );
				$dni            = ! empty( $address['dni'] ) ? sanitize_text_field( $address['dni'] ) : '';

				// Update billing details
				update_user_meta( $user_id, 'billing_first_name', $addr_firstname );
				update_user_meta( $user_id, 'billing_last_name', $addr_lastname );
				update_user_meta( $user_id, 'billing_company', $company );
				update_user_meta( $user_id, 'billing_address_1', $address1 );
				update_user_meta( $user_id, 'billing_address_2', $address2 );
				update_user_meta( $user_id, 'billing_city', $city );
				update_user_meta( $user_id, 'billing_postcode', $postcode );
				update_user_meta( $user_id, 'billing_country', $country );
				update_user_meta( $user_id, 'billing_state', $state );
				update_user_meta( $user_id, 'billing_phone', $phone );
				update_user_meta( $user_id, 'billing_email', $email );
				update_user_meta( $user_id, 'billing_dni', $dni );
				update_user_meta( $user_id, '_billing_dni', $dni );
				update_user_meta( $user_id, 'billing_nif', $dni );
				update_user_meta( $user_id, '_billing_nif', $dni );
				update_user_meta( $user_id, 'billing_cif', $dni );
				update_user_meta( $user_id, '_billing_cif', $dni );

				// Update shipping details
				update_user_meta( $user_id, 'shipping_first_name', $addr_firstname );
				update_user_meta( $user_id, 'shipping_last_name', $addr_lastname );
				update_user_meta( $user_id, 'shipping_company', $company );
				update_user_meta( $user_id, 'shipping_address_1', $address1 );
				update_user_meta( $user_id, 'shipping_address_2', $address2 );
				update_user_meta( $user_id, 'shipping_city', $city );
				update_user_meta( $user_id, 'shipping_postcode', $postcode );
				update_user_meta( $user_id, 'shipping_country', $country );
				update_user_meta( $user_id, 'shipping_state', $state );
				update_user_meta( $user_id, 'shipping_phone', $phone );

				$logs[] = sprintf( __( 'Address data successfully migrated for customer ID: %d.', 'prestashowoo-migration' ), $user_id );
			} else {
				// Fallbacks if no remote address was found
				update_user_meta( $user_id, 'billing_first_name', $firstname );
				update_user_meta( $user_id, 'billing_last_name', $lastname );
				update_user_meta( $user_id, 'shipping_first_name', $firstname );
				update_user_meta( $user_id, 'shipping_last_name', $lastname );
			}

			// Fetch and migrate customer loyalty points balance from PrestaShop
			$loyalty_points = $this->db->get_customer_loyalty_points( $id_customer );
			if ( $loyalty_points > 0 ) {
				update_user_meta( $user_id, 'loyalty_points', $loyalty_points );
				update_user_meta( $user_id, '_loyalty_points', $loyalty_points );
				update_user_meta( $user_id, '_prestashop_loyalty_points', $loyalty_points );
				$logs[] = sprintf( __( 'Migrated %d loyalty points for customer ID: %d.', 'prestashowoo-migration' ), $loyalty_points, $user_id );
			}
		}

		return array(
			'success' => true,
			'id'      => $user_id,
			'logs'    => $logs,
		);
	}

	/**
	 * Imports a single order.
	 */
	public function import_order( $ps_order ) {
		if ( class_exists( 'PrestaWoo_Migration_Admin' ) ) {
			PrestaWoo_Migration_Admin::disable_all_emails();
		}

		$id_order    = (int) $ps_order['id_order'];
		$id_customer = (int) $ps_order['id_customer'];
		$total_paid  = (float) $ps_order['total_paid'];
		$payment     = sanitize_text_field( $ps_order['payment'] );
		$date_add    = sanitize_text_field( $ps_order['date_add'] );
		$reference   = sanitize_text_field( $ps_order['reference'] );

		$logs = array();

		$existing_order_id = $this->find_order_by_prestashop_id( $id_order );
		if ( $existing_order_id ) {
			$logs[] = sprintf( __( 'Order ID %d already imported (WC ID: %d). Skipping.', 'prestashowoo-migration' ), $id_order, $existing_order_id );
			return array(
				'success' => true,
				'id'      => $existing_order_id,
				'logs'    => $logs,
			);
		}

		// Resolve customer details in WordPress / PrestaShop
		$wc_customer_id = 0;
		$customer_email = '';
		$customer_first = '';
		$customer_last  = '';

		$args = array(
			'meta_key'   => '_prestashop_customer_id',
			'meta_value' => $id_customer,
			'number'     => 1,
			'fields'     => 'all',
		);
		$users_query = get_users( $args );
		if ( ! empty( $users_query ) ) {
			$user_obj       = $users_query[0];
			$wc_customer_id = (int) $user_obj->ID;
			$customer_email = $user_obj->user_email;
			$customer_first = $user_obj->first_name;
			$customer_last  = $user_obj->last_name;
		} else {
			// Query remote customer details if user not found in WP
			$ps_cust = $this->db->get_customer_by_id( $id_customer );
			if ( $ps_cust ) {
				$customer_email = sanitize_email( $ps_cust['email'] );
				$customer_first = sanitize_text_field( $ps_cust['firstname'] );
				$customer_last  = sanitize_text_field( $ps_cust['lastname'] );
				if ( ! empty( $customer_email ) ) {
					$user_by_email = get_user_by( 'email', $customer_email );
					if ( $user_by_email ) {
						$wc_customer_id = (int) $user_by_email->ID;
					}
				}
			}
		}

		$order = new WC_Order();
		if ( $wc_customer_id ) {
			$order->set_customer_id( $wc_customer_id );
		}
		$order->set_date_created( strtotime( $date_add ) );
		$order->set_payment_method_title( $payment );
		
		$order->update_meta_data( '_prestashop_order_id', $id_order );
		$order->update_meta_data( '_prestashop_order_reference', $reference );

		// Resolve Invoice (Billing) Address
		$id_address_invoice = ! empty( $ps_order['id_address_invoice'] ) ? (int) $ps_order['id_address_invoice'] : 0;
		$inv_addr = $id_address_invoice ? $this->db->get_order_address( $id_address_invoice ) : null;
		if ( ! $inv_addr ) {
			$inv_addr = $this->db->get_customer_address( $id_customer );
		}

		// Resolve Delivery (Shipping) Address
		$id_address_delivery = ! empty( $ps_order['id_address_delivery'] ) ? (int) $ps_order['id_address_delivery'] : 0;
		$del_addr = $id_address_delivery ? $this->db->get_order_address( $id_address_delivery ) : null;
		if ( ! $del_addr ) {
			$del_addr = $inv_addr ? $inv_addr : $this->db->get_customer_address( $id_customer );
		}

		// Map Billing Address
		$billing_dni = '';
		$billing_vat = '';
		if ( $inv_addr ) {
			$b_country   = ! empty( $inv_addr['country_iso'] ) ? strtoupper( sanitize_text_field( $inv_addr['country_iso'] ) ) : '';
			$b_state     = self::resolve_state_code( $b_country, ! empty( $inv_addr['state_iso'] ) ? $inv_addr['state_iso'] : '', ! empty( $inv_addr['state_name'] ) ? $inv_addr['state_name'] : '' );
			$b_first     = ! empty( $inv_addr['address_firstname'] ) ? sanitize_text_field( $inv_addr['address_firstname'] ) : $customer_first;
			$b_last      = ! empty( $inv_addr['address_lastname'] ) ? sanitize_text_field( $inv_addr['address_lastname'] ) : $customer_last;
			$b_phone     = ! empty( $inv_addr['phone_mobile'] ) ? sanitize_text_field( $inv_addr['phone_mobile'] ) : ( ! empty( $inv_addr['phone'] ) ? sanitize_text_field( $inv_addr['phone'] ) : '' );
			$billing_dni = ! empty( $inv_addr['dni'] ) ? sanitize_text_field( $inv_addr['dni'] ) : '';
			$billing_vat = ! empty( $inv_addr['vat_number'] ) ? sanitize_text_field( $inv_addr['vat_number'] ) : '';

			$order->set_billing_first_name( $b_first );
			$order->set_billing_last_name( $b_last );
			$order->set_billing_company( ! empty( $inv_addr['company'] ) ? sanitize_text_field( $inv_addr['company'] ) : '' );
			$order->set_billing_address_1( ! empty( $inv_addr['address1'] ) ? sanitize_text_field( $inv_addr['address1'] ) : '' );
			$order->set_billing_address_2( ! empty( $inv_addr['address2'] ) ? sanitize_text_field( $inv_addr['address2'] ) : '' );
			$order->set_billing_city( ! empty( $inv_addr['city'] ) ? sanitize_text_field( $inv_addr['city'] ) : '' );
			$order->set_billing_state( $b_state );
			$order->set_billing_postcode( ! empty( $inv_addr['postcode'] ) ? sanitize_text_field( $inv_addr['postcode'] ) : '' );
			$order->set_billing_country( $b_country );
			$order->set_billing_phone( $b_phone );
			$order->set_billing_email( $customer_email );
		} else {
			$order->set_billing_first_name( $customer_first );
			$order->set_billing_last_name( $customer_last );
			$order->set_billing_email( $customer_email );
		}

		// Map Shipping Address
		if ( $del_addr ) {
			$s_country = ! empty( $del_addr['country_iso'] ) ? strtoupper( sanitize_text_field( $del_addr['country_iso'] ) ) : '';
			$s_state   = self::resolve_state_code( $s_country, ! empty( $del_addr['state_iso'] ) ? $del_addr['state_iso'] : '', ! empty( $del_addr['state_name'] ) ? $del_addr['state_name'] : '' );
			$s_first   = ! empty( $del_addr['address_firstname'] ) ? sanitize_text_field( $del_addr['address_firstname'] ) : $customer_first;
			$s_last    = ! empty( $del_addr['address_lastname'] ) ? sanitize_text_field( $del_addr['address_lastname'] ) : $customer_last;
			$s_phone   = ! empty( $del_addr['phone_mobile'] ) ? sanitize_text_field( $del_addr['phone_mobile'] ) : ( ! empty( $del_addr['phone'] ) ? sanitize_text_field( $del_addr['phone'] ) : '' );

			$order->set_shipping_first_name( $s_first );
			$order->set_shipping_last_name( $s_last );
			$order->set_shipping_company( ! empty( $del_addr['company'] ) ? sanitize_text_field( $del_addr['company'] ) : '' );
			$order->set_shipping_address_1( ! empty( $del_addr['address1'] ) ? sanitize_text_field( $del_addr['address1'] ) : '' );
			$order->set_shipping_address_2( ! empty( $del_addr['address2'] ) ? sanitize_text_field( $del_addr['address2'] ) : '' );
			$order->set_shipping_city( ! empty( $del_addr['city'] ) ? sanitize_text_field( $del_addr['city'] ) : '' );
			$order->set_shipping_state( $s_state );
			$order->set_shipping_postcode( ! empty( $del_addr['postcode'] ) ? sanitize_text_field( $del_addr['postcode'] ) : '' );
			$order->set_shipping_country( $s_country );
			$order->set_shipping_phone( $s_phone );
		}

		// Store DNI / CIF / NIF / VAT Number in standard WooCommerce and invoicing plugin meta keys
		$dni_value = ! empty( $billing_dni ) ? $billing_dni : $billing_vat;
		if ( ! empty( $dni_value ) ) {
			$order->update_meta_data( '_billing_dni', $dni_value );
			$order->update_meta_data( 'billing_dni', $dni_value );
			$order->update_meta_data( '_billing_nif', $dni_value );
			$order->update_meta_data( 'billing_nif', $dni_value );
			$order->update_meta_data( '_billing_cif', $dni_value );
			$order->update_meta_data( 'billing_cif', $dni_value );
			$order->update_meta_data( '_vat_number', $dni_value );
			$order->update_meta_data( 'vat_number', $dni_value );
			$order->update_meta_data( '_billing_vat', $dni_value );
		}
		if ( ! empty( $billing_vat ) ) {
			$order->update_meta_data( '_billing_vat_number', $billing_vat );
			$order->update_meta_data( 'billing_vat_number', $billing_vat );
		}

		// Process Line Items
		$details = $this->db->get_order_details( $id_order );
		foreach ( $details as $item_row ) {
			$ps_prod_id = (int) $item_row['product_id'];
			$ps_attr_id = (int) $item_row['product_attribute_id'];

			$wc_product_id = 0;
			if ( $ps_attr_id > 0 ) {
				$wc_product_id = $this->find_variation_by_prestashop_attribute_id( $ps_attr_id );
			}
			if ( ! $wc_product_id ) {
				$wc_product_id = $this->find_product_by_prestashop_id( $ps_prod_id );
			}

			if ( $wc_product_id ) {
				$product_obj = wc_get_product( $wc_product_id );
				if ( $product_obj ) {
					$order->add_product( $product_obj, (int) $item_row['product_quantity'], array(
						'subtotal' => (float) $item_row['product_price'],
						'total'    => (float) $item_row['product_price'] * (int) $item_row['product_quantity'],
					) );
					continue;
				}
			}

			$item = new WC_Order_Item_Product();
			$item->set_name( $item_row['product_name'] );
			$item->set_quantity( (int) $item_row['product_quantity'] );
			$item->set_subtotal( (float) $item_row['product_price'] );
			$item->set_total( (float) $item_row['product_price'] * (int) $item_row['product_quantity'] );
			$order->add_item( $item );
		}

		// Register Shipping line item if present
		$total_shipping = isset( $ps_order['total_shipping_tax_incl'] ) && (float) $ps_order['total_shipping_tax_incl'] > 0
			? (float) $ps_order['total_shipping_tax_incl']
			: ( isset( $ps_order['total_shipping'] ) ? (float) $ps_order['total_shipping'] : 0.0 );

		if ( $total_shipping > 0 ) {
			$shipping_item = new WC_Order_Item_Shipping();
			$shipping_item->set_method_title( __( 'Envío', 'prestashowoo-migration' ) );
			$shipping_item->set_total( $total_shipping );
			$order->add_item( $shipping_item );
		}

		// Register Discounts if present
		$total_discounts = isset( $ps_order['total_discounts_tax_incl'] ) ? (float) $ps_order['total_discounts_tax_incl'] : ( isset( $ps_order['total_discounts'] ) ? (float) $ps_order['total_discounts'] : 0.0 );
		if ( $total_discounts > 0 ) {
			$order->set_discount_total( $total_discounts );
		}

		// Calculate subtotals and set exact final totals
		$order->calculate_totals( false );
		$order->set_total( $total_paid );

		// Set order status as completed
		$order->set_status( 'completed' );

		// Store fiscal and financial audit meta keys
		$order->update_meta_data( '_prestashop_total_shipping', $total_shipping );
		$order->update_meta_data( '_prestashop_total_discounts', $total_discounts );
		if ( isset( $ps_order['total_paid_tax_excl'] ) ) {
			$order->update_meta_data( '_prestashop_total_paid_tax_excl', (float) $ps_order['total_paid_tax_excl'] );
		}
		if ( isset( $ps_order['total_paid_tax_incl'] ) ) {
			$order->update_meta_data( '_prestashop_total_paid_tax_incl', (float) $ps_order['total_paid_tax_incl'] );
		}
		if ( isset( $ps_order['total_shipping_tax_excl'] ) ) {
			$order->update_meta_data( '_prestashop_total_shipping_tax_excl', (float) $ps_order['total_shipping_tax_excl'] );
		}
		if ( isset( $ps_order['total_shipping_tax_incl'] ) ) {
			$order->update_meta_data( '_prestashop_total_shipping_tax_incl', (float) $ps_order['total_shipping_tax_incl'] );
		}

		$order_id = $order->save();

		if ( $order_id ) {
			$logs[] = sprintf( __( 'Created Order ID %d (Reference: %s) in WooCommerce with full billing/shipping details.', 'prestashowoo-migration' ), $order_id, $reference );
		} else {
			throw new Exception( __( 'Failed to save WooCommerce order.', 'prestashowoo-migration' ) );
		}

		return array(
			'success' => true,
			'id'      => $order_id,
			'logs'    => $logs,
		);
	}

	/**
	 * Get total count of migrated records to delete for a given entity type.
	 *
	 * @param string $entity_type Entity type.
	 * @return int Total count.
	 */
	public function get_clean_count( $entity_type ) {
		global $wpdb;
		switch ( $entity_type ) {
			case 'products':
				$vars  = (int) $wpdb->get_var( "SELECT COUNT(post_id) FROM {$wpdb->postmeta} WHERE meta_key = '_prestashop_attribute_id'" );
				$prods = (int) $wpdb->get_var( "SELECT COUNT(post_id) FROM {$wpdb->postmeta} WHERE meta_key = '_prestashop_product_id'" );
				return $vars + $prods;
			case 'categories':
				return (int) $wpdb->get_var( "SELECT COUNT(term_id) FROM {$wpdb->termmeta} WHERE meta_key = '_prestashop_category_id'" );
			case 'brands':
				return (int) $wpdb->get_var( "SELECT COUNT(term_id) FROM {$wpdb->termmeta} WHERE meta_key = '_prestashop_manufacturer_id'" );
			case 'customers':
				$current_user_id = (int) get_current_user_id();
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(user_id) FROM {$wpdb->usermeta} WHERE meta_key = '_prestashop_customer_id' AND user_id != %d", $current_user_id ) );
			case 'orders':
				return (int) $wpdb->get_var( "SELECT COUNT(post_id) FROM {$wpdb->postmeta} WHERE meta_key = '_prestashop_order_id'" );
		}
		return 0;
	}

	/**
	 * Maintenance: Deletes migrated data in batches.
	 *
	 * @param string $entity_type Entity type to purge.
	 * @param int    $limit Max records to delete in this batch.
	 * @return array Suffix count details.
	 */
	public function clean_database_batch( $entity_type, $limit = 50 ) {
		global $wpdb;
		$deleted = 0;

		switch ( $entity_type ) {
			case 'products':
				// Deleting variations first.
				$vars = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_prestashop_attribute_id' LIMIT %d", $limit ) );
				foreach ( $vars as $var_id ) {
					wp_delete_post( $var_id, true );
					$deleted++;
				}
				
				if ( $deleted < $limit ) {
					$remaining_limit = $limit - $deleted;
					$prods = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_prestashop_product_id' LIMIT %d", $remaining_limit ) );
					foreach ( $prods as $prod_id ) {
						wp_delete_post( $prod_id, true );
						$deleted++;
					}
				}
				break;

			case 'categories':
				$terms = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->termmeta} WHERE meta_key = '_prestashop_category_id' LIMIT %d", $limit ) );
				foreach ( $terms as $term_id ) {
					wp_delete_term( $term_id, 'product_cat' );
					$deleted++;
				}
				break;

			case 'brands':
				$terms = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->termmeta} WHERE meta_key = '_prestashop_manufacturer_id' LIMIT %d", $limit ) );
				foreach ( $terms as $term_id ) {
					wp_delete_term( $term_id, 'product_brand' );
					$deleted++;
				}
				break;

			case 'customers':
				$current_user_id = (int) get_current_user_id();
				$users = $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = '_prestashop_customer_id' AND user_id != %d LIMIT %d", $current_user_id, $limit ) );
				foreach ( $users as $user_id ) {
					wp_delete_user( $user_id );
					$deleted++;
				}
				break;

			case 'orders':
				$orders = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_prestashop_order_id' LIMIT %d", $limit ) );
				foreach ( $orders as $order_id ) {
					wp_delete_post( $order_id, true );
					$deleted++;
				}
				break;
		}

		$remaining = $this->get_clean_count( $entity_type );
		return array(
			'deleted'   => $deleted,
			'remaining' => $remaining,
		);
	}

	/**
	 * Get total count of WooCommerce records regardless of origin.
	 *
	 * @param string $entity_type Entity type.
	 * @return int Total count.
	 */
	public function get_reset_count( $entity_type ) {
		global $wpdb;
		switch ( $entity_type ) {
			case 'products':
				return (int) $wpdb->get_var( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type IN ('product', 'product_variation') AND post_status != 'trash'" );
			case 'categories':
				$default_cat = (int) get_option( 'default_product_cat' );
				return (int) $wpdb->get_var( $wpdb->prepare( "
					SELECT COUNT(t.term_id) 
					FROM {$wpdb->terms} t
					INNER JOIN {$wpdb->term_taxonomy} tt ON t.term_id = tt.term_id
					WHERE tt.taxonomy = 'product_cat' AND t.term_id != %d
				", $default_cat ) );
			case 'brands':
				return (int) $wpdb->get_var( "
					SELECT COUNT(t.term_id) 
					FROM {$wpdb->terms} t
					INNER JOIN {$wpdb->term_taxonomy} tt ON t.term_id = tt.term_id
					WHERE tt.taxonomy = 'product_brand'
				" );
			case 'customers':
				$query = new WP_User_Query( array(
					'role'        => 'customer',
					'fields'      => 'ID',
					'count_total' => true,
				) );
				return (int) $query->get_total();
			case 'orders':
				if ( function_exists( 'wc_get_orders' ) ) {
					$query = new WC_Order_Query( array(
						'limit'  => -1,
						'return' => 'ids',
					) );
					$orders = $query->get_orders();
					return count( $orders );
				} else {
					return (int) $wpdb->get_var( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = 'shop_order'" );
				}
		}
		return 0;
	}

	/**
	 * Reset Store: Deletes ALL data from WooCommerce regardless of origin in batches.
	 *
	 * @param string $entity_type Entity type to purge.
	 * @param int    $limit Max records to delete in this batch.
	 * @return array Cleanup details.
	 */
	public function reset_entire_store_batch( $entity_type, $limit = 50 ) {
		global $wpdb;
		$deleted = 0;

		switch ( $entity_type ) {
			case 'products':
				$products = get_posts( array(
					'post_type'      => array( 'product', 'product_variation' ),
					'posts_per_page' => $limit,
					'post_status'    => 'any',
					'fields'         => 'ids',
				) );
				foreach ( $products as $prod_id ) {
					wp_delete_post( $prod_id, true );
					$deleted++;
				}
				break;

			case 'categories':
				$default_cat = (int) get_option( 'default_product_cat' );
				$terms = get_terms( array(
					'taxonomy'   => 'product_cat',
					'hide_empty' => false,
					'number'     => $limit,
					'exclude'    => array( $default_cat ),
				) );
				if ( ! is_wp_error( $terms ) ) {
					foreach ( $terms as $term ) {
						if ( $term->slug === 'uncategorized' ) {
							continue;
						}
						wp_delete_term( $term->term_id, 'product_cat' );
						$deleted++;
					}
				}
				break;

			case 'brands':
				$terms = get_terms( array(
					'taxonomy'   => 'product_brand',
					'hide_empty' => false,
					'number'     => $limit,
				) );
				if ( ! is_wp_error( $terms ) ) {
					foreach ( $terms as $term ) {
						wp_delete_term( $term->term_id, 'product_brand' );
						$deleted++;
					}
				}
				break;

			case 'customers':
				$current_user_id = (int) get_current_user_id();
				$users = get_users( array(
					'role'   => 'customer',
					'fields' => 'ID',
					'number' => $limit,
				) );
				foreach ( $users as $user_id ) {
					if ( (int) $user_id === $current_user_id ) {
						continue;
					}
					wp_delete_user( $user_id );
					$deleted++;
				}
				break;

			case 'orders':
				if ( function_exists( 'wc_get_orders' ) ) {
					$orders = wc_get_orders( array(
						'limit'  => $limit,
						'return' => 'ids',
					) );
					foreach ( $orders as $order_id ) {
						$order = wc_get_order( $order_id );
						if ( $order ) {
							$order->delete( true );
							$deleted++;
						}
					}
				} else {
					$orders = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'shop_order' LIMIT %d", $limit ) );
					foreach ( $orders as $order_id ) {
						wp_delete_post( $order_id, true );
						$deleted++;
					}
				}
				break;
		}

		$remaining = $this->get_reset_count( $entity_type );
		return array(
			'deleted'   => $deleted,
			'remaining' => $remaining,
		);
	}

	/**
	 * SEO Redirections.
	 */
	public function handle_301_redirects() {
		if ( is_admin() ) {
			return;
		}

		$request = trim( $_SERVER['REQUEST_URI'], '/' );
		if ( ( $pos = strpos( $request, '?' ) ) !== false ) {
			$request = substr( $request, 0, $pos );
		}

		if ( preg_match( '/^([0-9]+)-([a-zA-Z0-9\-]+)(?:\.html)?$/', $request, $matches ) ) {
			$ps_id = (int) $matches[1];

			$wc_product_id = $this->find_product_by_prestashop_id( $ps_id );
			if ( $wc_product_id ) {
				wp_redirect( get_permalink( $wc_product_id ), 301 );
				exit;
			}

			$term = $this->find_category_by_prestashop_id( $ps_id );
			if ( $term ) {
				wp_redirect( get_term_link( $term ), 301 );
				exit;
			}
		}
	}

	/**
	 * Helper to locate term by PrestaShop Category ID.
	 */
	private function find_category_by_prestashop_id( $ps_id ) {
		$terms = get_terms( array(
			'taxonomy'   => 'product_cat',
			'hide_empty' => false,
			'meta_query' => array(
				array(
					'key'     => '_prestashop_category_id',
					'value'   => (int) $ps_id,
					'compare' => '=',
				),
			),
		) );

		return ! empty( $terms ) && ! is_wp_error( $terms ) ? $terms[0] : false;
	}

	/**
	 * Helper to locate term by PrestaShop Manufacturer ID.
	 */
	private function find_brand_by_prestashop_id( $ps_id ) {
		$terms = get_terms( array(
			'taxonomy'   => 'product_brand',
			'hide_empty' => false,
			'meta_query' => array(
				array(
					'key'     => '_prestashop_manufacturer_id',
					'value'   => (int) $ps_id,
					'compare' => '=',
				),
			),
		) );

		return ! empty( $terms ) && ! is_wp_error( $terms ) ? $terms[0] : false;
	}

	/**
	 * Find a WooCommerce product ID by original PrestaShop Product ID.
	 */
	private function find_product_by_prestashop_id( $ps_id ) {
		$args = array(
			'post_type'      => 'product',
			'posts_per_page' => 1,
			'post_status'    => 'any',
			'meta_query'     => array(
				array(
					'key'     => '_prestashop_product_id',
					'value'   => (int) $ps_id,
					'compare' => '=',
				),
			),
			'fields'         => 'ids',
		);

		$query = new WP_Query( $args );
		return ! empty( $query->posts ) ? (int) $query->posts[0] : false;
	}

	/**
	 * Find WooCommerce product variation ID by original PrestaShop attribute ID.
	 */
	private function find_variation_by_prestashop_attribute_id( $ps_attribute_id ) {
		$args = array(
			'post_type'      => 'product_variation',
			'posts_per_page' => 1,
			'post_status'    => 'any',
			'meta_query'     => array(
				array(
					'key'     => '_prestashop_attribute_id',
					'value'   => (int) $ps_attribute_id,
					'compare' => '=',
				),
			),
			'fields'         => 'ids',
		);

		$query = new WP_Query( $args );
		return ! empty( $query->posts ) ? (int) $query->posts[0] : false;
	}

	/**
	 * Find WooCommerce order ID by original PrestaShop order ID.
	 */
	private function find_order_by_prestashop_id( $ps_order_id ) {
		$args = array(
			'post_type'      => 'shop_order',
			'posts_per_page' => 1,
			'post_status'    => 'any',
			'meta_query'     => array(
				array(
					'key'     => '_prestashop_order_id',
					'value'   => (int) $ps_order_id,
					'compare' => '=',
				),
			),
			'fields'         => 'ids',
		);

		$query = new WP_Query( $args );
		return ! empty( $query->posts ) ? (int) $query->posts[0] : false;
	}

	/**
	 * Maps and creates the global attributes, terms, and ties them to the variable product.
	 */
	private function process_variable_attributes( &$product, $combinations, $parent_price_excluded, $rate, $id_lang, &$logs ) {
		$grouped_combos = array();
		$attributes_map = array();

		foreach ( $combinations as $row ) {
			$combo_id = (int) $row['id_product_attribute'];
			if ( ! isset( $grouped_combos[ $combo_id ] ) ) {
				$grouped_combos[ $combo_id ] = array(
					'id_product_attribute' => $combo_id,
					'reference'            => $row['variation_reference'],
					'price_impact'         => (float) $row['price_impact'],
					'weight_impact'        => isset( $row['weight_impact'] ) ? (float) $row['weight_impact'] : 0.0,
					'attributes'           => array(),
				);
			}

			$group_name     = sanitize_text_field( $row['group_name'] );
			$taxonomy_slug  = $this->create_or_get_attribute_taxonomy( $group_name );
			
			$value          = sanitize_text_field( $row['attribute_value'] );
			$term_slug      = $this->create_or_get_attribute_term( $taxonomy_slug, $value );

			$grouped_combos[ $combo_id ]['attributes'][ $taxonomy_slug ] = $term_slug;

			if ( ! isset( $attributes_map[ $taxonomy_slug ] ) ) {
				$attributes_map[ $taxonomy_slug ] = array(
					'name'  => $taxonomy_slug,
					'terms' => array(),
				);
			}
			if ( ! in_array( $term_slug, $attributes_map[ $taxonomy_slug ]['terms'], true ) ) {
				$attributes_map[ $taxonomy_slug ]['terms'][] = $term_slug;
			}
		}

		$wc_attributes = array();
		$position      = 0;

		foreach ( $attributes_map as $tax => $data ) {
			$wc_attr = new WC_Product_Attribute();
			$wc_attr->set_id( wc_attribute_taxonomy_id_by_name( $tax ) );
			$wc_attr->set_name( $tax );
			$wc_attr->set_options( $data['terms'] );
			$wc_attr->set_position( $position++ );
			$wc_attr->set_visible( true );
			$wc_attr->set_variation( true );
			$wc_attributes[ $tax ] = $wc_attr;
		}

		$product->set_attributes( $wc_attributes );
		$product->save();

		foreach ( $grouped_combos as $combo_id => $combo_data ) {
			$var_sku   = sanitize_text_field( $combo_data['reference'] );
			
			// Calculate regular price (excluded) then convert if WooCommerce requires inclusive tax pricing
			$final_val_excluded = $parent_price_excluded + $combo_data['price_impact'];
			$final_val = $final_val_excluded;
			
			$wc_prices_include_tax = get_option( 'woocommerce_prices_include_tax' ) === 'yes';
			if ( $wc_prices_include_tax && $rate > 0 ) {
				$final_val = $final_val_excluded * ( 1 + ( $rate / 100 ) );
			}
			
			if ( empty( $var_sku ) ) {
				$var_sku = $product->get_sku() . '-' . $combo_id;
			}

			$existing_var_id = $this->find_variation_by_prestashop_attribute_id( $combo_id );
			
			if ( ! $existing_var_id && ! empty( $var_sku ) ) {
				$existing_var_id = wc_get_product_id_by_sku( $var_sku );
			}

			$variation = new WC_Product_Variation( $existing_var_id );
			$variation->set_parent_id( $product->get_id() );
			$variation->set_status( 'publish' );
			$variation->set_sku( $var_sku );
			$variation->set_regular_price( $final_val );
			$variation->set_price( $final_val );
			
			// Weight mapping for variations
			$weight_impact = (float) $combo_data['weight_impact'];
			$final_weight = $product->get_weight() + $weight_impact;
			if ( $final_weight > 0 ) {
				$variation->set_weight( $final_weight );
			}
			
			// Stock mapping for variations
			$stock = $this->db->get_product_stock( $product->get_meta( '_prestashop_product_id' ), $combo_id );
			$variation->set_manage_stock( true );
			$variation->set_stock_quantity( $stock );
			$variation->set_stock_status( $stock > 0 ? 'instock' : 'outofstock' );

			$var_attributes = array();
			foreach ( $combo_data['attributes'] as $tax => $val_slug ) {
				$var_attributes[ 'attribute_' . $tax ] = $val_slug;
			}
			$variation->set_attributes( $var_attributes );

			$variation->update_meta_data( '_prestashop_product_id', (int) $product->get_meta( '_prestashop_product_id' ) );
			$variation->update_meta_data( '_prestashop_attribute_id', $combo_id );
			
			$variation_id = $variation->save();
			
			if ( $variation_id ) {
				$logs[] = sprintf( 
					__( 'Created/Updated variation ID %d for SKU %s (Price: %s)', 'prestashowoo-migration' ), 
					$variation_id, 
					$var_sku, 
					$final_val 
				);
			}
		}
	}

	/**
	 * Registers a global WooCommerce attribute taxonomy.
	 */
	private function create_or_get_attribute_taxonomy( $group_name ) {
		$slug = sanitize_title( $group_name );
		$taxonomy = 'pa_' . $slug;

		if ( ! taxonomy_exists( $taxonomy ) ) {
			wc_create_attribute( array(
				'name'         => $group_name,
				'slug'         => $slug,
				'type'         => 'select',
				'order_by'     => 'menu_order',
				'has_archives' => true,
			) );

			register_taxonomy(
				$taxonomy,
				apply_filters( 'woocommerce_taxonomy_objects_' . $taxonomy, array( 'product' ) ),
				apply_filters( 'woocommerce_taxonomy_args_' . $taxonomy, array(
					'labels'       => array( 'name' => $group_name ),
					'hierarchical' => true,
					'show_ui'      => false,
					'query_var'    => true,
					'rewrite'      => array( 'slug' => $taxonomy ),
				) )
			);

			delete_transient( 'wc_attribute_taxonomies' );
		}

		return $taxonomy;
	}

	/**
	 * Registers a value (term) within a global WooCommerce attribute.
	 */
	private function create_or_get_attribute_term( $taxonomy, $value ) {
		$term = get_term_by( 'name', $value, $taxonomy );
		
		if ( ! $term ) {
			$inserted = wp_insert_term( $value, $taxonomy );
			if ( ! is_wp_error( $inserted ) ) {
				$term = get_term( $inserted['term_id'], $taxonomy );
			} else {
				$term = get_term_by( 'slug', sanitize_title( $value ), $taxonomy );
				if ( ! $term ) {
					return sanitize_title( $value );
				}
			}
		}

		return $term->slug;
	}

	/**
	 * Process downloading and attaching media images.
	 */
	private function process_product_images( $product_id, $id_product, $product_name, $combinations, &$logs ) {
		$images = $this->db->get_product_images( $id_product );
		if ( empty( $images ) ) {
			return;
		}

		$parent_product = wc_get_product( $product_id );
		$gallery_ids = array();
		$cover_id = 0;

		foreach ( $images as $img ) {
			$id_image = (int) $img['id_image'];
			$is_cover = (int) $img['cover'] === 1;

			$attachment_id = $this->download_and_sideload_image( $id_image, $product_name, $logs );
			if ( $attachment_id ) {
				if ( $is_cover ) {
					$cover_id = $attachment_id;
				} else {
					$gallery_ids[] = $attachment_id;
				}
			}
		}

		if ( $cover_id ) {
			$parent_product->set_image_id( $cover_id );
		} elseif ( ! empty( $gallery_ids ) ) {
			$parent_product->set_image_id( $gallery_ids[0] );
			unset( $gallery_ids[0] );
		}
		
		if ( ! empty( $gallery_ids ) ) {
			$parent_product->set_gallery_image_ids( $gallery_ids );
		}
		$parent_product->save();

		if ( ! empty( $combinations ) ) {
			$mapped_variations = array();
			foreach ( $combinations as $row ) {
				$combo_id = (int) $row['id_product_attribute'];
				
				if ( in_array( $combo_id, $mapped_variations, true ) ) {
					continue;
				}

				$combo_images = $this->db->get_combination_images( $combo_id );
				if ( ! empty( $combo_images ) ) {
					$id_image = (int) $combo_images[0]['id_image'];
					
					$var_attachment_id = $this->download_and_sideload_image( $id_image, $product_name . ' - ' . $row['variation_reference'], $logs );
					if ( $var_attachment_id ) {
						$variation_id = $this->find_variation_by_prestashop_attribute_id( $combo_id );
						if ( $variation_id ) {
							$variation = new WC_Product_Variation( $variation_id );
							$variation->set_image_id( $var_attachment_id );
							$variation->save();
							$mapped_variations[] = $combo_id;
						}
					}
				}
			}
		}
	}

	/**
	 * Downloads image from remote url, or reuses it if previously imported.
	 */
	private function download_and_sideload_image( $id_image, $title, &$logs ) {
		$args = array(
			'post_type'      => 'attachment',
			'posts_per_page' => 1,
			'post_status'    => 'any',
			'meta_query'     => array(
				array(
					'key'     => '_prestashop_image_id',
					'value'   => $id_image,
					'compare' => '=',
				),
			),
			'fields'         => 'ids',
		);

		$query = new WP_Query( $args );
		if ( ! empty( $query->posts ) ) {
			$attachment_id = (int) $query->posts[0];
			$file = get_attached_file( $attachment_id );
			if ( $file && file_exists( $file ) ) {
				return $attachment_id;
			} else {
				wp_delete_attachment( $attachment_id, true );
			}
		}

		$id_image_str = (string) $id_image;
		$split_path   = implode( '/', str_split( $id_image_str ) );
		$remote_url   = $this->shop_url . '/img/p/' . $split_path . '/' . $id_image . '.jpg';

		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		// Temporarily apply filters for downloading.
		add_filter( 'http_request_args', array( $this, 'adjust_download_request_args' ) );
		add_filter( 'http_request_host_is_external', '__return_true' );
		$tmp = download_url( $remote_url );
		remove_filter( 'http_request_args', array( $this, 'adjust_download_request_args' ) );
		remove_filter( 'http_request_host_is_external', '__return_true' );

		if ( is_wp_error( $tmp ) ) {
			$logs[] = sprintf( __( 'Failed to download image %s: %s', 'prestashowoo-migration' ), $remote_url, $tmp->get_error_message() );
			return false;
		}

		// Verify if the downloaded file is actually a valid image.
		$img_info = @getimagesize( $tmp );
		if ( ! is_array( $img_info ) ) {
			@unlink( $tmp );
			$logs[] = sprintf( __( 'Failed to download image %s: Downloaded file is not a valid image (possible HTML redirection).', 'prestashowoo-migration' ), $remote_url );
			return false;
		}

		$file_array = array(
			'name'     => basename( $remote_url ),
			'tmp_name' => $tmp,
		);

		$attachment_id = media_handle_sideload( $file_array, 0, $title );
		
		if ( is_wp_error( $attachment_id ) ) {
			@unlink( $file_array['tmp_name'] );
			$logs[] = sprintf( __( 'Failed to sideload image %s: %s', 'prestashowoo-migration' ), $remote_url, $attachment_id->get_error_message() );
			return false;
		}

		update_post_meta( $attachment_id, '_prestashop_image_id', $id_image );
		$logs[] = sprintf( __( 'Imported image: %s (Attachment ID: %d)', 'prestashowoo-migration' ), $remote_url, $attachment_id );

		return $attachment_id;
	}

	/**
	 * Downloads brand image from remote URL, or reuses it if already exists.
	 */
	private function download_and_attach_brand_image( $term_id, $id_brand, $brand_name, &$logs ) {
		// Look if we already downloaded this brand image.
		$args = array(
			'post_type'      => 'attachment',
			'posts_per_page' => 1,
			'post_status'    => 'any',
			'meta_query'     => array(
				array(
					'key'     => '_prestashop_brand_image_id',
					'value'   => $id_brand,
					'compare' => '=',
				),
			),
			'fields'         => 'ids',
		);

		$query = new WP_Query( $args );
		if ( ! empty( $query->posts ) ) {
			$attachment_id = (int) $query->posts[0];
			$file = get_attached_file( $attachment_id );
			if ( $file && file_exists( $file ) ) {
				$logs[] = sprintf( '[Debug] Reutilizando imagen de marca existente en la base de datos (Attachment ID: %d).', $attachment_id );
				update_term_meta( $term_id, 'thumbnail_id', $attachment_id );
				update_term_meta( $term_id, 'pwb_brand_image', $attachment_id );
				return $attachment_id;
			} else {
				$logs[] = sprintf( '[Debug] Se encontró el registro de imagen ID %d pero el archivo físico no existe en el disco. Eliminando registro roto para descargar de nuevo.', $attachment_id );
				wp_delete_attachment( $attachment_id, true );
			}
		}

		// Prepare a comprehensive list of likely PrestaShop manufacturer image locations.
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

		$logs[] = sprintf( '[Debug] Intentando descargar imagen de marca para %s de los posibles candidatos en /img/m/', $brand_name );

		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$tmp = null;
		$downloaded_url = '';

		// Temporarily apply filters for downloading.
		add_filter( 'http_request_args', array( $this, 'adjust_download_request_args' ) );
		add_filter( 'http_request_host_is_external', '__return_true' );

		foreach ( $candidate_paths as $path ) {
			$remote_url = $this->shop_url . '/img/m/' . $path;
			$download_result = download_url( $remote_url );
			if ( ! is_wp_error( $download_result ) ) {
				// Verify if the downloaded file is actually a valid image.
				$img_info = @getimagesize( $download_result );
				if ( is_array( $img_info ) ) {
					$tmp = $download_result;
					$downloaded_url = $remote_url;
					break;
				} else {
					@unlink( $download_result ); // Delete invalid HTML or empty file.
					$logs[] = sprintf( '[Debug] Descargado archivo de %s pero no es una imagen válida (posible redirección o HTML de 404).', $remote_url );
				}
			} else {
				$logs[] = sprintf( '[Debug] Intento fallido con URL: %s. Motivo: %s', $remote_url, $download_result->get_error_message() );
			}
		}

		remove_filter( 'http_request_args', array( $this, 'adjust_download_request_args' ) );
		remove_filter( 'http_request_host_is_external', '__return_true' );

		if ( empty( $downloaded_url ) || ! $tmp ) {
			$logs[] = sprintf( __( '[Warning] No se pudo descargar ninguna imagen para la marca %1$s de las URLs de candidato en PrestaShop.', 'prestashowoo-migration' ), $brand_name );
			return false;
		}

		$file_array = array(
			'name'     => basename( $downloaded_url ),
			'tmp_name' => $tmp,
		);

		// Attach to no post (0) because it belongs to a term.
		$attachment_id = media_handle_sideload( $file_array, 0, $brand_name );
		
		if ( is_wp_error( $attachment_id ) ) {
			@unlink( $file_array['tmp_name'] );
			$logs[] = sprintf( __( '[Error] Fallo al registrar la imagen de la marca %1$s en WordPress. Motivo: %2$s', 'prestashowoo-migration' ), $brand_name, $attachment_id->get_error_message() );
			return false;
		}

		update_post_meta( $attachment_id, '_prestashop_brand_image_id', $id_brand );
		update_term_meta( $term_id, 'thumbnail_id', $attachment_id );
		update_term_meta( $term_id, 'pwb_brand_image', $attachment_id );
		$logs[] = sprintf( __( 'Importada imagen de la marca: %s (Attachment ID: %d)', 'prestashowoo-migration' ), $downloaded_url, $attachment_id );

		return $attachment_id;
	}

	/**
	 * Adjust HTTP request arguments for image downloads.
	 */
	public function adjust_download_request_args( $args ) {
		$args['sslverify'] = false;
		$args['user-agent'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
		$args['headers']['Referer'] = $this->shop_url;
		return $args;
	}

	/**
	 * Import global configuration sections based on toggled user selections.
	 *
	 * @param array $options List of toggled sections (store_info, taxes, cms, carriers).
	 * @param int   $id_lang Language ID for CMS pages.
	 * @return array Logs of execution.
	 */
	public function import_global_configuration( $options, $id_lang ) {
		$logs = array();

		// 1. Store settings
		if ( ! empty( $options['store_info'] ) ) {
			$logs[] = '[System] Iniciando importación de Datos de la Empresa...';
			$config = $this->db->get_shop_configuration();
			if ( ! empty( $config ) ) {
				$res_logs = $this->import_store_settings( $config );
				$logs = array_merge( $logs, $res_logs );
			} else {
				$logs[] = '[Error] No se pudieron obtener los datos de configuración de PrestaShop.';
			}
		}

		// 2. Tax Rates
		if ( ! empty( $options['taxes'] ) ) {
			$logs[] = '[System] Iniciando importación de Tasas de Impuestos...';
			$taxes = $this->db->get_active_taxes_list( $id_lang );
			if ( ! empty( $taxes ) ) {
				$res_logs = $this->import_tax_rates( $taxes );
				$logs = array_merge( $logs, $res_logs );
			} else {
				$logs[] = '[Warning] No se encontraron tasas de impuestos activas en PrestaShop para importar.';
			}
		}

		// 3. CMS Pages
		if ( ! empty( $options['cms'] ) ) {
			$logs[] = '[System] Iniciando importación de Páginas estáticas CMS...';
			$pages = $this->db->get_cms_pages( $id_lang );
			if ( ! empty( $pages ) ) {
				$res_logs = $this->import_cms_pages( $pages );
				$logs = array_merge( $logs, $res_logs );
			} else {
				$logs[] = '[Warning] No se encontraron páginas CMS activas en PrestaShop.';
			}
		}

		// 4. Shipping Carriers
		if ( ! empty( $options['carriers'] ) ) {
			$logs[] = '[System] Iniciando importación de Transportistas...';
			$carriers = $this->db->get_active_carriers();
			if ( ! empty( $carriers ) ) {
				$res_logs = $this->import_carriers( $carriers );
				$logs = array_merge( $logs, $res_logs );
			} else {
				$logs[] = '[Warning] No se encontraron transportistas activos en PrestaShop.';
			}
		}

		return $logs;
	}

	/**
	 * Import store settings (address, phone, name, currency).
	 */
	private function import_store_settings( $config ) {
		$logs = array();

		if ( ! empty( $config['PS_SHOP_NAME'] ) ) {
			update_option( 'blogname', $config['PS_SHOP_NAME'] );
			$logs[] = sprintf( '[Store Info] Nombre de la tienda actualizado a: %s', $config['PS_SHOP_NAME'] );
		}

		if ( ! empty( $config['PS_SHOP_ADDR1'] ) ) {
			$addr = $config['PS_SHOP_ADDR1'];
			if ( ! empty( $config['PS_SHOP_ADDR2'] ) ) {
				update_option( 'woocommerce_store_address_2', $config['PS_SHOP_ADDR2'] );
				$logs[] = sprintf( '[Store Info] Dirección línea 2 actualizada: %s', $config['PS_SHOP_ADDR2'] );
			}
			update_option( 'woocommerce_store_address', $addr );
			$logs[] = sprintf( '[Store Info] Dirección principal de la tienda actualizada: %s', $addr );
		}

		if ( ! empty( $config['PS_SHOP_CITY'] ) ) {
			update_option( 'woocommerce_store_city', $config['PS_SHOP_CITY'] );
			$logs[] = sprintf( '[Store Info] Ciudad actualizada: %s', $config['PS_SHOP_CITY'] );
		}

		if ( ! empty( $config['PS_SHOP_CODE'] ) ) {
			update_option( 'woocommerce_store_postcode', $config['PS_SHOP_CODE'] );
			$logs[] = sprintf( '[Store Info] Código Postal actualizado: %s', $config['PS_SHOP_CODE'] );
		}

		if ( ! empty( $config['currency_iso'] ) ) {
			update_option( 'woocommerce_currency', strtoupper( $config['currency_iso'] ) );
			$logs[] = sprintf( '[Store Info] Moneda principal configurada como: %s', strtoupper( $config['currency_iso'] ) );
		}

		// Resolve Country & State
		if ( ! empty( $config['country_iso'] ) ) {
			$country_code = strtoupper( $config['country_iso'] );
			$state_code = ! empty( $config['state_iso'] ) ? strtoupper( $config['state_iso'] ) : '';
			
			$final_country_state = $country_code;
			if ( ! empty( $state_code ) ) {
				$final_country_state .= ':' . $state_code;
			}
			
			update_option( 'woocommerce_default_country', $final_country_state );
			$logs[] = sprintf( '[Store Info] Ubicación por defecto de la tienda actualizada: %s', $final_country_state );
		}

		return $logs;
	}

	/**
	 * Import active tax rates into WooCommerce.
	 */
	private function import_tax_rates( $taxes ) {
		$logs = array();

		if ( ! class_exists( 'WC_Tax' ) ) {
			$logs[] = '[Error] La clase WC_Tax no existe. ¿Está WooCommerce activo?';
			return $logs;
		}

		global $wpdb;

		foreach ( $taxes as $tax ) {
			$rate = (float) $tax['rate'];
			$name = sanitize_text_field( $tax['name'] );

			// Check if tax rate with same name and percentage already exists in WooCommerce
			$existing = $wpdb->get_var( $wpdb->prepare(
				"SELECT tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_name = %s AND tax_rate = %f",
				$name,
				$rate
			) );

			if ( $existing ) {
				$logs[] = sprintf( '[Taxes] La tasa de impuesto "%s" (%.2f%%) ya existe (ID WooCommerce: %d). Reutilizada.', $name, $rate, $existing );
			} else {
				// Insert using standard WooCommerce tax helper
				$tax_rate_data = array(
					'tax_rate_country'  => '*', // Applies globally
					'tax_rate_state'    => '*',
					'tax_rate'          => $rate,
					'tax_rate_name'     => $name,
					'tax_rate_priority' => 1,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => 1,
					'tax_rate_class'    => '', // Standard class
				);

				$tax_rate_id = WC_Tax::_insert_tax_rate( $tax_rate_data );

				if ( ! is_wp_error( $tax_rate_id ) && $tax_rate_id > 0 ) {
					$logs[] = sprintf( '[Taxes] Creada tasa de impuesto: "%s" (%.2f%%) | WooCommerce ID: %d', $name, $rate, $tax_rate_id );
				} else {
					$logs[] = sprintf( '[Error] No se pudo crear la tasa de impuesto "%s".', $name );
				}
			}
		}

		return $logs;
	}

	/**
	 * Import CMS pages as WordPress Pages.
	 */
	private function import_cms_pages( $pages ) {
		$logs = array();

		foreach ( $pages as $page ) {
			$id_cms = (int) $page['id_cms'];
			$title = sanitize_text_field( $page['meta_title'] );
			$content = wp_kses_post( $page['content'] );
			$slug = sanitize_title( $page['link_rewrite'] );

			if ( empty( $title ) ) {
				continue;
			}

			// Check if page already imported
			$args = array(
				'post_type'      => 'page',
				'posts_per_page' => 1,
				'post_status'    => 'any',
				'meta_query'     => array(
					array(
						'key'     => '_prestashop_cms_id',
						'value'   => $id_cms,
						'compare' => '=',
					),
				),
				'fields'         => 'ids',
			);

			$query = new WP_Query( $args );
			$existing_page_id = ! empty( $query->posts ) ? (int) $query->posts[0] : false;

			$post_data = array(
				'post_title'   => $title,
				'post_content' => $content,
				'post_status'  => 'publish',
				'post_type'    => 'page',
				'post_name'    => $slug,
			);

			if ( $existing_page_id ) {
				$post_data['ID'] = $existing_page_id;
				$page_id = wp_update_post( $post_data );
				$logs[] = sprintf( '[CMS Pages] Actualizada página estática: "%s" (ID: %d)', $title, $page_id );
			} else {
				$page_id = wp_insert_post( $post_data );
				if ( $page_id && ! is_wp_error( $page_id ) ) {
					update_post_meta( $page_id, '_prestashop_cms_id', $id_cms );
					$logs[] = sprintf( '[CMS Pages] Creada página estática: "%s" (ID: %d)', $title, $page_id );
				} else {
					$logs[] = sprintf( '[Error] No se pudo crear la página estática "%s".', $title );
				}
			}
		}

		return $logs;
	}

	/**
	 * Import shipping carriers as Flat Rate or Free shipping methods.
	 */
	private function import_carriers( $carriers ) {
		$logs = array();

		if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
			$logs[] = '[Error] La clase WC_Shipping_Zones no existe. ¿Está WooCommerce activo?';
			return $logs;
		}

		// Get default global shipping zone (zone ID 0 represents "Locations not covered by other zones")
		$zone = new WC_Shipping_Zone( 0 );

		foreach ( $carriers as $carrier ) {
			$id_carrier = (int) $carrier['id_carrier'];
			$name = sanitize_text_field( $carrier['name'] );
			$is_free = (int) $carrier['is_free'] === 1;

			if ( empty( $name ) || strtolower( $name ) === '0' ) {
				$name = 'Envío Estándar'; // Fallback for 0-named default carriers
			}

			// Check if carrier method is already registered in Zone 0 options
			$methods = $zone->get_shipping_methods();
			$already_exists = false;
			foreach ( $methods as $method ) {
				$instance_option_key = $method->get_instance_option_key();
				$options = get_option( $instance_option_key, array() );
				if ( isset( $options['title'] ) && $options['title'] === $name ) {
					$already_exists = true;
					break;
				}
			}

			if ( $already_exists ) {
				$logs[] = sprintf( '[Shipping] El transportista "%s" ya está registrado como método de envío en la zona por defecto.', $name );
			} else {
				// Register flat_rate or free_shipping
				$method_type = $is_free ? 'free_shipping' : 'flat_rate';
				$instance_id = $zone->add_shipping_method( $method_type );

				if ( $instance_id ) {
					$method = WC_Shipping_Zones::get_shipping_method( $instance_id );
					update_option( $method->get_instance_option_key(), array(
						'title'      => $name,
						'cost'       => $is_free ? '0' : '10.00', // Set default flat rate placeholder
						'tax_status' => 'taxable',
					) );
					$logs[] = sprintf( '[Shipping] Registrado transportista "%s" (Tipo: %s) en WooCommerce | Método ID: %d', $name, $method_type, $instance_id );
				} else {
					$logs[] = sprintf( '[Error] No se pudo añadir el transportista "%s" a la zona de envío.', $name );
				}
			}
		}

		return $logs;
	}

	/**
	 * Helper: Resolve WooCommerce state/province code from country, state code, and state name.
	 *
	 * @param string $country 2-letter ISO country code.
	 * @param string $state_code State code or ISO from PrestaShop.
	 * @param string $state_name State name from PrestaShop.
	 * @return string Resolved WooCommerce state code.
	 */
	private static function resolve_state_code( $country, $state_code = '', $state_name = '' ) {
		$country = strtoupper( trim( $country ) );
		$state   = '';

		if ( ! empty( $state_code ) && strpos( $state_code, '-' ) !== false ) {
			$parts      = explode( '-', $state_code );
			$state_code = end( $parts );
		}

		if ( ! empty( $country ) && class_exists( 'WooCommerce' ) && isset( WC()->countries ) ) {
			$wc_states = WC()->countries->get_states( $country );
			if ( ! empty( $wc_states ) && is_array( $wc_states ) ) {
				$state_code_upper = strtoupper( trim( $state_code ) );
				if ( array_key_exists( $state_code_upper, $wc_states ) ) {
					return $state_code_upper;
				} else {
					if ( ! empty( $state_name ) ) {
						$clean_name = self::clean_string_for_matching( $state_name );
						foreach ( $wc_states as $code => $name ) {
							if ( self::clean_string_for_matching( $name ) === $clean_name ) {
								return $code;
							}
						}
					}

					if ( ! empty( $state_code ) ) {
						$clean_code_name = self::clean_string_for_matching( $state_code );
						foreach ( $wc_states as $code => $name ) {
							if ( self::clean_string_for_matching( $name ) === $clean_code_name ) {
								return $code;
							}
						}
					}
				}
			}
		}

		if ( $country === 'ES' && empty( $state ) ) {
			$es_custom_map = array(
				'la coruna' => 'C', 'a coruna' => 'C', 'coruna' => 'C',
				'alava' => 'VI', 'araba' => 'VI',
				'albacete' => 'AB',
				'alicante' => 'A', 'alacant' => 'A',
				'almeria' => 'AL',
				'asturias' => 'O', 'oviedo' => 'O',
				'avila' => 'AV',
				'badajoz' => 'BA',
				'baleares' => 'PM', 'islas baleares' => 'PM', 'illes balears' => 'PM', 'palma' => 'PM', 'palma de mallorca' => 'PM',
				'barcelona' => 'B',
				'burgos' => 'BU',
				'caceres' => 'CC',
				'cadiz' => 'CA',
				'cantabria' => 'S', 'santander' => 'S',
				'castellon' => 'CS', 'castello' => 'CS',
				'ciudad real' => 'CR',
				'cordoba' => 'CO',
				'cuenca' => 'CU',
				'girona' => 'GI', 'gerona' => 'GI',
				'granada' => 'GR',
				'guadalajara' => 'GU',
				'guipuzcoa' => 'SS', 'gipuzkoa' => 'SS',
				'huelva' => 'H',
				'huesca' => 'HU',
				'jaen' => 'J',
				'la rioja' => 'LO', 'rioja' => 'LO', 'logrono' => 'LO',
				'las palmas' => 'GC', 'gran canaria' => 'GC',
				'leon' => 'LE',
				'lleida' => 'L', 'lerida' => 'L',
				'lugo' => 'LU',
				'madrid' => 'M',
				'malaga' => 'MA',
				'murcia' => 'MU',
				'navarra' => 'NA', 'nafarroa' => 'NA', 'pamplona' => 'NA',
				'ourense' => 'OR', 'orense' => 'OR',
				'palencia' => 'P',
				'pontevedra' => 'PO',
				'salamanca' => 'SA',
				'santa cruz de tenerife' => 'TF', 'tenerife' => 'TF',
				'segovia' => 'SG',
				'sevilla' => 'SE',
				'soria' => 'SO',
				'tarragona' => 'T',
				'teruel' => 'TE',
				'toledo' => 'TO',
				'valencia' => 'V',
				'valladolid' => 'VA',
				'vizcaya' => 'BI', 'bizkaia' => 'BI',
				'zamora' => 'ZA',
				'zaragoza' => 'Z',
				'ceuta' => 'CE',
				'melilla' => 'ML'
			);

			$clean_state_name = ! empty( $state_name ) ? self::clean_string_for_matching( $state_name ) : '';
			$clean_state_code = ! empty( $state_code ) ? self::clean_string_for_matching( $state_code ) : '';

			if ( ! empty( $clean_state_name ) && isset( $es_custom_map[ $clean_state_name ] ) ) {
				return $es_custom_map[ $clean_state_name ];
			} elseif ( ! empty( $clean_state_code ) && isset( $es_custom_map[ $clean_state_code ] ) ) {
				return $es_custom_map[ $clean_state_code ];
			}
		}

		return ! empty( $state_code ) ? $state_code : ( ! empty( $state_name ) ? sanitize_text_field( $state_name ) : '' );
	}

	/**
	 * Clean a string for matching (removes accents and converts to lowercase).
	 */
	private static function clean_string_for_matching( $string ) {
		$string = mb_strtolower( trim( $string ), 'UTF-8' );
		
		$accent_map = array(
			'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
			'ä' => 'a', 'ë' => 'e', 'ï' => 'i', 'ö' => 'o', 'ü' => 'u',
			'â' => 'a', 'ê' => 'e', 'î' => 'i', 'ô' => 'o', 'û' => 'u',
			'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
			'ñ' => 'n', 'ç' => 'c',
		);
		
		$string = strtr( $string, $accent_map );
		$string = preg_replace( '/[^a-z0-9]/', ' ', $string );
		$string = preg_replace( '/\s+/', ' ', $string );
		
		return trim( $string );
	}
}

