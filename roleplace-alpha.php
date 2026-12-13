<?php
/**
 * Plugin Name: RolePlace Beta
 * Plugin URI: https://github.com/garrettmickley/RolePlace
 * Update URI: https://github.com/garrettmickley/RolePlace
 * Description: A small, place-based, semi-synchronous roleplaying community.
 * Version: 0.2.0-beta.1
 * Requires at least: 6.8
 * Requires PHP: 8.1
 * Author: RolePlace contributors
 * License: GPL-2.0-or-later
 * Text Domain: roleplace
 */

defined( 'ABSPATH' ) || exit;

define( 'ROLEPLACE_VERSION', '0.2.0-beta.1' );
define( 'ROLEPLACE_SCHEMA_VERSION', '2' );
define( 'ROLEPLACE_FILE', __FILE__ );
define( 'ROLEPLACE_DIR', plugin_dir_path( __FILE__ ) );
define( 'ROLEPLACE_URL', plugin_dir_url( __FILE__ ) );
define( 'ROLEPLACE_FIRST_ARRIVAL_MESSAGE_LIMIT', 20 );
define( 'ROLEPLACE_FIRST_ARRIVAL_WINDOW_SECONDS', 3600 );
define( 'ROLEPLACE_PRESENCE_TIMEOUT_SECONDS', 7200 );
define( 'ROLEPLACE_ACTION_MAX_LENGTH', 1000 );
define( 'ROLEPLACE_DIALOGUE_MAX_LENGTH', 1000 );

require_once ROLEPLACE_DIR . 'includes/class-roleplace-result.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-installer.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-migration.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-locks.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-authorization.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-commands.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-audit.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-moderation.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-archive.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-reports.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-suspensions.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-character-transaction.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-characters.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-character-requests.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-request-views.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-privacy.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-settings.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-registration.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-coordinator.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-blocks.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-updates.php';
require_once ROLEPLACE_DIR . 'includes/class-roleplace-plugin.php';

register_activation_hook( __FILE__, array( 'RolePlace_Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'RolePlace_Installer', 'deactivate' ) );

RolePlace_Plugin::boot();
