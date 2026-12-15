<?php
/**
 * Plugin Name:       EC Login
 * Description:       A login screen that doesn't look like WordPress: the site logo and a big headline beside a solid kit-color sign-in panel, using the Elementor kit's colors and fonts, with a small "Site by EyeCandy" credit.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Eye Candy Creative
 * Author URI:        https://eyecandycreative.net/
 * License:           GPL-2.0-or-later
 * Text Domain:       ec-login
 */

defined( 'ABSPATH' ) || exit;

define( 'ECLOGIN_VERSION', '1.0.0' );
define( 'ECLOGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ECLOGIN_URL', plugin_dir_url( __FILE__ ) );

require_once ECLOGIN_DIR . 'includes/class-updater.php';
require_once ECLOGIN_DIR . 'includes/class-login.php';

// Updates come from GitHub releases. Override the repo in wp-config.php with ECLOGIN_UPDATE_REPO if it moves.
if ( ! defined( 'ECLOGIN_UPDATE_REPO' ) ) {
	define( 'ECLOGIN_UPDATE_REPO', 'EyeCandy-Creative/EC-Login' );
}
$GLOBALS['eclogin_updater'] = new \ECLogin\GitHub_Updater( __FILE__, ECLOGIN_UPDATE_REPO, 'ec-login', ECLOGIN_VERSION );

\ECLogin\Login::init();
