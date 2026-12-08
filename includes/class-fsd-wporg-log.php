<?php
/** Protokoll der wordpress.org-SVN-Vorgänge (Ringpuffer in wp_options). */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FSD_WPOrg_Log {
	const OPTION_KEY  = 'fsd_wporg_log';
	const MAX_ENTRIES = 200;
	const MAX_OUTPUT  = 4000;

	const STATUS_SUCCESS = 'success';
	const STATUS_ERROR   = 'error';
	const STATUS_INFO    = 'info';

	public function all() {
		$entries = get_option( self::OPTION_KEY, array() );
		return is_array( $entries ) ? $entries : array();
	}

	public function add( $status, $action, $output = '' ) {
		$output = (string) $output;
		if ( strlen( $output ) > self::MAX_OUTPUT ) {
			$output = substr( $output, 0, self::MAX_OUTPUT ) . "\n…";
		}

		$entries = $this->all();
		array_unshift(
			$entries,
			array(
				'time'   => time(),
				'status' => (string) $status,
				'action' => (string) $action,
				'output' => $output,
			)
		);
		update_option( self::OPTION_KEY, array_slice( $entries, 0, self::MAX_ENTRIES ), false );
	}

	public function clear() {
		delete_option( self::OPTION_KEY );
	}
}
