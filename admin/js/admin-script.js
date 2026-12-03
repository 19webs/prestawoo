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

		checkForCheckpoint();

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
	 * RESILIENCE & CHECKPOINT ENGINE
	 */
	const CHECKPOINT_STORAGE_KEY = 'prestashowoo_sync_checkpoint';
	let retryCount = 0;
	const MAX_RETRIES = 5;
	const RETRY_DELAY_SECS = 5;
	let retryCountdownTimer = null;

	function getStoredCheckpoint() {
		try {
			const local = localStorage.getItem(CHECKPOINT_STORAGE_KEY);
			if (local) {
				const parsed = JSON.parse(local);
				if (parsed && parsed.status === 'in_progress') {
					return parsed;
				}
			}
		} catch (e) {}

		if (window.prestashowoo_ajax && prestashowoo_ajax.checkpoint) {
			if (prestashowoo_ajax.checkpoint.status === 'in_progress') {
				return prestashowoo_ajax.checkpoint;
			}
		}
		return null;
	}

	function saveCheckpoint(data) {
		data.status = 'in_progress';
		data.timestamp = Date.now();
		try {
			localStorage.setItem(CHECKPOINT_STORAGE_KEY, JSON.stringify(data));
		} catch (e) {}

		$.ajax({
			url: prestashowoo_ajax.ajax_url,
			type: 'POST',
			data: {
				action: 'prestashowoo_save_checkpoint',
				security: prestashowoo_ajax.nonce,
				checkpoint_json: JSON.stringify(data)
			},
			dataType: 'json'
		});
	}

	function clearCheckpoint() {
		try {
			localStorage.removeItem(CHECKPOINT_STORAGE_KEY);
		} catch (e) {}
		if (window.prestashowoo_ajax) {
			prestashowoo_ajax.checkpoint = null;
		}
		$('#sync-resume-banner').slideUp(200);

		$.ajax({
			url: prestashowoo_ajax.ajax_url,
			type: 'POST',
			data: {
				action: 'prestashowoo_clear_checkpoint',
				security: prestashowoo_ajax.nonce
			},
			dataType: 'json'
		});
	}

	function checkForCheckpoint() {
		const cp = getStoredCheckpoint();
		if (!cp || cp.status !== 'in_progress' || !cp.queue || cp.queue.length === 0) {
			$('#sync-resume-banner').hide();
			return;
		}

		const entityLabels = {
			brands: 'Marcas',
			categories: 'Categorías',
			products: 'Productos',
			customers: 'Clientes',
			orders: 'Pedidos'
		};

		const currentEnt = cp.entity || cp.queue[cp.currentQueueIndex] || 'registros';
		const entLabel = entityLabels[currentEnt] || currentEnt;
		const entTotal = (cp.stats && cp.stats[currentEnt]) ? cp.stats[currentEnt] : '?';
		const percent = cp.targetTotalCount > 0 ? Math.round((cp.processedCount / cp.targetTotalCount) * 100) : 0;

		$('#sync-resume-details').html(
			`Se interrumpió en <strong>${entLabel}</strong> (lote en elemento <strong>${cp.currentOffset}</strong> de ${entTotal}). ` +
			`Progreso acumulado: <strong>${cp.processedCount}</strong> de <strong>${cp.targetTotalCount}</strong> (${percent}%).`
		);

		updateProgressBar(percent);
		$('#stat-processed').text(cp.processedCount);
		$('#stat-target-total').text(cp.targetTotalCount);
		$('#stat-status-text').removeClass('status-running status-done').addClass('status-idle').text('INTERRUPTED');

		$('#sync-resume-banner').slideDown(250);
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

					// Check if a sync checkpoint was waiting to be resumed
					checkForCheckpoint();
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
	 * RESUME Button Click Handler.
	 */
	$('#prestashowoo-resume-btn').on('click', function() {
		const cp = getStoredCheckpoint();
		if (!cp) return;

		queue = cp.queue || [];
		currentQueueIndex = cp.currentQueueIndex || 0;
		currentOffset = cp.currentOffset || 0;
		processedCount = cp.processedCount || 0;
		targetTotalCount = cp.targetTotalCount || 0;
		importImagesActive = cp.importImages !== undefined ? cp.importImages : true;
		syncActiveOnly = cp.syncActiveOnly !== undefined ? cp.syncActiveOnly : false;
		
		// Batch size can be re-read from input to allow lowering it if the server was timing out
		batchSize = parseInt($('#prestashowoo-settings-form #batch_size').val()) || cp.batchSize || 10;
		if (cp.stats) {
			stats = $.extend(stats, cp.stats);
		}

		isRunning = true;
		retryCount = 0;

		$('#sync-resume-banner').slideUp(200);

		// UI transitions.
		$startBtn.prop('disabled', true);
		$pauseBtn.prop('disabled', false);
		$testConnBtn.prop('disabled', true);
		$form.find('input, select, button').prop('disabled', true);
		$('.checkbox-group-panel input').prop('disabled', true);
		$('#prestashowoo-settings-form #import_images, #prestashowoo-settings-form #sync_active_only').prop('disabled', true);

		$('#stat-target-total').text(targetTotalCount);
		$('#stat-processed').text(processedCount);
		$('#stat-status-text').removeClass('status-idle status-done status-retry').addClass('status-running').text('RESUMING');
		setConnectionStatus('syncing', 'Reanudando sincronización...');

		const entityLabels = {
			brands: 'Marcas',
			categories: 'Categorías',
			products: 'Productos',
			customers: 'Clientes',
			orders: 'Pedidos'
		};
		const currentEnt = queue[currentQueueIndex] || 'datos';
		const currentLabel = entityLabels[currentEnt] || currentEnt;

		appendTerminal(`[Resume Bridge] Reanudando sincronización desde punto de control: "${currentLabel}" (offset ${currentOffset})...`, 'system-line');
		appendTerminal(`[Resume Bridge] Progreso previo restaurado: ${processedCount} / ${targetTotalCount} registros.`, 'system-line');

		runBatchMigration();
	});

	/**
	 * DISCARD Checkpoint Button Click Handler.
	 */
	$('#prestashowoo-discard-checkpoint-btn').on('click', function() {
		if (!confirm('¿Estás seguro de descartar el punto de restauración? La próxima sincronización comenzará desde cero.')) {
			return;
		}
		clearCheckpoint();
		updateProgressBar(0);
		$('#stat-processed').text(0);
		$('#stat-status-text').removeClass('status-running status-retry').addClass('status-idle').text('IDLE');
		appendTerminal('[System] Punto de restauración descartado. Listo para iniciar nueva sincronización.', 'system-line');
	});

	/**
	 * START Sincronización button.
	 */
	$startBtn.on('click', function() {
		if (isRunning) return;

		// If a previous checkpoint exists, confirm overwrite
		const existingCp = getStoredCheckpoint();
		if (existingCp) {
			if (!confirm('Se ha detectado un punto de restauración previo. Si inicias una nueva sincronización se descartará el punto anterior y comenzará desde cero.\n\n¿Deseas descartar y empezar desde cero?')) {
				return;
			}
			clearCheckpoint();
		}

		// Read checkbox values before disabling inputs using scoped selectors and prop()
		const $importImagesCheckbox = $('#prestashowoo-settings-form #import_images');
		const $syncActiveCheckbox = $('#prestashowoo-settings-form #sync_active_only');

		importImagesActive = $importImagesCheckbox.length ? $importImagesCheckbox.prop('checked') : true;
		syncActiveOnly = $syncActiveCheckbox.length ? $syncActiveCheckbox.prop('checked') : false;

		// Build selective execution queue pipeline (order: brands first, then categories, then products, then customers, then orders).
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
		retryCount = 0;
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
		$('#stat-status-text').removeClass('status-idle status-done status-retry').addClass('status-running').text('RUNNING');
		setConnectionStatus('syncing', 'Syncing catalog...');
		
		updateProgressBar(0);
		appendTerminal('[System] Starting queue sync bridge...', 'system-line');

		// Save initial checkpoint
		saveCheckpoint({
			queue: queue,
			currentQueueIndex: currentQueueIndex,
			entity: queue[0],
			currentOffset: 0,
			processedCount: 0,
			targetTotalCount: targetTotalCount,
			stats: stats,
			batchSize: batchSize,
			importImages: importImagesActive,
			syncActiveOnly: syncActiveOnly,
			dateFrom: $('#prestashowoo-settings-form #date_from_filter').val(),
			dateTo: $('#prestashowoo-settings-form #date_to_filter').val()
		});

		// Execute queue pipeline.
		runBatchMigration();
	});

	/**
	 * PAUSE button.
	 */
	$pauseBtn.on('click', function() {
		if (!isRunning) return;
		
		isRunning = false;
		if (retryCountdownTimer) {
			clearInterval(retryCountdownTimer);
			retryCountdownTimer = null;
		}
		$pauseBtn.prop('disabled', true);
		$('#stat-status-text').removeClass('status-running status-retry').addClass('status-idle').text('PAUSING');
		appendTerminal('[System] Suspendiendo procesamiento tras el lote actual...', 'warning-line');

		// Persist checkpoint on pause so the user can close the browser safely
		if (queue.length > 0 && currentQueueIndex < queue.length) {
			saveCheckpoint({
				queue: queue,
				currentQueueIndex: currentQueueIndex,
				entity: queue[currentQueueIndex],
				currentOffset: currentOffset,
				processedCount: processedCount,
				targetTotalCount: targetTotalCount,
				stats: stats,
				batchSize: batchSize,
				importImages: importImagesActive,
				syncActiveOnly: syncActiveOnly,
				dateFrom: $('#prestashowoo-settings-form #date_from_filter').val(),
				dateTo: $('#prestashowoo-settings-form #date_to_filter').val()
			});
		}
	});

	/**
	 * Execution engine: Sequential Batch importer with Auto-Retry & Checkpointing.
	 */
	function runBatchMigration() {
		if (!isRunning) {
			$('#stat-status-text').removeClass('status-running status-retry').addClass('status-idle').text('PAUSED');
			setConnectionStatus('online', 'PrestaShop Connection: Connected');
			$startBtn.prop('disabled', false);
			$testConnBtn.prop('disabled', false);
			$form.find('input, select, button').prop('disabled', false);
			$('.checkbox-group-panel input').prop('disabled', false);
			$('#import_images, #sync_active_only').prop('disabled', false);
			appendTerminal('[System] Sincronización pausada. Puedes reanudar en cualquier momento.', 'warning-line');
			checkForCheckpoint();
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

		function handleBatchFailure(errorMessage) {
			if (!isRunning) return;

			if (retryCount < MAX_RETRIES) {
				retryCount++;
				const remainingSecs = RETRY_DELAY_SECS;
				appendTerminal(`[Alerta Red/Timeout] Conexión interrumpida (${errorMessage}). Reintentando lote de "${entity}" (offset ${currentOffset}) en ${remainingSecs}s... [Intento ${retryCount} de ${MAX_RETRIES}]`, 'warning-line');
				$('#stat-status-text').removeClass('status-running status-idle').addClass('status-retry').text(`RETRYING (${retryCount}/${MAX_RETRIES})`);
				setConnectionStatus('syncing', `Reintentando en ${remainingSecs}s (${retryCount}/${MAX_RETRIES})...`);

				let countdown = remainingSecs;
				if (retryCountdownTimer) clearInterval(retryCountdownTimer);
				retryCountdownTimer = setInterval(function() {
					countdown--;
					if (countdown > 0) {
						setConnectionStatus('syncing', `Reintentando en ${countdown}s (${retryCount}/${MAX_RETRIES})...`);
					} else {
						clearInterval(retryCountdownTimer);
						retryCountdownTimer = null;
						if (isRunning) {
							runBatchMigration();
						}
					}
				}, 1000);
				return;
			}

			// Max retries exceeded
			appendTerminal(`[Error Crítico] Conexión perdida tras ${MAX_RETRIES} intentos consecutivos. Guardando punto de control seguro en "${entity}" (offset ${currentOffset}).`, 'error-line');
			saveCheckpoint({
				queue: queue,
				currentQueueIndex: currentQueueIndex,
				entity: entity,
				currentOffset: currentOffset,
				processedCount: processedCount,
				targetTotalCount: targetTotalCount,
				stats: stats,
				batchSize: batchSize,
				importImages: importImagesActive,
				syncActiveOnly: syncActiveOnly,
				dateFrom: dateFromVal,
				dateTo: dateToVal
			});
			resetControlUI();
			checkForCheckpoint();
		}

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
					retryCount = 0; // Reset retry counter on successful batch!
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

					let nextQueueIndex = currentQueueIndex;
					let nextOffset = currentOffset;

					if (data.done || data.processed_count === 0) {
						appendTerminal(`[System] Finalizada la fase de entidad: ${entity}`, 'system-line');
						nextQueueIndex++;
						nextOffset = 0;
					} else {
						nextOffset += batchSize;
					}

					currentQueueIndex = nextQueueIndex;
					currentOffset = nextOffset;

					// Checkpoint persistence after every single batch
					saveCheckpoint({
						queue: queue,
						currentQueueIndex: currentQueueIndex,
						entity: queue[currentQueueIndex] || entity,
						currentOffset: currentOffset,
						processedCount: processedCount,
						targetTotalCount: targetTotalCount,
						stats: stats,
						batchSize: batchSize,
						importImages: importImagesActive,
						syncActiveOnly: syncActiveOnly,
						dateFrom: dateFromVal,
						dateTo: dateToVal
					});

					setTimeout(runBatchMigration, 500);
				} else {
					appendTerminal('[Error] El lote reportó fallo: ' + response.data.message, 'error-line');
					handleBatchFailure(response.data.message || 'Error en ejecución de lote');
				}
			},
			error: function(xhr, status, error) {
				handleBatchFailure(error || status || 'Corte de conexión AJAX');
			}
		});
	}

	/**
	 * Concludes migration.
	 */
	function finishMigration() {
		isRunning = false;
		if (retryCountdownTimer) {
			clearInterval(retryCountdownTimer);
			retryCountdownTimer = null;
		}

		clearCheckpoint(); // Fully completed, clear any active checkpoint!

		$startBtn.prop('disabled', true);
		$pauseBtn.prop('disabled', true);
		$testConnBtn.prop('disabled', false);
		$form.find('input, select, button').prop('disabled', false);
		$('.checkbox-group-panel input').prop('disabled', false);
		$('#import_images, #sync_active_only').prop('disabled', false);

		$('#stat-status-text').removeClass('status-running status-idle status-retry').addClass('status-done').text('COMPLETED');
		setConnectionStatus('online', 'PrestaShop Connection: Fully Synced');
		updateProgressBar(100);
		
		appendTerminal('[System] Sync bridge pipeline finished successfully!', 'success-line');
	}

	/**
	 * Soft reset on errors.
	 */
	function resetControlUI() {
		isRunning = false;
		if (retryCountdownTimer) {
			clearInterval(retryCountdownTimer);
			retryCountdownTimer = null;
		}
		$startBtn.prop('disabled', false);
		$pauseBtn.prop('disabled', true);
		$testConnBtn.prop('disabled', false);
		$form.find('input, select, button').prop('disabled', false);
		$('.checkbox-group-panel input').prop('disabled', false);
		$('#import_images, #sync_active_only').prop('disabled', false);
		$('#stat-status-text').removeClass('status-running status-done').addClass('status-idle').text('INTERRUPTED');
		setConnectionStatus('offline', 'Sync interrupted');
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

	// ==========================================
	// UNIFIED CSV EXPORT HANDLERS
	// ==========================================

	// Selector to switch between panels
	$('#export_entity_selector').on('change', function() {
		const val = $(this).val();
		$('.export-entity-panel').hide();
		if (val === 'products') {
			$('#export-panel-products').show();
			if ($('#prod-stat-total').text() === '—') {
				countProducts();
			}
		} else if (val === 'invoices') {
			$('#export-panel-invoices').show();
			if ($('#inv-stat-count').text() === '—') {
				countInvoices();
			}
		} else if (val === 'orders') {
			$('#export-panel-orders').show();
			if ($('#ord-stat-count').text() === '—') {
				countOrders();
			}
		}
	});

	// --- 1. PRODUCTS EXPORT ---
	function countProducts() {
		const $btn = $('#btn-count-products');
		$btn.prop('disabled', true).css('opacity', '0.7');
		$('#prod-stat-total').text('...');
		$('#prod-stat-active').text('...');
		$('#prod-stat-combs').text('...');
		$('#prod-stat-stock').text('...');

		$.ajax({
			url: prestashowoo_ajax.ajax_url,
			type: 'POST',
			data: {
				action: 'prestashowoo_count_products_export',
				security: prestashowoo_ajax.nonce
			},
			success: function(response) {
				$btn.prop('disabled', false).css('opacity', '1');
				if (response.success && response.data) {
					$('#prod-stat-total').text(response.data.total_products);
					$('#prod-stat-active').text(response.data.active_products);
					$('#prod-stat-combs').text(response.data.total_combinations);
					$('#prod-stat-stock').text(response.data.total_stock);
				} else {
					$('#prod-stat-total').text('0');
					$('#prod-stat-active').text('0');
					$('#prod-stat-combs').text('0');
					$('#prod-stat-stock').text('0');
				}
			},
			error: function() {
				$btn.prop('disabled', false).css('opacity', '1');
				$('#prod-stat-total').text('Error');
				$('#prod-stat-active').text('—');
				$('#prod-stat-combs').text('—');
				$('#prod-stat-stock').text('—');
			}
		});
	}

	$('#btn-count-products').on('click', function(e) {
		e.preventDefault();
		countProducts();
	});

	$('#btn-download-products-csv').on('click', function(e) {
		e.preventDefault();
		const baseUrl = $(this).data('base-url');
		const activeOnly = $('#product_export_active_only').is(':checked') ? 1 : 0;
		const includeCombs = $('#product_export_include_combinations').is(':checked') ? 1 : 0;

		let url = baseUrl;
		url += '&active_only=' + activeOnly;
		url += '&include_combinations=' + includeCombs;

		window.location.href = url;
	});

	// --- 2. INVOICES EXPORT ---
	function countInvoices() {
		const $btn = $('#btn-count-invoices');
		const from = $('#invoice_date_from').val();
		const to = $('#invoice_date_to').val();

		$btn.prop('disabled', true).css('opacity', '0.7');
		$('#inv-stat-count').text('...');
		$('#inv-stat-base').text('...');
		$('#inv-stat-iva').text('...');
		$('#inv-stat-grand').text('...');

		$.ajax({
			url: prestashowoo_ajax.ajax_url,
			type: 'POST',
			data: {
				action: 'prestashowoo_count_invoices',
				security: prestashowoo_ajax.nonce,
				date_from: from,
				date_to: to
			},
			success: function(response) {
				$btn.prop('disabled', false).css('opacity', '1');
				if (response.success && response.data) {
					$('#inv-stat-count').text(response.data.total);
					$('#inv-stat-base').text(response.data.base_total_formatted);
					$('#inv-stat-iva').text(response.data.iva_total_formatted);
					$('#inv-stat-grand').text(response.data.grand_total_formatted);

					if (response.data.global_total > 0 && response.data.global_min_date && response.data.global_max_date) {
						$('#inv-global-range-badge')
							.html('<strong>Histórico en PrestaShop:</strong> ' + response.data.global_total + ' facturas (' + response.data.global_min_date + ' al ' + response.data.global_max_date + ')')
							.show();
					}
				} else {
					$('#inv-stat-count').text('0');
					$('#inv-stat-base').text('0,00 €');
					$('#inv-stat-iva').text('0,00 €');
					$('#inv-stat-grand').text('0,00 €');
				}
			},
			error: function() {
				$btn.prop('disabled', false).css('opacity', '1');
				$('#inv-stat-count').text('Error');
				$('#inv-stat-base').text('—');
				$('#inv-stat-iva').text('—');
				$('#inv-stat-grand').text('—');
			}
		});
	}

	$('#btn-count-invoices').on('click', function(e) {
		e.preventDefault();
		countInvoices();
	});

	$('#btn-invoices-all-history').on('click', function(e) {
		e.preventDefault();
		$('#invoice_date_from').val('');
		$('#invoice_date_to').val('');
		countInvoices();
	});

	$('.invoice-date-input').on('change', function() {
		countInvoices();
	});

	$('#btn-download-invoices-csv').on('click', function(e) {
		e.preventDefault();
		const baseUrl = $(this).data('base-url');
		const from = $('#invoice_date_from').val();
		const to = $('#invoice_date_to').val();

		let url = baseUrl;
		if (from) {
			url += '&date_from=' + encodeURIComponent(from);
		}
		if (to) {
			url += '&date_to=' + encodeURIComponent(to);
		}

		window.location.href = url;
	});

	// --- 3. ORDERS EXPORT ---
	function countOrders() {
		const $btn = $('#btn-count-orders');
		const from = $('#order_date_from').val();
		const to = $('#order_date_to').val();

		$btn.prop('disabled', true).css('opacity', '0.7');
		$('#ord-stat-count').text('...');
		$('#ord-stat-sales').text('...');
		$('#ord-stat-shipping').text('...');
		$('#ord-stat-discounts').text('...');

		$.ajax({
			url: prestashowoo_ajax.ajax_url,
			type: 'POST',
			data: {
				action: 'prestashowoo_count_orders_export',
				security: prestashowoo_ajax.nonce,
				date_from: from,
				date_to: to
			},
			success: function(response) {
				$btn.prop('disabled', false).css('opacity', '1');
				if (response.success && response.data) {
					$('#ord-stat-count').text(response.data.total);
					$('#ord-stat-sales').text(response.data.total_sales_formatted);
					$('#ord-stat-shipping').text(response.data.total_shipping_formatted);
					$('#ord-stat-discounts').text(response.data.total_discounts_formatted);

					if (response.data.global_total > 0 && response.data.global_min_date && response.data.global_max_date) {
						$('#ord-global-range-badge')
							.html('<strong>Histórico en PrestaShop:</strong> ' + response.data.global_total + ' pedidos (' + response.data.global_min_date + ' al ' + response.data.global_max_date + ')')
							.show();
					}
				} else {
					$('#ord-stat-count').text('0');
					$('#ord-stat-sales').text('0,00 €');
					$('#ord-stat-shipping').text('0,00 €');
					$('#ord-stat-discounts').text('0,00 €');
				}
			},
			error: function() {
				$btn.prop('disabled', false).css('opacity', '1');
				$('#ord-stat-count').text('Error');
				$('#ord-stat-sales').text('—');
				$('#ord-stat-shipping').text('—');
				$('#ord-stat-discounts').text('—');
			}
		});
	}

	$('#btn-count-orders').on('click', function(e) {
		e.preventDefault();
		countOrders();
	});

	$('#btn-orders-all-history').on('click', function(e) {
		e.preventDefault();
		$('#order_date_from').val('');
		$('#order_date_to').val('');
		countOrders();
	});

	$('.order-date-input').on('change', function() {
		countOrders();
	});

	$('#btn-download-orders-csv').on('click', function(e) {
		e.preventDefault();
		const baseUrl = $(this).data('base-url');
		const from = $('#order_date_from').val();
		const to = $('#order_date_to').val();

		let url = baseUrl;
		if (from) {
			url += '&date_from=' + encodeURIComponent(from);
		}
		if (to) {
			url += '&date_to=' + encodeURIComponent(to);
		}

		window.location.href = url;
	});

	// Trigger calculation when clicking the tab
	$('.prestashowoo-tabs-nav a[data-tab="tab-invoices"]').on('click', function() {
		const currentEntity = $('#export_entity_selector').val();
		if (currentEntity === 'products' && $('#prod-stat-total').text() === '—') {
			countProducts();
		} else if (currentEntity === 'invoices' && $('#inv-stat-count').text() === '—') {
			countInvoices();
		} else if (currentEntity === 'orders' && $('#ord-stat-count').text() === '—') {
			countOrders();
		}
	});

	// GitHub Updater: Manual version check via AJAX in header
	$(document).on('click', '#prestashowoo_force_update_check_btn', function(e) {
		e.preventDefault();
		const $btn = $(this);
		if ($btn.hasClass('disabled')) {
			return;
		}
		const $statusText = $('#prestashowoo_updater_widget_status');
		const $actionContainer = $('#prestashowoo_updater_widget_action');

		$btn.addClass('disabled').text('Comprobando...');

		$.ajax({
			url: prestashowoo_ajax.ajax_url,
			type: 'POST',
			dataType: 'json',
			data: {
				action: 'prestashowoo_force_update_check',
				security: prestashowoo_ajax.nonce
			},
			success: function(response) {
				if (response && response.success && response.data) {
					const data = response.data;
					if (data.has_update) {
						$statusText.html(
							'<span class="updater-status-update-title">¡Nueva versión disponible!</span>' +
							'Última versión: <strong>v' + data.new_version + '</strong>'
						);
						$actionContainer.html(
							'<a href="' + data.update_url + '" class="button button-primary updater-btn-upgrade">' +
								'Actualizar ahora' +
							'</a>'
						);
					} else {
						$statusText.html(
							'<span class="updater-status-ok">' +
								'<span class="updater-dot-ok"></span>' +
								'Plugin actualizado (v' + data.current_version + ')' +
							'</span>'
						);
						$btn.removeClass('disabled').text('Comprobar versión');
						alert('Tu plugin PrestaWoo Migration PRO ya está actualizado a la última versión disponible (v' + data.current_version + ').');
					}
				} else {
					const errMsg = (response && response.data && response.data.message) ? response.data.message : 'No se pudo comprobar en GitHub.';
					$statusText.html('<span style="color:#b45309; font-weight:600;">' + errMsg + '</span>');
					$btn.removeClass('disabled').text('Comprobar versión');
				}
			},
			error: function() {
				$btn.removeClass('disabled').text('Comprobar versión');
				alert('Error de conexión con el servidor.');
			}
		});
	});
});
