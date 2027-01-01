<?php
namespace PontifexOI\Admin;

// Prevent direct access to the file.
defined('ABSPATH') || exit;

/**
 * Handles all administrative-side functionality of the plugin.
 */
class Admin {
	private static $instance = null;

	/**
	 * Get the singleton instance of the class.
	 *
	 * @return self
	 */
	public static function get_instance() {
		if (self::$instance === null) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Class constructor.
	 * Hooks into WordPress actions.
	 */
	private function __construct() {
		add_action('admin_menu', [$this, 'register_menu']);
		add_action('admin_init', [$this, 'register_settings']);
		add_action('admin_notices', [$this, 'render_reconciliation_notice']);
		add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);

		// Register AJAX handlers for authenticated users (wp_ajax_)
		add_action('wp_ajax_pontifex_oi_fetch_soap_data', 'pontifex_oi_fetch_soap_data_handler');
		// Gebruikt de class methode voor de inzendingen AJAX handler
		add_action('wp_ajax_pontifex_oi_fetch_submissions', [__CLASS__, 'ajax_fetch_submissions']);
		add_action('admin_post_pontifex_oi_export_submissions', [$this, 'export_submissions']);
	}

	/**
	 * Notify authorized admins when payments require reconciliation.
	 */
	public function render_reconciliation_notice(): void {
		if (!current_user_can('manage_options')) {
			return;
		}
		$screen = function_exists('get_current_screen') ? get_current_screen() : null;
		if (!$screen || strpos((string) $screen->id, 'pontifex_oi') === false) {
			return;
		}
		global $wpdb;
		$reconciliation_like = $wpdb->esc_like('pontifex_reconciliation_') . '%';
		$review_like = $wpdb->esc_like('pontifex_review_') . '%';
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$reconciliation_like,
				$review_like
			)
		);
		$index_status = get_option('pontifex_oi_order_index_checked', '');
		if (in_array($index_status, ['needs_migration', 'needs_review'], true)) {
			echo '<div class="notice notice-error"><p>';
			esc_html_e('Pontifex: unieke betaal-ID-index ontbreekt of oude dubbele inschrijvingen blokkeren de migratie. Maak eerst een databaseback-up en herstel dit op staging.', 'pontifex-oi');
			echo '</p></div>';
		}
		if ($count > 0) {
			printf(
				'<div class="notice notice-warning"><p>%s</p></div>',
				esc_html(sprintf(
					/* translators: %d: number of payments requiring administrator review */
					_n('%d Pontifex-betaling vereist handmatige controle.', '%d Pontifex-betalingen vereisen handmatige controle.', $count, 'pontifex-oi'),
					$count
				))
			);
		}
	}

	/**
	 * Registers the main and submenu pages for the plugin.
	 */
	public function register_menu() {
		// Main menu item
		add_menu_page(
			__('Pontifex OI', 'pontifex-oi'),
			__('Pontifex OI', 'pontifex-oi'),
			'manage_options',
			'pontifex_oi_main',
			[$this, 'mollie_settings_page'], // Set the Mollie page as the default
			'dashicons-awards',
			60
		);

		// Submenu for Mollie & Webhook settings (main page)
		add_submenu_page(
			'pontifex_oi_main',
			__('Mollie & Webhook', 'pontifex-oi'),
			__('Mollie & Webhook', 'pontifex-oi'),
			'manage_options',
			'pontifex_oi_main',
			[$this, 'mollie_settings_page']
		);

		// Submenu for SOAP settings
		add_submenu_page(
			'pontifex_oi_main',
			__('SOAP-instellingen', 'pontifex-oi'),
			__('SOAP-instellingen', 'pontifex-oi'),
			'manage_options',
			'pontifex_oi_soap',
			[$this, 'soap_settings_page']
		);

		// Submenu voor Inzendingen (overzicht)
		add_submenu_page(
			'pontifex_oi_main',
			__('Inzendingen', 'pontifex-oi'),
			__('Inzendingen', 'pontifex-oi'),
			'manage_options',
			'pontifex_oi_submissions',
			function () {
				// Zorg dat helper beschikbaar is
				if (!class_exists('\PontifexOI\Helpers\Registrations')) {
					require_once PONTIFEX_OI_PATH . 'includes/helpers/class-registrations.php';
				}
				// NOTE: The function pontifex_oi_order_to_rows must be globally available (defined in submissions-helpers.php or page-submissions.php)
				// We include page-submissions.php here for the UI, which may still define the helper if submissions-helpers.php is not yet available globally.
				include_once PONTIFEX_OI_PATH . 'admin/page-submissions.php';
			}
		);
	}

	/**
	 * Registers all plugin settings.
	 */
	public function register_settings() {
		// Mollie settings
		register_setting('pontifex_oi_mollie_group', 'pontifex_oi_mollie_live_api_key', [
			'sanitize_callback' => 'sanitize_text_field',
		]);
		register_setting('pontifex_oi_mollie_group', 'pontifex_oi_mollie_test_api_key', [
			'sanitize_callback' => 'sanitize_text_field',
		]);

		// ✅ AANPASSING: Gebruik 'integer' type en een strikte 0/1 sanitize_callback.
		register_setting('pontifex_oi_mollie_group', 'pontifex_oi_mollie_test_mode', [
			'type'				=> 'integer',
			'default'			=> 0,
			// Custom sanitize callback om de input naar 1 of 0 te dwingen
			'sanitize_callback' => function ($value) {
				return in_array($value, ['1', 1, true, 'true', 'on', 'yes'], true) ? 1 : 0;
			},
		]);
		
		register_setting('pontifex_oi_mollie_group', 'pontifex_oi_webhook_secret', [
			'sanitize_callback' => 'sanitize_text_field',
		]);

		// SOAP settings
		register_setting('pontifex_oi_soap_group', 'pontifex_oi_soap_url', [
			// Gebruik esc_url_raw voor URL's
			'sanitize_callback' => 'esc_url_raw',
		]);
		register_setting('pontifex_oi_soap_group', 'pontifex_oi_soap_user_id', [
			// Gebruik sanitize_text_field
			'sanitize_callback' => 'sanitize_text_field',
		]);
		register_setting('pontifex_oi_soap_group', 'pontifex_oi_soap_company_id', [
			'sanitize_callback' => 'sanitize_text_field',
		]);
		register_setting('pontifex_oi_soap_group', 'pontifex_oi_soap_hash', [
			'sanitize_callback' => 'sanitize_text_field',
		]);
	}

	/**
	 * Enqueues admin-specific styles and scripts.
	 *
	 * @param string $hook The current admin page.
	 */
	public function enqueue_admin_assets($hook) {
		// DEBUG: Log de huidige hook waarde naar de error log
		if (defined('WP_DEBUG') && WP_DEBUG === true && defined('WP_DEBUG_LOG') && WP_DEBUG_LOG === true) {
			error_log('DEBUG: Current hook = ' . $hook);
		}

		$is_pontifex_page = (
			// Check 1: Simpele string check
			strpos($hook, 'pontifex_oi') !== false ||
			(
				function_exists('get_current_screen') &&
				($screen = get_current_screen()) &&
				(
					// Check 2: Controleren van screen ID
					str_contains($screen->id, 'pontifex_oi') ||
					// Check 3: Expliciete lijst van hooks (deze zijn correct voor je submenu's)
					in_array($hook, [ // Veranderd van $screen->id naar $hook voor de meest accurate vergelijking
						'toplevel_page_pontifex_oi_main',
						'pontifex_oi_main_page_pontifex_oi_soap',
						'pontifex_oi_main_page_pontifex_oi_submissions', // Dit is de verwachte hook voor Inzendingen
					], true)
				)
			)
		);

		if (!$is_pontifex_page) {
			return;
		}

		// Enqueue styles
		wp_enqueue_style(
			'pontifex-oi-shared',
			PONTIFEX_OI_URL . 'assets/css/pontifex-oi-shared.css',
			[],
			PONTIFEX_OI_VERSION
		);

		wp_enqueue_style(
			'pontifex-oi-admin',
			PONTIFEX_OI_URL . 'assets/css/pontifex-oi-admin.css',
			['pontifex-oi-shared'],
			PONTIFEX_OI_VERSION
		);

		// Enqueue scripts
		if (file_exists(PONTIFEX_OI_PATH . 'assets/js/pontifex-oi-admin.js')) {
			wp_enqueue_script(
				'pontifex-oi-admin',
				PONTIFEX_OI_URL . 'assets/js/pontifex-oi-admin.js',
				['jquery'],
				PONTIFEX_OI_VERSION,
				true
			);

			// Pass data to the script (met nonce)
			wp_localize_script('pontifex-oi-admin', 'PontifexOIAdmin', [
				'ajaxUrl' => admin_url('admin-ajax.php'),
				'nonce'	=> wp_create_nonce('pontifex_oi_admin'),
			]);

			// Pass translations / i18n texts for JS
			wp_localize_script('pontifex-oi-admin', 'POI_PRICES_DATA', [
				'i18n' => [
					'loading' => __('Laden...', 'pontifex-oi'),
					'please_wait' => __('Even geduld...', 'pontifex-oi'),
					'no_submissions' => __('Geen inzendingen', 'pontifex-oi'),
					'no_results_found' => __('Er zijn geen resultaten gevonden.', 'pontifex-oi'),
					'error' => __('Fout', 'pontifex-oi'),
					'loading_error_generic' => __('Er is een fout opgetreden bij het laden.', 'pontifex-oi'),
				],
			]);
		}
	}

	/**
	 * Renders the Mollie settings page.
	 */
	public function mollie_settings_page() {
		// De waarde is nu strikt 0 of 1
		$test_mode_value = (int)get_option('pontifex_oi_mollie_test_mode', 0);
		$live_key = esc_attr(get_option('pontifex_oi_mollie_live_api_key', ''));
		$test_key = esc_attr(get_option('pontifex_oi_mollie_test_api_key', ''));
		$test_mode = $test_mode_value === 1 ? 'checked' : '';
		$webhook_secret = esc_attr(get_option('pontifex_oi_webhook_secret', ''));
		?>
		<div class="pontifex-admin-wrap">
			<div class="pontifex-admin-card">
				<?php if (isset($_GET['settings-updated']) && $_GET['settings-updated']) : ?>
					<div id="message" class="updated notice notice-success is-dismissible" style="margin:0 0 0 0 !important; width:89%;">
						<p><?php esc_html_e('Instellingen zijn opgeslagen.', 'pontifex-oi'); ?></p>
					</div>
				<?php endif; ?>
				<form method="post" action="options.php" autocomplete="off">
					<?php settings_fields('pontifex_oi_mollie_group'); ?>
					<div class="pontifex-admin-row">
						<label for="pontifex_oi_mollie_live_api_key" class="pontifex-admin-label"><?php esc_html_e('Live API Key', 'pontifex-oi'); ?></label>
						<div class="pontifex-admin-desc"><?php esc_html_e('Voer hier je live Mollie API key in (begin meestal met live_).', 'pontifex-oi'); ?></div>
						<input type="password" id="pontifex_oi_mollie_live_api_key" name="pontifex_oi_mollie_live_api_key" class="pontifex-admin-input" value="<?php echo $live_key; ?>" />
					</div>

					<div class="pontifex-admin-row">
						<label for="pontifex_oi_mollie_test_api_key" class="pontifex-admin-label"><?php esc_html_e('Test API Key', 'pontifex-oi'); ?></label>
						<div class="pontifex-admin-desc"><?php esc_html_e('Voer hier je test Mollie API key in (begin meestal met test_).', 'pontifex-oi'); ?></div>
						<input type="password" id="pontifex_oi_mollie_test_api_key" name="pontifex_oi_mollie_test_api_key" class="pontifex-admin-input" value="<?php echo $test_key; ?>" />
					</div>

					<div class="pontifex-admin-row pontifex-admin-toggle-row">
						<label for="pontifex_oi_mollie_test_mode" class="pontifex-admin-label" style="margin-bottom:0;"><?php esc_html_e('Testmodus', 'pontifex-oi'); ?></label>
					
						<input type="hidden" name="pontifex_oi_mollie_test_mode" value="0">
					
						<label class="pontifex-toggle-switch<?php echo $test_mode ? ' checked' : ''; ?>">
							<input type="checkbox" id="pontifex_oi_mollie_test_mode" name="pontifex_oi_mollie_test_mode" value="1" style="display:none;" <?php echo $test_mode; ?>>
							<span class="pontifex-toggle-knob"></span>
						</label>
						<span class="pontifex-toggle-label">
							<?php echo $test_mode ? esc_html__('ingeschakeld', 'pontifex-oi') : esc_html__('uitgeschakeld', 'pontifex-oi'); ?>
						</span>
					</div>

					<hr />

					<div class="pontifex-admin-row">
						<label for="pontifex_oi_webhook_secret" class="pontifex-admin-label"><?php esc_html_e('Webhook Secret', 'pontifex-oi'); ?></label>
						<div class="pontifex-admin-desc">
							<?php esc_html_e('Gebruik dit secret als extra beveiliging voor je Mollie-webhooks. Voeg het toe aan je Mollie webhook URL als een querystring (bijv. ?secret=JOUWSECRET) of stuur het als een header X-Pontifex-Secret.', 'pontifex-oi'); ?>
						</div>
						<input type="password" id="pontifex_oi_webhook_secret" name="pontifex_oi_webhook_secret" class="pontifex-admin-input" value="<?php echo $webhook_secret; ?>" />
					</div>

					<button type="submit" class="pontifex-admin-submit"><?php esc_html_e('Opslaan', 'pontifex-oi'); ?></button>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the SOAP settings page by including a separate file.
	 */
	public function soap_settings_page() {
		include_once PONTIFEX_OI_PATH . 'admin/page-soap-settings.php';
	}


	/**
	 * Export up to 5,000 registrations before any admin HTML is rendered.
	 *
	 * Access requires the administrator capability and a request nonce.
	 */
	public function export_submissions(): void {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Je hebt geen toestemming om inschrijvingen te exporteren.', 'pontifex-oi'), '', ['response' => 403]);
		}

		check_admin_referer('pontifex_oi_export_submissions');

		$search = isset($_GET['s']) && is_string($_GET['s'])
			? sanitize_text_field(wp_unslash($_GET['s']))
			: '';
		$orderby = isset($_GET['orderby']) && is_string($_GET['orderby'])
			? sanitize_key(wp_unslash($_GET['orderby']))
			: 'created_at';
		$order = isset($_GET['order']) && is_string($_GET['order']) && strtoupper(wp_unslash($_GET['order'])) === 'ASC'
			? 'ASC'
			: 'DESC';

		require_once PONTIFEX_OI_PATH . 'includes/helpers/submissions-helpers.php';

		$list = \PontifexOI\Helpers\Registrations::list(1, 5000, $search, $orderby, $order);
		if ((int) ($list['total'] ?? 0) > 5000) {
			wp_die(esc_html__('De export bevat meer dan 5000 inschrijvingen. Beperk de zoekopdracht.', 'pontifex-oi'), '', ['response' => 400]);
		}

		$output = fopen('php://output', 'wb');
		if ($output === false) {
			wp_die(esc_html__('Het CSV-bestand kon niet worden gemaakt.', 'pontifex-oi'), '', ['response' => 500]);
		}

		nocache_headers();
		header('Content-Type: text/csv; charset=utf-8');
		header('Content-Disposition: attachment; filename="inzendingen-' . gmdate('Ymd-His') . '.csv"');
		header('X-Content-Type-Options: nosniff');

		$headers = [
			'Naam', 'Tussenvoegsel', 'Achternaam', 'Geboortedatum',
			'Postcode', 'Huisnummer', 'Straat', 'Stad',
			'Telefoonnummer', 'E-mailadres', 'Bedrijfsnaam', 'Functie',
			'BTW-nummer', 'Examen', 'Taal', 'Lesmateriaal', 'Extra lesmateriaal',
			'Locatie', 'Datum', 'Tijd', 'Totaal',
		];

		// UTF-8 BOM helps Excel recognize Dutch names and other Unicode text.
		fwrite($output, "\xEF\xBB\xBF");
		fputcsv($output, $headers, ',', '"', '');

		foreach ($list['rows'] ?? [] as $registration) {
			$payload = json_decode((string) ($registration['payload'] ?? ''), true);
			if (!is_array($payload)) {
				continue;
			}
			foreach (pontifex_oi_order_to_rows($payload) as $row) {
				fputcsv($output, array_map('pontifex_oi_csv_safe_cell', $row), ',', '"', '');
			}
		}

		fclose($output);
		exit;
	}

	/**
	 * Fetches submission data for the admin overview via AJAX.
	 *
	 * @static
	 */
	public static function ajax_fetch_submissions() {
		// SECURITY: Check user capabilities and Nonce
		if (
			!current_user_can('manage_options') ||
			// Controleer nonce tegen actie 'pontifex_oi_admin'. Nonce moet in de POST data zitten.
			!check_ajax_referer('pontifex_oi_admin', 'nonce', false)
		) {
			wp_send_json_error([
				'message' => 'Insufficient permissions or invalid security token.'
			]);
		}

		// Suppress errors for JSON output (Good practice for AJAX handlers)
		error_reporting(0);
		@ini_set('display_errors', 0);

		// Clean output buffers
		while (ob_get_level()) {
			ob_end_clean();
		}

		// Set JSON header (wp_send_json_success/error handles this, but explicit is fine)
		header('Content-Type: application/json; charset=utf-8');

		// Parse POST parameters
		$page = isset($_POST['paged']) ? max(1, (int)$_POST['paged']) : 1;
		$per_page = isset($_POST['per_page']) ? max(1, min(200, (int)$_POST['per_page'])) : 20;
		$search = isset($_POST['s']) ? sanitize_text_field($_POST['s']) : '';
		$orderby = isset($_POST['orderby']) ? sanitize_text_field($_POST['orderby']) : 'created_at';
		$order = (isset($_POST['order']) && strtoupper($_POST['order']) === 'ASC') ? 'ASC' : 'DESC';

		// Include the Registrations helper class
		if (!class_exists('\PontifexOI\Helpers\Registrations')) {
			// PONTIFEX_OI_PATH should be defined globally by the plugin
			require_once PONTIFEX_OI_PATH . 'includes/helpers/class-registrations.php';
		}

		$list = \PontifexOI\Helpers\Registrations::list($page, $per_page, $search, $orderby, $order);

		// Ensure $list has the expected structure
		if (!is_array($list)) {
			// Dit zorgt voor een veilige fallback, inclusief per_page voor de JS
			$list = ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'per_page' => $per_page];
		}

		// Gebruik de flatten helper (pure data, geen HTML output)
		if (!function_exists('pontifex_oi_flatten_payload')) {
			require_once PONTIFEX_OI_PATH . 'includes/helpers/submissions-helpers.php';
		}

		$cards = [];
		foreach ($list['rows'] as $r) {
			$payload = json_decode($r['payload'] ?? '{}', true) ?: [];
			$cards[] = pontifex_oi_flatten_payload($payload, [
				'order_id'	 => $r['order_id'] ?? '',
				'created_at' => $r['created_at'] ?? '',
			]);
		}

		// Success response
		wp_send_json_success([
			'rows'	=> $cards, // LET OP: is nu een lijst met {title, fields[]}
			'total'	=> $list['total'] ?? 0,
			'pages'	=> $list['pages'] ?? 1,
			'page'	=> $list['page'] ?? 1,
			'per_page' => $list['per_page'] ?? $per_page,
		]);
	}
}