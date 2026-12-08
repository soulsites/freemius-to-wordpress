<?php
/**
 * Dünner Wrapper um das svn-Kommandozeilenprogramm für ein Plugin-Repository
 * auf plugins.svn.wordpress.org.
 *
 * - Befehle werden per proc_open() als Array (ohne Shell) ausgeführt.
 * - Das SVN-Passwort geht ausschließlich über stdin (--password-from-stdin,
 *   ab svn 1.10) und erscheint dadurch weder in der Prozessliste noch im Log.
 * - Die Arbeitskopie hält nur trunk/ und assets/ vollständig vor; tags/ bleibt
 *   leer und wird bei Bedarf gezielt (--parents) nachgeladen.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FSD_WPOrg_SVN {

	const REPO_BASE = 'https://plugins.svn.wordpress.org/';

	/** @var string */
	private $slug;

	/** @var string */
	private $username;

	/** @var string */
	private $password;

	/** @var string Basisordner (enthält Arbeitskopie + svn-Konfiguration). */
	private $base_dir;

	/** @var FSD_WPOrg_Log */
	private $log;

	public function __construct( $slug, $username, $password, $base_dir, FSD_WPOrg_Log $log ) {
		$this->slug     = sanitize_title( $slug );
		$this->username = (string) $username;
		$this->password = (string) $password;
		$this->base_dir = untrailingslashit( $base_dir );
		$this->log      = $log;
	}

	/** Prüft, ob svn per proc_open aufrufbar ist. */
	public static function is_available() {
		static $available = null;
		if ( null !== $available ) {
			return $available;
		}
		if ( ! function_exists( 'proc_open' ) ) {
			return $available = false;
		}
		$proc = @proc_open( array( self::binary(), '--version', '--quiet' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_resource( $proc ) ) {
			return $available = false;
		}
		// Ausgabe erst lesen, sonst bricht svn beim Schreiben mit SIGPIPE ab.
		stream_get_contents( $pipes[1] );
		stream_get_contents( $pipes[2] );
		fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $pipes[2] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $available = ( 0 === proc_close( $proc ) );
	}

	private static function binary() {
		return (string) apply_filters( 'fsd_wporg_svn_binary', 'svn' );
	}

	public function slug() {
		return $this->slug;
	}

	public function has_credentials() {
		return '' !== $this->username && '' !== $this->password;
	}

	public function url( $rel = '' ) {
		return trailingslashit( (string) apply_filters( 'fsd_wporg_repo_base', self::REPO_BASE ) ) . $this->slug . ( '' !== $rel ? '/' . ltrim( $rel, '/' ) : '' );
	}

	public function path( $rel = '' ) {
		return $this->base_dir . '/wc-' . $this->slug . ( '' !== $rel ? '/' . ltrim( $rel, '/' ) : '' );
	}

	/**
	 * Legt die Arbeitskopie an bzw. bringt sie auf HEAD.
	 *
	 * @return true|WP_Error
	 */
	public function ensure_working_copy() {
		if ( ! is_dir( $this->path( '.svn' ) ) ) {
			$result = $this->run( array( 'checkout', '--depth', 'immediates', $this->remote(), $this->wc() ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			return $this->run( array( 'update', '--set-depth', 'infinity', $this->wc( 'trunk' ), $this->wc( 'assets' ) ) );
		}

		// Nach einem abgebrochenen Lauf kann die Arbeitskopie gesperrt sein.
		$this->run( array( 'cleanup', $this->wc() ) );
		$this->run( array( 'revert', '--depth', 'infinity', $this->wc() ) );

		return $this->run( array( 'update', $this->wc() ) );
	}

	/** Lädt einen Pfad samt fehlender Elternordner in die Arbeitskopie. */
	public function update_parents( $rel ) {
		return $this->run( array( 'update', '--parents', $this->wc( $rel ) ) );
	}

	/** Fügt alle unversionierten Dateien unterhalb von $rel hinzu und entfernt fehlende. */
	public function sync_status( $rel ) {
		$result = $this->run( array( 'add', '--force', '--depth', 'infinity', $this->wc( $rel ) ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$status = $this->run( array( 'status', $this->wc( $rel ) ) );
		if ( is_wp_error( $status ) ) {
			return $status;
		}

		$missing = array();
		foreach ( preg_split( '/\R/', $status ) as $line ) {
			if ( isset( $line[0] ) && '!' === $line[0] ) {
				$missing[] = self::peg( trim( substr( $line, 8 ) ) );
			}
		}

		return $missing ? $this->run( array_merge( array( 'delete', '--force' ), $missing ) ) : true;
	}

	public function add( $rel ) {
		return $this->run( array( 'add', '--force', $this->wc( $rel ) ) );
	}

	public function delete( $rel ) {
		return $this->run( array( 'delete', '--force', $this->wc( $rel ) ) );
	}

	public function set_property( $name, $value, $rel ) {
		return $this->run( array( 'propset', $name, $value, $this->wc( $rel ) ) );
	}

	/** Prüft, ob ein Pfad im entfernten Repository existiert. */
	public function remote_exists( $rel ) {
		return ! is_wp_error( $this->run( array( 'info', $this->remote( $rel ) ), false, false ) );
	}

	/**
	 * Committet die angegebenen relativen Pfade.
	 *
	 * @return string|WP_Error svn-Ausgabe.
	 */
	public function commit( array $rels, $message ) {
		$paths = array_map( array( $this, 'wc' ), $rels );
		return $this->run( array_merge( array( 'commit', '-m', $message ), $paths ), true );
	}

	/** Serverseitige Kopie, z. B. trunk → tags/1.2.3. */
	public function remote_copy( $from, $to, $message ) {
		return $this->run( array( 'copy', $this->remote( $from ), $this->remote( $to ), '-m', $message ), true );
	}

	/**
	 * Führt einen svn-Befehl aus.
	 *
	 * @param array $args    Argumente ohne Binary.
	 * @param bool  $auth    Zugangsdaten mitsenden (für schreibende Befehle).
	 * @param bool  $log     Ergebnis protokollieren.
	 * @return string|WP_Error stdout bei Erfolg.
	 */
	private function run( array $args, $auth = false, $log = true ) {
		if ( $auth && ! $this->has_credentials() ) {
			return new WP_Error( 'fsd_svn_credentials', __( 'Bitte SVN-Benutzername und -Passwort hinterlegen.', 'freemius-dashboard' ) );
		}

		$config_dir = $this->base_dir . '/svn-config';
		wp_mkdir_p( $config_dir );

		$cmd  = array_merge( array( self::binary() ), $args, array( '--non-interactive', '--config-dir', $config_dir ) );
		if ( $auth ) {
			$cmd = array_merge( $cmd, array( '--username', $this->username, '--password-from-stdin', '--no-auth-cache' ) );
		}

		$out_file = wp_tempnam( 'fsd-svn-out' );
		$err_file = wp_tempnam( 'fsd-svn-err' );
		$env      = array(
			'PATH'   => getenv( 'PATH' ) ? getenv( 'PATH' ) : '/usr/local/bin:/usr/bin:/bin',
			'HOME'   => $config_dir,
			'LC_ALL' => 'C.UTF-8',
		);

		$proc = proc_open(
			$cmd,
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'file', $out_file, 'w' ),
				2 => array( 'file', $err_file, 'w' ),
			),
			$pipes,
			$this->base_dir,
			$env
		);

		if ( ! is_resource( $proc ) ) {
			return new WP_Error( 'fsd_svn_exec', __( 'svn konnte nicht gestartet werden.', 'freemius-dashboard' ) );
		}

		fwrite( $pipes[0], $auth ? $this->password . "\n" : '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $pipes[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$code = proc_close( $proc );

		$stdout = (string) file_get_contents( $out_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$stderr = (string) file_get_contents( $err_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		wp_delete_file( $out_file );
		wp_delete_file( $err_file );

		if ( $log ) {
			$this->log->add(
				0 === $code ? FSD_WPOrg_Log::STATUS_SUCCESS : FSD_WPOrg_Log::STATUS_ERROR,
				'svn ' . $this->describe( $args ),
				trim( $stdout . "\n" . $stderr )
			);
		}

		if ( 0 !== $code ) {
			return new WP_Error( 'fsd_svn_failed', trim( '' !== trim( $stderr ) ? $stderr : $stdout ) );
		}

		return $stdout;
	}

	/** Kurzform eines Befehls für das Protokoll (Basisordner gekürzt). */
	private function describe( array $args ) {
		return str_replace( $this->base_dir . '/', '', implode( ' ', $args ) );
	}

	/** Arbeitskopie-Pfad als svn-Argument. */
	private function wc( $rel = '' ) {
		return self::peg( $this->path( $rel ) );
	}

	/** Repository-URL als svn-Argument. */
	private function remote( $rel = '' ) {
		return self::peg( $this->url( $rel ) );
	}

	/** svn interpretiert "@" als Peg-Revision – ein abschließendes "@" verhindert das. */
	private static function peg( $target ) {
		return false !== strpos( $target, '@' ) ? $target . '@' : $target;
	}
}
