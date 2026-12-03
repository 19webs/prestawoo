<?php
/**
 * Provide an admin area view for the plugin.
 *
 * @package    PrestaWoo_Migration
 * @subpackage PrestaWoo_Migration/admin/partials
 */

// Secure file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Retrieve saved options.
$settings = wp_parse_args(
	get_option( 'prestashowoo_migration_settings', array() ),
	array(
		'db_host'          => '127.0.0.1',
		'db_user'          => '',
		'db_pass'          => '',
		'db_name'          => '',
		'db_port'          => '3306',
		'db_prefix'        => 'ps_',
		'id_lang'          => '1',
		'shop_url'         => '',
		'batch_size'       => '10',
		'enable_redirects' => '0',
		'sync_brands'      => '1',
		'sync_categories'  => '1',
		'sync_products'    => '1',
		'sync_customers'   => '0',
		'sync_orders'      => '0',
		'sync_active_only' => '1',
		'import_images'    => '1',
	)
);
$new_version     = '';
$release         = false;
$update_err      = '';
$plugin_slug     = defined( 'PRESTAWOO_MIGRATION_BASENAME' ) ? PRESTAWOO_MIGRATION_BASENAME : 'prestawoo/prestashowoo-migration.php';
$current_version = defined( 'PRESTAWOO_MIGRATION_VERSION' ) ? PRESTAWOO_MIGRATION_VERSION : '1.0.2';

if ( class_exists( 'PrestaWoo_Updater' ) ) {
	$updater     = PrestaWoo_Updater::get_instance();
	$plugin_slug = $updater->get_plugin_slug();
	$release     = $updater->get_latest_github_release();
	if ( $release && isset( $release['version'] ) ) {
		$new_version = $release['version'];
	} else {
		$update_err = $updater->get_last_error();
	}
}

$has_update      = ! empty( $new_version ) && version_compare( $current_version, $new_version, '<' );
$force_check_url = add_query_arg(
	array(
		'page'                          => 'prestashowoo-migration',
		'prestashowoo_force_update_check' => '1',
	),
	admin_url( 'admin.php' )
);
$upgrade_url = wp_nonce_url(
	self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $plugin_slug ) ),
	'upgrade-plugin_' . $plugin_slug
);
?>

<div class="wrap prestashowoo-wrap">
	<header class="prestashowoo-header">
		<div class="logo-area">
			<span class="dashicons dashicons-update icon-glow"></span>
			<div>
				<h1 style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
					<?php esc_html_e( 'PrestaWoo Migration PRO', 'prestashowoo-migration' ); ?>
					<span class="prestashowoo-version-badge">v<?php echo esc_html( $current_version ); ?></span>
				</h1>
				<p class="description"><?php esc_html_e( 'Enterprise-grade PrestaShop-to-WooCommerce catalog sync bridge.', 'prestashowoo-migration' ); ?></p>
			</div>
		</div>
		<div class="prestashowoo-header-actions">
			<div class="badge-status-system">
				<span class="indicator offline" id="connection-indicator"></span>
				<span id="connection-indicator-text"><?php esc_html_e( 'PrestaShop Connection: Disconnected', 'prestashowoo-migration' ); ?></span>
			</div>

			<!-- Bloque de Actualización de GitHub -->
			<div id="prestashowoo_updater_header_container">
				<div id="prestashowoo_updater_widget_status">
					<?php if ( $has_update ) : ?>
						<span class="updater-status-update-title"><?php esc_html_e( '¡Nueva versión disponible!', 'prestashowoo-migration' ); ?></span>
						<?php printf( esc_html__( 'Última versión: %s', 'prestashowoo-migration' ), '<strong>v' . esc_html( $new_version ) . '</strong>' ); ?>
					<?php elseif ( $release ) : ?>
						<span class="updater-status-ok">
							<span class="updater-dot-ok"></span>
							<?php esc_html_e( 'Plugin actualizado', 'prestashowoo-migration' ); ?>
						</span>
					<?php else : ?>
						<span class="updater-status-neutral">
							<?php printf( esc_html__( 'Versión actual: v%s', 'prestashowoo-migration' ), esc_html( $current_version ) ); ?>
						</span>
					<?php endif; ?>
				</div>
				<div id="prestashowoo_updater_widget_action">
					<?php if ( $has_update ) : ?>
						<a href="<?php echo esc_url( $upgrade_url ); ?>" class="button button-primary updater-btn-upgrade">
							<?php esc_html_e( 'Actualizar ahora', 'prestashowoo-migration' ); ?>
						</a>
					<?php else : ?>
						<a href="<?php echo esc_url( $force_check_url ); ?>" id="prestashowoo_force_update_check_btn" class="button button-secondary updater-btn-check">
							<?php esc_html_e( 'Comprobar versión', 'prestashowoo-migration' ); ?>
						</a>
					<?php endif; ?>
				</div>
			</div>
		</div>
	</header>

	<?php if ( isset( $_GET['prestashowoo_update_checked'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
		<?php if ( $has_update ) : ?>
			<div class="notice notice-warning is-dismissible">
				<p><strong><?php printf( esc_html__( 'Nueva versión disponible en GitHub: v%s. Pulsa "Actualizar ahora" para instalarla.', 'prestashowoo-migration' ), esc_html( $new_version ) ); ?></strong></p>
			</div>
		<?php elseif ( $release ) : ?>
			<div class="notice notice-success is-dismissible">
				<p><strong><?php printf( esc_html__( 'PrestaWoo Migration PRO está actualizado a la última versión (v%s).', 'prestashowoo-migration' ), esc_html( $current_version ) ); ?></strong></p>
			</div>
		<?php else : ?>
			<div class="notice notice-warning is-dismissible">
				<p><strong><?php echo esc_html( ! empty( $update_err ) ? $update_err : __( 'No se pudo consultar GitHub en este momento.', 'prestashowoo-migration' ) ); ?></strong></p>
			</div>
		<?php endif; ?>
	<?php endif; ?>

	<?php if ( isset( $_GET['settings-updated'] ) && $_GET['settings-updated'] ) : ?>
		<div class="notice notice-success is-dismissible">
			<p><strong><?php esc_html_e( 'Configuration settings saved successfully.', 'prestashowoo-migration' ); ?></strong></p>
		</div>
	<?php endif; ?>

	<!-- Tabs Navigation -->
	<nav class="prestashowoo-tabs-nav">
		<a href="#" class="tab-link active" data-tab="tab-config">
			<span class="dashicons dashicons-admin-settings"></span> <?php esc_html_e( '1. Configuración', 'prestashowoo-migration' ); ?>
		</a>
		<a href="#" class="tab-link" data-tab="tab-migration">
			<span class="dashicons dashicons-random"></span> <?php esc_html_e( '2. Migración', 'prestashowoo-migration' ); ?>
		</a>
		<a href="#" class="tab-link" data-tab="tab-maintenance">
			<span class="dashicons dashicons-trash"></span> <?php esc_html_e( '3. Mantenimiento y Limpieza', 'prestashowoo-migration' ); ?>
		</a>
		<a href="#" class="tab-link" data-tab="tab-global-config">
			<span class="dashicons dashicons-admin-generic"></span> <?php esc_html_e( '4. Configuración Global', 'prestashowoo-migration' ); ?>
		</a>
		<a href="#" class="tab-link" data-tab="tab-invoices">
			<span class="dashicons dashicons-media-spreadsheet"></span> <?php esc_html_e( '5. Exportar Datos CSV', 'prestashowoo-migration' ); ?>
		</a>
		<a href="#" class="tab-link" data-tab="tab-redirects">
			<span class="dashicons dashicons-admin-links"></span> <?php esc_html_e( '6. Redirecciones 301', 'prestashowoo-migration' ); ?>
		</a>
	</nav>

	<form method="post" action="options.php" id="prestashowoo-settings-form">
		<?php settings_fields( 'prestashowoo_migration_options_group' ); ?>

		<!-- TAB 1: CONFIGURATION -->
		<div id="tab-config" class="tab-content active">
			<div class="prestashowoo-grid-half">
				<div class="prestashowoo-card">
					<h2><span class="dashicons dashicons-admin-network"></span> <?php esc_html_e( 'Credenciales de Base de Datos', 'prestashowoo-migration' ); ?></h2>
					<hr/>
					<div class="form-group">
						<label for="db_host"><?php esc_html_e( 'Database Host', 'prestashowoo-migration' ); ?></label>
						<input type="text" id="db_host" name="prestashowoo_migration_settings[db_host]" value="<?php echo esc_attr( $settings['db_host'] ); ?>" required placeholder="e.g. localhost or remote IP" />
					</div>

					<div class="form-group-row">
						<div class="form-group">
							<label for="db_port"><?php esc_html_e( 'Port', 'prestashowoo-migration' ); ?></label>
							<input type="number" id="db_port" name="prestashowoo_migration_settings[db_port]" value="<?php echo esc_attr( $settings['db_port'] ); ?>" required placeholder="3306" />
						</div>
						<div class="form-group">
							<label for="db_prefix"><?php esc_html_e( 'Table Prefix', 'prestashowoo-migration' ); ?></label>
							<input type="text" id="db_prefix" name="prestashowoo_migration_settings[db_prefix]" value="<?php echo esc_attr( $settings['db_prefix'] ); ?>" required placeholder="ps_" />
						</div>
					</div>

					<div class="form-group">
						<label for="db_name"><?php esc_html_e( 'Database Name', 'prestashowoo-migration' ); ?></label>
						<input type="text" id="db_name" name="prestashowoo_migration_settings[db_name]" value="<?php echo esc_attr( $settings['db_name'] ); ?>" required />
					</div>

					<div class="form-group">
						<label for="db_user"><?php esc_html_e( 'Database Username', 'prestashowoo-migration' ); ?></label>
						<input type="text" id="db_user" name="prestashowoo_migration_settings[db_user]" value="<?php echo esc_attr( $settings['db_user'] ); ?>" required />
					</div>

					<div class="form-group">
						<label for="db_pass"><?php esc_html_e( 'Database Password', 'prestashowoo-migration' ); ?></label>
						<input type="password" id="db_pass" name="prestashowoo_migration_settings[db_pass]" value="<?php echo esc_attr( $settings['db_pass'] ); ?>" />
					</div>
				</div>

				<div class="prestashowoo-card">
					<h2><span class="dashicons dashicons-translation"></span> <?php esc_html_e( 'Idioma e Imágenes', 'prestashowoo-migration' ); ?></h2>
					<hr/>

					<div class="form-group">
						<label for="id_lang_select"><?php esc_html_e( 'PrestaShop Language', 'prestashowoo-migration' ); ?></label>
						<select id="id_lang_select" class="lang-selector-dropdown">
							<option value="<?php echo esc_attr( $settings['id_lang'] ); ?>"><?php printf( esc_html__( 'Language ID %s (Saved)', 'prestashowoo-migration' ), esc_attr( $settings['id_lang'] ) ); ?></option>
						</select>
						<input type="hidden" id="id_lang" name="prestashowoo_migration_settings[id_lang]" value="<?php echo esc_attr( $settings['id_lang'] ); ?>" />
						<p class="field-desc"><?php esc_html_e( 'Available languages are queried dynamically after a successful connection test.', 'prestashowoo-migration' ); ?></p>
					</div>

					<div class="form-group">
						<label for="shop_url"><?php esc_html_e( 'Source Shop Base URL', 'prestashowoo-migration' ); ?></label>
						<input type="url" id="shop_url" name="prestashowoo_migration_settings[shop_url]" value="<?php echo esc_url( $settings['shop_url'] ); ?>" required placeholder="https://example.com" />
						<p class="field-desc"><?php esc_html_e( 'Absolute URL of the PrestaShop shop (required for downloading image media).', 'prestashowoo-migration' ); ?></p>
					</div>

					<div class="form-group">
						<label for="batch_size"><?php esc_html_e( 'Default Batch Size', 'prestashowoo-migration' ); ?></label>
						<input type="number" id="batch_size" name="prestashowoo_migration_settings[batch_size]" value="<?php echo esc_attr( $settings['batch_size'] ); ?>" min="1" max="100" required />
						<p class="field-desc"><?php esc_html_e( 'Adjust products per execution. Set lower if your server experiences timeouts.', 'prestashowoo-migration' ); ?></p>
					</div>

					<div class="form-buttons" style="margin-top: 40px; display: flex; gap: 10px; flex-wrap: wrap;">
						<button type="submit" class="button button-primary action-btn"><?php esc_html_e( 'Guardar Configuración', 'prestashowoo-migration' ); ?></button>
						<button type="button" id="prestashowoo-test-conn-btn" class="button button-secondary action-btn"><?php esc_html_e( 'Probar Conexión', 'prestashowoo-migration' ); ?></button>
						<button type="button" id="prestashowoo-diagnostic-brands-btn" class="button button-secondary action-btn" style="background: #0f172a !important; color: white !important; border: none !important; box-shadow: 0 4px 6px -1px rgb(0 0 0 / 0.1);"><span class="dashicons dashicons-search" style="vertical-align: middle; margin-top: -3px; font-size: 16px; margin-right: 4px;"></span><?php esc_html_e( 'Diagnosticar Imágenes de Marcas', 'prestashowoo-migration' ); ?></button>
					</div>
				</div>
			</div>
		</div>

		<!-- TAB 2: MIGRATION -->
		<div id="tab-migration" class="tab-content">
			<div class="prestashowoo-grid">
				<!-- Migration Selectors & Options -->
				<div class="prestashowoo-card">
					<h2><span class="dashicons dashicons-filter"></span> <?php esc_html_e( 'Parámetros de Importación', 'prestashowoo-migration' ); ?></h2>
					<hr/>

					<div class="form-group">
						<label><?php esc_html_e( '¿Qué deseas importar?', 'prestashowoo-migration' ); ?></label>
						<div class="checkbox-group-panel">
							<label class="checkbox-item">
								<input type="hidden" name="prestashowoo_migration_settings[sync_brands]" value="0" />
								<input type="checkbox" id="sync_brands" name="prestashowoo_migration_settings[sync_brands]" value="1" <?php checked( $settings['sync_brands'], '1' ); ?> />
								<span><?php esc_html_e( 'Marcas (Fabricantes)', 'prestashowoo-migration' ); ?></span>
							</label>
							<label class="checkbox-item">
								<input type="hidden" name="prestashowoo_migration_settings[sync_categories]" value="0" />
								<input type="checkbox" id="sync_categories" name="prestashowoo_migration_settings[sync_categories]" value="1" <?php checked( $settings['sync_categories'], '1' ); ?> />
								<span><?php esc_html_e( 'Categorías', 'prestashowoo-migration' ); ?></span>
							</label>
							<label class="checkbox-item">
								<input type="hidden" name="prestashowoo_migration_settings[sync_products]" value="0" />
								<input type="checkbox" id="sync_products" name="prestashowoo_migration_settings[sync_products]" value="1" <?php checked( $settings['sync_products'], '1' ); ?> />
								<span><?php esc_html_e( 'Productos y Combinaciones', 'prestashowoo-migration' ); ?></span>
							</label>
							<label class="checkbox-item">
								<input type="hidden" name="prestashowoo_migration_settings[sync_customers]" value="0" />
								<input type="checkbox" id="sync_customers" name="prestashowoo_migration_settings[sync_customers]" value="1" <?php checked( $settings['sync_customers'], '1' ); ?> />
								<span><?php esc_html_e( 'Clientes', 'prestashowoo-migration' ); ?></span>
							</label>
							<label class="checkbox-item">
								<input type="hidden" name="prestashowoo_migration_settings[sync_orders]" value="0" />
								<input type="checkbox" id="sync_orders" name="prestashowoo_migration_settings[sync_orders]" value="1" <?php checked( $settings['sync_orders'], '1' ); ?> />
								<span><?php esc_html_e( 'Pedidos', 'prestashowoo-migration' ); ?></span>
							</label>
						</div>
					</div>

					<div class="form-group">
						<label><?php esc_html_e( 'Filtrar por Rango de Fecha de Registro (PrestaShop)', 'prestashowoo-migration' ); ?></label>
						<div class="form-group-row">
							<div class="date-filter-box">
								<span class="field-desc"><?php esc_html_e( 'Desde (Inicio):', 'prestashowoo-migration' ); ?></span>
								<input type="date" id="date_from_filter" class="date-filter-picker" />
							</div>
							<div class="date-filter-box">
								<span class="field-desc"><?php esc_html_e( 'Hasta (Fin):', 'prestashowoo-migration' ); ?></span>
								<input type="date" id="date_to_filter" class="date-filter-picker" />
							</div>
						</div>
						<p class="field-desc"><?php esc_html_e( 'Afecta a Productos, Clientes y Pedidos. Deja en blanco para importar todo el historial.', 'prestashowoo-migration' ); ?></p>
					</div>

					<div class="form-group" style="margin-top: 20px;">
						<label class="checkbox-item">
							<input type="hidden" name="prestashowoo_migration_settings[sync_active_only]" value="0" />
							<input type="checkbox" id="sync_active_only" name="prestashowoo_migration_settings[sync_active_only]" value="1" <?php checked( $settings['sync_active_only'], '1' ); ?> />
							<strong><?php esc_html_e( 'Importar solo productos activos (PrestaShop)', 'prestashowoo-migration' ); ?></strong>
						</label>
						<p class="field-desc"><?php esc_html_e( 'Si se marca, se omitirán los productos que estén desactivados en la tienda de origen. Recomendado para evitar importar borradores o catálogos obsoletos.', 'prestashowoo-migration' ); ?></p>
					</div>

					<div class="form-group" style="margin-top: 25px;">
						<label class="checkbox-item">
							<input type="hidden" name="prestashowoo_migration_settings[import_images]" value="0" />
							<input type="checkbox" id="import_images" name="prestashowoo_migration_settings[import_images]" value="1" <?php checked( $settings['import_images'], '1' ); ?> />
							<strong><?php esc_html_e( 'Importar imágenes físicas a la biblioteca de medios', 'prestashowoo-migration' ); ?></strong>
						</label>
						<p class="field-desc"><?php esc_html_e( 'Si se desmarca, los productos se migrarán instantáneamente sin descargar archivos de foto, útil para pruebas rápidas de datos.', 'prestashowoo-migration' ); ?></p>
					</div>

					<div class="console-actions" style="margin-top: 30px;">
						<button type="button" id="prestashowoo-start-btn" class="button button-primary console-btn start-action" disabled>
							<span class="dashicons dashicons-controls-play"></span> <?php esc_html_e( 'Iniciar Sincronización', 'prestashowoo-migration' ); ?>
						</button>
						<button type="button" id="prestashowoo-pause-btn" class="button button-secondary console-btn pause-action" disabled>
							<span class="dashicons dashicons-controls-pause"></span> <?php esc_html_e( 'Pausar', 'prestashowoo-migration' ); ?>
						</button>
					</div>
				</div>

				<!-- Execution Console -->
				<div class="prestashowoo-card">
					<h2><span class="dashicons dashicons-performance"></span> <?php esc_html_e( 'Consola de Sincronización', 'prestashowoo-migration' ); ?></h2>
					<hr/>

					<!-- Checkpoint Recovery / Resume Banner -->
					<div id="sync-resume-banner" class="sync-resume-card" style="display: none; background: #eff6ff; border: 1px solid #bfdbfe; border-left: 5px solid #2563eb; border-radius: 12px; padding: 18px 20px; margin-bottom: 22px; box-shadow: 0 4px 15px rgba(37,99,235,0.08);">
						<div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px;">
							<div style="display: flex; align-items: flex-start; gap: 14px; max-width: 60%;">
								<span class="dashicons dashicons-backup" style="font-size: 30px; width: 30px; height: 30px; color: #2563eb; margin-top: 2px;"></span>
								<div>
									<strong style="color: #1e40af; font-size: 14px;"><?php esc_html_e( '¡Punto de restauración detectado!', 'prestashowoo-migration' ); ?></strong>
									<p id="sync-resume-details" style="margin: 4px 0 0 0; color: #1e3a8a; font-size: 13px; line-height: 1.4;">
										<?php esc_html_e( 'Se encontró una sincronización previa interrumpida.', 'prestashowoo-migration' ); ?>
									</p>
								</div>
							</div>
							<div style="display: flex; gap: 10px; align-items: center;">
								<button type="button" id="prestashowoo-resume-btn" class="button button-primary" style="background: #2563eb !important; border: none !important; font-weight: 600; padding: 6px 14px; box-shadow: 0 4px 10px rgba(37,99,235,0.25); display: inline-flex; align-items: center; gap: 6px;">
									<span class="dashicons dashicons-controls-play" style="font-size: 16px; width: 16px; height: 16px;"></span> <?php esc_html_e( 'Reanudar desde donde iba', 'prestashowoo-migration' ); ?>
								</button>
								<button type="button" id="prestashowoo-discard-checkpoint-btn" class="button button-secondary" style="color: #64748b; font-size: 12px; padding: 6px 12px; display: inline-flex; align-items: center; gap: 4px;">
									<span class="dashicons dashicons-trash" style="font-size: 15px; width: 15px; height: 15px;"></span> <?php esc_html_e( 'Empezar de nuevo', 'prestashowoo-migration' ); ?>
								</button>
							</div>
						</div>
					</div>

					<!-- Multi-Entity Stats Bar -->
					<div class="stats-overview-grid">
						<div class="stat-small-box">
							<span class="stat-small-title"><?php esc_html_e( 'Marcas', 'prestashowoo-migration' ); ?></span>
							<span class="stat-small-num" id="stat-total-brands">-</span>
						</div>
						<div class="stat-small-box">
							<span class="stat-small-title"><?php esc_html_e( 'Categorías', 'prestashowoo-migration' ); ?></span>
							<span class="stat-small-num" id="stat-total-categories">-</span>
						</div>
						<div class="stat-small-box">
							<span class="stat-small-title"><?php esc_html_e( 'Productos', 'prestashowoo-migration' ); ?></span>
							<span class="stat-small-num" id="stat-total-products">-</span>
						</div>
						<div class="stat-small-box">
							<span class="stat-small-title"><?php esc_html_e( 'Clientes', 'prestashowoo-migration' ); ?></span>
							<span class="stat-small-num" id="stat-total-customers">-</span>
						</div>
						<div class="stat-small-box">
							<span class="stat-small-title"><?php esc_html_e( 'Pedidos', 'prestashowoo-migration' ); ?></span>
							<span class="stat-small-num" id="stat-total-orders">-</span>
						</div>
					</div>

					<div class="stats-state-bar">
						<span><?php esc_html_e( 'Estado:', 'prestashowoo-migration' ); ?> <strong id="stat-status-text" class="status-idle"><?php esc_html_e( 'IDLE', 'prestashowoo-migration' ); ?></strong></span>
						<span><?php esc_html_e( 'Procesados:', 'prestashowoo-migration' ); ?> <strong id="stat-processed">0</strong> / <strong id="stat-target-total">0</strong></span>
					</div>

					<div class="progress-container">
						<div class="progress-bar-label">
							<span><?php esc_html_e( 'Progreso Sincronización', 'prestashowoo-migration' ); ?></span>
							<span id="progress-percentage">0%</span>
						</div>
						<div class="progress-bar-track">
							<div class="progress-bar-fill" id="progress-bar-fill" style="width: 0%;"></div>
						</div>
					</div>

					<div class="terminal-panel">
						<div class="terminal-header">
							<div class="terminal-buttons">
								<span class="dot red"></span>
								<span class="dot yellow"></span>
								<span class="dot green"></span>
							</div>
							<span class="terminal-title"><?php esc_html_e( 'console.log', 'prestashowoo-migration' ); ?></span>
							<button type="button" id="clear-terminal-btn" class="clear-btn"><?php esc_html_e( 'Clear', 'prestashowoo-migration' ); ?></button>
						</div>
						<div class="terminal-body" id="migration-terminal-output">
							<div class="terminal-line system-line"><?php esc_html_e( '[System] Console initialized. Ready to sync database...', 'prestashowoo-migration' ); ?></div>
						</div>
					</div>
				</div>
			</div>
		</div>

		<!-- TAB 3: MAINTENANCE & RESET -->
		<div id="tab-maintenance" class="tab-content">

			<!-- Real-time Maintenance Progress Box -->
			<div id="maintenance-progress-box" class="prestashowoo-card maintenance-progress-card" style="display: none; border-left: 4px solid #4f46e5; background: #ffffff; margin-bottom: 24px;">
				<div class="maintenance-progress-header" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
					<div style="display: flex; align-items: center; gap: 10px;">
						<span id="maintenance-progress-spinner" class="spinner is-active" style="float: none; margin: 0;"></span>
						<strong id="maintenance-progress-title" style="font-size: 15px; color: #1e293b;">
							<?php esc_html_e( 'Procesando eliminación...', 'prestashowoo-migration' ); ?>
						</strong>
					</div>
					<span id="maintenance-progress-badge" class="maintenance-badge-running">
						<?php esc_html_e( 'EN PROGRESO', 'prestashowoo-migration' ); ?>
					</span>
				</div>

				<div class="stats-state-bar" style="margin-bottom: 14px; background: #f8fafc; padding: 10px 14px; border-radius: 8px; border: 1px solid #e2e8f0;">
					<span><?php esc_html_e( 'Estado:', 'prestashowoo-migration' ); ?> <strong id="maintenance-status-msg" style="color: #4f46e5;"><?php esc_html_e( 'Calculando registros a eliminar...', 'prestashowoo-migration' ); ?></strong></span>
					<span><?php esc_html_e( 'Eliminados:', 'prestashowoo-migration' ); ?> <strong id="maintenance-processed-count">0</strong> / <strong id="maintenance-total-count">Calculando...</strong></span>
				</div>

				<div class="progress-container" style="margin-bottom: 0;">
					<div class="progress-bar-label">
						<span id="maintenance-progress-entity-label"><?php esc_html_e( 'Progreso de eliminación', 'prestashowoo-migration' ); ?></span>
						<span id="maintenance-progress-percentage" style="font-weight: 700; color: #4f46e5;">0%</span>
					</div>
					<div class="progress-bar-track" style="height: 12px;">
						<div class="progress-bar-fill" id="maintenance-progress-bar-fill" style="width: 0%; background: linear-gradient(90deg, #ef4444 0%, #f59e0b 50%, #10b981 100%);"></div>
					</div>
				</div>
			</div>

			<!-- Selective Maintenance Card -->
			<div class="prestashowoo-card" style="margin-bottom: 24px;">
				<div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
					<h2><span class="dashicons dashicons-trash" style="color: #0284c7;"></span> <?php esc_html_e( 'Mantenimiento del Catálogo en WooCommerce (Limpieza Selectiva)', 'prestashowoo-migration' ); ?></h2>
					<span style="background: #e0f2fe; color: #0284c7; padding: 4px 10px; border-radius: 6px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;">
						<?php esc_html_e( 'SEGURO · Solo importados de PrestaShop', 'prestashowoo-migration' ); ?>
					</span>
				</div>
				<hr/>
				<div class="alert-maintenance-warning">
					<span class="dashicons dashicons-warning"></span>
					<div>
						<strong><?php esc_html_e( 'Información Importante sobre Seguridad de Datos:', 'prestashowoo-migration' ); ?></strong>
						<p><?php esc_html_e( 'Estas herramientas borran ÚNICAMENTE los elementos que fueron importados desde PrestaShop (identificados internamente por su clave de sincronización remota). Cualquier producto, categoría, marca o cliente nativo que hayas creado a mano en WooCommerce NO se verá afectado y permanecerá intacto.', 'prestashowoo-migration' ); ?></p>
					</div>
				</div>

				<div class="maintenance-actions-grid">
					<div class="maintenance-action-card">
						<h4><?php esc_html_e( 'Limpiar Marcas Migradas', 'prestashowoo-migration' ); ?></h4>
						<p><?php esc_html_e( 'Elimina de WooCommerce las marcas/fabricantes asociadas que contengan el ID origen de PrestaShop.', 'prestashowoo-migration' ); ?></p>
						<button type="button" class="button button-link-delete purge-trigger-btn" data-entity="brands">
							<span class="dashicons dashicons-trash"></span> <?php esc_html_e( 'Borrar Marcas Migradas', 'prestashowoo-migration' ); ?>
						</button>
					</div>

					<div class="maintenance-action-card">
						<h4><?php esc_html_e( 'Limpiar Categorías Migradas', 'prestashowoo-migration' ); ?></h4>
						<p><?php esc_html_e( 'Borra de WooCommerce todas las categorías de productos importadas que contengan metadatos de PrestaShop.', 'prestashowoo-migration' ); ?></p>
						<button type="button" class="button button-link-delete purge-trigger-btn" data-entity="categories">
							<span class="dashicons dashicons-trash"></span> <?php esc_html_e( 'Borrar Categorías Migradas', 'prestashowoo-migration' ); ?>
						</button>
					</div>

					<div class="maintenance-action-card">
						<h4><?php esc_html_e( 'Limpiar Productos Migrados', 'prestashowoo-migration' ); ?></h4>
						<p><?php esc_html_e( 'Borra de WooCommerce todos los productos y variaciones que contengan el ID origen de PrestaShop.', 'prestashowoo-migration' ); ?></p>
						<button type="button" class="button button-link-delete purge-trigger-btn" data-entity="products">
							<span class="dashicons dashicons-trash"></span> <?php esc_html_e( 'Borrar Productos Migrados', 'prestashowoo-migration' ); ?>
						</button>
					</div>

					<div class="maintenance-action-card">
						<h4><?php esc_html_e( 'Limpiar Clientes Migrados', 'prestashowoo-migration' ); ?></h4>
						<p><?php esc_html_e( 'Borra los usuarios creados como clientes con metadatos de PrestaShop (preserva cuentas de administrador).', 'prestashowoo-migration' ); ?></p>
						<button type="button" class="button button-link-delete purge-trigger-btn" data-entity="customers">
							<span class="dashicons dashicons-trash"></span> <?php esc_html_e( 'Borrar Clientes Migrados', 'prestashowoo-migration' ); ?>
						</button>
					</div>

					<div class="maintenance-action-card">
						<h4><?php esc_html_e( 'Limpiar Pedidos Migrados', 'prestashowoo-migration' ); ?></h4>
						<p><?php esc_html_e( 'Elimina de la base de datos de WooCommerce los pedidos de compra migrados desde PrestaShop.', 'prestashowoo-migration' ); ?></p>
						<button type="button" class="button button-link-delete purge-trigger-btn" data-entity="orders">
							<span class="dashicons dashicons-trash"></span> <?php esc_html_e( 'Borrar Pedidos Migrados', 'prestashowoo-migration' ); ?>
						</button>
					</div>
				</div>

				<div class="maintenance-footer-all">
					<button type="button" class="button button-primary action-btn-delete purge-trigger-btn" data-entity="all" style="background:#dc2626 !important; border:none !important; box-shadow:0 4px 12px rgba(220,38,38,0.25) !important;">
						<span class="dashicons dashicons-warning"></span> <?php esc_html_e( 'Borrar Absolutamente Todo lo Migrado', 'prestashowoo-migration' ); ?>
					</button>
				</div>
			</div>

			<!-- Absolute Reset Card -->
			<div class="prestashowoo-card">
				<div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
					<h2><span class="dashicons dashicons-warning" style="color: #dc2626;"></span> <?php esc_html_e( 'Eliminación Completa de la Base de Datos (Reset WooCommerce)', 'prestashowoo-migration' ); ?></h2>
					<span style="background: #fee2e2; color: #dc2626; padding: 4px 10px; border-radius: 6px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;">
						<?php esc_html_e( 'PELIGRO · Vacía WooCommerce al Completo', 'prestashowoo-migration' ); ?>
					</span>
				</div>
				<hr/>
				<div class="alert-maintenance-warning" style="background: #fff5f5; border: 1px solid #feb2b2; color: #9b2c2c;">
					<span class="dashicons dashicons-warning" style="color: #dc2626;"></span>
					<div>
						<strong><?php esc_html_e( '¡PELIGRO DE BORRADO ABSOLUTO!', 'prestashowoo-migration' ); ?></strong>
						<p><?php esc_html_e( 'Estas herramientas borran TODOS los registros del WooCommerce local de forma incondicional, tanto los importados de PrestaShop como los creados de forma nativa a mano. Utiliza esta sección únicamente si deseas vaciar la tienda por completo para empezar una instalación limpia desde cero.', 'prestashowoo-migration' ); ?></p>
					</div>
				</div>

				<div class="maintenance-actions-grid">
					<div class="maintenance-action-card">
						<h4><?php esc_html_e( 'Borrar Absolutamente TODAS las Marcas', 'prestashowoo-migration' ); ?></h4>
						<p><?php esc_html_e( 'Elimina incondicionalmente todas las marcas de productos de WooCommerce.', 'prestashowoo-migration' ); ?></p>
						<button type="button" class="button button-link-delete reset-trigger-btn" data-entity="brands">
							<span class="dashicons dashicons-trash"></span> <?php esc_html_e( 'Vaciar Marcas de la Tienda', 'prestashowoo-migration' ); ?>
						</button>
					</div>

					<div class="maintenance-action-card">
						<h4><?php esc_html_e( 'Borrar Absolutamente TODAS las Categorías', 'prestashowoo-migration' ); ?></h4>
						<p><?php esc_html_e( 'Borra incondicionalmente todas las categorías de productos (excepto la categoría predeterminada).', 'prestashowoo-migration' ); ?></p>
						<button type="button" class="button button-link-delete reset-trigger-btn" data-entity="categories">
							<span class="dashicons dashicons-trash"></span> <?php esc_html_e( 'Vaciar Categorías de la Tienda', 'prestashowoo-migration' ); ?>
						</button>
					</div>

					<div class="maintenance-action-card">
						<h4><?php esc_html_e( 'Borrar Absolutamente TODOS los Productos', 'prestashowoo-migration' ); ?></h4>
						<p><?php esc_html_e( 'Elimina de forma irreversible todos los productos simples y variables registrados en WooCommerce.', 'prestashowoo-migration' ); ?></p>
						<button type="button" class="button button-link-delete reset-trigger-btn" data-entity="products">
							<span class="dashicons dashicons-trash"></span> <?php esc_html_e( 'Vaciar Productos de la Tienda', 'prestashowoo-migration' ); ?>
						</button>
					</div>

					<div class="maintenance-action-card">
						<h4><?php esc_html_e( 'Borrar Absolutamente TODOS los Clientes', 'prestashowoo-migration' ); ?></h4>
						<p><?php esc_html_e( 'Borra todas las cuentas de clientes del WooCommerce local (los administradores están protegidos).', 'prestashowoo-migration' ); ?></p>
						<button type="button" class="button button-link-delete reset-trigger-btn" data-entity="customers">
							<span class="dashicons dashicons-trash"></span> <?php esc_html_e( 'Vaciar Clientes de la Tienda', 'prestashowoo-migration' ); ?>
						</button>
					</div>

					<div class="maintenance-action-card">
						<h4><?php esc_html_e( 'Borrar Absolutamente TODOS los Pedidos', 'prestashowoo-migration' ); ?></h4>
						<p><?php esc_html_e( 'Elimina de forma permanente todos los pedidos de la base de datos de WooCommerce.', 'prestashowoo-migration' ); ?></p>
						<button type="button" class="button button-link-delete reset-trigger-btn" data-entity="orders">
							<span class="dashicons dashicons-trash"></span> <?php esc_html_e( 'Vaciar Historial de Pedidos', 'prestashowoo-migration' ); ?>
						</button>
					</div>
				</div>

				<div class="maintenance-footer-all">
					<button type="button" class="button button-primary action-btn-delete reset-trigger-btn" data-entity="all" style="background:#dc2626 !important; border:none !important; box-shadow:0 4px 12px rgba(220,38,38,0.25) !important;">
						<span class="dashicons dashicons-warning"></span> <?php esc_html_e( 'Borrar Absolutamente Todo (Reset Completo)', 'prestashowoo-migration' ); ?>
					</button>
				</div>
			</div>
		</div>

		<!-- TAB 4: GLOBAL CONFIGURATION -->
		<div id="tab-global-config" class="tab-content">
			<div class="prestashowoo-card" style="max-width: 650px;">
				<h2><span class="dashicons dashicons-admin-generic"></span> <?php esc_html_e( 'Configuración Global de la Tienda', 'prestashowoo-migration' ); ?></h2>
				<hr/>
				<p class="description-large">
					<?php esc_html_e( 'Importa y configura los parámetros globales de la tienda desde PrestaShop de forma selectiva e independiente.', 'prestashowoo-migration' ); ?>
				</p>

				<div class="form-group">
					<label><?php esc_html_e( 'Selecciona los elementos a importar:', 'prestashowoo-migration' ); ?></label>
					<div class="checkbox-group-panel">
						<label class="checkbox-item">
							<input type="checkbox" id="import_store_info" checked />
							<span><strong><?php esc_html_e( 'Datos de la Empresa / Dirección', 'prestashowoo-migration' ); ?></strong> (<?php esc_html_e( 'Nombre, Email, Dirección, Ciudad, CP, País y Moneda por defecto', 'prestashowoo-migration' ); ?>)</span>
						</label>
						<label class="checkbox-item">
							<input type="checkbox" id="import_taxes_rates" checked />
							<span><strong><?php esc_html_e( 'Tasas de Impuestos', 'prestashowoo-migration' ); ?></strong> (<?php esc_html_e( 'Carga de tasas activas de PrestaShop en la base de datos de WooCommerce', 'prestashowoo-migration' ); ?>)</span>
						</label>
						<label class="checkbox-item">
							<input type="checkbox" id="import_cms_pages" checked />
							<span><strong><?php esc_html_e( 'Páginas CMS (Políticas y Estáticas)', 'prestashowoo-migration' ); ?></strong> (<?php esc_html_e( 'Crea las páginas CMS activas directamente en tu WordPress', 'prestashowoo-migration' ); ?>)</span>
						</label>
						<label class="checkbox-item">
							<input type="checkbox" id="import_carriers" checked />
							<span><strong><?php esc_html_e( 'Transportistas (Métodos de Envío)', 'prestashowoo-migration' ); ?></strong> (<?php esc_html_e( 'Registra los transportistas activos en la zona de envío de WooCommerce', 'prestashowoo-migration' ); ?>)</span>
						</label>
					</div>
				</div>

				<div class="form-buttons" style="margin-top: 30px;">
					<button type="button" id="prestashowoo-import-global-btn" class="button button-primary action-btn" style="background: #10b981 !important; border: none !important; box-shadow: 0 4px 12px rgba(16,185,129,0.25) !important;">
						<span class="dashicons dashicons-download" style="vertical-align: middle; margin-top: -3px; margin-right: 4px;"></span><?php esc_html_e( 'Importar Configuración Seleccionada', 'prestashowoo-migration' ); ?>
					</button>
				</div>
			</div>

			<!-- CRM Loyalty & Vouchers Export Card -->
			<div class="prestashowoo-card" style="max-width: 650px; margin-top: 24px;">
				<h2><span class="dashicons dashicons-awards" style="color: #3b82f6;"></span> <?php esc_html_e( 'Puntos de Fidelidad y Bonos (Exportador para CRM)', 'prestashowoo-migration' ); ?></h2>
				<hr/>
				<p class="description-large">
					<?php esc_html_e( 'Genera y descarga directamente el archivo CSV formateado para el migrador de tu CRM con los saldos de puntos y bonos activos de PrestaShop, vinculados con el ID de cliente de WooCommerce.', 'prestashowoo-migration' ); ?>
				</p>

				<div class="alert-maintenance-warning" style="background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; margin-bottom: 20px;">
					<span class="dashicons dashicons-yes-alt" style="color: #16a34a;"></span>
					<div>
						<strong><?php esc_html_e( 'Estructura exacta del archivo CSV generado:', 'prestashowoo-migration' ); ?></strong>
						<p style="font-family: monospace; font-size: 12px; margin-top: 4px;">tipo, woocommerce_id, email, puntos, codigo, valor, compra_minima, caducidad, referencia_externa</p>
					</div>
				</div>

				<div class="form-buttons">
					<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=prestashowoo_export_loyalty_csv' ), 'prestashowoo_export_loyalty_csv_nonce' ) ); ?>" class="button button-primary action-btn" style="background: #3b82f6 !important; border: none !important; box-shadow: 0 4px 12px rgba(59,130,246,0.25) !important; text-decoration: none; display: inline-flex; align-items: center; gap: 6px;">
						<span class="dashicons dashicons-media-spreadsheet" style="font-size: 18px; width: 18px; height: 18px;"></span><?php esc_html_e( 'Descargar CSV de Fidelidad para CRM', 'prestashowoo-migration' ); ?>
					</a>
				</div>
			</div>
		</div>

		<!-- TAB 5: UNIFIED CSV EXPORT CENTER -->
		<div id="tab-invoices" class="tab-content">
			<div class="prestashowoo-card" style="max-width: 850px;">
				<h2><span class="dashicons dashicons-media-spreadsheet" style="color: #0284c7;"></span> <?php esc_html_e( 'Centro de Exportación Directa a CSV', 'prestashowoo-migration' ); ?></h2>
				<hr/>
				<p class="description-large">
					<?php esc_html_e( 'Exporta directamente archivos CSV oficiales y completos desde tu base de datos de PrestaShop para conservar tu histórico contable, precios de coste, márgenes comerciales, stock y pedidos sin límites de WooCommerce.', 'prestashowoo-migration' ); ?>
				</p>

				<!-- Selector de tipo de exportación -->
				<div style="margin: 24px 0 24px 0; background: #f8fafc; padding: 18px 22px; border-radius: 12px; border: 1px solid #cbd5e1; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
					<label for="export_entity_selector" style="font-size: 14px; font-weight: 700; color: #1e293b; display: block; margin-bottom: 8px;">
						<span class="dashicons dashicons-category" style="vertical-align: middle; color: #0284c7;"></span> <?php esc_html_e( '¿Qué deseas exportar a CSV?', 'prestashowoo-migration' ); ?>
					</label>
					<select id="export_entity_selector" style="font-size: 14px; padding: 6px 14px; height: 42px; max-width: 520px; width: 100%; border-radius: 8px; border: 1px solid #94a3b8; font-weight: 600; color: #0f172a; background: #ffffff;">
						<option value="products" selected><?php esc_html_e( '📦 Catálogo de Productos (Precios de Coste, Stock, PVP y Márgenes)', 'prestashowoo-migration' ); ?></option>
						<option value="invoices"><?php esc_html_e( '🧾 Facturas Fiscales Oficiales (Histórico Contable e IVA)', 'prestashowoo-migration' ); ?></option>
						<option value="orders"><?php esc_html_e( '🛍️ Histórico de Pedidos Completo (Clientes, Estados y Totales)', 'prestashowoo-migration' ); ?></option>
					</select>
				</div>

				<!-- ============================================== -->
				<!-- PANEL 1: PRODUCTOS CON PRECIO DE COSTE Y STOCK -->
				<!-- ============================================== -->
				<div id="export-panel-products" class="export-entity-panel">
					<div style="background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; padding: 12px 16px; margin-bottom: 20px;">
						<p style="margin: 0; color: #166534; font-size: 13px; line-height: 1.5;">
							<span class="dashicons dashicons-yes-alt" style="color: #16a34a; vertical-align: middle;"></span>
							<strong><?php esc_html_e( 'Incluye Precios de Coste de PrestaShop:', 'prestashowoo-migration' ); ?></strong>
							<?php esc_html_e( 'Al no gestionar WooCommerce precios de coste de forma nativa, este exportador extrae el "wholesale_price", PVP sin/con IVA, % impuesto, margen unitario (€ y %), stock real y variaciones para tu contabilidad y gestión de compras.', 'prestashowoo-migration' ); ?>
						</p>
					</div>

					<div class="form-group" style="margin-top: 16px;">
						<label style="font-weight: 600;"><?php esc_html_e( 'Opciones de exportación de catálogo:', 'prestashowoo-migration' ); ?></label>
						<div style="display: flex; flex-direction: column; gap: 8px; margin-top: 8px;">
							<label style="display: inline-flex; align-items: center; gap: 8px; font-weight: normal; cursor: pointer;">
								<input type="checkbox" id="product_export_active_only" value="1" />
								<?php esc_html_e( 'Exportar únicamente productos activos (excluir desactivados)', 'prestashowoo-migration' ); ?>
							</label>
							<label style="display: inline-flex; align-items: center; gap: 8px; font-weight: normal; cursor: pointer;">
								<input type="checkbox" id="product_export_include_combinations" value="1" checked />
								<?php esc_html_e( 'Incluir desglose de combinaciones / variaciones (con su coste y stock individual)', 'prestashowoo-migration' ); ?>
							</label>
						</div>
					</div>

					<!-- Resumen Previo en Vivo de Productos -->
					<div id="product-stats-card" style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; padding: 20px; margin: 24px 0;">
						<div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px;">
							<strong style="color: #1e293b; font-size: 14px; display: flex; align-items: center; gap: 6px;">
								<span class="dashicons dashicons-chart-bar" style="color: #10b981;"></span> <?php esc_html_e( 'Resumen del Catálogo en PrestaShop:', 'prestashowoo-migration' ); ?>
							</strong>
							<button type="button" id="btn-count-products" class="button button-secondary" style="font-size: 12px; display: inline-flex; align-items: center; gap: 4px;">
								<span class="dashicons dashicons-update" style="font-size: 14px; width: 14px; height: 14px;"></span> <?php esc_html_e( 'Calcular / Comprobar Catálogo', 'prestashowoo-migration' ); ?>
							</button>
						</div>

						<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 14px;">
							<div style="background: #ffffff; padding: 12px 16px; border-radius: 8px; border: 1px solid #e2e8f0;">
								<span style="font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 600; display: block;"><?php esc_html_e( 'Total Productos', 'prestashowoo-migration' ); ?></span>
								<strong id="prod-stat-total" style="font-size: 20px; color: #0284c7;">—</strong>
							</div>
							<div style="background: #ffffff; padding: 12px 16px; border-radius: 8px; border: 1px solid #e2e8f0;">
								<span style="font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 600; display: block;"><?php esc_html_e( 'Productos Activos', 'prestashowoo-migration' ); ?></span>
								<strong id="prod-stat-active" style="font-size: 20px; color: #10b981;">—</strong>
							</div>
							<div style="background: #ffffff; padding: 12px 16px; border-radius: 8px; border: 1px solid #e2e8f0;">
								<span style="font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 600; display: block;"><?php esc_html_e( 'Combinaciones', 'prestashowoo-migration' ); ?></span>
								<strong id="prod-stat-combs" style="font-size: 20px; color: #6366f1;">—</strong>
							</div>
							<div style="background: #ffffff; padding: 12px 16px; border-radius: 8px; border: 1px solid #e2e8f0;">
								<span style="font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 600; display: block;"><?php esc_html_e( 'Stock Disponible', 'prestashowoo-migration' ); ?></span>
								<strong id="prod-stat-stock" style="font-size: 20px; color: #334155;">—</strong>
							</div>
						</div>
					</div>

					<div class="form-buttons" style="margin-top: 24px;">
						<button type="button" id="btn-download-products-csv" data-base-url="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=prestashowoo_export_products_csv' ), 'prestashowoo_export_products_csv_nonce' ) ); ?>" class="button button-primary action-btn" style="background: #10b981 !important; border: none !important; box-shadow: 0 4px 12px rgba(16,185,129,0.25) !important; display: inline-flex; align-items: center; gap: 8px; font-size: 15px; padding: 12px 24px !important;">
							<span class="dashicons dashicons-download" style="font-size: 18px; width: 18px; height: 18px;"></span><?php esc_html_e( 'Descargar CSV de Productos con Precios de Coste', 'prestashowoo-migration' ); ?>
						</button>
					</div>

					<div style="margin-top: 36px; padding-top: 24px; border-top: 1px solid #f1f5f9;">
						<h3 style="font-size: 14px; color: #334155; margin-bottom: 12px;"><span class="dashicons dashicons-info" style="color: #64748b;"></span> <?php esc_html_e( 'Campos incluidos en el CSV de Productos:', 'prestashowoo-migration' ); ?></h3>
						<div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px 18px; font-size: 12px; color: #475569; line-height: 1.6;">
							<ul style="margin: 0; padding-left: 20px; list-style-type: disc;">
								<li><strong><?php esc_html_e( 'Identificación y Catálogo:', 'prestashowoo-migration' ); ?></strong> <?php esc_html_e( 'ID Producto, ID Variación, Tipo (Simple / Variable / Variación), Nombre, Atributos de Variación, Referencia, Ref. Proveedor, Código EAN13, Código UPC, Marca y Categoría Principal.', 'prestashowoo-migration' ); ?></li>
								<li><strong><?php esc_html_e( 'Costes y Precios:', 'prestashowoo-migration' ); ?></strong> <?php esc_html_e( 'Precio Coste Sin IVA (wholesale_price), PVP Venta Sin IVA, % IVA aplicado, PVP Venta Con IVA, Margen Comercial en Euros y Margen Comercial en Porcentaje.', 'prestashowoo-migration' ); ?></li>
								<li><strong><?php esc_html_e( 'Inventario y Estado:', 'prestashowoo-migration' ); ?></strong> <?php esc_html_e( 'Stock Disponible por producto y variación, Peso (kg), Estado (Activo/Inactivo), Fecha Creación y Modificación.', 'prestashowoo-migration' ); ?></li>
							</ul>
						</div>
					</div>
				</div>

				<!-- ============================================== -->
				<!-- PANEL 2: FACTURAS FISCALES OFICIALES           -->
				<!-- ============================================== -->
				<div id="export-panel-invoices" class="export-entity-panel" style="display: none;">
					<div class="form-group" style="margin-top: 16px;">
						<div style="display: flex; justify-content: space-between; align-items: baseline; flex-wrap: wrap; gap: 8px;">
							<label><?php esc_html_e( 'Filtro por fecha de emisión de factura (opcional):', 'prestashowoo-migration' ); ?></label>
							<span id="inv-global-range-badge" style="font-size: 12px; color: #475569; background: #e0f2fe; border: 1px solid #bae6fd; padding: 4px 10px; border-radius: 6px; display: none;"></span>
						</div>
						<p class="field-desc" style="margin-bottom: 12px;"><?php esc_html_e( 'Deja ambas fechas vacías para exportar todas las facturas de todo el histórico de PrestaShop.', 'prestashowoo-migration' ); ?></p>
						<div class="form-group-row" style="align-items: flex-end; gap: 12px; flex-wrap: wrap;">
							<div class="date-filter-box">
								<span class="field-desc"><?php esc_html_e( 'Fecha desde:', 'prestashowoo-migration' ); ?></span>
								<input type="date" id="invoice_date_from" class="invoice-date-input" />
							</div>
							<div class="date-filter-box">
								<span class="field-desc"><?php esc_html_e( 'Fecha hasta:', 'prestashowoo-migration' ); ?></span>
								<input type="date" id="invoice_date_to" class="invoice-date-input" />
							</div>
							<div style="margin-bottom: 2px;">
								<button type="button" id="btn-invoices-all-history" class="button button-secondary" style="height: 36px; display: inline-flex; align-items: center; gap: 4px;">
									<span class="dashicons dashicons-calendar-alt" style="font-size: 15px; width: 15px; height: 15px;"></span> <?php esc_html_e( 'Todo el Histórico', 'prestashowoo-migration' ); ?>
								</button>
							</div>
						</div>
					</div>

					<!-- Resumen Previo en Vivo de Facturas -->
					<div id="invoice-stats-card" style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; padding: 20px; margin: 24px 0;">
						<div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px;">
							<strong style="color: #1e293b; font-size: 14px; display: flex; align-items: center; gap: 6px;">
								<span class="dashicons dashicons-chart-pie" style="color: #6366f1;"></span> <?php esc_html_e( 'Resumen del período seleccionado:', 'prestashowoo-migration' ); ?>
							</strong>
							<button type="button" id="btn-count-invoices" class="button button-secondary" style="font-size: 12px; display: inline-flex; align-items: center; gap: 4px;">
								<span class="dashicons dashicons-update" style="font-size: 14px; width: 14px; height: 14px;"></span> <?php esc_html_e( 'Calcular / Comprobar Facturas', 'prestashowoo-migration' ); ?>
							</button>
						</div>

						<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 14px;">
							<div style="background: #ffffff; padding: 12px 16px; border-radius: 8px; border: 1px solid #e2e8f0;">
								<span style="font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 600; display: block;"><?php esc_html_e( 'Total Facturas', 'prestashowoo-migration' ); ?></span>
								<strong id="inv-stat-count" style="font-size: 20px; color: #0284c7;">—</strong>
							</div>
							<div style="background: #ffffff; padding: 12px 16px; border-radius: 8px; border: 1px solid #e2e8f0;">
								<span style="font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 600; display: block;"><?php esc_html_e( 'Base Imponible Total', 'prestashowoo-migration' ); ?></span>
								<strong id="inv-stat-base" style="font-size: 18px; color: #334155;">—</strong>
							</div>
							<div style="background: #ffffff; padding: 12px 16px; border-radius: 8px; border: 1px solid #e2e8f0;">
								<span style="font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 600; display: block;"><?php esc_html_e( 'Total IVA / Impuestos', 'prestashowoo-migration' ); ?></span>
								<strong id="inv-stat-iva" style="font-size: 18px; color: #334155;">—</strong>
							</div>
							<div style="background: #ffffff; padding: 12px 16px; border-radius: 8px; border: 1px solid #e2e8f0;">
								<span style="font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 600; display: block;"><?php esc_html_e( 'Total Con Impuestos', 'prestashowoo-migration' ); ?></span>
								<strong id="inv-stat-grand" style="font-size: 20px; color: #10b981;">—</strong>
							</div>
						</div>
					</div>

					<div class="form-buttons" style="margin-top: 24px;">
						<button type="button" id="btn-download-invoices-csv" data-base-url="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=prestashowoo_export_invoices_csv' ), 'prestashowoo_export_invoices_csv_nonce' ) ); ?>" class="button button-primary action-btn" style="background: #0284c7 !important; border: none !important; box-shadow: 0 4px 12px rgba(2,132,199,0.25) !important; display: inline-flex; align-items: center; gap: 8px; font-size: 15px; padding: 12px 24px !important;">
							<span class="dashicons dashicons-download" style="font-size: 18px; width: 18px; height: 18px;"></span><?php esc_html_e( 'Descargar CSV de Facturas Oficiales', 'prestashowoo-migration' ); ?>
						</button>
					</div>

					<div style="margin-top: 36px; padding-top: 24px; border-top: 1px solid #f1f5f9;">
						<h3 style="font-size: 14px; color: #334155; margin-bottom: 12px;"><span class="dashicons dashicons-info" style="color: #64748b;"></span> <?php esc_html_e( 'Campos incluidos en el CSV de Facturas:', 'prestashowoo-migration' ); ?></h3>
						<div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px 18px; font-size: 12px; color: #475569; line-height: 1.6;">
							<ul style="margin: 0; padding-left: 20px; list-style-type: disc;">
								<li><strong><?php esc_html_e( 'Identificación:', 'prestashowoo-migration' ); ?></strong> <?php esc_html_e( 'ID Factura PrestaShop, Número Completo con Prefijo oficial (ej: FA001234), Número Correlativo, Prefijo, Fecha de Emisión, ID Pedido, Referencia Pedido, Estado y Método de Pago.', 'prestashowoo-migration' ); ?></li>
								<li><strong><?php esc_html_e( 'Datos Fiscales del Cliente:', 'prestashowoo-migration' ); ?></strong> <?php esc_html_e( 'CIF/NIF/DNI/NIE, NIF Intracomunitario (VAT), Razón Social / Empresa, Nombre y Apellidos, Dirección de Facturación completa, Código Postal, Ciudad, Provincia, País y Código ISO.', 'prestashowoo-migration' ); ?></li>
								<li><strong><?php esc_html_e( 'Contacto:', 'prestashowoo-migration' ); ?></strong> <?php esc_html_e( 'Email y Teléfonos de contacto.', 'prestashowoo-migration' ); ?></li>
								<li><strong><?php esc_html_e( 'Desglose Económico:', 'prestashowoo-migration' ); ?></strong> <?php esc_html_e( 'Base imponible de productos, Descuentos sin IVA, Gastos de envío sin IVA, Base imponible total, Cuota total de IVA/Impuestos, Desglose por tipos de IVA (ej: 21%, 10%), Total Factura con IVA y Moneda.', 'prestashowoo-migration' ); ?></li>
								<li><strong><?php esc_html_e( 'Compatibilidad:', 'prestashowoo-migration' ); ?></strong> <?php esc_html_e( 'Separador por punto y coma (;) y codificación UTF-8 con BOM para apertura nativa e inmediata en Excel, Numbers y programas contables.', 'prestashowoo-migration' ); ?></li>
							</ul>
						</div>
					</div>
				</div>

				<!-- ============================================== -->
				<!-- PANEL 3: HISTÓRICO COMPLETO DE PEDIDOS         -->
				<!-- ============================================== -->
				<div id="export-panel-orders" class="export-entity-panel" style="display: none;">
					<div class="form-group" style="margin-top: 16px;">
						<div style="display: flex; justify-content: space-between; align-items: baseline; flex-wrap: wrap; gap: 8px;">
							<label><?php esc_html_e( 'Filtro por fecha de realización de pedido (opcional):', 'prestashowoo-migration' ); ?></label>
							<span id="ord-global-range-badge" style="font-size: 12px; color: #475569; background: #e0f2fe; border: 1px solid #bae6fd; padding: 4px 10px; border-radius: 6px; display: none;"></span>
						</div>
						<p class="field-desc" style="margin-bottom: 12px;"><?php esc_html_e( 'Deja ambas fechas vacías para exportar todos los pedidos de todo el histórico de PrestaShop.', 'prestashowoo-migration' ); ?></p>
						<div class="form-group-row" style="align-items: flex-end; gap: 12px; flex-wrap: wrap;">
							<div class="date-filter-box">
								<span class="field-desc"><?php esc_html_e( 'Fecha desde:', 'prestashowoo-migration' ); ?></span>
								<input type="date" id="order_date_from" class="order-date-input" />
							</div>
							<div class="date-filter-box">
								<span class="field-desc"><?php esc_html_e( 'Fecha hasta:', 'prestashowoo-migration' ); ?></span>
								<input type="date" id="order_date_to" class="order-date-input" />
							</div>
							<div style="margin-bottom: 2px;">
								<button type="button" id="btn-orders-all-history" class="button button-secondary" style="height: 36px; display: inline-flex; align-items: center; gap: 4px;">
									<span class="dashicons dashicons-calendar-alt" style="font-size: 15px; width: 15px; height: 15px;"></span> <?php esc_html_e( 'Todo el Histórico', 'prestashowoo-migration' ); ?>
								</button>
							</div>
						</div>
					</div>

					<!-- Resumen Previo en Vivo de Pedidos -->
					<div id="order-stats-card" style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; padding: 20px; margin: 24px 0;">
						<div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px;">
							<strong style="color: #1e293b; font-size: 14px; display: flex; align-items: center; gap: 6px;">
								<span class="dashicons dashicons-cart" style="color: #f59e0b;"></span> <?php esc_html_e( 'Resumen de Pedidos del período:', 'prestashowoo-migration' ); ?>
							</strong>
							<button type="button" id="btn-count-orders" class="button button-secondary" style="font-size: 12px; display: inline-flex; align-items: center; gap: 4px;">
								<span class="dashicons dashicons-update" style="font-size: 14px; width: 14px; height: 14px;"></span> <?php esc_html_e( 'Calcular / Comprobar Pedidos', 'prestashowoo-migration' ); ?>
							</button>
						</div>

						<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 14px;">
							<div style="background: #ffffff; padding: 12px 16px; border-radius: 8px; border: 1px solid #e2e8f0;">
								<span style="font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 600; display: block;"><?php esc_html_e( 'Total Pedidos', 'prestashowoo-migration' ); ?></span>
								<strong id="ord-stat-count" style="font-size: 20px; color: #0284c7;">—</strong>
							</div>
							<div style="background: #ffffff; padding: 12px 16px; border-radius: 8px; border: 1px solid #e2e8f0;">
								<span style="font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 600; display: block;"><?php esc_html_e( 'Facturación Total', 'prestashowoo-migration' ); ?></span>
								<strong id="ord-stat-sales" style="font-size: 18px; color: #10b981;">—</strong>
							</div>
							<div style="background: #ffffff; padding: 12px 16px; border-radius: 8px; border: 1px solid #e2e8f0;">
								<span style="font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 600; display: block;"><?php esc_html_e( 'Gastos de Envío', 'prestashowoo-migration' ); ?></span>
								<strong id="ord-stat-shipping" style="font-size: 18px; color: #334155;">—</strong>
							</div>
							<div style="background: #ffffff; padding: 12px 16px; border-radius: 8px; border: 1px solid #e2e8f0;">
								<span style="font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 600; display: block;"><?php esc_html_e( 'Descuentos Totales', 'prestashowoo-migration' ); ?></span>
								<strong id="ord-stat-discounts" style="font-size: 18px; color: #ef4444;">—</strong>
							</div>
						</div>
					</div>

					<div class="form-buttons" style="margin-top: 24px;">
						<button type="button" id="btn-download-orders-csv" data-base-url="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=prestashowoo_export_orders_csv' ), 'prestashowoo_export_orders_csv_nonce' ) ); ?>" class="button button-primary action-btn" style="background: #f59e0b !important; border: none !important; box-shadow: 0 4px 12px rgba(245,158,11,0.25) !important; display: inline-flex; align-items: center; gap: 8px; font-size: 15px; padding: 12px 24px !important;">
							<span class="dashicons dashicons-download" style="font-size: 18px; width: 18px; height: 18px;"></span><?php esc_html_e( 'Descargar CSV de Pedidos Completos', 'prestashowoo-migration' ); ?>
						</button>
					</div>

					<div style="margin-top: 36px; padding-top: 24px; border-top: 1px solid #f1f5f9;">
						<h3 style="font-size: 14px; color: #334155; margin-bottom: 12px;"><span class="dashicons dashicons-info" style="color: #64748b;"></span> <?php esc_html_e( 'Campos incluidos en el CSV de Pedidos:', 'prestashowoo-migration' ); ?></h3>
						<div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px 18px; font-size: 12px; color: #475569; line-height: 1.6;">
							<ul style="margin: 0; padding-left: 20px; list-style-type: disc;">
								<li><strong><?php esc_html_e( 'Datos del Pedido:', 'prestashowoo-migration' ); ?></strong> <?php esc_html_e( 'ID Pedido, Referencia, Fecha, Estado, Método de Pago, Moneda, Número y Fecha de Factura asociada.', 'prestashowoo-migration' ); ?></li>
								<li><strong><?php esc_html_e( 'Datos del Cliente y Logística:', 'prestashowoo-migration' ); ?></strong> <?php esc_html_e( 'ID Cliente, Nombre, Apellidos, Email, Empresa, CIF/NIF, Teléfono, Dirección de Envío completa y Dirección de Facturación completa.', 'prestashowoo-migration' ); ?></li>
								<li><strong><?php esc_html_e( 'Totales Económicos:', 'prestashowoo-migration' ); ?></strong> <?php esc_html_e( 'Total productos sin y con IVA, Total descuentos con IVA, Gastos de envío sin y con IVA, Base imponible total, Impuestos totales y Total final del pedido.', 'prestashowoo-migration' ); ?></li>
							</ul>
						</div>
					</div>
				</div>

			</div>
		</div>

		<!-- TAB 6: REDIRECTS -->
		<div id="tab-redirects" class="tab-content">
			<div class="prestashowoo-card" style="max-width: 650px;">
				<h2><span class="dashicons dashicons-admin-links"></span> <?php esc_html_e( 'Redirecciones 301 (SEO Redirection Bridge)', 'prestashowoo-migration' ); ?></h2>
				<hr/>
				<p class="description-large">
					<?php esc_html_e( 'Al cambiar de PrestaShop a WooCommerce, las antiguas URLs de productos y categorías indexadas en buscadores arrojarán un error 404. Activa este módulo para interceptar estas URLs y redirigir dinámicamente con redirecciones permanentes HTTP 301.', 'prestashowoo-migration' ); ?>
				</p>

				<div class="redirects-toggle-card">
					<label class="redirects-switch">
						<input type="checkbox" id="enable_redirects_checkbox" <?php checked( $settings['enable_redirects'], '1' ); ?> />
						<span class="slider round"></span>
					</label>
					<div>
						<strong><?php esc_html_e( 'Activar Redireccionamiento Dinámico', 'prestashowoo-migration' ); ?></strong>
						<p class="field-desc"><?php esc_html_e( 'Interceptará peticiones tipo /ID-link_rewrite.html y las llevará a sus nuevos enlaces permanentes.', 'prestashowoo-migration' ); ?></p>
					</div>
					<input type="hidden" id="enable_redirects" name="prestashowoo_migration_settings[enable_redirects]" value="<?php echo esc_attr( $settings['enable_redirects'] ); ?>" />
				</div>

				<div class="redirect-format-box">
					<h5><?php esc_html_e( 'Patrón de URL Soportado:', 'prestashowoo-migration' ); ?></h5>
					<code>https://tu-woocommerce.com/<strong>{ID}</strong>-<strong>{link-rewrite}</strong>.html</code>
					<p class="field-desc" style="margin-top: 10px;"><?php esc_html_e( 'Ejemplo: Si tenías una URL de PrestaShop como /12-reloj-elegante.html, el sistema buscará el producto que migró con el ID original 12 y redirigirá directamente al nuevo enlace en WooCommerce.', 'prestashowoo-migration' ); ?></p>
				</div>

				<div class="form-buttons" style="margin-top: 30px;">
					<button type="submit" class="button button-primary action-btn"><?php esc_html_e( 'Guardar Configuración SEO', 'prestashowoo-migration' ); ?></button>
				</div>
			</div>
		</div>

	</form>
</div>
