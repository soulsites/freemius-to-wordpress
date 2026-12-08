<?php
/**
 * Plugin Name:       Freemius Dashboard
 * Plugin URI:        https://github.com/soulsites/freemius-to-wordpress
 * Description:       Verbindet WordPress mit der Freemius API und zeigt Käufe, Kundendaten und Umsatz in einem minimalistischen Dashboard (Material M3) an.
 * Version:           1.13.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Freemius Dashboard
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       freemius-dashboard
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FSD_VERSION', '1.13.0' );
define( 'FSD_PLUGIN_FILE', __FILE__ );
define( 'FSD_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'FSD_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'FSD_OPTION_KEY', 'fsd_settings' );
define( 'FSD_EMAIL_OPTION_KEY', 'fsd_email_settings' );

require_once FSD_PLUGIN_DIR . 'includes/class-fsd-api.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-settings.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-email-settings.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-webhook.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-brevo-api.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-brevo-log.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-brevo.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-brevo-reconcile.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-elementor-integration.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-month-filter.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-power-users.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-dashboard.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-affiliates.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-affiliate-signup.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-coupons.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-wporg-log.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-wporg-info.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-wporg-svn.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-wporg-deployer.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-wporg.php';
require_once FSD_PLUGIN_DIR . 'includes/class-fsd-plugin.php';

register_deactivation_hook( __FILE__, array( 'FSD_Plugin', 'deactivate' ) );
FSD_Plugin::instance();
