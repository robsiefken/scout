<?php
/**
 * Plugin Name:       Scout
 * Description:       A chatbot that reads the pages you choose in real time through a web-scraping MCP server, then answers visitor questions from them.
 * Version:           1.2.25
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Swedish Institute
 * License:           GPL-2.0-or-later
 * Text Domain:       live-scraper-chatbot
 */

defined( 'ABSPATH' ) || exit;

define( 'LSC_VERSION', '1.2.25' );
define( 'LSC_FILE', __FILE__ );
define( 'LSC_DIR', plugin_dir_path( __FILE__ ) );
define( 'LSC_URL', plugin_dir_url( __FILE__ ) );

require_once LSC_DIR . 'includes/class-lsc-settings.php';
require_once LSC_DIR . 'includes/class-lsc-mcp-client.php';
require_once LSC_DIR . 'includes/class-lsc-search.php';
require_once LSC_DIR . 'includes/class-lsc-scraper.php';
require_once LSC_DIR . 'includes/class-lsc-answer.php';
require_once LSC_DIR . 'includes/class-lsc-feedback.php';
require_once LSC_DIR . 'includes/class-lsc-rest.php';
require_once LSC_DIR . 'includes/class-lsc-frontend.php';
require_once LSC_DIR . 'includes/class-lsc-updates.php';

/**
 * Start the plugin classes.
 */
function lsc_init() {
	LSC_Settings::instance()->hooks();
	LSC_Feedback::maybe_install();
	LSC_Feedback::hooks();
	LSC_Rest::instance()->hooks();
	LSC_Frontend::instance()->hooks();
	LSC_Updates::hooks();
}
add_action( 'plugins_loaded', 'lsc_init' );

/**
 * On activation: save the default settings and create the feedback table.
 */
function lsc_activate() {
	LSC_Settings::activate();
	LSC_Feedback::install();
}
register_activation_hook( __FILE__, 'lsc_activate' );
