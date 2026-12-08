<?php
/**
 * Liest den öffentlichen Stand eines Plugins aus der wordpress.org Plugin-Info-API.
 * Keine Zugangsdaten nötig.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FSD_WPOrg_Info {

	const API_URL   = 'https://api.wordpress.org/plugins/info/1.2/';
	const CACHE_TTL = HOUR_IN_SECONDS;

	/** @var string */
	private $slug;

	public function __construct( $slug ) {
		$this->slug = sanitize_title( $slug );
	}

	private function cache_key() {
		return 'fsd_wporg_info_' . md5( $this->slug );
	}

	public function flush() {
		delete_transient( $this->cache_key() );
	}

	/** @return object|WP_Error */
	public function get() {
		if ( '' === $this->slug ) {
			return new WP_Error( 'fsd_wporg_slug', __( 'Bitte den Plugin-Slug auf wordpress.org hinterlegen.', 'freemius-dashboard' ) );
		}

		$cached = get_transient( $this->cache_key() );
		if ( is_object( $cached ) ) {
			return $cached;
		}

		$url = add_query_arg(
			array(
				'action'  => 'plugin_information',
				'request' => array(
					'slug'   => $this->slug,
					'fields' => array(
						'active_installs' => true,
						'sections'        => false,
						'versions'        => false,
						'reviews'         => false,
						'banners'         => false,
						'icons'           => true,
					),
				),
			),
			self::API_URL
		);

		$response = wp_remote_get( $url, array( 'timeout' => 15 ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ) );
		if ( ! is_object( $data ) || isset( $data->error ) ) {
			$msg = is_object( $data ) && isset( $data->error ) ? (string) $data->error : __( 'Ungültige Antwort von wordpress.org.', 'freemius-dashboard' );
			return new WP_Error( 'fsd_wporg_info', $msg );
		}

		set_transient( $this->cache_key(), $data, self::CACHE_TTL );
		return $data;
	}
}
