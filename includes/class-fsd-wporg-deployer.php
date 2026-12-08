<?php
/**
 * Veröffentlicht die kostenlose Freemius-Version auf wordpress.org und pflegt
 * readme.txt sowie Banner/Icons/Screenshots (SVN-Ordner assets/).
 *
 * Ablauf eines Deploys:
 * 1. Free-ZIP der gewählten Version über die Freemius-API laden und entpacken.
 * 2. "Stable tag" in der readme.txt gegen die Version prüfen.
 * 3. trunk/ vollständig ersetzen, Änderungen in SVN registrieren, committen.
 * 4. trunk serverseitig nach tags/<version> kopieren.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FSD_WPOrg_Deployer {

	/** Erlaubte Asset-Dateinamen gemäß wordpress.org-Vorgaben. */
	const ASSET_PATTERN = '/^(?:banner-(?:772x250|1544x500)(?:-rtl)?\.(?:png|jpe?g)|icon-(?:128x128|256x256)\.(?:png|jpe?g|gif)|icon\.svg|screenshot-[1-9][0-9]*\.(?:png|jpe?g|gif))$/';

	const MIME_TYPES = array(
		'png'  => 'image/png',
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'gif'  => 'image/gif',
		'svg'  => 'image/svg+xml',
	);

	/** @var FSD_Api */
	private $api;

	/** @var FSD_WPOrg_SVN */
	private $svn;

	/** @var FSD_WPOrg_Log */
	private $log;

	/** @var string */
	private $tmp_dir;

	public function __construct( FSD_Api $api, FSD_WPOrg_SVN $svn, FSD_WPOrg_Log $log, $tmp_dir ) {
		$this->api     = $api;
		$this->svn     = $svn;
		$this->log     = $log;
		$this->tmp_dir = untrailingslashit( $tmp_dir );
	}

	/**
	 * @param int    $tag_id  Freemius-Tag-ID.
	 * @param string $version Versionsnummer des Tags.
	 * @param string $message Commit-Nachricht (optional).
	 * @return string|WP_Error Erfolgsmeldung.
	 */
	public function deploy( $tag_id, $version, $message = '' ) {
		if ( ! preg_match( '/^[0-9A-Za-z.\-+]+$/', $version ) ) {
			return new WP_Error( 'fsd_wporg_version', __( 'Ungültige Versionsnummer.', 'freemius-dashboard' ) );
		}
		if ( $this->svn->remote_exists( 'tags/' . $version ) ) {
			/* translators: %s: Version */
			return new WP_Error( 'fsd_wporg_tag_exists', sprintf( __( 'Version %s existiert auf wordpress.org bereits als Tag.', 'freemius-dashboard' ), $version ) );
		}

		$result = $this->svn->ensure_working_copy();
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$source = $this->fetch_free_version( $tag_id );
		if ( is_wp_error( $source ) ) {
			return $source;
		}

		$stable = $this->stable_tag( (string) @file_get_contents( $source . '/readme.txt' ) ); // phpcs:ignore
		if ( $stable !== $version ) {
			$this->cleanup_tmp();
			return new WP_Error(
				'fsd_wporg_stable_tag',
				/* translators: 1: Stable tag aus readme.txt, 2: Version */
				sprintf( __( '„Stable tag“ in der readme.txt (%1$s) passt nicht zur Version %2$s. Bitte im Code korrigieren und neu in Freemius deployen.', 'freemius-dashboard' ), $stable ? $stable : '—', $version )
			);
		}

		$trunk = $this->svn->path( 'trunk' );
		$this->clear_dir( $trunk );
		$this->copy_dir( $source, $trunk );
		$this->cleanup_tmp();

		$result = $this->svn->sync_status( 'trunk' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		/* translators: %s: Version */
		$message = '' !== trim( $message ) ? $message : sprintf( __( 'Update to version %s', 'freemius-dashboard' ), $version );
		$result  = $this->svn->commit( array( 'trunk' ), $message );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		/* translators: %s: Version */
		$result = $this->svn->remote_copy( 'trunk', 'tags/' . $version, sprintf( __( 'Tagging version %s', 'freemius-dashboard' ), $version ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		/* translators: %s: Version */
		$done = sprintf( __( 'Version %s wurde auf wordpress.org veröffentlicht.', 'freemius-dashboard' ), $version );
		$this->log->add( FSD_WPOrg_Log::STATUS_SUCCESS, 'deploy', $done );
		return $done;
	}

	/** @return string|WP_Error Inhalt der trunk/readme.txt. */
	public function get_readme() {
		$result = $this->svn->ensure_working_copy();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$file = $this->svn->path( 'trunk/readme.txt' );
		return file_exists( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * Schreibt die readme.txt nach trunk und – falls vorhanden – in den Tag,
	 * auf den "Stable tag" zeigt. Nur dieser Tag bestimmt die Plugin-Seite.
	 *
	 * @return string|WP_Error
	 */
	public function save_readme( $content, $message = '' ) {
		$content = str_replace( array( "\r\n", "\r" ), "\n", (string) $content );
		if ( '' === trim( $content ) ) {
			return new WP_Error( 'fsd_wporg_readme_empty', __( 'Die readme.txt darf nicht leer sein.', 'freemius-dashboard' ) );
		}

		$result = $this->svn->ensure_working_copy();
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$paths  = array( 'trunk/readme.txt' );
		$stable = $this->stable_tag( $content );

		if ( '' !== $stable && 'trunk' !== $stable && $this->svn->remote_exists( 'tags/' . $stable . '/readme.txt' ) ) {
			$result = $this->svn->update_parents( 'tags/' . $stable . '/readme.txt' );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$paths[] = 'tags/' . $stable . '/readme.txt';
		}

		foreach ( $paths as $rel ) {
			file_put_contents( $this->svn->path( $rel ), $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$this->svn->add( 'trunk/readme.txt' );

		$message = '' !== trim( $message ) ? $message : __( 'Update readme.txt', 'freemius-dashboard' );
		$result  = $this->svn->commit( $paths, $message );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return 1 === count( $paths )
			? __( 'readme.txt in trunk gespeichert.', 'freemius-dashboard' )
			/* translators: %s: Stable tag */
			: sprintf( __( 'readme.txt in trunk und tags/%s gespeichert.', 'freemius-dashboard' ), $stable );
	}

	/** @return string[] Dateinamen im assets/-Ordner der Arbeitskopie. */
	public function list_assets() {
		$dir = $this->svn->path( 'assets' );
		if ( ! is_dir( $dir ) ) {
			return array();
		}
		$files = array_values( array_filter( scandir( $dir ), static function ( $f ) use ( $dir ) {
			return '.' !== $f[0] && is_file( $dir . '/' . $f );
		} ) );
		natsort( $files );
		return array_values( $files );
	}

	public function asset_url( $file ) {
		return 'https://ps.w.org/' . rawurlencode( $this->svn->slug() ) . '/assets/' . rawurlencode( $file );
	}

	/**
	 * @param array $files Normalisierte Upload-Einträge (name, tmp_name, error).
	 * @return string|WP_Error
	 */
	public function upload_assets( array $files, $message = '' ) {
		$result = $this->svn->ensure_working_copy();
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$added = array();
		foreach ( $files as $file ) {
			if ( UPLOAD_ERR_OK !== (int) $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
				continue;
			}
			$name = strtolower( sanitize_file_name( $file['name'] ) );
			if ( ! preg_match( self::ASSET_PATTERN, $name ) ) {
				/* translators: %s: Dateiname */
				return new WP_Error( 'fsd_wporg_asset_name', sprintf( __( '„%s“ ist kein gültiger Asset-Name (z. B. banner-772x250.png, icon-256x256.png, screenshot-1.png).', 'freemius-dashboard' ), $name ) );
			}

			$target = $this->svn->path( 'assets/' . $name );
			if ( ! move_uploaded_file( $file['tmp_name'], $target ) ) {
				/* translators: %s: Dateiname */
				return new WP_Error( 'fsd_wporg_asset_move', sprintf( __( '„%s“ konnte nicht gespeichert werden.', 'freemius-dashboard' ), $name ) );
			}

			$this->svn->add( 'assets/' . $name );
			$this->svn->set_property( 'svn:mime-type', self::MIME_TYPES[ pathinfo( $name, PATHINFO_EXTENSION ) ], 'assets/' . $name );
			$added[] = $name;
		}

		if ( ! $added ) {
			return new WP_Error( 'fsd_wporg_asset_none', __( 'Keine Datei hochgeladen.', 'freemius-dashboard' ) );
		}

		$message = '' !== trim( $message ) ? $message : __( 'Update assets', 'freemius-dashboard' ) . ': ' . implode( ', ', $added );
		$result  = $this->svn->commit( array( 'assets' ), $message );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		/* translators: %s: Dateinamen */
		return sprintf( __( 'Hochgeladen: %s', 'freemius-dashboard' ), implode( ', ', $added ) );
	}

	/** @return string|WP_Error */
	public function delete_assets( array $names, $message = '' ) {
		$result = $this->svn->ensure_working_copy();
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$existing = $this->list_assets();
		$deleted  = array();
		foreach ( $names as $name ) {
			$name = basename( (string) $name );
			if ( in_array( $name, $existing, true ) && ! is_wp_error( $this->svn->delete( 'assets/' . $name ) ) ) {
				$deleted[] = $name;
			}
		}

		if ( ! $deleted ) {
			return new WP_Error( 'fsd_wporg_asset_none', __( 'Keine Datei ausgewählt.', 'freemius-dashboard' ) );
		}

		$message = '' !== trim( $message ) ? $message : __( 'Remove assets', 'freemius-dashboard' ) . ': ' . implode( ', ', $deleted );
		$result  = $this->svn->commit( array( 'assets' ), $message );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		/* translators: %s: Dateinamen */
		return sprintf( __( 'Gelöscht: %s', 'freemius-dashboard' ), implode( ', ', $deleted ) );
	}

	/** Liest "Stable tag" aus einer readme.txt. */
	public function stable_tag( $readme ) {
		return preg_match( '/^[ \t*]*Stable tag:[ \t]*(\S+)/mi', (string) $readme, $m ) ? trim( $m[1] ) : '';
	}

	/**
	 * Lädt und entpackt das Free-ZIP.
	 *
	 * @return string|WP_Error Pfad zum Plugin-Hauptordner.
	 */
	private function fetch_free_version( $tag_id ) {
		$this->cleanup_tmp();
		wp_mkdir_p( $this->tmp_dir );

		$zip    = $this->tmp_dir . '/free.zip';
		$target = $this->tmp_dir . '/extract';

		$result = $this->api->download_tag_zip( $tag_id, $zip, false );
		if ( is_wp_error( $result ) ) {
			$this->log->add( FSD_WPOrg_Log::STATUS_ERROR, 'freemius download', $result->get_error_message() );
			$this->cleanup_tmp();
			return $result;
		}
		$this->log->add( FSD_WPOrg_Log::STATUS_SUCCESS, 'freemius download', size_format( filesize( $zip ) ) );

		$result = $this->unzip( $zip, $target );
		if ( is_wp_error( $result ) ) {
			$this->cleanup_tmp();
			return $result;
		}

		// Freemius packt das Plugin in einen Unterordner – diesen als Quelle nehmen.
		$entries = array_values( array_diff( scandir( $target ), array( '.', '..', '__MACOSX' ) ) );
		if ( 1 === count( $entries ) && is_dir( $target . '/' . $entries[0] ) ) {
			$target .= '/' . $entries[0];
		}

		if ( ! file_exists( $target . '/readme.txt' ) ) {
			$this->cleanup_tmp();
			return new WP_Error( 'fsd_wporg_no_readme', __( 'Im Free-ZIP wurde keine readme.txt gefunden.', 'freemius-dashboard' ) );
		}

		return $target;
	}

	/** @return true|WP_Error */
	private function unzip( $zip, $target ) {
		if ( class_exists( 'ZipArchive' ) ) {
			$archive = new ZipArchive();
			if ( true !== $archive->open( $zip ) ) {
				return new WP_Error( 'fsd_wporg_unzip', __( 'Das ZIP konnte nicht geöffnet werden.', 'freemius-dashboard' ) );
			}
			$ok = $archive->extractTo( $target );
			$archive->close();
			return $ok ? true : new WP_Error( 'fsd_wporg_unzip', __( 'Das ZIP konnte nicht entpackt werden.', 'freemius-dashboard' ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
		$result = unzip_file( $zip, $target );
		return is_wp_error( $result ) ? $result : true;
	}

	private function cleanup_tmp() {
		if ( is_dir( $this->tmp_dir ) ) {
			$this->clear_dir( $this->tmp_dir );
			@rmdir( $this->tmp_dir ); // phpcs:ignore
		}
	}

	/** Löscht den Inhalt eines Ordners (nicht den Ordner selbst). */
	private function clear_dir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			return;
		}
		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() ); // phpcs:ignore
		}
	}

	private function copy_dir( $from, $to ) {
		wp_mkdir_p( $to );
		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $from, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);
		foreach ( $items as $item ) {
			$dest = $to . '/' . substr( $item->getPathname(), strlen( $from ) + 1 );
			if ( $item->isDir() ) {
				wp_mkdir_p( $dest );
			} else {
				copy( $item->getPathname(), $dest );
			}
		}
	}
}
