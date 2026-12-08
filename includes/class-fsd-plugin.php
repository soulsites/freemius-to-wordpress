<?php
/**
 * Plugin-Bootstrap: Menüs, Assets, AJAX-Verbindungstest.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FSD_Plugin {

	private static $instance = null;

	/** @var FSD_Settings */
	private $settings;

	/** @var FSD_Email_Settings */
	private $email_settings;

	/** @var FSD_Webhook */
	private $webhook;
	/** @var FSD_Brevo */
	private $brevo;

	/** @var FSD_Brevo_Reconcile */
	private $brevo_reconcile;

	/** @var FSD_Elementor_Integration */
	private $elementor;

	/** @var FSD_Dashboard */
	private $dashboard;

	/** @var FSD_Power_Users */
	private $power_users;

	/** @var FSD_Affiliates */
	private $affiliates;

	/** @var FSD_Coupons */
	private $coupons;

	/** @var FSD_WPOrg */
	private $wporg;

	/** @var FSD_Affiliate_Signup */
	private $affiliate_signup;

	/** @var array Von WordPress tatsächlich vergebene Admin-Hooknamen. */
	private $page_hooks = array();

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		$this->settings         = new FSD_Settings();
		$this->email_settings   = new FSD_Email_Settings();
		$this->webhook          = new FSD_Webhook();
		$this->brevo            = new FSD_Brevo();
		$this->brevo_reconcile  = new FSD_Brevo_Reconcile( $this->brevo );
		$this->power_users      = new FSD_Power_Users( $this->brevo );
		$this->elementor        = new FSD_Elementor_Integration( $this->brevo );
		$this->elementor->register();
		$this->affiliate_signup = new FSD_Affiliate_Signup();
		$this->coupons          = new FSD_Coupons();
		$this->wporg            = new FSD_WPOrg();
		$this->wporg->hooks();

		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this->settings, 'register' ) );
		add_action( 'admin_init', array( $this->email_settings, 'register' ) );
		add_action( 'admin_init', array( $this->brevo, 'register' ) );
		add_action( 'init', array( $this->affiliate_signup, 'register' ) );
		add_action( 'init', array( $this->brevo_reconcile, 'schedule_daily' ) );
		add_action( 'rest_api_init', array( $this->webhook, 'register_routes' ) );
		// Cron requests do not run rest_api_init. Register the callback during
		// every plugin bootstrap so scheduled purchase notifications are handled.
		add_action( FSD_Webhook::CRON_HOOK, array( $this->webhook, 'notify_purchase' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_fsd_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_' . FSD_Power_Users::AJAX_DETAILS, array( $this->power_users, 'ajax_details' ) );
		add_action( 'admin_post_fsd_send_test_email', array( $this, 'send_test_email' ) );
		add_action( FSD_Webhook::BREVO_CRON_HOOK, array( $this->brevo, 'handle_event' ) );
		add_action( 'wp_ajax_' . FSD_Brevo_Reconcile::AJAX_RECONCILE, array( $this->brevo_reconcile, 'ajax_reconcile_step' ) );
		add_action( 'wp_ajax_' . FSD_Brevo_Reconcile::AJAX_TRANSFER, array( $this->brevo_reconcile, 'ajax_transfer_step' ) );
		add_action( FSD_Brevo_Reconcile::DAILY_HOOK, array( $this->brevo_reconcile, 'start_daily' ) );
		add_action( FSD_Brevo_Reconcile::DAILY_STEP_HOOK, array( $this->brevo_reconcile, 'run_daily_step' ) );
		add_action( 'admin_post_fsd_brevo_transfer_missing', array( $this->brevo, 'transfer_missing' ) );
		add_action( 'admin_post_fsd_brevo_test_connection', array( $this->brevo, 'test_connection' ) );
		add_action( 'admin_post_' . FSD_Coupons::BULK_ACTION, array( $this->coupons, 'handle_bulk' ) );
		add_action( 'admin_post_fsd_brevo_clear_log', array( $this->brevo, 'clear_log' ) );
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( FSD_Brevo_Reconcile::DAILY_HOOK );
		wp_clear_scheduled_hook( FSD_Brevo_Reconcile::DAILY_STEP_HOOK );
		delete_transient( FSD_Brevo_Reconcile::DAILY_STATE_KEY );
	}

	public function register_menu() {
		$capability = 'manage_options';

		$this->page_hooks['dashboard'] = add_menu_page(
			__( 'Freemius Dashboard', 'freemius-dashboard' ),
			__( 'Freemius', 'freemius-dashboard' ),
			$capability,
			FSD_Dashboard::PAGE_SLUG,
			array( $this, 'render_dashboard' ),
			'dashicons-chart-area',
			58
		);

		add_submenu_page(
			FSD_Dashboard::PAGE_SLUG,
			__( 'Dashboard', 'freemius-dashboard' ),
			__( 'Dashboard', 'freemius-dashboard' ),
			$capability,
			FSD_Dashboard::PAGE_SLUG,
			array( $this, 'render_dashboard' )
		);

		$this->page_hooks['settings'] = add_submenu_page(
			FSD_Dashboard::PAGE_SLUG,
			__( 'Einstellungen', 'freemius-dashboard' ),
			__( 'Einstellungen', 'freemius-dashboard' ),
			$capability,
			FSD_Settings::PAGE_SLUG,
			array( $this, 'render_settings' )
		);

		$this->page_hooks['affiliates'] = add_submenu_page(
			FSD_Dashboard::PAGE_SLUG,
			__( 'Affiliates', 'freemius-dashboard' ),
			__( 'Affiliates', 'freemius-dashboard' ),
			$capability,
			FSD_Affiliates::PAGE_SLUG,
			array( $this, 'render_affiliates' )
		);

		$this->page_hooks['coupons'] = add_submenu_page(
			FSD_Dashboard::PAGE_SLUG,
			__( 'Gutscheine', 'freemius-dashboard' ),
			__( 'Gutscheine', 'freemius-dashboard' ),
			$capability,
			FSD_Coupons::PAGE_SLUG,
			array( $this->coupons, 'render' )
		);

		$this->page_hooks['wporg'] = add_submenu_page(
			FSD_Dashboard::PAGE_SLUG,
			__( 'wordpress.org', 'freemius-dashboard' ),
			__( 'wordpress.org', 'freemius-dashboard' ),
			$capability,
			FSD_WPOrg::PAGE_SLUG,
			array( $this->wporg, 'render' )
		);

		$this->page_hooks['emails'] = add_submenu_page(
			FSD_Dashboard::PAGE_SLUG,
			__( 'E-Mails', 'freemius-dashboard' ),
			__( 'E-Mails', 'freemius-dashboard' ),
			$capability,
			FSD_Email_Settings::PAGE_SLUG,
			array( $this, 'render_emails' )
		);

		$this->page_hooks['brevo'] = add_submenu_page(
			FSD_Dashboard::PAGE_SLUG,
			__( 'Brevo', 'freemius-dashboard' ),
			__( 'Brevo', 'freemius-dashboard' ),
			$capability,
			FSD_Brevo::PAGE_SLUG,
			array( $this->brevo, 'render' )
		);
	}

	public function render_dashboard() {
		if ( null === $this->dashboard ) {
			$this->dashboard = new FSD_Dashboard( $this->brevo, $this->power_users );
		}
		$this->dashboard->render();
	}

	public function render_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap fsd-wrap">
			<h1 class="fsd-title"><?php esc_html_e( 'Freemius – Einstellungen', 'freemius-dashboard' ); ?></h1>
			<div class="fsd-card">
				<form method="post" action="options.php">
					<?php
					settings_fields( FSD_Settings::GROUP );
					do_settings_sections( FSD_Settings::PAGE_SLUG );
					submit_button( __( 'Speichern', 'freemius-dashboard' ), 'fsd-btn fsd-btn--filled' );
					?>
				</form>
				<p>
					<button type="button" class="fsd-btn fsd-btn--tonal" id="fsd-test-connection">
						<?php esc_html_e( 'Verbindung testen', 'freemius-dashboard' ); ?>
					</button>
					<span id="fsd-test-connection-result" class="fsd-test-result"></span>
				</p>
			</div>
		</div>
		<?php
	}

	public function render_affiliates() {
		if ( null === $this->affiliates ) {
			$this->affiliates = new FSD_Affiliates();
		}
		$this->affiliates->render();
	}

	public function render_emails() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap fsd-wrap">
			<h1 class="fsd-title"><?php esc_html_e( 'Freemius – E-Mails', 'freemius-dashboard' ); ?></h1>
			<?php if ( isset( $_GET['fsd_test_mail'] ) ) : ?>
				<?php $test_mail_status = sanitize_key( wp_unslash( $_GET['fsd_test_mail'] ) ); ?>
				<?php if ( 'success' === $test_mail_status ) : ?>
					<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Die Testmail wurde an alle gespeicherten Empfänger übergeben.', 'freemius-dashboard' ); ?></p></div>
				<?php elseif ( 'missing_recipients' === $test_mail_status ) : ?>
					<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Bitte speichere zuerst mindestens eine gültige Empfängeradresse.', 'freemius-dashboard' ); ?></p></div>
				<?php else : ?>
					<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Die Testmail konnte nicht versendet werden. Bitte prüfe die WordPress- bzw. SMTP-Mailkonfiguration.', 'freemius-dashboard' ); ?></p></div>
				<?php endif; ?>
			<?php endif; ?>
			<div class="fsd-card">
				<form method="post" action="options.php">
					<?php
					settings_fields( FSD_Email_Settings::GROUP );
					do_settings_sections( FSD_Email_Settings::PAGE_SLUG );
					submit_button( __( 'Speichern', 'freemius-dashboard' ), 'fsd-btn fsd-btn--filled' );
					?>
				</form>
				<hr />
				<h2><?php esc_html_e( 'Mailversand testen', 'freemius-dashboard' ); ?></h2>
				<p><?php esc_html_e( 'Erzeugt eine Beispiel-Kaufmail und verschickt sie an alle oben gespeicherten Empfänger.', 'freemius-dashboard' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="fsd_send_test_email" />
					<?php wp_nonce_field( 'fsd_send_test_email' ); ?>
					<?php submit_button( __( 'Testmail senden', 'freemius-dashboard' ), 'fsd-btn fsd-btn--tonal', 'submit', false ); ?>
				</form>
			</div>
		</div>
		<?php
	}

	public function send_test_email() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'freemius-dashboard' ) );
		}

		check_admin_referer( 'fsd_send_test_email' );

		$email_settings = FSD_Email_Settings::get_settings();
		$status         = 'error';

		if ( empty( $email_settings['recipients'] ) ) {
			$status = 'missing_recipients';
		} elseif ( $this->webhook->send_test_email() ) {
			$status = 'success';
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'          => FSD_Email_Settings::PAGE_SLUG,
					'fsd_test_mail' => $status,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function enqueue_assets( $hook ) {
		$dashboard_hook  = $this->page_hooks['dashboard'] ?? '';
		$settings_hook   = $this->page_hooks['settings'] ?? '';
		$affiliates_hook = $this->page_hooks['affiliates'] ?? '';
		$emails_hook     = $this->page_hooks['emails'] ?? '';
		$brevo_hook      = $this->page_hooks['brevo'] ?? '';
		$coupons_hook    = $this->page_hooks['coupons'] ?? '';
		$wporg_hook      = $this->page_hooks['wporg'] ?? '';
		$current_page    = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$is_dashboard    = $dashboard_hook === $hook || FSD_Dashboard::PAGE_SLUG === $current_page;
		$is_settings     = $settings_hook === $hook || FSD_Settings::PAGE_SLUG === $current_page;
		$is_brevo        = $brevo_hook === $hook || FSD_Brevo::PAGE_SLUG === $current_page;
		$is_coupons      = $coupons_hook === $hook || FSD_Coupons::PAGE_SLUG === $current_page;
		$is_wporg        = $wporg_hook === $hook || FSD_WPOrg::PAGE_SLUG === $current_page;

		if ( ! in_array( $hook, array( $dashboard_hook, $settings_hook, $affiliates_hook, $emails_hook, $brevo_hook, $coupons_hook, $wporg_hook ), true )
			&& ! in_array( $current_page, array( FSD_Dashboard::PAGE_SLUG, FSD_Settings::PAGE_SLUG, FSD_Affiliates::PAGE_SLUG, FSD_Email_Settings::PAGE_SLUG, FSD_Brevo::PAGE_SLUG, FSD_Coupons::PAGE_SLUG, FSD_WPOrg::PAGE_SLUG ), true ) ) {
			return;
		}

		wp_enqueue_style( 'fsd-admin', FSD_PLUGIN_URL . 'assets/css/fsd-admin.css', array(), FSD_VERSION );

		if ( $is_dashboard ) {
			wp_enqueue_script( 'fsd-chart', FSD_PLUGIN_URL . 'assets/js/fsd-chart.js', array(), FSD_VERSION, true );
			$this->power_users->enqueue_script();
		}

		if ( $is_brevo ) {
			$this->brevo->enqueue_admin_script();
		}

		if ( $is_coupons ) {
			$this->coupons->enqueue_script();
		}

		if ( $is_wporg ) {
			$this->wporg->enqueue_script();
		}

		if ( $is_settings ) {
			wp_enqueue_script( 'fsd-settings', FSD_PLUGIN_URL . 'assets/js/fsd-settings.js', array(), FSD_VERSION, true );
			wp_localize_script(
				'fsd-settings',
				'fsdSettings',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'fsd_test_connection' ),
					'i18n'    => array(
						'testing' => __( 'Verbindung wird geprüft …', 'freemius-dashboard' ),
						'error'   => __( 'Fehler: ', 'freemius-dashboard' ),
					),
				)
			);
		}
	}

	/**
	 * Diagnose für "Invalid Authorization header": Uhrzeitabweichung zum
	 * Freemius-Server und maskierte Key-Merkmale (Präfix, Länge).
	 */
	private function auth_diagnosis( FSD_Api $api, $public_key, $secret_key ) {
		$lines = array();
		$skew  = $api->get_clock_skew();

		if ( null === $skew ) {
			$lines[] = __( 'Uhrzeit: Abgleich mit Freemius nicht möglich.', 'freemius-dashboard' );
		} elseif ( abs( $skew ) > 300 ) {
			/* translators: %d: Sekunden */
			$lines[] = sprintf( __( 'Uhrzeit: Die Serveruhr weicht um %d Sekunden von Freemius ab – das ist die Ursache. Bitte den Hoster bitten, die Serverzeit (NTP) zu korrigieren.', 'freemius-dashboard' ), $skew );
		} else {
			/* translators: %d: Sekunden */
			$lines[] = sprintf( __( 'Uhrzeit: OK (Abweichung %d s).', 'freemius-dashboard' ), $skew );
		}

		$lines[] = sprintf( 'Public Key: %s', self::mask_key( $public_key, 'pk_' ) );
		$lines[] = sprintf( 'Secret Key: %s', self::mask_key( $secret_key, 'sk_' ) );
		$lines[] = __( 'Public und Secret müssen aus demselben Schlüsselpaar unter Produkt-Einstellungen → Keys stammen. Secret im Zweifel neu kopieren und speichern.', 'freemius-dashboard' );

		return implode( "\n", $lines );
	}

	/** Zeigt nur Präfix, letzte 2 Zeichen und Länge – nie den Key selbst. */
	private static function mask_key( $key, $prefix ) {
		$key = (string) $key;
		if ( '' === $key ) {
			return __( 'leer', 'freemius-dashboard' );
		}
		$warn = 0 === strpos( $key, $prefix ) ? '' : ' ⚠ ' . sprintf( /* translators: %s: Präfix */ __( 'beginnt nicht mit „%s“', 'freemius-dashboard' ), $prefix );
		/* translators: 1: Anfang, 2: Ende, 3: Länge */
		return sprintf( __( '%1$s…%2$s (%3$d Zeichen)', 'freemius-dashboard' ), substr( $key, 0, 3 ), substr( $key, -2 ), strlen( $key ) ) . $warn;
	}

	public function ajax_test_connection() {
		check_ajax_referer( 'fsd_test_connection', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Keine Berechtigung.', 'freemius-dashboard' ) ), 403 );
		}

		$settings = FSD_Settings::get_settings();

		// Die aktuell im Formular stehenden Werte testen, nicht nur die zuletzt
		// gespeicherten – sonst prüft "Verbindung testen" unbemerkt veraltete
		// Zugangsdaten, wenn noch nicht auf "Speichern" geklickt wurde. Das
		// Secret-Feld bleibt beim Neuladen leer (siehe render_secret_field()),
		// daher hier derselbe Fallback auf den gespeicherten Wert wie beim Speichern.
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Keys werden über sanitize_key_value() bereinigt.
		$product_id = isset( $_POST['product_id'] ) ? preg_replace( '/\D/', '', wp_unslash( $_POST['product_id'] ) ) : $settings['product_id'];
		$public_key = isset( $_POST['public_key'] ) ? FSD_Settings::sanitize_key_value( wp_unslash( $_POST['public_key'] ) ) : $settings['public_key'];
		$secret_key = isset( $_POST['secret_key'] ) ? FSD_Settings::sanitize_key_value( wp_unslash( $_POST['secret_key'] ) ) : '';
		$secret_key = '' !== $secret_key ? $secret_key : $settings['secret_key'];
		// phpcs:enable

		$api = new FSD_Api( $product_id, $public_key, $secret_key, $product_id );

		if ( ! $api->is_configured() ) {
			wp_send_json_error( array( 'message' => __( 'Bitte alle Felder ausfüllen und speichern.', 'freemius-dashboard' ) ) );
		}

		$product = $api->get_product();

		if ( is_wp_error( $product ) ) {
			$message = $product->get_error_message();
			if ( 401 === (int) ( $product->get_error_data()['status'] ?? 0 ) ) {
				$message .= "\n" . $this->auth_diagnosis( $api, $public_key, $secret_key );
			}
			wp_send_json_error( array( 'message' => $message ) );
		}

		$title = isset( $product->title ) ? $product->title : ( isset( $product->slug ) ? $product->slug : $product_id );

		wp_send_json_success(
			array(
				/* translators: %s: product title */
				'message' => sprintf( __( 'Verbindung erfolgreich: „%s“', 'freemius-dashboard' ), $title ),
			)
		);
	}
}
