<?php
/**
 * Handles connection and queries to the remote PrestaShop Database.
 *
 * @package    PrestaWoo_Migration
 * @subpackage PrestaWoo_Migration/includes
 */

// Secure file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PrestaWoo_Migration_DB {

	/**
	 * Connection parameters.
	 */
	private $host;
	private $user;
	private $pass;
	private $dbname;
	private $prefix;
	private $port;

	/**
	 * PDO instance.
	 *
	 * @var PDO|null
	 */
	private $pdo = null;

	/**
	 * Constructor.
	 */
	public function __construct( $host, $user, $pass, $dbname, $prefix = 'ps_', $port = 3306 ) {
		$this->host   = $host;
		$this->user   = $user;
		$this->pass   = $pass;
		$this->dbname = $dbname;
		$this->prefix = ! empty( $prefix ) ? $prefix : 'ps_';
		$this->port   = ! empty( $port ) ? (int) $port : 3306;
	}

	/**
	 * Establish PDO connection.
	 *
	 * @return PDO
	 * @throws Exception
	 */
	public function connect() {
		if ( $this->pdo !== null ) {
			return $this->pdo;
		}

		$dsn = sprintf( 'mysql:host=%s;dbname=%s;port=%d;charset=utf8mb4', $this->host, $this->dbname, $this->port );
		$options = array(
			PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
			PDO::ATTR_EMULATE_PREPARES   => false,
			PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4',
		);

		try {
			$this->pdo = new PDO( $dsn, $this->user, $this->pass, $options );
			return $this->pdo;
		} catch ( PDOException $e ) {
			throw new Exception( sprintf( __( 'Database Connection Error: %s', 'prestashowoo-migration' ), $e->getMessage() ) );
		}
	}

	/**
	 * Test the database connection.
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function test_connection() {
		$db = $this->connect();
		
		try {
			$db->query( "SELECT 1 FROM {$this->prefix}product LIMIT 1" );
			return true;
		} catch ( PDOException $e ) {
			throw new Exception( sprintf( __( "Connection succeeded, but product table was not found using prefix '%s'. Details: %s", 'prestashowoo-migration' ), $this->prefix, $e->getMessage() ) );
		}
	}

	/**
	 * Retrieve languages.
	 *
	 * @return array
	 */
	public function get_languages() {
		try {
			$db = $this->connect();
			$sql = "SELECT id_lang, name, iso_code FROM {$this->prefix}lang WHERE active = 1 ORDER BY id_lang ASC";
			$stmt = $db->query( $sql );
			return $stmt->fetchAll();
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo languages query error: ' . $e->getMessage() );
			return array();
		}
	}

	/**
	 * Fetch total manufacturers (brands) in PrestaShop.
	 *
	 * @return int
	 */
	public function get_total_manufacturers() {
		try {
			$db = $this->connect();
			$sql = "SELECT COUNT(id_manufacturer) as total FROM {$this->prefix}manufacturer WHERE active = 1";
			$stmt = $db->query( $sql );
			$result = $stmt->fetch();
			return isset( $result['total'] ) ? (int) $result['total'] : 0;
		} catch ( Exception $e ) {
			return 0;
		}
	}

	/**
	 * Fetch a batch of manufacturers.
	 *
	 * @param int $id_lang Language ID.
	 * @param int $limit
	 * @param int $offset
	 * @return array
	 */
	public function get_manufacturers_batch( $id_lang, $limit, $offset ) {
		try {
			$db = $this->connect();
			$sql = "SELECT m.id_manufacturer, m.name, ml.description, ml.short_description
					FROM {$this->prefix}manufacturer m
					INNER JOIN {$this->prefix}manufacturer_lang ml ON (m.id_manufacturer = ml.id_manufacturer)
					WHERE ml.id_lang = :id_lang AND m.active = 1
					ORDER BY m.id_manufacturer ASC
					LIMIT :limit OFFSET :offset";
			
			$stmt = $db->prepare( $sql );
			$stmt->bindValue( ':id_lang', (int) $id_lang, PDO::PARAM_INT );
			$stmt->bindValue( ':limit', (int) $limit, PDO::PARAM_INT );
			$stmt->bindValue( ':offset', (int) $offset, PDO::PARAM_INT );
			$stmt->execute();
			
			return $stmt->fetchAll();
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo manufacturers batch error: ' . $e->getMessage() );
			return array();
		}
	}

	/**
	 * Retrieve total active products.
	 */
	public function get_total_products( $id_lang, $date_from = '1970-01-01 00:00:00', $date_to = '2099-12-31 23:59:59', $active_only = false ) {
		try {
			$db = $this->connect();
			$sql = "SELECT COUNT(p.id_product) as total
					FROM {$this->prefix}product p
					INNER JOIN {$this->prefix}product_lang pl ON (p.id_product = pl.id_product)
					WHERE pl.id_lang = :id_lang 
					  AND p.date_add >= :date_from 
					  AND p.date_add <= :date_to";
			
			if ( $active_only ) {
				$sql .= " AND p.active = 1";
			}
			
			$stmt = $db->prepare( $sql );
			$stmt->execute( array(
				':id_lang'   => $id_lang,
				':date_from' => $date_from,
				':date_to'   => $date_to,
			) );
			$result = $stmt->fetch();
			return isset( $result['total'] ) ? (int) $result['total'] : 0;
		} catch ( Exception $e ) {
			return 0;
		}
	}

	/**
	 * Fetch a batch of products.
	 */
	public function get_products_batch( $id_lang, $limit, $offset, $date_from = '1970-01-01 00:00:00', $date_to = '2099-12-31 23:59:59', $active_only = false ) {
		try {
			$db = $this->connect();
			
			$sql = "SELECT p.id_product, p.reference, p.price, p.active, p.id_manufacturer, p.id_tax_rules_group, p.weight, p.width, p.height, p.depth, pl.name, pl.description, pl.description_short, pl.link_rewrite
					FROM {$this->prefix}product p
					INNER JOIN {$this->prefix}product_lang pl ON (p.id_product = pl.id_product)
					WHERE pl.id_lang = :id_lang 
					  AND p.date_add >= :date_from 
					  AND p.date_add <= :date_to";
			
			if ( $active_only ) {
				$sql .= " AND p.active = 1";
			}
			
			$sql .= " ORDER BY p.id_product ASC LIMIT :limit OFFSET :offset";
			
			$stmt = $db->prepare( $sql );
			$stmt->bindValue( ':id_lang', (int) $id_lang, PDO::PARAM_INT );
			$stmt->bindValue( ':date_from', $date_from );
			$stmt->bindValue( ':date_to', $date_to );
			$stmt->bindValue( ':limit', (int) $limit, PDO::PARAM_INT );
			$stmt->bindValue( ':offset', (int) $offset, PDO::PARAM_INT );
			$stmt->execute();
			
			return $stmt->fetchAll();
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo product batch query error: ' . $e->getMessage() );
			return array();
		}
	}

	/**
	 * Fetch combinations/attributes for a specific product.
	 */
	public function get_product_combinations( $id_product, $id_lang ) {
		try {
			$db = $this->connect();
			
			$sql = "SELECT pa.id_product_attribute, pa.id_product, pa.reference AS variation_reference, pa.price AS price_impact, pa.weight AS weight_impact,
						   ag.id_attribute_group, agl.public_name AS group_name, a.id_attribute, al.name AS attribute_value
					FROM {$this->prefix}product_attribute pa
					INNER JOIN {$this->prefix}product_attribute_combination pac ON (pa.id_product_attribute = pac.id_product_attribute)
					INNER JOIN {$this->prefix}attribute a ON (pac.id_attribute = a.id_attribute)
					INNER JOIN {$this->prefix}attribute_lang al ON (a.id_attribute = al.id_attribute AND al.id_lang = :id_lang)
					INNER JOIN {$this->prefix}attribute_group ag ON (a.id_attribute_group = ag.id_attribute_group)
					INNER JOIN {$this->prefix}attribute_group_lang agl ON (ag.id_attribute_group = agl.id_attribute_group AND agl.id_lang = :id_lang)
					WHERE pa.id_product = :id_product
					ORDER BY pa.id_product_attribute ASC, ag.id_attribute_group ASC";
			
			$stmt = $db->prepare( $sql );
			$stmt->execute( array(
				':id_product' => (int) $id_product,
				':id_lang'    => (int) $id_lang,
			) );
			
			return $stmt->fetchAll();
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo combinations query error: ' . $e->getMessage() );
			return array();
		}
	}

	/**
	 * Fetch all categories.
	 */
	public function get_categories( $id_lang ) {
		try {
			$db = $this->connect();
			
			$sql = "SELECT c.id_category, c.id_parent, c.active, cl.name, cl.description, cl.link_rewrite
					FROM {$this->prefix}category c
					INNER JOIN {$this->prefix}category_lang cl ON (c.id_category = cl.id_category)
					WHERE cl.id_lang = :id_lang AND c.id_category > 2
					ORDER BY c.level_depth ASC, c.id_category ASC";
			
			$stmt = $db->prepare( $sql );
			$stmt->execute( array( ':id_lang' => (int) $id_lang ) );
			
			return $stmt->fetchAll();
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo categories query error: ' . $e->getMessage() );
			return array();
		}
	}

	/**
	 * Fetch category name and link rewrite by ID.
	 *
	 * @param int $id_category
	 * @param int $id_lang
	 * @return array|null
	 */
	public function get_category_name( $id_category, $id_lang ) {
		try {
			$db = $this->connect();
			$sql = "SELECT name, link_rewrite FROM {$this->prefix}category_lang WHERE id_category = :id_category AND id_lang = :id_lang LIMIT 1";
			$stmt = $db->prepare( $sql );
			$stmt->execute( array(
				':id_category' => (int) $id_category,
				':id_lang'     => (int) $id_lang,
			) );
			$res = $stmt->fetch();
			return $res ? $res : null;
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo get_category_name error: ' . $e->getMessage() );
			return null;
		}
	}

	/**
	 * Retrieve total customers.
	 */
	public function get_total_customers( $date_from = '1970-01-01 00:00:00', $date_to = '2099-12-31 23:59:59' ) {
		try {
			$db = $this->connect();
			$sql = "SELECT COUNT(id_customer) as total 
					FROM {$this->prefix}customer 
					WHERE date_add >= :date_from 
					  AND date_add <= :date_to";
			
			$stmt = $db->prepare( $sql );
			$stmt->execute( array(
				':date_from' => $date_from,
				':date_to'   => $date_to,
			) );
			$result = $stmt->fetch();
			return isset( $result['total'] ) ? (int) $result['total'] : 0;
		} catch ( Exception $e ) {
			return 0;
		}
	}

	/**
	 * Fetch a batch of customers.
	 */
	public function get_customers_batch( $date_from, $date_to, $limit, $offset ) {
		try {
			$db = $this->connect();
			
			$sql = "SELECT id_customer, firstname, lastname, email, active, date_add
					FROM {$this->prefix}customer
					WHERE date_add >= :date_from 
					  AND date_add <= :date_to
					ORDER BY id_customer ASC
					LIMIT :limit OFFSET :offset";
			
			$stmt = $db->prepare( $sql );
			$stmt->bindValue( ':date_from', $date_from );
			$stmt->bindValue( ':date_to', $date_to );
			$stmt->bindValue( ':limit', (int) $limit, PDO::PARAM_INT );
			$stmt->bindValue( ':offset', (int) $offset, PDO::PARAM_INT );
			$stmt->execute();
			
			return $stmt->fetchAll();
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo customer batch query error: ' . $e->getMessage() );
			return array();
		}
	}

	/**
	 * Fetch address details for a customer.
	 *
	 * @param int $id_customer
	 * @return array|null Address array, or null if not found.
	 */
	public function get_customer_address( $id_customer ) {
		try {
			$db = $this->connect();
			
			$sql = "SELECT a.company, a.firstname AS address_firstname, a.lastname AS address_lastname, a.dni, a.vat_number,
						   a.address1, a.address2, a.postcode, a.city, a.phone, a.phone_mobile,
						   c.iso_code AS country_iso, s.iso_code AS state_iso, s.name AS state_name
					FROM {$this->prefix}address a
					LEFT JOIN {$this->prefix}country c ON (a.id_country = c.id_country)
					LEFT JOIN {$this->prefix}state s ON (a.id_state = s.id_state)
					WHERE a.id_customer = :id_customer AND a.deleted = 0 AND a.active = 1
					ORDER BY a.id_address DESC
					LIMIT 1";
			
			$stmt = $db->prepare( $sql );
			$stmt->execute( array( ':id_customer' => (int) $id_customer ) );
			$res = $stmt->fetch();
			return $res ? $res : null;
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo get_customer_address error: ' . $e->getMessage() );
			return null;
		}
	}

	/**
	 * Fetch a specific address by its ID (historical order delivery or invoice address).
	 *
	 * @param int $id_address
	 * @return array|null Address details or null.
	 */
	public function get_order_address( $id_address ) {
		if ( empty( $id_address ) ) {
			return null;
		}
		try {
			$db = $this->connect();
			
			$sql = "SELECT a.company, a.firstname AS address_firstname, a.lastname AS address_lastname, a.dni, a.vat_number,
						   a.address1, a.address2, a.postcode, a.city, a.phone, a.phone_mobile,
						   c.iso_code AS country_iso, s.iso_code AS state_iso, s.name AS state_name
					FROM {$this->prefix}address a
					LEFT JOIN {$this->prefix}country c ON (a.id_country = c.id_country)
					LEFT JOIN {$this->prefix}state s ON (a.id_state = s.id_state)
					WHERE a.id_address = :id_address
					LIMIT 1";
			
			$stmt = $db->prepare( $sql );
			$stmt->execute( array( ':id_address' => (int) $id_address ) );
			$res = $stmt->fetch();
			return $res ? $res : null;
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo get_order_address error: ' . $e->getMessage() );
			return null;
		}
	}

	/**
	 * Fetch customer info by ID directly.
	 *
	 * @param int $id_customer
	 * @return array|null Customer details or null.
	 */
	public function get_customer_by_id( $id_customer ) {
		if ( empty( $id_customer ) ) {
			return null;
		}
		try {
			$db = $this->connect();
			$sql = "SELECT id_customer, firstname, lastname, email, company, siret, ape FROM {$this->prefix}customer WHERE id_customer = :id_customer LIMIT 1";
			$stmt = $db->prepare( $sql );
			$stmt->execute( array( ':id_customer' => (int) $id_customer ) );
			$res = $stmt->fetch();
			return $res ? $res : null;
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo get_customer_by_id error: ' . $e->getMessage() );
			return null;
		}
	}

	/**
	 * Retrieve total orders.
	 */
	public function get_total_orders( $date_from = '1970-01-01 00:00:00', $date_to = '2099-12-31 23:59:59' ) {
		try {
			$db = $this->connect();
			$sql = "SELECT COUNT(id_order) as total 
					FROM {$this->prefix}orders 
					WHERE date_add >= :date_from 
					  AND date_add <= :date_to";
			
			$stmt = $db->prepare( $sql );
			$stmt->execute( array(
				':date_from' => $date_from,
				':date_to'   => $date_to,
			) );
			$result = $stmt->fetch();
			return isset( $result['total'] ) ? (int) $result['total'] : 0;
		} catch ( Exception $e ) {
			return 0;
		}
	}

	/**
	 * Fetch a batch of orders.
	 */
	public function get_orders_batch( $date_from, $date_to, $limit, $offset ) {
		try {
			$db = $this->connect();
			
			$sql = "SELECT id_order, id_customer, id_address_delivery, id_address_invoice,
						   total_paid, total_paid_tax_incl, total_paid_tax_excl,
						   total_shipping, total_shipping_tax_incl, total_shipping_tax_excl,
						   total_discounts, total_discounts_tax_incl,
						   payment, date_add, reference
					FROM {$this->prefix}orders
					WHERE date_add >= :date_from 
					  AND date_add <= :date_to
					ORDER BY id_order ASC
					LIMIT :limit OFFSET :offset";
			
			$stmt = $db->prepare( $sql );
			$stmt->bindValue( ':date_from', $date_from );
			$stmt->bindValue( ':date_to', $date_to );
			$stmt->bindValue( ':limit', (int) $limit, PDO::PARAM_INT );
			$stmt->bindValue( ':offset', (int) $offset, PDO::PARAM_INT );
			$stmt->execute();
			
			return $stmt->fetchAll();
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo order batch query error: ' . $e->getMessage() );
			return array();
		}
	}

	/**
	 * Fetch order details (cart items) for a given order ID.
	 */
	public function get_order_details( $id_order ) {
		try {
			$db = $this->connect();
			
			$sql = "SELECT id_order_detail, product_id, product_attribute_id, product_name, product_quantity, product_price
					FROM {$this->prefix}order_detail
					WHERE id_order = :id_order";
			
			$stmt = $db->prepare( $sql );
			$stmt->execute( array( ':id_order' => (int) $id_order ) );
			
			return $stmt->fetchAll();
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo order details query error: ' . $e->getMessage() );
			return array();
		}
	}

	/**
	 * Fetch images associated with a specific product.
	 */
	public function get_product_images( $id_product ) {
		try {
			$db = $this->connect();
			
			$sql = "SELECT id_image, cover 
					FROM {$this->prefix}image 
					WHERE id_product = :id_product 
					ORDER BY cover DESC, position ASC";
			
			$stmt = $db->prepare( $sql );
			$stmt->execute( array( ':id_product' => (int) $id_product ) );
			
			return $stmt->fetchAll();
		} catch ( Exception $e ) {
			return array();
		}
	}

	/**
	 * Fetch images linked to a specific product attribute combination.
	 */
	public function get_combination_images( $id_product_attribute ) {
		try {
			$db = $this->connect();
			
			$sql = "SELECT id_image 
					FROM {$this->prefix}product_attribute_image 
					WHERE id_product_attribute = :id_product_attribute
					LIMIT 1";
			
			$stmt = $db->prepare( $sql );
			$stmt->execute( array( ':id_product_attribute' => (int) $id_product_attribute ) );
			
			return $stmt->fetchAll();
		} catch ( Exception $e ) {
			return array();
		}
	}

	/**
	 * Fetch category IDs associated with a product.
	 *
	 * @param int $id_product
	 * @return array List of category IDs.
	 */
	public function get_product_categories( $id_product ) {
		try {
			$db = $this->connect();
			$sql = "SELECT id_category FROM {$this->prefix}category_product WHERE id_product = :id_product";
			$stmt = $db->prepare( $sql );
			$stmt->execute( array( ':id_product' => (int) $id_product ) );
			return $stmt->fetchAll( PDO::FETCH_COLUMN );
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo get_product_categories error: ' . $e->getMessage() );
			return array();
		}
	}

	/**
	 * Fetch stock quantity for a product or specific variation.
	 *
	 * @param int $id_product
	 * @param int $id_product_attribute
	 * @return int Stock quantity.
	 */
	public function get_product_stock( $id_product, $id_product_attribute = 0 ) {
		try {
			$db = $this->connect();
			$sql = "SELECT quantity FROM {$this->prefix}stock_available WHERE id_product = :id_product AND id_product_attribute = :id_product_attribute";
			$stmt = $db->prepare( $sql );
			$stmt->execute( array(
				':id_product'           => (int) $id_product,
				':id_product_attribute' => (int) $id_product_attribute,
			) );
			$res = $stmt->fetch();
			return $res ? (int) $res['quantity'] : 0;
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo get_product_stock error: ' . $e->getMessage() );
			return 0;
		}
	}

	/**
	 * Fetch tax rule rate percentage and name.
	 *
	 * @param int $id_tax_rules_group
	 * @return array|null Rate and name array, or null on error.
	 */
	public function get_tax_rule_rate( $id_tax_rules_group ) {
		if ( ! $id_tax_rules_group ) {
			return null;
		}
		try {
			$db = $this->connect();
			$sql = "SELECT t.rate, t.name
					FROM {$this->prefix}tax_rule tr
					INNER JOIN {$this->prefix}tax t ON (tr.id_tax = t.id_tax)
					INNER JOIN {$this->prefix}tax_rules_group trg ON (tr.id_tax_rules_group = trg.id_tax_rules_group)
					WHERE tr.id_tax_rules_group = :id_tax_rules_group
					  AND t.active = 1
					  AND t.deleted = 0
					  AND trg.active = 1
					  AND trg.deleted = 0
					LIMIT 1";
			$stmt = $db->prepare( $sql );
			$stmt->execute( array( ':id_tax_rules_group' => (int) $id_tax_rules_group ) );
			$res = $stmt->fetch();
			return $res ? $res : null;
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo get_tax_rule_rate error: ' . $e->getMessage() );
			return null;
		}
	}

	/**
	 * Fetch general shop configurations.
	 *
	 * @return array Mapped configurations.
	 */
	public function get_shop_configuration() {
		try {
			$db = $this->connect();
			$sql = "SELECT name, value FROM {$this->prefix}configuration WHERE name IN ('PS_SHOP_NAME', 'PS_SHOP_EMAIL', 'PS_SHOP_ADDR1', 'PS_SHOP_ADDR2', 'PS_SHOP_CITY', 'PS_SHOP_CODE', 'PS_SHOP_PHONE', 'PS_SHOP_COUNTRY', 'PS_SHOP_STATE', 'PS_CURRENCY_DEFAULT')";
			$stmt = $db->query( $sql );
			$rows = $stmt->fetchAll();
			
			$config = array();
			foreach ( $rows as $row ) {
				$config[ $row['name'] ] = $row['value'];
			}

			// Resolve currency ISO code.
			if ( ! empty( $config['PS_CURRENCY_DEFAULT'] ) ) {
				$currency_sql = "SELECT iso_code FROM {$this->prefix}currency WHERE id_currency = :id_curr";
				$currency_stmt = $db->prepare( $currency_sql );
				$currency_stmt->execute( array( ':id_curr' => (int) $config['PS_CURRENCY_DEFAULT'] ) );
				$curr_row = $currency_stmt->fetch();
				$config['currency_iso'] = $curr_row ? $curr_row['iso_code'] : 'EUR';
			} else {
				$config['currency_iso'] = 'EUR';
			}

			// Resolve country ISO code.
			if ( ! empty( $config['PS_SHOP_COUNTRY'] ) ) {
				$country_sql = "SELECT iso_code FROM {$this->prefix}country WHERE id_country = :id_country";
				$country_stmt = $db->prepare( $country_sql );
				$country_stmt->execute( array( ':id_country' => (int) $config['PS_SHOP_COUNTRY'] ) );
				$country_row = $country_stmt->fetch();
				$config['country_iso'] = $country_row ? $country_row['iso_code'] : 'ES';
			} else {
				$config['country_iso'] = 'ES';
			}

			// Resolve state ISO code.
			if ( ! empty( $config['PS_SHOP_STATE'] ) ) {
				$state_sql = "SELECT iso_code FROM {$this->prefix}state WHERE id_state = :id_state";
				$state_stmt = $db->prepare( $state_sql );
				$state_stmt->execute( array( ':id_state' => (int) $config['PS_SHOP_STATE'] ) );
				$state_row = $state_stmt->fetch();
				$config['state_iso'] = $state_row ? $state_row['iso_code'] : '';
			} else {
				$config['state_iso'] = '';
			}

			return $config;
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo get_shop_configuration error: ' . $e->getMessage() );
			return array();
		}
	}

	/**
	 * Fetch all active taxes in PrestaShop.
	 *
	 * @param int $id_lang Language ID.
	 * @return array
	 */
	public function get_active_taxes_list( $id_lang ) {
		try {
			$db = $this->connect();
			$sql = "SELECT t.id_tax, t.rate, tl.name
					FROM {$this->prefix}tax t
					INNER JOIN {$this->prefix}tax_lang tl ON (t.id_tax = tl.id_tax)
					WHERE t.active = 1 AND t.deleted = 0 AND tl.id_lang = :id_lang";
			$stmt = $db->prepare( $sql );
			$stmt->execute( array( ':id_lang' => (int) $id_lang ) );
			return $stmt->fetchAll();
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo get_active_taxes_list error: ' . $e->getMessage() );
			return array();
		}
	}

	/**
	 * Fetch active CMS pages in PrestaShop.
	 *
	 * @param int $id_lang Language ID.
	 * @return array
	 */
	public function get_cms_pages( $id_lang ) {
		try {
			$db = $this->connect();
			$sql = "SELECT c.id_cms, cl.meta_title, cl.content, cl.link_rewrite
					FROM {$this->prefix}cms c
					INNER JOIN {$this->prefix}cms_lang cl ON (c.id_cms = cl.id_cms)
					WHERE c.active = 1 AND cl.id_lang = :id_lang";
			$stmt = $db->prepare( $sql );
			$stmt->execute( array( ':id_lang' => (int) $id_lang ) );
			return $stmt->fetchAll();
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo get_cms_pages error: ' . $e->getMessage() );
			return array();
		}
	}

	/**
	 * Fetch active carriers in PrestaShop.
	 *
	 * @return array
	 */
	public function get_active_carriers() {
		try {
			$db = $this->connect();
			$sql = "SELECT id_carrier, name, is_free FROM {$this->prefix}carrier WHERE deleted = 0 AND active = 1";
			$stmt = $db->query( $sql );
			return $stmt->fetchAll();
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo get_active_carriers error: ' . $e->getMessage() );
			return array();
		}
	}

	/**
	 * Fetch loyalty points balance for a specific customer from PrestaShop.
	 *
	 * @param int $id_customer
	 * @return int Points balance.
	 */
	public function get_customer_loyalty_points( $id_customer ) {
		try {
			$db = $this->connect();
			$sql = "SELECT SUM(CASE 
						WHEN f.id_loyalty_state IN (2, 5) THEN f.points 
						WHEN f.id_loyalty_state = 3 AND f.points < 0 THEN f.points 
						ELSE 0 
					END) AS total_points
					FROM {$this->prefix}loyalty f
					WHERE f.id_customer = :id_customer";
			$stmt = $db->prepare( $sql );
			$stmt->execute( array( ':id_customer' => (int) $id_customer ) );
			$res = $stmt->fetch();
			return $res && isset( $res['total_points'] ) ? max( 0, (int) $res['total_points'] ) : 0;
		} catch ( Exception $e ) {
			return 0;
		}
	}

	/**
	 * Fetch all customer loyalty points balances and active vouchers from PrestaShop.
	 *
	 * @return array Array with 'points' and 'bonos'.
	 */
	public function get_all_loyalty_points_and_bonos() {
		$result = array(
			'points' => array(),
			'bonos'  => array(),
		);

		try {
			$db = $this->connect();

			// 1. Fetch points balance by customer
			$sql_points = "SELECT f.id_customer, c.email,
								  SUM(CASE 
									  WHEN f.id_loyalty_state IN (2, 5) THEN f.points 
									  WHEN f.id_loyalty_state = 3 AND f.points < 0 THEN f.points 
									  ELSE 0 
								  END) AS total_points
						   FROM {$this->prefix}loyalty f
						   INNER JOIN {$this->prefix}customer c ON (f.id_customer = c.id_customer)
						   GROUP BY f.id_customer, c.email
						   HAVING total_points > 0";
			$stmt_points = $db->query( $sql_points );
			$result['points'] = $stmt_points->fetchAll();

			// 2. Fetch active vouchers (bonos) generated from loyalty points
			try {
				$sql_bonos = "SELECT cr.id_cart_rule, cr.id_customer, cr.code, cr.reduction_amount AS valor,
									 cr.minimum_amount AS compra_minima, cr.date_to AS caducidad, c.email
							  FROM {$this->prefix}cart_rule cr
							  INNER JOIN {$this->prefix}customer c ON (cr.id_customer = c.id_customer)
							  INNER JOIN {$this->prefix}loyalty l ON (cr.id_cart_rule = l.id_cart_rule)
							  WHERE cr.active = 1 
							    AND cr.quantity > 0 
							    AND cr.date_to >= NOW()
							  GROUP BY cr.id_cart_rule, cr.id_customer, cr.code, cr.reduction_amount, cr.minimum_amount, cr.date_to, c.email";
				$stmt_bonos = $db->query( $sql_bonos );
				$result['bonos'] = $stmt_bonos->fetchAll();
			} catch ( Exception $e_bonos ) {
				// Cart rule query error fallback
				error_log( 'PrestaWoo loyalty vouchers query notice: ' . $e_bonos->getMessage() );
			}

		} catch ( Exception $e ) {
			error_log( 'PrestaWoo loyalty export query error: ' . $e->getMessage() );
		}

		return $result;
	}
}
