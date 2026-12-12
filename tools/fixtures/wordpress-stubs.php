<?php
/** Run with PHP CLI only. Load the plugin against stubs, never WordPress. */
if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) exit( 1 );
define( 'ABSPATH', __DIR__ . '/' );
define( 'ROLEPLACE_REQUEST_CHECK', true );
define( 'HOUR_IN_SECONDS', 3600 );
require __DIR__ . '/character-request-database.php';

$hooks = $menus = array();
$user = 10;
$enabled = true;
$wpdb = new Request_Database();
$_SERVER['REQUEST_METHOD'] = 'POST';

function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
function plugin_dir_url( $file ) { return 'https://fiction.invalid/'; }
function wp_next_scheduled( $name ) { return 1; }
function register_activation_hook( ...$args ) {}
function register_deactivation_hook( ...$args ) {}
function add_action( $name, $callback, ...$args ) { $GLOBALS['hooks'][ $name ][] = $callback; }
function add_filter( ...$args ) {}
function add_submenu_page( ...$args ) { $GLOBALS['menus'][ $args[4] ] = $args; }
function add_management_page( ...$args ) { add_submenu_page( 'tools.php', ...$args ); }
function wp_generate_uuid4() { static $id = 0; return sprintf( '00000000-0000-4000-8000-%012d', ++$id ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function wp_trim_words( $text, $count ) {
	$words = preg_split( '/\s+/', strip_tags( $text ) );
	return implode( ' ', array_slice( $words, 0, $count ) ) . ( count( $words ) > $count ? '…' : '' );
}
function wp_html_excerpt( $text, $count, $suffix ) {
	return strlen( $text ) > $count ? substr( $text, 0, $count ) . $suffix : $text;
}
function wp_strip_all_tags( $value ) { return strip_tags( $value ); }
function wp_unslash( $value ) { return $value; }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_-]/', '', $value ) ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( $value ) ); }
function absint( $value ) { return abs( (int) $value ); }
function get_current_user_id() { return $GLOBALS['user']; }
function is_user_logged_in() { return get_current_user_id() > 0; }
function current_user_can( $cap ) {
	return match ( $cap ) {
		'roleplace_moderate' => in_array( get_current_user_id(), array( 30, 31 ), true ),
		'roleplace_participate' => in_array( get_current_user_id(), array( 10, 20 ), true ),
		default => false,
	};
}
function get_option( $name, $default = false ) {
	return match ( $name ) {
		'roleplace_schema_version' => ROLEPLACE_SCHEMA_VERSION,
		'roleplace_install_status' => 'ready',
		'roleplace_migration_status' => 'complete',
		'roleplace_beta_writes_enabled' => $GLOBALS['enabled'] ? '1' : '0',
		'roleplace_place_page_id' => $GLOBALS['place_page'] ?? 42,
		default => $default,
	};
}
function get_userdata( $id ) { return (object) array( 'ID' => $id, 'display_name' => 'Host ' . $id ); }
function get_user_by( $field, $value ) { return 'id' === $field && $value > 0 ? get_userdata( $value ) : false; }
function wp_salt( $scheme ) { return 'fictional-test-salt'; }
function wp_get_current_user() { return get_userdata( get_current_user_id() ); }
function apply_filters( $name, $value, ...$args ) { return $value; }
function __( $value, ...$args ) { return $value; }
function esc_html( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }
function esc_html__( $value, ...$args ) { return esc_html( $value ); }
function esc_html_e( $value, ...$args ) { echo esc_html( $value ); }
function esc_textarea( $value ) { return esc_html( $value ); }
function esc_attr( $value ) { return esc_html( $value ); }
function esc_attr_e( $value, ...$args ) { echo esc_attr( $value ); }
function esc_url( $value ) { return esc_html( $value ); }
function get_permalink( $id = 42 ) { return 42 === $id ? ( $GLOBALS['place_url'] ?? 'https://fiction.invalid/town/inn/' ) : false; }
function get_post_type( $id ) { return $GLOBALS['place_type'] ?? 'page'; }
function wp_validate_redirect( $url, $fallback ) { return str_starts_with( $url, home_url( '/' ) ) ? $url : $fallback; }
function get_post_status( $id ) { return 42 === $id ? ( $GLOBALS['place_status'] ?? 'publish' ) : false; }
function wp_login_url( $url ) { return '/login/'; }
function home_url( $path ) { return 'https://fiction.invalid' . $path; }
function admin_url( $path ) { return 'https://fiction.invalid/wp-admin/' . $path; }
function add_query_arg( $key, $value, $url ) { return "$url&$key=$value"; }
function wp_create_nonce( $action ) { return md5( get_current_user_id() . $action ); }
function wp_verify_nonce( $nonce, $action ) { return $nonce === wp_create_nonce( $action ) ? 1 : false; }
function wp_nonce_field( $action, $name = '_wpnonce', ...$args ) {
	echo '<input type="hidden" name="' . $name . '" value="' . wp_create_nonce( $action ) . '">';
}
function check_admin_referer( $action ) { return wp_verify_nonce( $_POST['_wpnonce'] ?? '', $action ); }
function nocache_headers() {}
class Request_Response extends Exception {}
function wp_die( $message, $title = '', $args = array() ) { throw new Request_Response( $message, $args['response'] ?? 500 ); }
function wp_safe_redirect( $url ) { throw new Request_Response( $url, 302 ); }

require dirname( __DIR__, 2 ) . '/roleplace-alpha.php';

function check( $ok, string $message ): void {
	if ( ! $ok ) throw new RuntimeException( $message );
}

function character( int $owner, string $name ): object {
	global $wpdb;
	$data = array( 'uuid' => wp_generate_uuid4(), 'user_id' => $owner, 'active_user_id' => $owner,
		'name' => $name, 'name_key' => strtolower( $name ), 'status' => 'active', 'version' => 1 );
	$wpdb->insert( 'wp_roleplace_characters', $data );
	$data['id'] = $wpdb->insert_id;
	$wpdb->insert( 'wp_roleplace_character_name_history', array( 'character_id' => $data['id'], 'current_guard' => 1, 'name' => $name, 'history_version' => 1 ) );
	return (object) $data;
}

// Submit the actual controls produced by the block and queue.
function fields( string $html, string $needle ): array {
	preg_match_all( '~<form\b.*?</form>~s', $html, $forms );
	foreach ( $forms[0] as $form ) {
		check( 1 === substr_count( $form, '<form' ), 'Nested form' );
		if ( ! str_contains( $form, $needle ) ) continue;
		check( str_contains( $form, admin_url( 'admin-post.php' ) ) && ! str_contains( $form, 'roleplace_action_text' ), 'Unexpected form target' );
		preg_match_all( '~<input[^>]*type="hidden"[^>]*name="([^"]+)"[^>]*value="([^"]*)"~', $form, $inputs );
		return array_combine( $inputs[1], $inputs[2] );
	}
	throw new RuntimeException( "Missing form for $needle" );
}

function submit( array $fields, int $expected = 200 ): string {
	global $hooks;
	$_POST = $_REQUEST = $fields;
	try {
		$hooks[ 'admin_post_' . $fields['action'] ][0]();
	} catch ( Request_Response $response ) {
		check( $expected === $response->getCode(), 'Unexpected response to ' . $fields['action'] );
		return $response->getMessage();
	} finally {
		$_POST = $_REQUEST = array();
	}
	throw new RuntimeException( 'Handler returned without responding' );
}
