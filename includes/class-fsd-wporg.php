<?php
/**
 * Unterseite „Freemius → wordpress.org“: überwacht die kostenlose Version im
 * Plugin-Verzeichnis und veröffentlicht neue Versionen, readme.txt und Assets
 * per SVN.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FSD_WPOrg {

	const PAGE_SLUG  = 'fsd-wporg';
	const GROUP      = 'fsd_wporg_group';
	const OPTION_KEY = 'fsd_wporg_settings';
	const LOCK_KEY   = 'fsd_wporg_lock';

	const ACTION_DEPLOY    = 'fsd_wporg_deploy';
	const ACTION_README    = 'fsd_wporg_readme';
	const ACTION_ASSETS    = 'fsd_wporg_assets';
	const ACTION_REFRESH   = 'fsd_wporg_refresh';
	const ACTION_CLEAR_LOG = 'fsd_wporg_clear_log';

	/** @var FSD_WPOrg_Log */
	private $log;

	public function __construct() {
		$this->log = new FSD_WPOrg_Log();
	}

	/** Hooks registrieren (aus FSD_Plugin aufgerufen). */
	public function hooks() {
		add_action( 'admin_init', array( $this, 'register_setting' ) );
		add_action( 'admin_post_' . self::ACTION_DEPLOY, array( $this, 'handle_deploy' ) );
		add_action( 'admin_post_' . self::ACTION_README, array( $this, 'handle_readme' ) );
		add_action( 'admin_post_' . self::ACTION_ASSETS, array( $this, 'handle_assets' ) );
		add_action( 'admin_post_' . self::ACTION_REFRESH, array( $this, 'handle_refresh' ) );
		add_action( 'admin_post_' . self::ACTION_CLEAR_LOG, array( $this, 'handle_clear_log' ) );
	}

	public function enqueue_script() {
		wp_enqueue_script( 'fsd-wporg', FSD_PLUGIN_URL . 'assets/js/fsd-wporg.js', array( 'jquery' ), FSD_VERSION, true );
		wp_localize_script(
			'fsd-wporg',
			'fsdWporg',
			array(
				'i18n' => array(
					/* translators: %s: Version */
					'confirmDeploy' => __( 'Version %s jetzt auf wordpress.org veröffentlichen? Das ist für alle Nutzer sofort sichtbar.', 'freemius-dashboard' ),
					'confirmDelete' => __( 'Markierte Assets wirklich auf wordpress.org löschen?', 'freemius-dashboard' ),
					'working'       => __( 'Läuft … bitte warten', 'freemius-dashboard' ),
				),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Einstellungen
	 * ------------------------------------------------------------------- */

	public static function defaults() {
		return array(
			'slug'     => '',
			'svn_user' => '',
			'svn_pass' => '',
		);
	}

	/** @return array Einstellungen, Passwort entschlüsselt. */
	public static function get_settings() {
		$settings             = wp_parse_args( (array) get_option( self::OPTION_KEY, array() ), self::defaults() );
		$settings['svn_pass'] = self::decrypt( $settings['svn_pass'] );
		return $settings;
	}

	public function register_setting() {
		register_setting(
			self::GROUP,
			self::OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	public function sanitize( $input ) {
		$input    = (array) $input;
		$existing = wp_parse_args( (array) get_option( self::OPTION_KEY, array() ), self::defaults() );
		$password = isset( $input['svn_pass'] ) ? trim( (string) $input['svn_pass'] ) : '';

		return array(
			'slug'     => isset( $input['slug'] ) ? sanitize_title( $input['slug'] ) : '',
			'svn_user' => isset( $input['svn_user'] ) ? sanitize_text_field( $input['svn_user'] ) : '',
			// Leeres Feld = gespeichertes Passwort behalten.
			'svn_pass' => '' !== $password ? self::encrypt( $password ) : $existing['svn_pass'],
		);
	}

	private static function crypt_key() {
		return hash( 'sha256', wp_salt( 'auth' ) . self::OPTION_KEY, true );
	}

	private static function encrypt( $plain ) {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return 'p:' . base64_encode( $plain ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		$iv = random_bytes( 16 );
		return 'e:' . base64_encode( $iv . openssl_encrypt( $plain, 'aes-256-cbc', self::crypt_key(), OPENSSL_RAW_DATA, $iv ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	private static function decrypt( $stored ) {
		$stored = (string) $stored;
		$raw    = base64_decode( substr( $stored, 2 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw ) {
			return '';
		}
		if ( 0 === strpos( $stored, 'p:' ) ) {
			return $raw;
		}
		if ( 0 !== strpos( $stored, 'e:' ) || strlen( $raw ) <= 16 || ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$plain = openssl_decrypt( substr( $raw, 16 ), 'aes-256-cbc', self::crypt_key(), OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );
		return false === $plain ? '' : $plain;
	}

	/* ---------------------------------------------------------------------
	 * Objekt-Fabrik
	 * ------------------------------------------------------------------- */

	/** Geschützter Arbeitsordner in uploads/ (Arbeitskopie, svn-Konfiguration, temporäre Dateien). */
	private static function base_dir() {
		$dir = trailingslashit( wp_upload_dir()['basedir'] ) . 'fsd-wporg';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return $dir;
	}

	private function svn() {
		$s = self::get_settings();
		return new FSD_WPOrg_SVN( $s['slug'], $s['svn_user'], $s['svn_pass'], self::base_dir(), $this->log );
	}

	private function api() {
		$s = FSD_Settings::get_settings();
		return new FSD_Api( $s['product_id'], $s['public_key'], $s['secret_key'], $s['product_id'] );
	}

	private function deployer() {
		return new FSD_WPOrg_Deployer( $this->api(), $this->svn(), $this->log, self::base_dir() . '/tmp' );
	}

	/* ---------------------------------------------------------------------
	 * admin-post-Handler
	 * ------------------------------------------------------------------- */

	public function handle_deploy() {
		$this->guard( self::ACTION_DEPLOY );

		$tag_id  = isset( $_POST['tag_id'] ) ? absint( $_POST['tag_id'] ) : 0;
		$version = $this->tag_version( $tag_id );
		$message = isset( $_POST['message'] ) ? sanitize_text_field( wp_unslash( $_POST['message'] ) ) : '';

		$this->locked(
			function () use ( $tag_id, $version, $message ) {
				$result = $this->deployer()->deploy( $tag_id, $version, $message );
				( new FSD_WPOrg_Info( self::get_settings()['slug'] ) )->flush();
				return $result;
			}
		);
		$this->redirect();
	}

	public function handle_readme() {
		$this->guard( self::ACTION_README );

		// Rohtext: readme.txt ist Klartext/Markdown und wird nie als HTML ausgegeben.
		$content = isset( $_POST['readme'] ) ? (string) wp_unslash( $_POST['readme'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$message = isset( $_POST['message'] ) ? sanitize_text_field( wp_unslash( $_POST['message'] ) ) : '';

		$this->locked(
			function () use ( $content, $message ) {
				return $this->deployer()->save_readme( $content, $message );
			}
		);
		$this->redirect( array( 'view' => 'readme' ) );
	}

	public function handle_assets() {
		$this->guard( self::ACTION_ASSETS );

		$delete  = isset( $_POST['delete'] ) ? array_map( 'sanitize_file_name', (array) wp_unslash( $_POST['delete'] ) ) : array();
		$message = isset( $_POST['message'] ) ? sanitize_text_field( wp_unslash( $_POST['message'] ) ) : '';
		$files   = self::normalize_files( isset( $_FILES['assets'] ) ? $_FILES['assets'] : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		$this->locked(
			function () use ( $delete, $files, $message ) {
				return $delete
					? $this->deployer()->delete_assets( $delete, $message )
					: $this->deployer()->upload_assets( $files, $message );
			}
		);
		$this->redirect();
	}

	public function handle_refresh() {
		$this->guard( self::ACTION_REFRESH );
		( new FSD_WPOrg_Info( self::get_settings()['slug'] ) )->flush();
		delete_transient( 'fsd_wporg_tags' );
		$this->redirect();
	}

	public function handle_clear_log() {
		$this->guard( self::ACTION_CLEAR_LOG );
		$this->log->clear();
		$this->redirect();
	}

	private function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'freemius-dashboard' ) );
		}
		check_admin_referer( $action );
	}

	/** Führt einen SVN-Vorgang exklusiv aus und merkt sich das Ergebnis als Hinweis. */
	private function locked( callable $task ) {
		if ( ! FSD_WPOrg_SVN::is_available() ) {
			$this->notice( 'error', __( 'svn ist auf diesem Server nicht verfügbar.', 'freemius-dashboard' ) );
			return;
		}
		if ( get_transient( self::LOCK_KEY ) ) {
			$this->notice( 'error', __( 'Es läuft bereits ein SVN-Vorgang. Bitte kurz warten.', 'freemius-dashboard' ) );
			return;
		}

		set_transient( self::LOCK_KEY, 1, 15 * MINUTE_IN_SECONDS );
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 900 ); // phpcs:ignore
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';

		try {
			$result = $task();
		} finally {
			delete_transient( self::LOCK_KEY );
		}

		if ( is_wp_error( $result ) ) {
			$this->notice( 'error', $result->get_error_message() );
		} else {
			$this->notice( 'success', (string) $result );
		}
	}

	private function notice( $type, $message ) {
		set_transient( 'fsd_wporg_notice_' . get_current_user_id(), array( 'type' => $type, 'message' => $message ), 5 * MINUTE_IN_SECONDS );
	}

	private function redirect( array $args = array() ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => self::PAGE_SLUG ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Wandelt ein Mehrfach-$_FILES-Feld in eine Liste einzelner Dateien um. */
	private static function normalize_files( $field ) {
		$files = array();
		if ( empty( $field['name'] ) || ! is_array( $field['name'] ) ) {
			return $files;
		}
		foreach ( $field['name'] as $i => $name ) {
			$files[] = array(
				'name'     => (string) $name,
				'tmp_name' => (string) $field['tmp_name'][ $i ],
				'error'    => (int) $field['error'][ $i ],
			);
		}
		return $files;
	}

	/* ---------------------------------------------------------------------
	 * Daten für die Anzeige
	 * ------------------------------------------------------------------- */

	/** @return array|WP_Error Freemius-Versionen mit Free-Variante (5 Min. gecacht). */
	private function get_tags() {
		$tags = get_transient( 'fsd_wporg_tags' );
		if ( is_array( $tags ) ) {
			return $tags;
		}
		$tags = $this->api()->get_tags();
		if ( is_wp_error( $tags ) ) {
			return $tags;
		}
		$tags = array_values(
			array_filter(
				$tags,
				static function ( $t ) {
					return ! isset( $t->has_free ) || ! empty( $t->has_free );
				}
			)
		);
		set_transient( 'fsd_wporg_tags', $tags, 5 * MINUTE_IN_SECONDS );
		return $tags;
	}

	/** Versionsnummer zu einer Freemius-Tag-ID (serverseitig, nicht aus dem Formular). */
	private function tag_version( $tag_id ) {
		$tags = $this->get_tags();
		if ( ! is_wp_error( $tags ) ) {
			foreach ( $tags as $tag ) {
				if ( (int) $tag->id === (int) $tag_id ) {
					return (string) $tag->version;
				}
			}
		}
		return '';
	}

	/* ---------------------------------------------------------------------
	 * Ausgabe
	 * ------------------------------------------------------------------- */

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = self::get_settings();
		$view     = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		echo '<div class="wrap fsd-wrap">';
		echo '<h1 class="fsd-title">' . esc_html__( 'Freemius – wordpress.org', 'freemius-dashboard' ) . '</h1>';

		$this->render_notice();

		if ( ! FSD_WPOrg_SVN::is_available() ) {
			echo '<div class="fsd-card fsd-notice fsd-notice--error">' . esc_html__( 'svn ist auf diesem Server nicht verfügbar (proc_open gesperrt oder svn nicht installiert). Nur die Statusanzeige funktioniert.', 'freemius-dashboard' ) . '</div>';
		}

		if ( 'readme' === $view && '' !== $settings['slug'] ) {
			$this->render_readme_editor();
		} else {
			if ( '' !== $settings['slug'] ) {
				$this->render_status( $settings );
				$this->render_deploy();
				$this->render_assets();
			}
			$this->render_credentials( $settings );
			$this->render_log();
		}

		echo '</div>';
	}

	private function render_notice() {
		$key    = 'fsd_wporg_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( $key );
		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			esc_attr( 'success' === $notice['type'] ? 'success' : 'error' ),
			nl2br( esc_html( $notice['message'] ) )
		);
	}

	private function render_credentials( array $settings ) {
		$name = self::OPTION_KEY;
		?>
		<div class="fsd-card">
			<h2 class="fsd-card__title"><?php esc_html_e( 'Zugang zu wordpress.org', 'freemius-dashboard' ); ?></h2>
			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="fsd-wporg-slug"><?php esc_html_e( 'Plugin-Slug', 'freemius-dashboard' ); ?></label></th>
						<td>
							<input type="text" id="fsd-wporg-slug" class="regular-text fsd-input" name="<?php echo esc_attr( $name ); ?>[slug]" value="<?php echo esc_attr( $settings['slug'] ); ?>" placeholder="mein-plugin" />
							<p class="description"><?php esc_html_e( 'Der Teil nach wordpress.org/plugins/ in der URL.', 'freemius-dashboard' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fsd-wporg-user"><?php esc_html_e( 'wordpress.org-Benutzername', 'freemius-dashboard' ); ?></label></th>
						<td><input type="text" id="fsd-wporg-user" class="regular-text fsd-input" name="<?php echo esc_attr( $name ); ?>[svn_user]" value="<?php echo esc_attr( $settings['svn_user'] ); ?>" autocomplete="off" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="fsd-wporg-pass"><?php esc_html_e( 'SVN-Passwort', 'freemius-dashboard' ); ?></label></th>
						<td>
							<input type="password" id="fsd-wporg-pass" class="regular-text fsd-input" name="<?php echo esc_attr( $name ); ?>[svn_pass]" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== $settings['svn_pass'] ? '••••••••' : '' ); ?>" />
							<p class="description"><?php esc_html_e( 'Nicht das Login-Passwort: unter profiles.wordpress.org → Konto & Sicherheit → „SVN-Passwort“ erzeugen. Leer lassen, um das gespeicherte zu behalten. Wird verschlüsselt gespeichert.', 'freemius-dashboard' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Speichern', 'freemius-dashboard' ), 'fsd-btn fsd-btn--filled' ); ?>
			</form>
		</div>
		<?php
	}

	private function render_status( array $settings ) {
		$info = ( new FSD_WPOrg_Info( $settings['slug'] ) )->get();
		$tags = $this->get_tags();

		$latest = '';
		if ( ! is_wp_error( $tags ) ) {
			foreach ( $tags as $tag ) {
				if ( ! isset( $tag->release_mode ) || 'released' === $tag->release_mode ) {
					$latest = (string) $tag->version;
					break;
				}
			}
		}

		echo '<div class="fsd-card">';
		echo '<div class="fsd-toolbar"><h2 class="fsd-card__title">' . esc_html__( 'Status', 'freemius-dashboard' ) . '</h2>';
		$this->action_button( self::ACTION_REFRESH, __( 'Aktualisieren', 'freemius-dashboard' ) );
		echo '</div>';

		if ( is_wp_error( $info ) ) {
			echo '<div class="fsd-notice fsd-notice--error">' . esc_html( $info->get_error_message() ) . '</div></div>';
			return;
		}

		$wporg_version = (string) ( $info->version ?? '' );
		if ( '' === $latest ) {
			$chip = '';
		} elseif ( version_compare( $wporg_version, $latest, '>=' ) ) {
			$chip = '<span class="fsd-chip fsd-chip--active">' . esc_html__( 'Aktuell', 'freemius-dashboard' ) . '</span>';
		} else {
			$chip = '<span class="fsd-chip fsd-chip--blocked">' . esc_html__( 'Veraltet', 'freemius-dashboard' ) . '</span>';
		}

		$rows = array(
			__( 'Version auf wordpress.org', 'freemius-dashboard' ) => esc_html( $wporg_version ) . ' ' . $chip,
			__( 'Neueste Freemius-Version', 'freemius-dashboard' )  => esc_html( is_wp_error( $tags ) ? $tags->get_error_message() : ( '' !== $latest ? $latest : '—' ) ),
			__( 'Getestet bis WP', 'freemius-dashboard' )           => esc_html( (string) ( $info->tested ?? '—' ) ),
			__( 'Benötigt WP / PHP', 'freemius-dashboard' )         => esc_html( ( $info->requires ?? '—' ) . ' / ' . ( $info->requires_php ?? '—' ) ),
			__( 'Aktive Installationen', 'freemius-dashboard' )     => esc_html( number_format_i18n( (int) ( $info->active_installs ?? 0 ) ) . '+' ),
			__( 'Downloads gesamt', 'freemius-dashboard' )          => esc_html( number_format_i18n( (int) ( $info->downloaded ?? 0 ) ) ),
			__( 'Bewertung', 'freemius-dashboard' )                 => esc_html( number_format_i18n( ( (int) ( $info->rating ?? 0 ) ) / 20, 1 ) . ' / 5 (' . (int) ( $info->num_ratings ?? 0 ) . ')' ),
			__( 'Support-Threads (gelöst)', 'freemius-dashboard' )  => esc_html( (int) ( $info->support_threads ?? 0 ) . ' (' . (int) ( $info->support_threads_resolved ?? 0 ) . ')' ),
			__( 'Zuletzt aktualisiert', 'freemius-dashboard' )      => esc_html( (string) ( $info->last_updated ?? '—' ) ),
		);

		echo '<dl class="fsd-modal__list">';
		foreach ( $rows as $label => $value ) {
			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . wp_kses_post( $value ) . '</dd>';
		}
		echo '</dl>';
		printf(
			'<p><a href="%s" target="_blank" rel="noopener">%s</a> · <a href="%s">%s</a></p>',
			esc_url( 'https://wordpress.org/plugins/' . $settings['slug'] . '/' ),
			esc_html__( 'Plugin-Seite öffnen', 'freemius-dashboard' ),
			esc_url( add_query_arg( array( 'page' => self::PAGE_SLUG, 'view' => 'readme' ), admin_url( 'admin.php' ) ) ),
			esc_html__( 'Beschreibung (readme.txt) bearbeiten', 'freemius-dashboard' )
		);
		echo '</div>';
	}

	private function render_deploy() {
		$tags = $this->get_tags();

		echo '<div class="fsd-card">';
		echo '<h2 class="fsd-card__title">' . esc_html__( 'Neue Version veröffentlichen', 'freemius-dashboard' ) . '</h2>';

		if ( is_wp_error( $tags ) ) {
			echo '<div class="fsd-notice fsd-notice--error">' . esc_html( $tags->get_error_message() ) . '</div></div>';
			return;
		}
		if ( ! $tags ) {
			echo '<p>' . esc_html__( 'In Freemius wurde noch keine Version mit Free-Variante deployt.', 'freemius-dashboard' ) . '</p></div>';
			return;
		}

		echo '<p>' . esc_html__( 'Lädt die kostenlose Variante der gewählten Freemius-Version, ersetzt trunk/ und legt tags/<version> an. „Stable tag“ in der readme.txt muss zur Version passen.', 'freemius-dashboard' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="fsd-wporg-form" id="fsd-wporg-deploy">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_DEPLOY ) . '" />';
		wp_nonce_field( self::ACTION_DEPLOY );
		echo '<div class="fsd-bulk"><select name="tag_id" class="fsd-select">';
		foreach ( $tags as $tag ) {
			$mode = (string) ( $tag->release_mode ?? '' );
			printf(
				'<option value="%d" data-version="%s">%s%s</option>',
				(int) $tag->id,
				esc_attr( (string) $tag->version ),
				esc_html( (string) $tag->version ),
				esc_html( '' !== $mode && 'released' !== $mode ? ' (' . $mode . ')' : '' )
			);
		}
		echo '</select>';
		echo '<input type="text" name="message" class="fsd-input" placeholder="' . esc_attr__( 'Commit-Nachricht (optional)', 'freemius-dashboard' ) . '" />';
		echo '<button type="submit" class="fsd-btn fsd-btn--filled">' . esc_html__( 'Veröffentlichen', 'freemius-dashboard' ) . '</button>';
		echo '</div></form></div>';
	}

	private function render_readme_editor() {
		$readme = $this->deployer()->get_readme();
		$back   = add_query_arg( 'page', self::PAGE_SLUG, admin_url( 'admin.php' ) );

		echo '<p><a href="' . esc_url( $back ) . '">&larr; ' . esc_html__( 'Zurück', 'freemius-dashboard' ) . '</a></p>';
		echo '<div class="fsd-card">';
		echo '<h2 class="fsd-card__title">readme.txt</h2>';

		if ( is_wp_error( $readme ) ) {
			echo '<div class="fsd-notice fsd-notice--error">' . esc_html( $readme->get_error_message() ) . '</div></div>';
			return;
		}

		echo '<p>' . esc_html__( 'Beschreibung, FAQ, Changelog und „Tested up to“ kommen aus dieser Datei. Gespeichert wird in trunk und im Tag, auf den „Stable tag“ zeigt – ohne neue Version.', 'freemius-dashboard' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="fsd-wporg-form">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_README ) . '" />';
		wp_nonce_field( self::ACTION_README );
		echo '<textarea name="readme" class="fsd-input fsd-wporg-readme" rows="30" spellcheck="false">' . esc_textarea( $readme ) . '</textarea>';
		echo '<div class="fsd-bulk">';
		echo '<input type="text" name="message" class="fsd-input" placeholder="' . esc_attr__( 'Commit-Nachricht (optional)', 'freemius-dashboard' ) . '" />';
		echo '<button type="submit" class="fsd-btn fsd-btn--filled">' . esc_html__( 'Auf wordpress.org speichern', 'freemius-dashboard' ) . '</button>';
		echo '<a class="fsd-btn fsd-btn--tonal" href="https://wordpress.org/plugins/developers/readme-validator/" target="_blank" rel="noopener">' . esc_html__( 'Readme-Validator', 'freemius-dashboard' ) . '</a>';
		echo '</div></form></div>';
	}

	private function render_assets() {
		$deployer = $this->deployer();
		$assets   = $deployer->list_assets();

		echo '<div class="fsd-card">';
		echo '<h2 class="fsd-card__title">' . esc_html__( 'Banner, Icons & Screenshots', 'freemius-dashboard' ) . '</h2>';
		echo '<p>' . esc_html__( 'Erlaubte Namen: banner-772x250 / banner-1544x500 (.png/.jpg), icon-128x128 / icon-256x256 (.png/.jpg/.gif), icon.svg, screenshot-1 … (.png/.jpg/.gif). Gleichnamige Dateien werden ersetzt.', 'freemius-dashboard' ) . '</p>';

		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="fsd-wporg-form" id="fsd-wporg-assets">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_ASSETS ) . '" />';
		wp_nonce_field( self::ACTION_ASSETS );

		if ( $assets ) {
			echo '<div class="fsd-table-wrap"><table class="fsd-table"><tbody>';
			foreach ( $assets as $file ) {
				printf(
					'<tr><td class="fsd-table__check"><input type="checkbox" class="fsd-wporg-delete" name="delete[]" value="%1$s" /></td><td><a href="%2$s" target="_blank" rel="noopener">%1$s</a></td></tr>',
					esc_attr( $file ),
					esc_url( $deployer->asset_url( $file ) )
				);
			}
			echo '</tbody></table></div>';
		} else {
			echo '<p><em>' . esc_html__( 'Noch keine Assets geladen – die Liste füllt sich nach dem ersten SVN-Vorgang.', 'freemius-dashboard' ) . '</em></p>';
		}

		echo '<div class="fsd-bulk">';
		echo '<input type="file" name="assets[]" multiple accept=".png,.jpg,.jpeg,.gif,.svg" />';
		echo '<button type="submit" class="fsd-btn fsd-btn--filled">' . esc_html__( 'Hochladen bzw. Markierte löschen', 'freemius-dashboard' ) . '</button>';
		echo '</div></form></div>';
	}

	private function render_log() {
		$entries = array_slice( $this->log->all(), 0, 30 );
		if ( ! $entries ) {
			return;
		}

		echo '<div class="fsd-card">';
		echo '<div class="fsd-toolbar"><h2 class="fsd-card__title">' . esc_html__( 'Protokoll', 'freemius-dashboard' ) . '</h2>';
		$this->action_button( self::ACTION_CLEAR_LOG, __( 'Leeren', 'freemius-dashboard' ) );
		echo '</div><div class="fsd-table-wrap"><table class="fsd-table"><tbody>';
		foreach ( $entries as $entry ) {
			printf(
				'<tr><td>%s</td><td><span class="fsd-chip %s">%s</span></td><td><details><summary><code>%s</code></summary><pre class="fsd-wporg-output">%s</pre></details></td></tr>',
				esc_html( wp_date( 'd.m.Y H:i:s', (int) $entry['time'] ) ),
				esc_attr( FSD_WPOrg_Log::STATUS_ERROR === $entry['status'] ? 'fsd-chip--blocked' : 'fsd-chip--active' ),
				esc_html( FSD_WPOrg_Log::STATUS_ERROR === $entry['status'] ? __( 'Fehler', 'freemius-dashboard' ) : __( 'OK', 'freemius-dashboard' ) ),
				esc_html( $entry['action'] ),
				esc_html( $entry['output'] )
			);
		}
		echo '</tbody></table></div></div>';
	}

	private function action_button( $action, $label ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		wp_nonce_field( $action );
		echo '<button type="submit" class="fsd-btn fsd-btn--tonal">' . esc_html( $label ) . '</button></form>';
	}
}
