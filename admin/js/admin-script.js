/**
 * PrestaWoo Migration PRO JS Script (v1.1)
 */
jQuery(document).ready(function($) {

	// App state.
	let isRunning = false;
	let processedCount = 0;
	let currentOffset = 0;
	let batchSize = parseInt($('#batch_size').val()) || 10;
	
	// Stats storage.
	let stats = {
		brands: 0,
		categories: 0,
		products: 0,
		customers: 0,
		orders: 0
	};
	
	let queue = [];
	let currentQueueIndex = 0;
	let targetTotalCount = 0;
	let importImagesActive = true;
	let syncActiveOnly = false;

	// Elements.
	const $form = $('#prestashowoo-settings-form');
	const $testConnBtn = $('#prestashowoo-test-conn-btn');
	const $startBtn = $('#prestashowoo-start-btn');
	const $pauseBtn = $('#prestashowoo-pause-btn');
	const $clearBtn = $('#clear-terminal-btn');
	const $terminal = $('#migration-terminal-output');
	const $indicator = $('#connection-indicator');
	const $indicatorText = $('#connection-indicator-text');
	
	// Tabs Controller.
	$('.prestashowoo-tabs-nav a').on('click', function(e) {
		e.preventDefault();
		const targetTab = $(this).data('tab');
		
		$('.prestashowoo-tabs-nav a').removeClass('active');
		$(this).addClass('active');
		
		$('.tab-content').removeClass('active');
		$('#' + targetTab).addClass('active');
	});

	// Toggle SEO Switch.
	$('#prestashowoo-settings-form #enable_redirects_checkbox').on('change', function() {
		$('#prestashowoo-settings-form #enable_redirects').val($(this).prop('checked') ? '1' : '0');
	});

	// Trigger stats reloading on Date Filter or Active Checkbox changes.
	$('#prestashowoo-settings-form #date_from_filter, #prestashowoo-settings-form #date_to_filter, #prestashowoo-settings-form #sync_active_only').on('change', function() {
		if ($('#prestashowoo-settings-form #db_host').val()) {
			retrieveCatalogStats();
		}
	});

	// Initialize dashboard.
	initDashboard();

	function initDashboard() {
		const host = $('#prestashowoo-settings-form #db_host').val();
		const name = $('#prestashowoo-settings-form #db_name').val();
		const user = $('#prestashowoo-settings-form #db_user').val();

		if (host && name && user) {
			retrieveCatalogStats();
			retrieveLanguageList(true); // Pull languages silently.
		}
	}

	/**
	 * Helper: Write log line into terminal console.
	 */
	function appendTerminal(message, typeClass = '') {
		const time = new Date().toLocaleTimeString();
		const line = `<div class="terminal-line ${typeClass}">[${time}] ${message}</div>`;
		$terminal.append(line);
		$terminal.scrollTop($terminal[0].scrollHeight);
	}

	/**
	 * Helper: Set Connection Indicator State.
	 */
	function setConnectionStatus(status, text) {
		$indicator.removeClass('online offline syncing');
		$indicatorText.text(text);
		
		if (status === 'online') {
			$indicator.addClass('online');
		} else if (status === 'offline') {
			$indicator.addClass('offline');
		} else if (status === 'syncing') {
			$indicator.addClass('syncing');
		}
	}

	/**
	 * Helper: Update UI Progress Bar.
	 */
	function updateProgressBar(percentage) {
		$('#progress-percentage').text(percentage + '%');
		$('#progress-bar-fill').css('width', percentage + '%');
	}

	/**
	 * AJAX: Test Remote Connection.
	 */
	$testConnBtn.on('click', function(e) {
		e.preventDefault();
		$testConnBtn.prop('disabled', true);
		appendTerminal('[System] Testing remote database credentials...', 'system-line');

		const formData = {
			action: 'prestashowoo_test_connection',
			security: prestashowoo_ajax.nonce,
			db_host: $('#db_host').val(),
			db_port: $('#db_port').val(),
			db_prefix: $('#db_prefix').val(),
			db_name: $('#db_name').val(),
			db_user: $('#db_user').val(),
			db_pass: $('#db_pass').val()
		};

		$.ajax({
			url: prestashowoo_ajax.ajax_url,
			type: 'POST',
			data: formData,
			dataType: 'json',
			success: function(response) {
				$testConnBtn.prop('disabled', false);
				if (response.success) {
					appendTerminal(response.data.message, 'success-line');
					setConnectionStatus('online', 'PrestaShop Connection: Connected');
					
					retrieveLanguageList(false);
					retrieveCatalogStats();
				} else {
					appendTerminal('[Error] ' + response.data.message, 'error-line');
					setConnectionStatus('offline', 'PrestaShop Connection: Disconnected');
					$startBtn.prop('disabled', true);
				}
			},
			error: function() {
				$testConnBtn.prop('disabled', false);
				appendTerminal('[Error] Connection test failed. Check host availability.', 'error-line');
				setConnectionStatus('offline', 'PrestaShop Connection: Disconnected');
				$startBtn.prop('disabled', true);
			}
		});
	});

	/**
	 * AJAX: Retrieve active languages.
	 */
	function retrieveLanguageList(silent = false) {
		const formData = {
			action: 'prestashowoo_get_languages',
			security: prestashowoo_ajax.nonce,
			db_host: $('#db_host').val(),
			db_port: $('#db_port').val(),
			db_prefix: $('#db_prefix').val(),
			db_name: $('#db_name').val(),
			db_user: $('#db_user').val(),
			db_pass: $('#db_pass').val()
		};

		$.ajax({
			url: prestashowoo_ajax.ajax_url,
			type: 'POST',
			data: formData,
			dataType: 'json',
			success: function(response) {
				if (response.success && response.data.languages) {
					const $select = $('#id_lang_select');
					const savedLangVal = $('#id_lang').val();
					
					$select.empty();
					response.data.languages.forEach(function(lang) {
						const isSelected = String(lang.id_lang) === String(savedLangVal) ? 'selected' : '';
						$select.append(`<option value="${lang.id_lang}" ${isSelected}>${lang.name} (${lang.iso_code})</option>`);
					});

					$select.off('change').on('change', function() {
						$('#id_lang').val($(this).val());
						retrieveCatalogStats();
					});

					if (!silent) {
						appendTerminal('[System] Language dropdown loaded successfully.', 'success-line');
					}
				}
			}
		});
	}

	/**
	 * AJAX: Fetch catalog stats for selected date filter range.
	 */
	function retrieveCatalogStats() {
		const dateFromVal = $('#prestashowoo-settings-form #date_from_filter').val();
		const dateToVal   = $('#prestashowoo-settings-form #date_to_filter').val();
		const activeOnly  = $('#prestashowoo-settings-form #sync_active_only').prop('checked') ? 1 : 0;
		
		$.ajax({
			url: prestashowoo_ajax.ajax_url,
			type: 'POST',
			data: {
				action: 'prestashowoo_get_stats',
				security: prestashowoo_ajax.nonce,
				date_from: dateFromVal,
				date_to: dateToVal,
				active_only: activeOnly
			},
			dataType: 'json',
			success: function(response) {
				if (response.success) {
					const data = response.data;
					stats.brands     = parseInt(data.brands) || 0;
					stats.categories = parseInt(data.categories) || 0;
					stats.products   = parseInt(data.products) || 0;
					stats.customers  = parseInt(data.customers) || 0;
					stats.orders     = parseInt(data.orders) || 0;

					$('#stat-total-brands').text(stats.brands);
					$('#stat-total-categories').text(stats.categories);
					$('#stat-total-products').text(stats.products);
					$('#stat-total-customers').text(stats.customers);
					$('#stat-total-orders').text(stats.orders);
					
					$startBtn.prop('disabled', false);
					setConnectionStatus('online', 'PrestaShop Connection: Connected');
				} else {
					$startBtn.prop('disabled', true);
					setConnectionStatus('offline', 'PrestaShop Connection: Disconnected');
				}
			},
			error: function() {
				$startBtn.prop('disabled', true);
				setConnectionStatus('offline', 'PrestaShop Connection: Disconnected');
			}
		});
	}

	/**
	 * START Sincronización button.
	 */
	$startBtn.on('click', function() {
		if (isRunning) return;

		// Read checkbox values before disabling inputs using scoped selectors and prop()
		const $importImagesCheckbox = $('#prestashowoo-settings-form #import_images');
		const $syncActiveCheckbox = $('#prestashowoo-settings-form #sync_active_only');

		importImagesActive = $importImagesCheckbox.length ? $importImagesCheckbox.prop('checked') : true;
		syncActiveOnly = $syncActiveCheckbox.length ? $syncActiveCheckbox.prop('checked') : false;

		// Build selective execution queue pipeline (order: brands first, then categories, then products).
		queue = [];
		if ($('#prestashowoo-settings-form #sync_brands').prop('checked'))     queue.push('brands');
		if ($('#prestashowoo-settings-form #sync_categories').prop('checked')) queue.push('categories');
		if ($('#prestashowoo-settings-form #sync_products').prop('checked'))   queue.push('products');
		if ($('#prestashowoo-settings-form #sync_customers').prop('checked'))  queue.push('customers');
		if ($('#prestashowoo-settings-form #sync_orders').prop('checked'))     queue.push('orders');

		if (queue.length === 0) {
			alert('Por favor, selecciona al menos una entidad para importar.');
			return;
		}

		// Calculate total targets sum.
		targetTotalCount = 0;
		queue.forEach(function(entity) {
			targetTotalCount += stats[entity];
		});

		if (targetTotalCount === 0) {
			alert('No hay registros disponibles para sincronizar basados en los filtros seleccionados.');
			return;
		}

		isRunning = true;
		batchSize = parseInt($('#prestashowoo-settings-form #batch_size').val()) || 10;
		processedCount = 0;
		currentOffset = 0;
		currentQueueIndex = 0;

		// UI transitions.
		$startBtn.prop('disabled', true);
		$pauseBtn.prop('disabled', false);
		$testConnBtn.prop('disabled', true);
		$form.find('input, select, button').prop('disabled', true);
		$('.checkbox-group-panel input').prop('disabled', true);
		$('#prestashowoo-settings-form #import_images, #prestashowoo-settings-form #sync_active_only').prop('disabled', true);

		$('#stat-target-total').text(targetTotalCount);
		$('#stat-status-text').removeClass('status-idle status-done').addClass('status-running').text('RUNNING');
		setConnectionStatus('syncing', 'Syncing catalog...');
		
		updateProgressBar(0);
		appendTerminal('[System] Starting queue sync bridge...', 'system-line');
		appendTerminal('[Debug] JS read parameters:', 'system-line');
		appendTerminal(' - #import_images elements found: ' + $importImagesCheckbox.length, 'system-line');
		appendTerminal(' - #import_images checked property: ' + $importImagesCheckbox.prop('checked'), 'system-line');
		appendTerminal(' - importImagesActive: ' + (importImagesActive ? 'true' : 'false'), 'system-line');
		appendTerminal(' - syncActiveOnly: ' + (syncActiveOnly ? 'true' : 'false'), 'system-line');

		// Execute queue pipeline.
		runBatchMigration();
	});

	/**
	 * PAUSE button.
	 */
	$pauseBtn.on('click', function() {
		if (!isRunning) return;
		
		isRunning = false;
		$pauseBtn.prop('disabled', true);
		$('#stat-status-text').removeClass('status-running').addClass('status-idle').text('PAUSING');
		appendTerminal('[System] Suspending processing after current batch finishes...', 'warning-line');
	});

	/**
	 * Execution engine: Sequential Batch importer.
	 */
	function runBatchMigration() {
		if (!isRunning) {
			$('#stat-status-text').removeClass('status-running').addClass('status-idle').text('PAUSED');
			setConnectionStatus('online', 'PrestaShop Connection: Connected');
			$startBtn.prop('disabled', false);
			$testConnBtn.prop('disabled', false);
			$form.find('input, select, button').prop('disabled', false);
			$('.checkbox-group-panel input').prop('disabled', false);
			$('#import_images, #sync_active_only').prop('disabled', false);
			appendTerminal('[System] Migration paused. You can resume by clicking Start.', 'warning-line');
			return;
		}

		if (currentQueueIndex >= queue.length) {
			finishMigration();
			return;
		}

		const entity = queue[currentQueueIndex];
		const entityTotal = stats[entity];

		if (entityTotal === 0) {
			appendTerminal(`[System] Entity "${entity}" has 0 records. Skipping...`, 'warning-line');
			currentQueueIndex++;
			currentOffset = 0;
			setTimeout(runBatchMigration, 300);
			return;
		}

		appendTerminal(`[System] Importing "${entity}" offset ${currentOffset} (Batch: ${batchSize})...`, 'system-line');

		const dateFromVal = $('#date_from_filter').val();
		const dateToVal   = $('#date_to_filter').val();
		const loadImages  = importImagesActive ? 1 : 0;
		const activeOnly  = syncActiveOnly ? 1 : 0;

		$.ajax({
			url: prestashowoo_ajax.ajax_url,
			type: 'POST',
			data: {
				action: 'prestashowoo_import_batch',
				security: prestashowoo_ajax.nonce,
				offset: currentOffset,
				limit: batchSize,
				entity: entity,
				date_from: dateFromVal,
				date_to: dateToVal,
				import_images: loadImages,
				active_only: activeOnly
			},
			dataType: 'json',
			success: function(response) {
				if (response.success) {
					const data = response.data;
					
					if (data.logs && data.logs.length > 0) {
						data.logs.forEach(function(line) {
							let cls = 'success-line';
							if (line.toLowerCase().indexOf('error') !== -1) {
								cls = 'error-line';
							} else if (line.toLowerCase().indexOf('warning') !== -1) {
								cls = 'warning-line';
							}
							appendTerminal(line, cls);
						});
					}

					processedCount += data.processed_count;
					$('#stat-processed').text(processedCount);

					let percentage = 0;
					if (targetTotalCount > 0) {
						percentage = Math.round((processedCount / targetTotalCount) * 100);
						if (percentage > 100) percentage = 100;
					}
					updateProgressBar(percentage);

					if (data.done || data.processed_count === 0) {
						appendTerminal(`[System] Completed entity stage: ${entity}`, 'system-line');
						currentQueueIndex++;
						currentOffset = 0;
						setTimeout(runBatchMigration, 500);
					} else {
						currentOffset += batchSize;
						setTimeout(runBatchMigration, 500);
					}
				} else {
					appendTerminal('[Error] Batch crashed: ' + response.data.message, 'error-line');
					resetControlUI();
				}
			},
			error: function(xhr, status, error) {
				appendTerminal('[Error] Ajax Connection lost: ' + error, 'error-line');
				resetControlUI();
			}
		});
	}

	/**
	 * Concludes migration.
	 */
	function finishMigration() {
		isRunning = false;
		$startBtn.prop('disabled', true);
		$pauseBtn.prop('disabled', true);
		$testConnBtn.prop('disabled', false);
		$form.find('input, select, button').prop('disabled', false);
		$('.checkbox-group-panel input').prop('disabled', false);
		$('#import_images, #sync_active_only').prop('disabled', false);

		$('#stat-status-text').removeClass('status-running status-idle').addClass('status-done').text('COMPLETED');
		setConnectionStatus('online', 'PrestaShop Connection: Fully Synced');
		updateProgressBar(100);
		
		appendTerminal('[System] Sync bridge pipeline finished successfully!', 'success-line');
	}

	/**
	 * Soft reset on errors.
	 */
	function resetControlUI() {
		isRunning = false;
		$startBtn.prop('disabled', false);
		$pauseBtn.prop('disabled', true);
		$testConnBtn.prop('disabled', false);
		$form.find('input, select, button').prop('disabled', false);
		$('.checkbox-group-panel input').prop('disabled', false);
		$('#import_images, #sync_active_only').prop('disabled', false);
		$('#stat-status-text').removeClass('status-running').addClass('status-idle').text('ERROR');
		setConnectionStatus('offline', 'Sync failed');
	}

	/**
	 * CLEAR button.
	 */
	$clearBtn.on('click', function() {
		$terminal.html('');
		appendTerminal('Console log cleared.', 'system-line');
	});
	/**
	 * BRAND IMAGE DIAGNOSTIC: Trigger diagnostic probe.
	 */
	$('#prestashowoo-diagnostic-brands-btn').on('click', function(e) {
		e.preventDefault();
		const $btn = $(this);
		$btn.prop('disabled', true).css('opacity', '0.5');

		// Switch to migration tab to show console terminal
		$('.prestashowoo-tabs-nav a[data-tab="tab-migration"]').trigger('click');
		
		appendTerminal('[System] Iniciando sonda de diagnóstico para imágenes de marcas en PrestaShop...', 'system-line');

		$.ajax({
			url: prestashowoo_ajax.ajax_url,
			type: 'POST',
			data: {
				action: 'prestashowoo_diagnostic_brands',
				security: prestashowoo_ajax.nonce
			},
			dataType: 'json',
			success: function(response) {
				$btn.prop('disabled', false).css('opacity', '1');
				if (response.success && response.data.logs) {
					response.data.logs.forEach(function(line) {
						let cls = 'success-line';
						if (line.indexOf('[Warning]') !== -1) {
							cls = 'warning-line';
						} else if (line.indexOf('[Debug]') !== -1) {
							cls = 'system-line';
						}
						appendTerminal(line, cls);
					});
					appendTerminal('[System] Diagnóstico de marcas completado.', 'success-line');
				} else {
					appendTerminal('[Error] Diagnóstico fallido: ' + (response.data.message || 'Error desconocido'), 'error-line');
				}
			},
			error: function() {
				$btn.prop('disabled', false).css('opacity', '1');
				appendTerminal('[Error] La petición de diagnóstico ha fallado.', 'error-line');
			}
		});
	});

	/**
	 * Batch cleanup variables.
	 */
	let cleanupQueue = [];
	let cleanupTotal = 0;
	let cleanupProcessed = 0;
	let cleanupOriginBtn = null;

	/**
	 * MAINTENANCE Tab: Purge buttons trigger.
	 */
	$('.purge-trigger-btn').on('click', function() {
		const entity = $(this).data('entity');
		let confirmMessage = '';

		if (entity === 'all') {
			confirmMessage = '¿ESTÁS SEGURO? Esta acción borrará de WooCommerce TODOS los productos, categorías, marcas, clientes y pedidos que fueron importados de PrestaShop.';
		} else {
			confirmMessage = `¿Estás seguro de borrar todos los registros migrados de tipo "${entity}" de WooCommerce?`;
		}

		if (!confirm(confirmMessage)) {
			return;
		}

		const $btn = $(this);
		cleanupOriginBtn = $btn;

		// Button loading feedback
		const origHtml = $btn.html();
		$btn.data('orig-html', origHtml);
		$btn.html('<span class="spinner is-active" style="float:none; margin:0 5px 0 0; vertical-align:middle;"></span> Eliminando...');

		// Disable buttons
		$('.purge-trigger-btn, .reset-trigger-btn').prop('disabled', true).css('opacity', '0.6');
		$btn.css('opacity', '1');

		// Show and configure maintenance progress card
		$('#maintenance-progress-box').slideDown(250);
		$('#maintenance-progress-spinner').addClass('is-active');
		$('#maintenance-progress-title').text(entity === 'all' ? 'Limpiando todos los datos migrados de PrestaShop...' : `Limpiando registros migrados de "${entity}"...`);
		$('#maintenance-progress-badge').removeClass('maintenance-badge-done maintenance-badge-error').addClass('maintenance-badge-running').text('EN PROGRESO');
		$('#maintenance-status-msg').text('Calculando registros a eliminar...');
		$('#maintenance-processed-count').text(0);
		$('#maintenance-total-count').text('Calculando...');
		$('#maintenance-progress-percentage').text('0%');
		$('#maintenance-progress-bar-fill').css('width', '0%');

		appendTerminal(`[Maintenance] Iniciando purga de datos migrados: "${entity}"...`, 'warning-line');

		// General form controls disabling
		$startBtn.prop('disabled', true);
		$testConnBtn.prop('disabled', true);
		$form.find('input, select, button').prop('disabled', true);
		$('.checkbox-group-panel input').prop('disabled', true);
		$('#import_images, #sync_active_only').prop('disabled', true);
		$('#stat-status-text').removeClass('status-idle status-done').addClass('status-running').text('CLEANING');

		const entitiesToClean = entity === 'all' ? ['orders', 'customers', 'products', 'categories', 'brands'] : [entity];
		
		// Initialize progress bar variables
		cleanupQueue = entitiesToClean;
		cleanupTotal = 0;
		cleanupProcessed = 0;

		updateProgressBar(0);
		$('#stat-processed').text(0);
		$('#stat-target-total').text('Calculando...');

		// Start sequential query to get total counts first
		getCleanupTotalsAndStart();
	});

	function getCleanupTotalsAndStart() {
		if (cleanupQueue.length === 0) {
			resetCleanupUI();
			return;
		}

		let pendingQueries = cleanupQueue.slice();
		let totalSum = 0;

		function fetchNextTotal() {
			if (pendingQueries.length === 0) {
				cleanupTotal = totalSum;
				$('#stat-target-total').text(cleanupTotal);
				$('#maintenance-total-count').text(cleanupTotal);

				if (cleanupTotal === 0) {
					appendTerminal('[Maintenance] No hay registros migrados que eliminar para las entidades seleccionadas.', 'success-line');
					$('#maintenance-status-msg').text('No se encontraron registros migrados que eliminar.');
					$('#maintenance-progress-spinner').removeClass('is-active');
					$('#maintenance-progress-badge').removeClass('maintenance-badge-running').addClass('maintenance-badge-done').text('SIN REGISTROS');
					$('#maintenance-progress-percentage').text('100%');
					$('#maintenance-progress-bar-fill').css('width', '100%');
					resetCleanupUI();
					return;
				}

				appendTerminal(`[Maintenance] Total de registros a eliminar: ${cleanupTotal}. Iniciando eliminación por lotes...`, 'warning-line');
				$('#maintenance-status-msg').text(`Iniciando eliminación de ${cleanupTotal} elementos...`);
				runCleanupBatch();
				return;
			}

			const currentEntity = pendingQueries.shift();
			$.ajax({
				url: prestashowoo_ajax.ajax_url,
				type: 'POST',
				data: {
					action: 'prestashowoo_clear_data',
					security: prestashowoo_ajax.nonce,
					entity: currentEntity,
					init: 1
				},
				dataType: 'json',
				success: function(response) {
					if (response.success && response.data.total) {
						totalSum += parseInt(response.data.total) || 0;
					}
					fetchNextTotal();
				},
				error: function() {
					fetchNextTotal();
				}
			});
		}

		fetchNextTotal();
	}

	function runCleanupBatch() {
		if (cleanupQueue.length === 0) {
			finishCleanup();
			return;
		}

		const currentEntity = cleanupQueue[0];
		appendTerminal(`[Maintenance] Eliminando lote de "${currentEntity}"...`, 'warning-line');
		$('#maintenance-status-msg').text(`Eliminando lote de "${currentEntity}"...`);

		$.ajax({
			url: prestashowoo_ajax.ajax_url,
			type: 'POST',
			data: {
				action: 'prestashowoo_clear_data',
				security: prestashowoo_ajax.nonce,
				entity: currentEntity
			},
			dataType: 'json',
			success: function(response) {
				if (response.success) {
					const data = response.data;
					cleanupProcessed += data.deleted;
					$('#stat-processed').text(cleanupProcessed);
					$('#maintenance-processed-count').text(cleanupProcessed);

					let percentage = 0;
					if (cleanupTotal > 0) {
						percentage = Math.round((cleanupProcessed / cleanupTotal) * 100);
						if (percentage > 100) percentage = 100;
					}
					updateProgressBar(percentage);
					$('#maintenance-progress-percentage').text(percentage + '%');
					$('#maintenance-progress-bar-fill').css('width', percentage + '%');

					if (data.done) {
						appendTerminal(`[Maintenance] Finalizada la eliminación de la entidad: ${currentEntity}`, 'success-line');
						cleanupQueue.shift(); // Move to next
					}
					
					setTimeout(runCleanupBatch, 300);
				} else {
					appendTerminal('[Error] El lote de limpieza falló: ' + response.data.message, 'error-line');
					$('#maintenance-status-msg').html('<span style="color:#dc2626; font-weight:600;">Error: ' + response.data.message + '</span>');
					$('#maintenance-progress-spinner').removeClass('is-active');
					$('#maintenance-progress-badge').removeClass('maintenance-badge-running').addClass('maintenance-badge-error').text('ERROR');
					resetCleanupUI();
				}
			},
			error: function() {
				appendTerminal('[Error] La petición de limpieza de lote ha fallado.', 'error-line');
				$('#maintenance-status-msg').html('<span style="color:#dc2626; font-weight:600;">Error en la petición AJAX de limpieza.</span>');
				$('#maintenance-progress-spinner').removeClass('is-active');
				$('#maintenance-progress-badge').removeClass('maintenance-badge-running').addClass('maintenance-badge-error').text('ERROR');
				resetCleanupUI();
			}
		});
	}

	function finishCleanup() {
		resetCleanupUI();
		appendTerminal('[Maintenance] Limpieza selectiva completada con éxito.', 'success-line');
		$('#maintenance-status-msg').html('<span style="color:#15803d; font-weight:600;">✓ Limpieza selectiva completada con éxito. Registros eliminados: ' + cleanupProcessed + '</span>');
		$('#maintenance-progress-spinner').removeClass('is-active');
		$('#maintenance-progress-badge').removeClass('maintenance-badge-running').addClass('maintenance-badge-done').text('COMPLETADO');
		$('#maintenance-progress-percentage').text('100%');
		$('#maintenance-progress-bar-fill').css('width', '100%');
		retrieveCatalogStats();
	}

	function resetCleanupUI() {
		$('.purge-trigger-btn, .reset-trigger-btn').prop('disabled', false).css('opacity', '1');
		if (cleanupOriginBtn && cleanupOriginBtn.data('orig-html')) {
			cleanupOriginBtn.html(cleanupOriginBtn.data('orig-html'));
		}
		$startBtn.prop('disabled', false);
		$testConnBtn.prop('disabled', false);
		$form.find('input, select, button').prop('disabled', false);
		$('.checkbox-group-panel input').prop('disabled', false);
		$('#import_images, #sync_active_only').prop('disabled', false);
		$('#stat-status-text').removeClass('status-running').addClass('status-done').text('COMPLETED');
		updateProgressBar(100);
	}

	/**
	 * Batch reset variables.
	 */
	let resetQueue = [];
	let resetTotal = 0;
	let resetProcessed = 0;
	let resetOriginBtn = null;

	/**
	 * RESET Tab: Purge buttons trigger.
	 */
	$('.reset-trigger-btn').on('click', function() {
		const entity = $(this).data('entity');
		let confirmMessage = '';

		if (entity === 'all') {
			confirmMessage = '¡¡ADVERTENCIA CRÍTICA!! ¿ESTÁS COMPLETAMENTE SEGURO? Esta acción vaciará por completo la tienda de WooCommerce, borrando incondicionalmente todos los productos, categorías, marcas, clientes y pedidos creados tanto de forma manual como importados de PrestaShop. ¡Esto no se puede deshacer!';
		} else {
			confirmMessage = `¿Estás seguro de borrar COMPLETAMENTE todos los registros (tanto manuales como importados) de tipo "${entity}" de la base de datos de WooCommerce?`;
		}

		if (!confirm(confirmMessage)) {
			return;
		}

		const $btn = $(this);
		resetOriginBtn = $btn;

		// Button loading feedback
		const origHtml = $btn.html();
		$btn.data('orig-html', origHtml);
		$btn.html('<span class="spinner is-active" style="float:none; margin:0 5px 0 0; vertical-align:middle;"></span> Vaciando...');

		// Disable buttons
		$('.purge-trigger-btn, .reset-trigger-btn').prop('disabled', true).css('opacity', '0.6');
		$btn.css('opacity', '1');

		// Show and configure maintenance progress card
		$('#maintenance-progress-box').slideDown(250);
		$('#maintenance-progress-spinner').addClass('is-active');
		$('#maintenance-progress-title').text(entity === 'all' ? 'Vaciando toda la tienda WooCommerce (Reset Completo)...' : `Vaciando todos los registros de "${entity}" en WooCommerce...`);
		$('#maintenance-progress-badge').removeClass('maintenance-badge-done maintenance-badge-error').addClass('maintenance-badge-running').text('EN PROGRESO');
		$('#maintenance-status-msg').text('Calculando total de elementos en la tienda...');
		$('#maintenance-processed-count').text(0);
		$('#maintenance-total-count').text('Calculando...');
		$('#maintenance-progress-percentage').text('0%');
		$('#maintenance-progress-bar-fill').css('width', '0%');

		appendTerminal(`[Reset Store] Iniciando vaciado completo: "${entity}"...`, 'error-line');

		// UI transitions.
		$startBtn.prop('disabled', true);
		$testConnBtn.prop('disabled', true);
		$form.find('input, select, button').prop('disabled', true);
		$('.checkbox-group-panel input').prop('disabled', true);
		$('#import_images, #sync_active_only').prop('disabled', true);
		$('#stat-status-text').removeClass('status-idle status-done').addClass('status-running').text('RESETTING');

		const entitiesToReset = entity === 'all' ? ['orders', 'customers', 'products', 'categories', 'brands'] : [entity];
		
		// Initialize progress bar variables
		resetQueue = entitiesToReset;
		resetTotal = 0;
		resetProcessed = 0;

		updateProgressBar(0);
		$('#stat-processed').text(0);
		$('#stat-target-total').text('Calculando...');

		// Start sequential query to get total counts first
		getResetTotalsAndStart();
	});

	function getResetTotalsAndStart() {
		if (resetQueue.length === 0) {
			resetResetUI();
			return;
		}

		let pendingQueries = resetQueue.slice();
		let totalSum = 0;

		function fetchNextTotal() {
			if (pendingQueries.length === 0) {
				resetTotal = totalSum;
				$('#stat-target-total').text(resetTotal);
				$('#maintenance-total-count').text(resetTotal);

				if (resetTotal === 0) {
					appendTerminal('[Reset Store] No hay registros que eliminar en WooCommerce.', 'success-line');
					$('#maintenance-status-msg').text('No se encontraron registros para eliminar en la tienda.');
					$('#maintenance-progress-spinner').removeClass('is-active');
					$('#maintenance-progress-badge').removeClass('maintenance-badge-running').addClass('maintenance-badge-done').text('TIENDA VACÍA');
					$('#maintenance-progress-percentage').text('100%');
					$('#maintenance-progress-bar-fill').css('width', '100%');
					resetResetUI();
					return;
				}

				appendTerminal(`[Reset Store] Total de registros a eliminar de WooCommerce: ${resetTotal}. Iniciando vaciado por lotes...`, 'error-line');
				$('#maintenance-status-msg').text(`Iniciando vaciado de ${resetTotal} elementos...`);
				runResetBatch();
				return;
			}

			const currentEntity = pendingQueries.shift();
			$.ajax({
				url: prestashowoo_ajax.ajax_url,
				type: 'POST',
				data: {
					action: 'prestashowoo_reset_store_data',
					security: prestashowoo_ajax.nonce,
					entity: currentEntity,
					init: 1
				},
				dataType: 'json',
				success: function(response) {
					if (response.success && response.data.total) {
						totalSum += parseInt(response.data.total) || 0;
					}
					fetchNextTotal();
				},
				error: function() {
					fetchNextTotal();
				}
			});
		}

		fetchNextTotal();
	}

	function runResetBatch() {
		if (resetQueue.length === 0) {
			finishReset();
			return;
		}

		const currentEntity = resetQueue[0];
		appendTerminal(`[Reset Store] Vaciando lote de "${currentEntity}" de WooCommerce...`, 'error-line');
		$('#maintenance-status-msg').text(`Vaciando lote de "${currentEntity}"...`);

		$.ajax({
			url: prestashowoo_ajax.ajax_url,
			type: 'POST',
			data: {
				action: 'prestashowoo_reset_store_data',
				security: prestashowoo_ajax.nonce,
				entity: currentEntity
			},
			dataType: 'json',
			success: function(response) {
				if (response.success) {
					const data = response.data;
					resetProcessed += data.deleted;
					$('#stat-processed').text(resetProcessed);
					$('#maintenance-processed-count').text(resetProcessed);

					let percentage = 0;
					if (resetTotal > 0) {
						percentage = Math.round((resetProcessed / resetTotal) * 100);
						if (percentage > 100) percentage = 100;
					}
					updateProgressBar(percentage);
					$('#maintenance-progress-percentage').text(percentage + '%');
					$('#maintenance-progress-bar-fill').css('width', percentage + '%');

					if (data.done) {
						appendTerminal(`[Reset Store] Finalizado el vaciado completo de la entidad: ${currentEntity}`, 'success-line');
						resetQueue.shift(); // Move to next
					}
					
					setTimeout(runResetBatch, 300);
				} else {
					appendTerminal('[Error] El lote de vaciado falló: ' + response.data.message, 'error-line');
					$('#maintenance-status-msg').html('<span style="color:#dc2626; font-weight:600;">Error: ' + response.data.message + '</span>');
					$('#maintenance-progress-spinner').removeClass('is-active');
					$('#maintenance-progress-badge').removeClass('maintenance-badge-running').addClass('maintenance-badge-error').text('ERROR');
					resetResetUI();
				}
			},
			error: function() {
				appendTerminal('[Error] La petición de vaciado de lote ha fallado.', 'error-line');
				$('#maintenance-status-msg').html('<span style="color:#dc2626; font-weight:600;">Error en la petición AJAX de vaciado.</span>');
				$('#maintenance-progress-spinner').removeClass('is-active');
				$('#maintenance-progress-badge').removeClass('maintenance-badge-running').addClass('maintenance-badge-error').text('ERROR');
				resetResetUI();
			}
		});
	}

	function finishReset() {
		resetResetUI();
		appendTerminal('[Reset Store] Vaciado total de WooCommerce completado con éxito.', 'success-line');
		$('#maintenance-status-msg').html('<span style="color:#15803d; font-weight:600;">✓ Vaciado total completado con éxito. Registros eliminados: ' + resetProcessed + '</span>');
		$('#maintenance-progress-spinner').removeClass('is-active');
		$('#maintenance-progress-badge').removeClass('maintenance-badge-running').addClass('maintenance-badge-done').text('COMPLETADO');
		$('#maintenance-progress-percentage').text('100%');
		$('#maintenance-progress-bar-fill').css('width', '100%');
		retrieveCatalogStats();
	}

	function resetResetUI() {
		$('.purge-trigger-btn, .reset-trigger-btn').prop('disabled', false).css('opacity', '1');
		if (resetOriginBtn && resetOriginBtn.data('orig-html')) {
			resetOriginBtn.html(resetOriginBtn.data('orig-html'));
		}
		$startBtn.prop('disabled', false);
		$testConnBtn.prop('disabled', false);
		$form.find('input, select, button').prop('disabled', false);
		$('.checkbox-group-panel input').prop('disabled', false);
		$('#prestashowoo-settings-form #import_images, #prestashowoo-settings-form #sync_active_only').prop('disabled', false);
		$('#stat-status-text').removeClass('status-running').addClass('status-done').text('COMPLETED');
		updateProgressBar(100);
	}

	/**
	 * GLOBAL CONFIGURATION: Import store settings, taxes, cms pages, and carriers.
	 */
	$('#prestashowoo-import-global-btn').on('click', function(e) {
		e.preventDefault();
		const $btn = $(this);

		const storeInfo = $('#import_store_info').prop('checked') ? 1 : 0;
		const taxes     = $('#import_taxes_rates').prop('checked') ? 1 : 0;
		const cms       = $('#import_cms_pages').prop('checked') ? 1 : 0;
		const carriers  = $('#import_carriers').prop('checked') ? 1 : 0;

		if (storeInfo === 0 && taxes === 0 && cms === 0 && carriers === 0) {
			alert('Por favor, selecciona al menos un elemento para importar.');
			return;
		}

		$btn.prop('disabled', true).css('opacity', '0.5');

		// Switch to migration tab to show console terminal and progress bar
		$('.prestashowoo-tabs-nav a[data-tab="tab-migration"]').trigger('click');

		// UI transitions.
		$startBtn.prop('disabled', true);
		$testConnBtn.prop('disabled', true);
		$form.find('input, select, button').prop('disabled', true);
		$('.checkbox-group-panel input').prop('disabled', true);
		$('#prestashowoo-settings-form #import_images, #prestashowoo-settings-form #sync_active_only').prop('disabled', true);
		$('#stat-status-text').removeClass('status-idle status-done').addClass('status-running').text('CONFIGURING');

		updateProgressBar(0);
		$('#stat-processed').text('0');
		$('#stat-target-total').text('1');
		
		appendTerminal('[System] Iniciando importación de configuración global...', 'system-line');

		$.ajax({
			url: prestashowoo_ajax.ajax_url,
			type: 'POST',
			data: {
				action: 'prestashowoo_import_global_config',
				security: prestashowoo_ajax.nonce,
				store_info: storeInfo,
				taxes: taxes,
				cms: cms,
				carriers: carriers
			},
			dataType: 'json',
			success: function(response) {
				$btn.prop('disabled', false).css('opacity', '1');
				resetGlobalConfigUI();

				if (response.success && response.data.logs) {
					response.data.logs.forEach(function(line) {
						let cls = 'success-line';
						if (line.indexOf('[Error]') !== -1) {
							cls = 'error-line';
						} else if (line.indexOf('[Warning]') !== -1) {
							cls = 'warning-line';
						} else if (line.indexOf('[System]') !== -1) {
							cls = 'system-line';
						}
						appendTerminal(line, cls);
					});
					appendTerminal('[System] Importación de configuración global completada con éxito.', 'success-line');
					updateProgressBar(100);
					$('#stat-processed').text('1');
					
					// Reload stats after general settings might have changed currency or default options
					retrieveCatalogStats();
				} else {
					appendTerminal('[Error] La importación falló: ' + (response.data.message || 'Error desconocido'), 'error-line');
				}
			},
			error: function() {
				$btn.prop('disabled', false).css('opacity', '1');
				resetGlobalConfigUI();
				appendTerminal('[Error] La petición de configuración global ha fallado.', 'error-line');
			}
		});
	});

	function resetGlobalConfigUI() {
		$startBtn.prop('disabled', false);
		$testConnBtn.prop('disabled', false);
		$form.find('input, select, button').prop('disabled', false);
		$('.checkbox-group-panel input').prop('disabled', false);
		$('#prestashowoo-settings-form #import_images, #prestashowoo-settings-form #sync_active_only').prop('disabled', false);
		$('#stat-status-text').removeClass('status-running').addClass('status-done').text('COMPLETED');
	}
});
