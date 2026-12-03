<?php
/**
 * Clase PrestaWoo_Updater.
 * Gestiona las actualizaciones automáticas seguras y directas desde el repositorio de GitHub
 * (mismo sistema que WP Agency Toolkit).
 *
 * @package    PrestaWoo_Migration
 * @subpackage PrestaWoo_Migration/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PrestaWoo_Updater {

	/**
	 * Instancia única de la clase.
	 *
	 * @var PrestaWoo_Updater|null
	 */
	private static $instance = null;

	/**
	 * Basename del plugin (carpeta/archivo principal).
	 *
	 * @var string
	 */
	private $plugin_slug = 'prestawoo/prestashowoo-migration.php';

	/**
	 * Nombre de la carpeta del plugin instalado actualmente.
	 *
	 * @var string
	 */
	private $plugin_dir = 'prestawoo';

	/**
	 * Propietario del repositorio en GitHub.
	 *
	 * @var string
	 */
	private $username = '19webs';

	/**
	 * Nombre del repositorio en GitHub.
	 *
	 * @var string
	 */
	private $repository = 'prestawoo';

	/**
	 * Clave del transient para cachear la respuesta de GitHub.
	 *
	 * @var string
	 */
	private $transient_key = 'prestawoo_github_update_check';

	/**
	 * Datos de la última versión obtenidos de GitHub en memoria durante la petición.
	 *
	 * @var array|false|null
	 */
	private $github_response = null;

	/**
	 * Último mensaje de error en la comprobación remota (si existe).
	 *
	 * @var string
	 */
	private $last_error = '';

	/**
	 * Obtiene la instancia única.
	 *
	 * @return PrestaWoo_Updater
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor. Registra los hooks del actualizador nativo de WordPress.
	 */
	private function __construct() {
		if ( defined( 'PRESTAWOO_MIGRATION_BASENAME' ) ) {
			$this->plugin_slug = PRESTAWOO_MIGRATION_BASENAME;
			$dir_name          = dirname( PRESTAWOO_MIGRATION_BASENAME );
			if ( ! empty( $dir_name ) && '.' !== $dir_name ) {
				$this->plugin_dir = $dir_name;
			}
		}

		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_update' ) );
		add_filter( 'plugins_api', array( $this, 'plugin_popup_info' ), 20, 3 );
		add_filter( 'upgrader_package_options', array( $this, 'refresh_package_before_upgrade' ) );
		add_filter( 'upgrader_source_selection', array( $this, 'rename_github_source' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( $this, 'on_upgrade_complete' ), 10, 2 );
	}

	/**
	 * Devuelve el basename del plugin.
	 *
	 * @return string
	 */
	public function get_plugin_slug() {
		return $this->plugin_slug;
	}

	/**
	 * Devuelve la URL del repositorio en GitHub.
	 *
	 * @return string
	 */
	public function get_github_url() {
		return "https://github.com/{$this->username}/{$this->repository}";
	}

	/**
	 * Devuelve el último error ocurrido durante la consulta a GitHub.
	 *
	 * @return string
	 */
	public function get_last_error() {
		return $this->last_error;
	}

	/**
	 * Consulta y determina la versión semántica más alta en GitHub.
	 *
	 * @param bool $force_refresh Si es true, ignora cualquier caché y consulta GitHub en tiempo real.
	 * @return array|false Datos de la versión más reciente o false en caso de fallo.
	 */
	public function get_latest_github_release( $force_refresh = false ) {
		if ( ! $force_refresh && null !== $this->github_response ) {
			return $this->github_response;
		}

		if ( ! $force_refresh ) {
			$cached = get_transient( $this->transient_key );
			if ( false !== $cached && is_array( $cached ) && ! empty( $cached['tag_name'] ) ) {
				$this->github_response = $cached;
				return $cached;
			}
		}

		$this->last_error = '';

		$current_ver = defined( 'PRESTAWOO_MIGRATION_VERSION' ) ? PRESTAWOO_MIGRATION_VERSION : '1.0.0';

		$args = array(
			'user-agent' => 'PrestaWoo-Updater/' . $current_ver . ' (WordPress/' . get_bloginfo( 'version' ) . ')',
			'timeout'    => 12,
			'headers'    => array(
				'Accept' => 'application/vnd.github.v3+json',
			),
		);

		// 1. Obtener todas las etiquetas de Git (hasta 100)
		$tags_url      = "https://api.github.com/repos/{$this->username}/{$this->repository}/tags?per_page=100";
		$tags_response = wp_remote_get( $tags_url, $args );

		if ( is_wp_error( $tags_response ) ) {
			$this->last_error      = $tags_response->get_error_message();
			$this->github_response = false;
			return false;
		}

		$status_code = wp_remote_retrieve_response_code( $tags_response );
		$tags_body   = wp_remote_retrieve_body( $tags_response );
		$tags_data   = json_decode( $tags_body, true );

		if ( 404 === (int) $status_code ) {
			$this->last_error      = sprintf( __( 'Repositorio no encontrado en GitHub (%s/%s).', 'prestashowoo-migration' ), $this->username, $this->repository );
			$this->github_response = false;
			return false;
		}

		if ( ! is_array( $tags_data ) || empty( $tags_data ) || isset( $tags_data['message'] ) ) {
			$this->last_error      = isset( $tags_data['message'] )
				? sanitize_text_field( $tags_data['message'] )
				: __( 'No hay etiquetas de versión publicadas en GitHub todavía.', 'prestashowoo-migration' );
			$this->github_response = false;
			return false;
		}

		// 2. Recorrer las etiquetas y encontrar la versión semántica MÁS ALTA
		$highest_version = '0.0.0';
		$highest_tag     = null;

		foreach ( $tags_data as $tag ) {
			if ( ! is_array( $tag ) || empty( $tag['name'] ) ) {
				continue;
			}
			$clean_ver = ltrim( trim( $tag['name'] ), 'vV' );
			if ( version_compare( $highest_version, $clean_ver, '<' ) ) {
				$highest_version = $clean_ver;
				$highest_tag     = $tag;
			}
		}

		if ( ! $highest_tag || ! isset( $highest_tag['name'] ) ) {
			$this->last_error      = __( 'No se encontró una etiqueta semántica válida en GitHub.', 'prestashowoo-migration' );
			$this->github_response = false;
			return false;
		}

		$tag_name     = $highest_tag['name'];
		$download_url = isset( $highest_tag['zipball_url'] ) ? $highest_tag['zipball_url'] : '';
		$html_url     = "https://github.com/{$this->username}/{$this->repository}/releases/tag/{$tag_name}";
		$body_notes   = sprintf( __( 'Mejoras, correcciones y nuevas funcionalidades en la versión %s.', 'prestashowoo-migration' ), $highest_version );

		// 3. Comprobar si existe una Release formal asociada con assets empaquetados (.zip)
		$releases_url      = "https://api.github.com/repos/{$this->username}/{$this->repository}/releases?per_page=10";
		$releases_response = wp_remote_get( $releases_url, $args );

		if ( ! is_wp_error( $releases_response ) ) {
			$releases_body = wp_remote_retrieve_body( $releases_response );
			$releases_data = json_decode( $releases_body, true );

			if ( is_array( $releases_data ) && ! empty( $releases_data ) && ! isset( $releases_data['message'] ) ) {
				foreach ( $releases_data as $rel ) {
					if ( isset( $rel['tag_name'] ) && $rel['tag_name'] === $tag_name ) {
						if ( ! empty( $rel['body'] ) ) {
							$body_notes = $rel['body'];
						}
						if ( ! empty( $rel['html_url'] ) ) {
							$html_url = $rel['html_url'];
						}
						if ( ! empty( $rel['assets'] ) && is_array( $rel['assets'] ) ) {
							foreach ( $rel['assets'] as $asset ) {
								if ( isset( $asset['name'] ) && false !== strpos( $asset['name'], '.zip' ) && ! empty( $asset['browser_download_url'] ) ) {
									$download_url = $asset['browser_download_url'];
									break;
								}
							}
						}
						break;
					}
				}
			}
		}

		$release = array(
			'tag_name'     => $tag_name,
			'version'      => $highest_version,
			'zipball_url'  => isset( $highest_tag['zipball_url'] ) ? $highest_tag['zipball_url'] : '',
			'download_url' => $download_url,
			'html_url'     => $html_url,
			'body'         => $body_notes,
		);

		$this->github_response = $release;
		set_transient( $this->transient_key, $release, 2 * HOUR_IN_SECONDS );

		return $release;
	}

	/**
	 * Compara versiones y notifica a WordPress si hay una nueva versión disponible.
	 *
	 * @param object $transient
	 * @return object
	 */
	public function check_for_update( $transient ) {
		if ( isset( $_GET['force-check'] ) || ( isset( $_GET['action'] ) && 'upgrade-plugin' === $_GET['action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			delete_transient( $this->transient_key );
			$this->github_response = null;
		}

		if ( empty( $transient ) || ! is_object( $transient ) ) {
			$transient = new stdClass();
		}

		$release = $this->get_latest_github_release();
		if ( ! $release || empty( $release['version'] ) ) {
			return $transient;
		}

		$new_version = $release['version'];
		$current_ver = defined( 'PRESTAWOO_MIGRATION_VERSION' ) ? PRESTAWOO_MIGRATION_VERSION : '1.0.0';

		if ( version_compare( $current_ver, $new_version, '<' ) ) {
			$package = array(
				'slug'        => $this->plugin_dir,
				'plugin'      => $this->plugin_slug,
				'new_version' => $new_version,
				'url'         => $release['html_url'],
				'package'     => ! empty( $release['download_url'] ) ? $release['download_url'] : $release['zipball_url'],
			);

			if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
				$transient->response = array();
			}

			$transient->response[ $this->plugin_slug ] = (object) $package;
		} else {
			if ( isset( $transient->response[ $this->plugin_slug ] ) ) {
				unset( $transient->response[ $this->plugin_slug ] );
			}
		}

		return $transient;
	}

	/**
	 * Hook que se dispara justo antes de descargar el paquete de actualización.
	 * Fuerza una comprobación en tiempo real para descargar siempre la versión más reciente.
	 *
	 * @param array $options Opciones del actualizador de WordPress.
	 * @return array
	 */
	public function refresh_package_before_upgrade( $options ) {
		if ( ! isset( $options['hook_extra']['plugin'] ) || $options['hook_extra']['plugin'] !== $this->plugin_slug ) {
			return $options;
		}

		$release = $this->get_latest_github_release( true );
		if ( $release && ! empty( $release['version'] ) ) {
			$download_url = ! empty( $release['download_url'] ) ? $release['download_url'] : $release['zipball_url'];
			if ( ! empty( $download_url ) ) {
				$options['package'] = $download_url;
			}
			$options['hook_extra']['new_version'] = $release['version'];
		}

		return $options;
	}

	/**
	 * Muestra la información detallada del plugin en la ventana emergente de detalles de WordPress.
	 *
	 * @param false|object|array $result
	 * @param string             $action
	 * @param object             $args
	 * @return false|object|array
	 */
	public function plugin_popup_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}

		if ( ! isset( $args->slug ) || ( $args->slug !== $this->plugin_dir && $args->slug !== $this->plugin_slug ) ) {
			return $result;
		}

		$release = $this->get_latest_github_release();
		if ( ! $release ) {
			return $result;
		}

		$new_version = $release['version'];
		$changelog   = ! empty( $release['body'] ) ? nl2br( esc_html( $release['body'] ) ) : __( 'Actualizaciones y mejoras de rendimiento.', 'prestashowoo-migration' );

		$res                = new stdClass();
		$res->name          = 'PrestaWoo Migration PRO';
		$res->slug          = $this->plugin_dir;
		$res->version       = $new_version;
		$res->author        = '<a href="https://19webs.es" target="_blank">19webs</a>';
		$res->homepage      = $this->get_github_url();
		$res->download_link = ! empty( $release['download_url'] ) ? $release['download_url'] : $release['zipball_url'];
		$res->sections      = array(
			'description' => __( 'Migrador modular profesional para importar catálogos, clientes, pedidos e historial desde PrestaShop a WooCommerce con exportación CSV para CRM.', 'prestashowoo-migration' ),
			'changelog'   => $changelog,
		);

		return $res;
	}

	/**
	 * Renombra de forma segura la carpeta descomprimida de GitHub al directorio activo del plugin.
	 * Evita borrar la carpeta de origen si ya tiene el nombre correcto.
	 *
	 * @param string      $source        Ruta temporal de la carpeta descomprimida.
	 * @param string      $remote_source Ruta remota de origen.
	 * @param WP_Upgrader $upgrader      Instancia del actualizador.
	 * @param array       $hook_extra    Datos adicionales del hook.
	 * @return string Ruta lista para ser instalada.
	 */
	public function rename_github_source( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		global $wp_filesystem;

		if ( empty( $wp_filesystem ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}

		$source_clean  = untrailingslashit( $source );
		$has_main_file = file_exists( $source_clean . '/prestashowoo-migration.php' );

		if ( ! $has_main_file ) {
			$files = glob( $source_clean . '/*/prestashowoo-migration.php' );
			if ( ! empty( $files ) ) {
				$source_clean  = dirname( $files[0] );
				$has_main_file = true;
			}
		}

		if ( ! $has_main_file ) {
			return $source;
		}

		$parent_dir          = dirname( $source_clean );
		$correct_destination = trailingslashit( $parent_dir ) . $this->plugin_dir;

		if ( untrailingslashit( $correct_destination ) === $source_clean ) {
			return trailingslashit( $correct_destination );
		}

		if ( $wp_filesystem && $wp_filesystem->exists( $correct_destination ) ) {
			$wp_filesystem->delete( $correct_destination, true );
		}

		if ( $wp_filesystem && $wp_filesystem->move( $source_clean, $correct_destination, true ) ) {
			return trailingslashit( $correct_destination );
		}

		return $source;
	}

	/**
	 * Limpia las cachés transitorias tras completarse la actualización.
	 *
	 * @param WP_Upgrader $upgrader
	 * @param array       $options
	 */
	public function on_upgrade_complete( $upgrader, $options ) {
		if ( isset( $options['action'], $options['type'] ) && 'update' === $options['action'] && 'plugin' === $options['type'] ) {
			if ( isset( $options['plugins'] ) && is_array( $options['plugins'] ) && in_array( $this->plugin_slug, $options['plugins'], true ) ) {
				delete_transient( $this->transient_key );
				delete_site_transient( 'update_plugins' );
				$this->github_response = null;
			}
		}
	}
}
