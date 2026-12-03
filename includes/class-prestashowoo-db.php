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

			$has_product_shop = false;
			try {
				$check = $db->query( "SHOW TABLES LIKE '{$this->prefix}product_shop'" );
				if ( $check && $check->fetch() ) {
					$has_product_shop = true;
				}
			} catch ( Exception $e ) {
				$has_product_shop = false;
			}

			if ( $has_product_shop ) {
				$sql = "SELECT COUNT(DISTINCT p.id_product) as total
						FROM {$this->prefix}product p
						LEFT JOIN {$this->prefix}product_shop ps ON (p.id_product = ps.id_product AND (ps.id_shop = p.id_shop_default OR ps.id_shop = 1))
						INNER JOIN {$this->prefix}product_lang pl ON (p.id_product = pl.id_product AND (pl.id_shop = p.id_shop_default OR pl.id_shop = 1 OR pl.id_shop IS NULL))
						WHERE pl.id_lang = :id_lang 
						  AND COALESCE(ps.date_add, p.date_add) >= :date_from 
						  AND COALESCE(ps.date_add, p.date_add) <= :date_to";

				if ( $active_only ) {
					$sql .= " AND COALESCE(ps.active, p.active) = 1";
				}
			} else {
				$sql = "SELECT COUNT(DISTINCT p.id_product) as total
						FROM {$this->prefix}product p
						INNER JOIN {$this->prefix}product_lang pl ON (p.id_product = pl.id_product)
						WHERE pl.id_lang = :id_lang 
						  AND p.date_add >= :date_from 
						  AND p.date_add <= :date_to";

				if ( $active_only ) {
					$sql .= " AND p.active = 1";
				}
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
	 * Fetch a batch of products with historical dates (date_add, date_upd) and shop status.
	 */
	public function get_products_batch( $id_lang, $limit, $offset, $date_from = '1970-01-01 00:00:00', $date_to = '2099-12-31 23:59:59', $active_only = false ) {
		try {
			$db = $this->connect();
			
			$has_product_shop = false;
			try {
				$check = $db->query( "SHOW TABLES LIKE '{$this->prefix}product_shop'" );
				if ( $check && $check->fetch() ) {
					$has_product_shop = true;
				}
			} catch ( Exception $e ) {
				$has_product_shop = false;
			}

			if ( $has_product_shop ) {
				$sql = "SELECT 
							p.id_product, 
							p.reference, 
							COALESCE(ps.price, p.price) AS price, 
							COALESCE(ps.active, p.active) AS active, 
							p.id_manufacturer, 
							COALESCE(ps.id_tax_rules_group, p.id_tax_rules_group) AS id_tax_rules_group, 
							p.weight, p.width, p.height, p.depth,
							COALESCE(ps.date_add, p.date_add) AS date_add,
							COALESCE(ps.date_upd, p.date_upd) AS date_upd,
							pl.name, pl.description, pl.description_short, pl.link_rewrite
						FROM {$this->prefix}product p
						LEFT JOIN {$this->prefix}product_shop ps ON (p.id_product = ps.id_product AND (ps.id_shop = p.id_shop_default OR ps.id_shop = 1))
						INNER JOIN {$this->prefix}product_lang pl ON (p.id_product = pl.id_product AND (pl.id_shop = p.id_shop_default OR pl.id_shop = 1 OR pl.id_shop IS NULL))
						WHERE pl.id_lang = :id_lang 
						  AND COALESCE(ps.date_add, p.date_add) >= :date_from 
						  AND COALESCE(ps.date_add, p.date_add) <= :date_to";

				if ( $active_only ) {
					$sql .= " AND COALESCE(ps.active, p.active) = 1";
				}

				$sql .= " GROUP BY p.id_product ORDER BY p.id_product ASC LIMIT :limit OFFSET :offset";
			} else {
				$sql = "SELECT 
							p.id_product, 
							p.reference, 
							p.price, 
							p.active, 
							p.id_manufacturer, 
							p.id_tax_rules_group, 
							p.weight, p.width, p.height, p.depth,
							p.date_add,
							p.date_upd,
							pl.name, pl.description, pl.description_short, pl.link_rewrite
						FROM {$this->prefix}product p
						INNER JOIN {$this->prefix}product_lang pl ON (p.id_product = pl.id_product)
						WHERE pl.id_lang = :id_lang 
						  AND p.date_add >= :date_from 
						  AND p.date_add <= :date_to";

				if ( $active_only ) {
					$sql .= " AND p.active = 1";
				}

				$sql .= " GROUP BY p.id_product ORDER BY p.id_product ASC LIMIT :limit OFFSET :offset";
			}
			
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

	/**
	 * Retrieve invoice prefix configuration from PrestaShop.
	 *
	 * @param int $id_lang Language ID.
	 * @return string Prefix (e.g. 'FA' or '#IN').
	 */
	public function get_invoice_prefix( $id_lang = 1 ) {
		try {
			$db = $this->connect();
			// Check language-specific configuration first
			$sql_lang = "SELECT value FROM {$this->prefix}configuration_lang cl
						 INNER JOIN {$this->prefix}configuration c ON (cl.id_configuration = c.id_configuration)
						 WHERE c.name = 'PS_INVOICE_PREFIX' AND cl.id_lang = :id_lang LIMIT 1";
			$stmt = $db->prepare( $sql_lang );
			$stmt->execute( array( ':id_lang' => (int) $id_lang ) );
			$res = $stmt->fetch();
			if ( ! empty( $res['value'] ) ) {
				return trim( $res['value'] );
			}

			// Fallback to global configuration
			$sql = "SELECT value FROM {$this->prefix}configuration WHERE name = 'PS_INVOICE_PREFIX' LIMIT 1";
			$stmt2 = $db->query( $sql );
			$res2 = $stmt2->fetch();
			if ( ! empty( $res2['value'] ) ) {
				return trim( $res2['value'] );
			}
		} catch ( Exception $e ) {
			// Silently fallback
		}
		return 'FA';
	}

	/**
	 * Retrieve summary stats of invoices for a given date range.
	 *
	 * @param string $date_from
	 * @param string $date_to
	 * @return array
	 */
	public function get_invoices_summary( $date_from = '1970-01-01 00:00:00', $date_to = '2099-12-31 23:59:59' ) {
		$summary = array(
			'total'            => 0,
			'base_total'       => 0.0,
			'iva_total'        => 0.0,
			'grand_total'      => 0.0,
			'min_date'         => '',
			'max_date'         => '',
			'global_total'     => 0,
			'global_min_date'  => '',
			'global_max_date'  => '',
			'source'           => 'order_invoice',
		);

		try {
			$db = $this->connect();

			// 1. Detect whether ps_order_invoice has records, or if ps_orders has invoices
			$has_oi_table = false;
			try {
				$check_oi = $db->query( "SELECT COUNT(id_order_invoice) AS total, MIN(date_add) AS min_d, MAX(date_add) AS max_d FROM {$this->prefix}order_invoice" );
				$oi_stat = $check_oi->fetch();
				if ( $oi_stat && (int) $oi_stat['total'] > 0 ) {
					$has_oi_table = true;
					$summary['global_total']    = (int) $oi_stat['total'];
					$summary['global_min_date'] = ! empty( $oi_stat['min_d'] ) ? substr( $oi_stat['min_d'], 0, 10 ) : '';
					$summary['global_max_date'] = ! empty( $oi_stat['max_d'] ) ? substr( $oi_stat['max_d'], 0, 10 ) : '';
				}
			} catch ( Exception $e_chk ) {
				$has_oi_table = false;
			}

			if ( ! $has_oi_table ) {
				$summary['source'] = 'orders';
				try {
					$check_ord = $db->query( "SELECT COUNT(id_order) AS total, MIN(date_add) AS min_d, MAX(date_add) AS max_d FROM {$this->prefix}orders WHERE invoice_number > 0" );
					$ord_stat = $check_ord->fetch();
					if ( $ord_stat && (int) $ord_stat['total'] > 0 ) {
						$summary['global_total']    = (int) $ord_stat['total'];
						$summary['global_min_date'] = ! empty( $ord_stat['min_d'] ) ? substr( $ord_stat['min_d'], 0, 10 ) : '';
						$summary['global_max_date'] = ! empty( $ord_stat['max_d'] ) ? substr( $ord_stat['max_d'], 0, 10 ) : '';
					} else {
						// Fallback: all completed / valid orders
						$check_all = $db->query( "SELECT COUNT(id_order) AS total, MIN(date_add) AS min_d, MAX(date_add) AS max_d FROM {$this->prefix}orders WHERE valid = 1 OR current_state > 0" );
						$all_stat = $check_all->fetch();
						if ( $all_stat ) {
							$summary['global_total']    = (int) $all_stat['total'];
							$summary['global_min_date'] = ! empty( $all_stat['min_d'] ) ? substr( $all_stat['min_d'], 0, 10 ) : '';
							$summary['global_max_date'] = ! empty( $all_stat['max_d'] ) ? substr( $all_stat['max_d'], 0, 10 ) : '';
						}
					}
				} catch ( Exception $e_ord ) {
					// Orders query fallback error
				}
			}

			// 2. Query filtered by date
			if ( $summary['source'] === 'order_invoice' ) {
				$sql = "SELECT COUNT(oi.id_order_invoice) AS total,
							   COALESCE(SUM(oi.total_paid_tax_excl), 0) AS base_total,
							   COALESCE(SUM(oi.total_paid_tax_incl - oi.total_paid_tax_excl), 0) AS iva_total,
							   COALESCE(SUM(oi.total_paid_tax_incl), 0) AS grand_total,
							   MIN(oi.date_add) AS min_date,
							   MAX(oi.date_add) AS max_date
						FROM {$this->prefix}order_invoice oi
						WHERE oi.date_add >= :date_from AND oi.date_add <= :date_to";

				$stmt = $db->prepare( $sql );
				$stmt->execute( array(
					':date_from' => $date_from,
					':date_to'   => $date_to,
				) );
				$row = $stmt->fetch();
				if ( $row ) {
					$summary['total']       = (int) $row['total'];
					$summary['base_total']  = (float) $row['base_total'];
					$summary['iva_total']   = (float) $row['iva_total'];
					$summary['grand_total'] = (float) $row['grand_total'];
					$summary['min_date']    = ! empty( $row['min_date'] ) ? substr( $row['min_date'], 0, 10 ) : '';
					$summary['max_date']    = ! empty( $row['max_date'] ) ? substr( $row['max_date'], 0, 10 ) : '';
				}
			} else {
				$sql = "SELECT COUNT(o.id_order) AS total,
							   COALESCE(SUM(o.total_paid_tax_excl), 0) AS base_total,
							   COALESCE(SUM(o.total_paid_tax_incl - o.total_paid_tax_excl), 0) AS iva_total,
							   COALESCE(SUM(o.total_paid_tax_incl), 0) AS grand_total,
							   MIN(o.date_add) AS min_date,
							   MAX(o.date_add) AS max_date
						FROM {$this->prefix}orders o
						WHERE (o.invoice_number > 0 OR o.valid = 1)
						  AND o.date_add >= :date_from AND o.date_add <= :date_to";

				$stmt = $db->prepare( $sql );
				$stmt->execute( array(
					':date_from' => $date_from,
					':date_to'   => $date_to,
				) );
				$row = $stmt->fetch();
				if ( $row ) {
					$summary['total']       = (int) $row['total'];
					$summary['base_total']  = (float) $row['base_total'];
					$summary['iva_total']   = (float) $row['iva_total'];
					$summary['grand_total'] = (float) $row['grand_total'];
					$summary['min_date']    = ! empty( $row['min_date'] ) ? substr( $row['min_date'], 0, 10 ) : '';
					$summary['max_date']    = ! empty( $row['max_date'] ) ? substr( $row['max_date'], 0, 10 ) : '';
				}
			}
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo get_invoices_summary error: ' . $e->getMessage() );
		}

		return $summary;
	}

	/**
	 * Fetch all invoice records with complete billing details for CSV export.
	 *
	 * @param string $date_from
	 * @param string $date_to
	 * @param int    $id_lang
	 * @return array
	 * @throws Exception
	 */
	public function get_invoices_for_export( $date_from = '1970-01-01 00:00:00', $date_to = '2099-12-31 23:59:59', $id_lang = 1 ) {
		$invoices = array();
		$db = $this->connect();

		// 1. Check if ps_order_invoice table exists and has rows
		$use_order_invoice = false;
		try {
			$chk = $db->query( "SELECT COUNT(id_order_invoice) AS total FROM {$this->prefix}order_invoice" );
			$r = $chk->fetch();
			if ( $r && (int) $r['total'] > 0 ) {
				$use_order_invoice = true;
			}
		} catch ( Exception $e_chk ) {
			$use_order_invoice = false;
		}

		// 2. Fetch pre-calculated tax breakdowns if order_invoice_tax table exists
		$tax_breakdowns = array();
		if ( $use_order_invoice ) {
			try {
				$sql_taxes = "SELECT oit.id_order_invoice, t.rate, SUM(oit.amount) AS tax_amount
							  FROM {$this->prefix}order_invoice_tax oit
							  INNER JOIN {$this->prefix}tax t ON (oit.id_tax = t.id_tax)
							  GROUP BY oit.id_order_invoice, t.rate";
				$stmt_taxes = $db->query( $sql_taxes );
				while ( $t_row = $stmt_taxes->fetch() ) {
					$inv_id = (int) $t_row['id_order_invoice'];
					$rate   = number_format( (float) $t_row['rate'], 1, '.', '' ) . '%';
					$amount = number_format( (float) $t_row['tax_amount'], 2, '.', '' );
					if ( ! isset( $tax_breakdowns[ $inv_id ] ) ) {
						$tax_breakdowns[ $inv_id ] = array();
					}
					$tax_breakdowns[ $inv_id ][] = $rate . ': ' . $amount;
				}
			} catch ( Exception $e_tax ) {
				// Table might not exist or be empty, ignore
			}
		}

		$prefix = $this->get_invoice_prefix( $id_lang );

		// 3. Build Query based on source table
		if ( $use_order_invoice ) {
			$sql = "SELECT 
						oi.id_order_invoice,
						oi.number AS invoice_number,
						oi.date_add AS invoice_date,
						o.id_order,
						o.reference AS order_reference,
						o.payment AS payment_method,
						COALESCE(osl.name, '') AS order_status,
						COALESCE(NULLIF(a.company, ''), '') AS company,
						COALESCE(NULLIF(a.firstname, ''), '') AS firstname,
						COALESCE(NULLIF(a.lastname, ''), '') AS lastname,
						COALESCE(NULLIF(a.dni, ''), a.vat_number, c.siret, '') AS cif_nif,
						COALESCE(NULLIF(a.vat_number, ''), '') AS vat_number,
						COALESCE(NULLIF(a.address1, ''), '') AS address1,
						COALESCE(NULLIF(a.address2, ''), '') AS address2,
						COALESCE(NULLIF(a.postcode, ''), '') AS postcode,
						COALESCE(NULLIF(a.city, ''), '') AS city,
						COALESCE(NULLIF(s.name, ''), '') AS state_name,
						COALESCE(NULLIF(cl.name, ''), '') AS country_name,
						COALESCE(NULLIF(co.iso_code, ''), '') AS country_iso,
						COALESCE(NULLIF(c.email, ''), '') AS email,
						COALESCE(NULLIF(a.phone, ''), a.phone_mobile, '') AS phone,
						oi.total_products AS products_tax_excl,
						oi.total_products_wt AS products_tax_incl,
						oi.total_discount_tax_excl AS discounts_tax_excl,
						oi.total_shipping_tax_excl AS shipping_tax_excl,
						oi.total_paid_tax_excl AS total_tax_excl,
						(oi.total_paid_tax_incl - oi.total_paid_tax_excl) AS total_tax,
						oi.total_paid_tax_incl AS total_tax_incl,
						COALESCE(NULLIF(curr.iso_code, ''), 'EUR') AS currency_iso
					FROM {$this->prefix}order_invoice oi
					INNER JOIN {$this->prefix}orders o ON (oi.id_order = o.id_order)
					LEFT JOIN {$this->prefix}customer c ON (o.id_customer = c.id_customer)
					LEFT JOIN {$this->prefix}address a ON (o.id_address_invoice = a.id_address)
					LEFT JOIN {$this->prefix}country co ON (a.id_country = co.id_country)
					LEFT JOIN {$this->prefix}country_lang cl ON (a.id_country = cl.id_country AND cl.id_lang = :id_lang_country)
					LEFT JOIN {$this->prefix}state s ON (a.id_state = s.id_state)
					LEFT JOIN {$this->prefix}currency curr ON (o.id_currency = curr.id_currency)
					LEFT JOIN {$this->prefix}order_state_lang osl ON (o.current_state = osl.id_order_state AND osl.id_lang = :id_lang_state)
					WHERE oi.date_add >= :date_from AND oi.date_add <= :date_to
					ORDER BY oi.date_add ASC, oi.number ASC";

			$stmt = $db->prepare( $sql );
			$stmt->execute( array(
				':id_lang_country' => (int) $id_lang,
				':id_lang_state'   => (int) $id_lang,
				':date_from'       => $date_from,
				':date_to'         => $date_to,
			) );

			while ( $row = $stmt->fetch() ) {
				$inv_id = (int) $row['id_order_invoice'];
				$num_int = (int) $row['invoice_number'];
				$formatted_num = $prefix . str_pad( (string) $num_int, 6, '0', STR_PAD_LEFT );

				$row['formatted_invoice_number'] = $formatted_num;
				$row['invoice_prefix']           = $prefix;
				$row['tax_breakdown']            = isset( $tax_breakdowns[ $inv_id ] ) ? implode( ' | ', $tax_breakdowns[ $inv_id ] ) : '';

				$invoices[] = $row;
			}
		} else {
			// Fallback: extract directly from ps_orders
			$sql = "SELECT 
						o.id_order AS id_order_invoice,
						COALESCE(NULLIF(o.invoice_number, 0), o.id_order) AS invoice_number,
						COALESCE(NULLIF(o.invoice_date, '0000-00-00 00:00:00'), o.date_add) AS invoice_date,
						o.id_order,
						o.reference AS order_reference,
						o.payment AS payment_method,
						COALESCE(osl.name, '') AS order_status,
						COALESCE(NULLIF(a.company, ''), '') AS company,
						COALESCE(NULLIF(a.firstname, ''), '') AS firstname,
						COALESCE(NULLIF(a.lastname, ''), '') AS lastname,
						COALESCE(NULLIF(a.dni, ''), a.vat_number, c.siret, '') AS cif_nif,
						COALESCE(NULLIF(a.vat_number, ''), '') AS vat_number,
						COALESCE(NULLIF(a.address1, ''), '') AS address1,
						COALESCE(NULLIF(a.address2, ''), '') AS address2,
						COALESCE(NULLIF(a.postcode, ''), '') AS postcode,
						COALESCE(NULLIF(a.city, ''), '') AS city,
						COALESCE(NULLIF(s.name, ''), '') AS state_name,
						COALESCE(NULLIF(cl.name, ''), '') AS country_name,
						COALESCE(NULLIF(co.iso_code, ''), '') AS country_iso,
						COALESCE(NULLIF(c.email, ''), '') AS email,
						COALESCE(NULLIF(a.phone, ''), a.phone_mobile, '') AS phone,
						o.total_products AS products_tax_excl,
						o.total_products_wt AS products_tax_incl,
						COALESCE(o.total_discounts_tax_excl, 0) AS discounts_tax_excl,
						COALESCE(o.total_shipping_tax_excl, 0) AS shipping_tax_excl,
						o.total_paid_tax_excl AS total_tax_excl,
						(o.total_paid_tax_incl - o.total_paid_tax_excl) AS total_tax,
						o.total_paid_tax_incl AS total_tax_incl,
						COALESCE(NULLIF(curr.iso_code, ''), 'EUR') AS currency_iso
					FROM {$this->prefix}orders o
					LEFT JOIN {$this->prefix}customer c ON (o.id_customer = c.id_customer)
					LEFT JOIN {$this->prefix}address a ON (o.id_address_invoice = a.id_address)
					LEFT JOIN {$this->prefix}country co ON (a.id_country = co.id_country)
					LEFT JOIN {$this->prefix}country_lang cl ON (a.id_country = cl.id_country AND cl.id_lang = :id_lang_country)
					LEFT JOIN {$this->prefix}state s ON (a.id_state = s.id_state)
					LEFT JOIN {$this->prefix}currency curr ON (o.id_currency = curr.id_currency)
					LEFT JOIN {$this->prefix}order_state_lang osl ON (o.current_state = osl.id_order_state AND osl.id_lang = :id_lang_state)
					WHERE (o.invoice_number > 0 OR o.valid = 1)
					  AND o.date_add >= :date_from AND o.date_add <= :date_to
					ORDER BY o.date_add ASC, o.id_order ASC";

			$stmt = $db->prepare( $sql );
			$stmt->execute( array(
				':id_lang_country' => (int) $id_lang,
				':id_lang_state'   => (int) $id_lang,
				':date_from'       => $date_from,
				':date_to'         => $date_to,
			) );

			while ( $row = $stmt->fetch() ) {
				$num_int = (int) $row['invoice_number'];
				$formatted_num = $prefix . str_pad( (string) $num_int, 6, '0', STR_PAD_LEFT );

				$row['formatted_invoice_number'] = $formatted_num;
				$row['invoice_prefix']           = $prefix;
				$row['tax_breakdown']            = '';

				$invoices[] = $row;
			}
		}

		return $invoices;
	}

	/**
	 * Fetch all tax rules mapped by id_tax_rules_group to tax rate.
	 *
	 * @return array
	 */
	public function get_all_tax_rules_rates() {
		$rates = array();
		try {
			$db = $this->connect();
			$sql = "SELECT tr.id_tax_rules_group, t.rate
					FROM {$this->prefix}tax_rule tr
					INNER JOIN {$this->prefix}tax t ON (tr.id_tax = t.id_tax)
					WHERE t.active = 1 AND t.deleted = 0";
			$stmt = $db->query( $sql );
			while ( $row = $stmt->fetch() ) {
				$group = (int) $row['id_tax_rules_group'];
				if ( ! isset( $rates[ $group ] ) ) {
					$rates[ $group ] = (float) $row['rate'];
				}
			}
		} catch ( Exception $e ) {
			// Tax tables might vary
		}
		return $rates;
	}

	/**
	 * Summary statistics for Product export.
	 *
	 * @return array
	 */
	public function get_products_export_summary() {
		$summary = array(
			'total_products'     => 0,
			'active_products'    => 0,
			'total_combinations' => 0,
			'total_stock'        => 0,
		);

		try {
			$db = $this->connect();

			// 1. Total & active products
			$p_res = $db->query( "SELECT COUNT(id_product) AS total, SUM(CASE WHEN active = 1 THEN 1 ELSE 0 END) AS total_active FROM {$this->prefix}product" );
			if ( $p_res && ( $p_row = $p_res->fetch() ) ) {
				$summary['total_products']  = (int) $p_row['total'];
				$summary['active_products'] = (int) $p_row['total_active'];
			}

			// 2. Combinations count
			try {
				$pa_res = $db->query( "SELECT COUNT(id_product_attribute) AS total FROM {$this->prefix}product_attribute" );
				if ( $pa_res && ( $pa_row = $pa_res->fetch() ) ) {
					$summary['total_combinations'] = (int) $pa_row['total'];
				}
			} catch ( Exception $e_pa ) {
				$summary['total_combinations'] = 0;
			}

			// 3. Stock count
			try {
				$sa_res = $db->query( "SELECT SUM(quantity) AS total_stock FROM {$this->prefix}stock_available WHERE id_product_attribute = 0" );
				if ( $sa_res && ( $sa_row = $sa_res->fetch() ) ) {
					$summary['total_stock'] = (int) $sa_row['total_stock'];
				}
			} catch ( Exception $e_sa ) {
				try {
					$sa_res2 = $db->query( "SELECT SUM(quantity) AS total_stock FROM {$this->prefix}product" );
					if ( $sa_res2 && ( $sa_row2 = $sa_res2->fetch() ) ) {
						$summary['total_stock'] = (int) $sa_row2['total_stock'];
					}
				} catch ( Exception $e_sa2 ) {
					$summary['total_stock'] = 0;
				}
			}

		} catch ( Exception $e ) {
			error_log( 'PrestaWoo get_products_export_summary error: ' . $e->getMessage() );
		}

		return $summary;
	}

	/**
	 * Fetch full product catalog for CSV export including cost price, sale prices, stock, margins, and combinations.
	 *
	 * @param int  $id_lang
	 * @param bool $active_only
	 * @param bool $include_combinations
	 * @return array
	 */
	public function get_products_for_export( $id_lang = 1, $active_only = false, $include_combinations = true ) {
		$results = array();
		$db = $this->connect();

		// 1. Preload Tax Rates
		$tax_rates = $this->get_all_tax_rules_rates();

		// 2. Preload Combinations and their attributes if enabled
		$combinations_by_product = array();
		$combination_attributes = array();

		if ( $include_combinations ) {
			try {
				// Query Combination Attribute Labels (e.g. "Color: Azul")
				$sql_attrs = "SELECT pac.id_product_attribute, 
									 agl.public_name AS group_name, 
									 al.name AS attribute_value
							  FROM {$this->prefix}product_attribute_combination pac
							  INNER JOIN {$this->prefix}attribute a ON (pac.id_attribute = a.id_attribute)
							  INNER JOIN {$this->prefix}attribute_lang al ON (a.id_attribute = al.id_attribute AND al.id_lang = :id_lang_attr)
							  INNER JOIN {$this->prefix}attribute_group ag ON (a.id_attribute_group = ag.id_attribute_group)
							  INNER JOIN {$this->prefix}attribute_group_lang agl ON (ag.id_attribute_group = agl.id_attribute_group AND agl.id_lang = :id_lang_grp)
							  ORDER BY pac.id_product_attribute ASC, ag.position ASC";
				$stmt_attrs = $db->prepare( $sql_attrs );
				$stmt_attrs->execute( array(
					':id_lang_attr' => (int) $id_lang,
					':id_lang_grp'  => (int) $id_lang,
				) );
				while ( $a_row = $stmt_attrs->fetch() ) {
					$pa_id = (int) $a_row['id_product_attribute'];
					if ( ! isset( $combination_attributes[ $pa_id ] ) ) {
						$combination_attributes[ $pa_id ] = array();
					}
					$combination_attributes[ $pa_id ][] = $a_row['group_name'] . ': ' . $a_row['attribute_value'];
				}

				// Query Combinations Data
				$sql_pa = "SELECT pa.id_product_attribute,
								  pa.id_product,
								  pa.reference,
								  pa.supplier_reference,
								  pa.ean13,
								  pa.upc,
								  pa.wholesale_price,
								  pa.price AS price_impact,
								  pa.weight AS weight_impact,
								  COALESCE(sa.quantity, 0) AS stock
						   FROM {$this->prefix}product_attribute pa
						   LEFT JOIN {$this->prefix}stock_available sa ON (pa.id_product = sa.id_product AND pa.id_product_attribute = sa.id_product_attribute)
						   ORDER BY pa.id_product ASC, pa.id_product_attribute ASC";
				$stmt_pa = $db->query( $sql_pa );
				while ( $pa_row = $stmt_pa->fetch() ) {
					$p_id = (int) $pa_row['id_product'];
					if ( ! isset( $combinations_by_product[ $p_id ] ) ) {
						$combinations_by_product[ $p_id ] = array();
					}
					$combinations_by_product[ $p_id ][] = $pa_row;
				}
			} catch ( Exception $e_pa ) {
				// Combinations might not exist in this database
			}
		}

		// 3. Query Base Products
		$has_product_shop = false;
		try {
			$chk_ps = $db->query( "SHOW TABLES LIKE '{$this->prefix}product_shop'" );
			if ( $chk_ps && $chk_ps->fetch() ) {
				$has_product_shop = true;
			}
		} catch ( Exception $e_chk ) {
			$has_product_shop = false;
		}

		if ( $has_product_shop ) {
			$sql = "SELECT 
						p.id_product,
						p.reference,
						p.supplier_reference,
						p.ean13,
						p.upc,
						COALESCE(ps.wholesale_price, p.wholesale_price, 0) AS wholesale_price,
						COALESCE(ps.price, p.price, 0) AS price,
						COALESCE(ps.active, p.active, 0) AS active,
						p.weight,
						COALESCE(ps.id_tax_rules_group, p.id_tax_rules_group, 0) AS id_tax_rules_group,
						p.id_category_default,
						p.id_manufacturer,
						p.date_add,
						p.date_upd,
						pl.name AS product_name,
						COALESCE(m.name, '') AS manufacturer_name,
						COALESCE(cl.name, '') AS category_name,
						COALESCE(sa.quantity, 0) AS stock
					FROM {$this->prefix}product p
					LEFT JOIN {$this->prefix}product_shop ps ON (p.id_product = ps.id_product AND (ps.id_shop = p.id_shop_default OR ps.id_shop = 1))
					INNER JOIN {$this->prefix}product_lang pl ON (p.id_product = pl.id_product AND (pl.id_shop = p.id_shop_default OR pl.id_shop = 1 OR pl.id_shop IS NULL))
					LEFT JOIN {$this->prefix}manufacturer m ON (p.id_manufacturer = m.id_manufacturer)
					LEFT JOIN {$this->prefix}category_lang cl ON (p.id_category_default = cl.id_category AND cl.id_lang = :id_lang_cat)
					LEFT JOIN {$this->prefix}stock_available sa ON (p.id_product = sa.id_product AND sa.id_product_attribute = 0)
					WHERE pl.id_lang = :id_lang";

			if ( $active_only ) {
				$sql .= " AND COALESCE(ps.active, p.active) = 1";
			}

			$sql .= " GROUP BY p.id_product ORDER BY p.id_product ASC";
		} else {
			$sql = "SELECT 
						p.id_product,
						p.reference,
						p.supplier_reference,
						p.ean13,
						p.upc,
						COALESCE(p.wholesale_price, 0) AS wholesale_price,
						COALESCE(p.price, 0) AS price,
						COALESCE(p.active, 0) AS active,
						p.weight,
						COALESCE(p.id_tax_rules_group, 0) AS id_tax_rules_group,
						p.id_category_default,
						p.id_manufacturer,
						p.date_add,
						p.date_upd,
						pl.name AS product_name,
						COALESCE(m.name, '') AS manufacturer_name,
						COALESCE(cl.name, '') AS category_name,
						COALESCE(sa.quantity, p.quantity, 0) AS stock
					FROM {$this->prefix}product p
					INNER JOIN {$this->prefix}product_lang pl ON (p.id_product = pl.id_product AND pl.id_lang = :id_lang)
					LEFT JOIN {$this->prefix}manufacturer m ON (p.id_manufacturer = m.id_manufacturer)
					LEFT JOIN {$this->prefix}category_lang cl ON (p.id_category_default = cl.id_category AND cl.id_lang = :id_lang_cat)
					LEFT JOIN {$this->prefix}stock_available sa ON (p.id_product = sa.id_product AND sa.id_product_attribute = 0)
					WHERE 1=1";

			if ( $active_only ) {
				$sql .= " AND p.active = 1";
			}

			$sql .= " GROUP BY p.id_product ORDER BY p.id_product ASC";
		}

		$stmt = $db->prepare( $sql );
		$stmt->execute( array(
			':id_lang'     => (int) $id_lang,
			':id_lang_cat' => (int) $id_lang,
		) );

		while ( $p = $stmt->fetch() ) {
			$id_p = (int) $p['id_product'];
			$tax_group = (int) $p['id_tax_rules_group'];
			$tax_rate  = isset( $tax_rates[ $tax_group ] ) ? (float) $tax_rates[ $tax_group ] : 0.0;

			$base_cost  = (float) $p['wholesale_price'];
			$base_price = (float) $p['price'];
			$base_p_tax = $base_price * ( 1.0 + ( $tax_rate / 100.0 ) );

			$has_combs = isset( $combinations_by_product[ $id_p ] ) && ! empty( $combinations_by_product[ $id_p ] );

			// 1. Parent or Simple product row
			$margin_val = $base_price - $base_cost;
			$margin_pct = ( $base_price > 0 ) ? ( ( $margin_val / $base_price ) * 100.0 ) : 0.0;

			$results[] = array(
				'id_product'           => $id_p,
				'id_product_attribute' => 0,
				'type'                 => $has_combs ? 'Variable (Padre)' : 'Simple',
				'product_name'         => $p['product_name'],
				'combination_name'     => '',
				'reference'            => $p['reference'],
				'supplier_reference'   => $p['supplier_reference'],
				'ean13'                => $p['ean13'],
				'upc'                  => $p['upc'],
				'manufacturer_name'    => $p['manufacturer_name'],
				'category_name'        => $p['category_name'],
				'status'               => ( (int) $p['active'] === 1 ) ? 'Activo' : 'Inactivo',
				'wholesale_price'      => $base_cost,
				'price_tax_excl'       => $base_price,
				'tax_rate'             => $tax_rate,
				'price_tax_incl'       => $base_p_tax,
				'margin_amount'        => $margin_val,
				'margin_percent'       => $margin_pct,
				'stock'                => (int) $p['stock'],
				'weight'               => (float) $p['weight'],
				'date_add'             => $p['date_add'],
				'date_upd'             => $p['date_upd'],
			);

			// 2. Child combination rows
			if ( $has_combs && $include_combinations ) {
				foreach ( $combinations_by_product[ $id_p ] as $comb ) {
					$pa_id = (int) $comb['id_product_attribute'];
					$comb_cost = ( (float) $comb['wholesale_price'] > 0 ) ? (float) $comb['wholesale_price'] : $base_cost;
					$comb_price = $base_price + (float) $comb['price_impact'];
					$comb_p_tax = $comb_price * ( 1.0 + ( $tax_rate / 100.0 ) );

					$comb_margin_val = $comb_price - $comb_cost;
					$comb_margin_pct = ( $comb_price > 0 ) ? ( ( $comb_margin_val / $comb_price ) * 100.0 ) : 0.0;

					$comb_label = isset( $combination_attributes[ $pa_id ] ) ? implode( ' | ', $combination_attributes[ $pa_id ] ) : '';

					$comb_ref = ! empty( $comb['reference'] ) ? $comb['reference'] : $p['reference'];
					$comb_ean = ! empty( $comb['ean13'] ) ? $comb['ean13'] : $p['ean13'];
					$comb_upc = ! empty( $comb['upc'] ) ? $comb['upc'] : $p['upc'];
					$comb_supp_ref = ! empty( $comb['supplier_reference'] ) ? $comb['supplier_reference'] : $p['supplier_reference'];
					$comb_weight = (float) $p['weight'] + (float) $comb['weight_impact'];

					$results[] = array(
						'id_product'           => $id_p,
						'id_product_attribute' => $pa_id,
						'type'                 => 'Variacion',
						'product_name'         => $p['product_name'],
						'combination_name'     => $comb_label,
						'reference'            => $comb_ref,
						'supplier_reference'   => $comb_supp_ref,
						'ean13'                => $comb_ean,
						'upc'                  => $comb_upc,
						'manufacturer_name'    => $p['manufacturer_name'],
						'category_name'        => $p['category_name'],
						'status'               => ( (int) $p['active'] === 1 ) ? 'Activo' : 'Inactivo',
						'wholesale_price'      => $comb_cost,
						'price_tax_excl'       => $comb_price,
						'tax_rate'             => $tax_rate,
						'price_tax_incl'       => $comb_p_tax,
						'margin_amount'        => $comb_margin_val,
						'margin_percent'       => $comb_margin_pct,
						'stock'                => (int) $comb['stock'],
						'weight'               => $comb_weight,
						'date_add'             => $p['date_add'],
						'date_upd'             => $p['date_upd'],
					);
				}
			}
		}

		return $results;
	}

	/**
	 * Summary statistics for Orders export.
	 *
	 * @param string $date_from
	 * @param string $date_to
	 * @return array
	 */
	public function get_orders_export_summary( $date_from = '1970-01-01 00:00:00', $date_to = '2099-12-31 23:59:59' ) {
		$summary = array(
			'total'           => 0,
			'total_sales'     => 0.0,
			'total_shipping'  => 0.0,
			'total_discounts' => 0.0,
			'min_date'        => '',
			'max_date'        => '',
			'global_total'    => 0,
			'global_min_date' => '',
			'global_max_date' => '',
		);

		try {
			$db = $this->connect();

			// Global bounds
			$g_stmt = $db->query( "SELECT COUNT(id_order) AS total, MIN(date_add) AS min_d, MAX(date_add) AS max_d FROM {$this->prefix}orders" );
			if ( $g_stmt && ( $g_row = $g_stmt->fetch() ) ) {
				$summary['global_total']    = (int) $g_row['total'];
				$summary['global_min_date'] = ! empty( $g_row['min_d'] ) ? substr( $g_row['min_d'], 0, 10 ) : '';
				$summary['global_max_date'] = ! empty( $g_row['max_d'] ) ? substr( $g_row['max_d'], 0, 10 ) : '';
			}

			// Filtered
			$sql = "SELECT COUNT(o.id_order) AS total,
						   COALESCE(SUM(o.total_paid_tax_incl), 0) AS total_sales,
						   COALESCE(SUM(o.total_shipping_tax_incl), 0) AS total_shipping,
						   COALESCE(SUM(o.total_discounts_tax_incl), 0) AS total_discounts,
						   MIN(o.date_add) AS min_date,
						   MAX(o.date_add) AS max_date
					FROM {$this->prefix}orders o
					WHERE o.date_add >= :date_from AND o.date_add <= :date_to";
			$stmt = $db->prepare( $sql );
			$stmt->execute( array(
				':date_from' => $date_from,
				':date_to'   => $date_to,
			) );
			if ( $row = $stmt->fetch() ) {
				$summary['total']           = (int) $row['total'];
				$summary['total_sales']     = (float) $row['total_sales'];
				$summary['total_shipping']  = (float) $row['total_shipping'];
				$summary['total_discounts'] = (float) $row['total_discounts'];
				$summary['min_date']        = ! empty( $row['min_date'] ) ? substr( $row['min_date'], 0, 10 ) : '';
				$summary['max_date']        = ! empty( $row['max_date'] ) ? substr( $row['max_date'], 0, 10 ) : '';
			}
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo get_orders_export_summary error: ' . $e->getMessage() );
		}

		return $summary;
	}

	/**
	 * Fetch full orders records for CSV export.
	 *
	 * @param string $date_from
	 * @param string $date_to
	 * @param int    $id_lang
	 * @return array
	 */
	public function get_orders_for_export( $date_from = '1970-01-01 00:00:00', $date_to = '2099-12-31 23:59:59', $id_lang = 1 ) {
		$orders = array();
		try {
			$db = $this->connect();
			$prefix = $this->get_invoice_prefix( $id_lang );

			$sql = "SELECT 
						o.id_order,
						o.reference AS order_reference,
						o.date_add AS order_date,
						COALESCE(osl.name, '') AS order_status,
						o.payment AS payment_method,
						o.id_customer,
						COALESCE(NULLIF(c.firstname, ''), '') AS firstname,
						COALESCE(NULLIF(c.lastname, ''), '') AS lastname,
						COALESCE(NULLIF(c.email, ''), '') AS email,
						COALESCE(NULLIF(a_inv.company, ''), NULLIF(a_del.company, ''), '') AS company,
						COALESCE(NULLIF(a_inv.dni, ''), a_inv.vat_number, c.siret, '') AS cif_nif,
						COALESCE(NULLIF(a_inv.phone, ''), a_inv.phone_mobile, a_del.phone, a_del.phone_mobile, '') AS phone,
						CONCAT_WS(', ', NULLIF(a_del.address1, ''), NULLIF(a_del.address2, ''), NULLIF(a_del.postcode, ''), NULLIF(a_del.city, ''), NULLIF(s_del.name, ''), NULLIF(cl_del.name, '')) AS shipping_address,
						CONCAT_WS(', ', NULLIF(a_inv.address1, ''), NULLIF(a_inv.address2, ''), NULLIF(a_inv.postcode, ''), NULLIF(a_inv.city, ''), NULLIF(s_inv.name, ''), NULLIF(cl_inv.name, '')) AS invoice_address,
						o.invoice_number,
						o.invoice_date,
						o.total_products AS products_tax_excl,
						o.total_products_wt AS products_tax_incl,
						COALESCE(o.total_discounts_tax_excl, 0) AS discounts_tax_excl,
						COALESCE(o.total_discounts_tax_incl, o.total_discounts) AS discounts_tax_incl,
						COALESCE(o.total_shipping_tax_excl, 0) AS shipping_tax_excl,
						o.total_shipping_tax_incl AS shipping_tax_incl,
						o.total_paid_tax_excl,
						(o.total_paid_tax_incl - o.total_paid_tax_excl) AS total_tax,
						o.total_paid_tax_incl,
						COALESCE(NULLIF(curr.iso_code, ''), 'EUR') AS currency_iso
					FROM {$this->prefix}orders o
					LEFT JOIN {$this->prefix}customer c ON (o.id_customer = c.id_customer)
					LEFT JOIN {$this->prefix}address a_inv ON (o.id_address_invoice = a_inv.id_address)
					LEFT JOIN {$this->prefix}country_lang cl_inv ON (a_inv.id_country = cl_inv.id_country AND cl_inv.id_lang = :id_lang_country_inv)
					LEFT JOIN {$this->prefix}state s_inv ON (a_inv.id_state = s_inv.id_state)
					LEFT JOIN {$this->prefix}address a_del ON (o.id_address_delivery = a_del.id_address)
					LEFT JOIN {$this->prefix}country_lang cl_del ON (a_del.id_country = cl_del.id_country AND cl_del.id_lang = :id_lang_country_del)
					LEFT JOIN {$this->prefix}state s_del ON (a_del.id_state = s_del.id_state)
					LEFT JOIN {$this->prefix}order_state_lang osl ON (o.current_state = osl.id_order_state AND osl.id_lang = :id_lang_state)
					LEFT JOIN {$this->prefix}currency curr ON (o.id_currency = curr.id_currency)
					WHERE o.date_add >= :date_from AND o.date_add <= :date_to
					ORDER BY o.date_add ASC, o.id_order ASC";

			$stmt = $db->prepare( $sql );
			$stmt->execute( array(
				':id_lang_country_inv' => (int) $id_lang,
				':id_lang_country_del' => (int) $id_lang,
				':id_lang_state'       => (int) $id_lang,
				':date_from'           => $date_from,
				':date_to'             => $date_to,
			) );

			while ( $row = $stmt->fetch() ) {
				if ( ! empty( $row['invoice_number'] ) && (int) $row['invoice_number'] > 0 ) {
					$row['formatted_invoice_number'] = $prefix . str_pad( (string) $row['invoice_number'], 6, '0', STR_PAD_LEFT );
				} else {
					$row['formatted_invoice_number'] = '';
				}
				$orders[] = $row;
			}
		} catch ( Exception $e ) {
			error_log( 'PrestaWoo get_orders_for_export error: ' . $e->getMessage() );
		}

		return $orders;
	}
}
