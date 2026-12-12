<?php
/** Run with PHP CLI only. Load the plugin against stubs, never WordPress. */
if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) exit( 1 );
define( 'ABSPATH', __DIR__ . '/' );
define( 'ROLEPLACE_REQUEST_CHECK', true );
define( 'HOUR_IN_SECONDS', 3600 );
require __DIR__ . '/../fixtures/character-request-database.php';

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
		'roleplace_place_page_id' => 42,
		default => $default,
	};
}
function get_userdata( $id ) { return (object) array( 'ID' => $id, 'display_name' => 'Host ' . $id ); }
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
function get_permalink( $id = 42 ) { return 42 === $id ? 'https://fiction.invalid/inn/' : false; }
function get_post_status( $id ) { return 42 === $id ? 'publish' : false; }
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

function interaction( ?object $character, string $state = 'ready' ): string {
	$coordinator = new RolePlace_Coordinator();
	$result = $coordinator->result();
	$result->state = $state;
	$result->character = $character;
	RolePlace_Blocks::register_hooks( $coordinator );
	return RolePlace_Blocks::interaction();
}

function queue(): string {
	ob_start();
	RolePlace_Character_Requests::render_admin();
	return ob_get_clean();
}

// Submit the actual controls produced by the block and queue.
function fields( string $html, string $needle ): array {
	preg_match_all( '~<form\b.*?</form>~s', $html, $forms );
	foreach ( $forms[0] as $form ) {
		check( 1 === substr_count( $form, '<form' ), 'Nested form' );
		if ( ! str_contains( $form, $needle ) ) continue;
		check( str_contains( $form, admin_url( 'admin-post.php' ) ) && ! str_contains( $form, 'roleplace_action_text' ), 'Request posted through conversation form' );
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

function request_row( $uuid ): object {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM wp_roleplace_character_requests WHERE request_uuid = %s', $uuid ) );
}

function create_request( string $type, string $name = '' ): string {
	$uuid = wp_generate_uuid4();
	$result = RolePlace_Character_Requests::create( $type, $name, '', $uuid, wp_generate_uuid4() );
	check( 'completed' === ( $result['state'] ?? '' ), "Could not create $type request" );
	return $uuid;
}

foreach ( array( '', '_cancel', '_moderate' ) as $suffix ) {
	$hook = 'admin_post_roleplace_character_request' . $suffix;
	check( isset( $hooks[ $hook ][0] ) && is_callable( $hooks[ $hook ][0] ) && ! isset( $hooks[ $hook ][1] ), "Missing or duplicate handler for $hook" );
}
check( in_array( array( RolePlace_Character_Requests::class, 'menu' ), $hooks['admin_menu'], true ), 'Queue not registered' );
RolePlace_Character_Requests::menu();
$menu = $menus['roleplace-character-requests'];
check( 'roleplace' === $menu[0] && 'roleplace_moderate' === $menu[3] && is_callable( $menu[5] ), 'Incorrect queue location or capability' );

$mara = character( 10, 'Mara' );
$other = character( 20, 'Juniper' );
foreach ( array( 'inert', 'speculative', 'maintenance', 'configuration_error', 'logged_out', 'ineligible', 'suspended' ) as $state ) {
	check( ! str_contains( interaction( $mara, $state ), 'roleplace_character_request' ), "Exposed controls in $state" );
}
$html = interaction( $mara, 'arrival' );
$rename = fields( $html, 'value="rename"' ) + array( 'requested_name' => 'Map Keeper', 'participant_note' => 'A fictional note' );
$retire = fields( $html, 'value="retire"' );
check( $mara->uuid === $rename['character_uuid'] && '1' === $rename['character_version'], 'Missing character binding' );
$wpdb->fail_on = 'FROM `wp_roleplace_suspensions`';
submit( $rename, 403 );
$wpdb->fail_on = '';
$_SERVER['REQUEST_METHOD'] = 'GET';
submit( $rename, 403 );
$_SERVER['REQUEST_METHOD'] = 'POST';
submit( array_replace( $rename, array( '_wpnonce' => 'invalid' ) ), 403 );
foreach ( array( 0, 40 ) as $user ) submit( $rename, 403 );
$user = 10;
$enabled = false;
submit( $rename, 403 );
$enabled = true;
$wpdb->query( "INSERT INTO wp_roleplace_suspensions (user_id, status) VALUES (10, 'active')" );
submit( $rename, 403 );
$wpdb->query( 'DELETE FROM wp_roleplace_suspensions' );
submit( $retire );
check( ! $wpdb->get_var( 'SELECT COUNT(*) FROM wp_roleplace_character_requests' ), 'Unauthorized or unconfirmed submission' );
$confirmation = submit( $rename );
check( str_contains( $confirmation, get_permalink( 42 ) ) && str_contains( $confirmation, 'submitted' ), 'Missing Place confirmation' );
submit( $rename );
check( 1 === count( RolePlace_Audit::for_command( $rename['command_uuid'] ) ), 'Duplicate submission event' );
$duplicate = RolePlace_Character_Requests::create( 'rename', 'Duplicate', '', wp_generate_uuid4(), wp_generate_uuid4() );
check( 'duplicate_open_request' === $duplicate['code'], 'Duplicate open rename allowed' );
submit( $retire + array( 'confirm_retirement' => '1' ) );
$html = interaction( $mara );
check( 2 === substr_count( $html, 'value="roleplace_character_request_cancel"' ) && ! str_contains( $html, 'value="roleplace_character_request"' ), 'Expected two pending requests' );
$cancel = fields( $html, 'value="' . $retire['request_uuid'] . '"' );
submit( array_replace( $cancel, array( '_wpnonce' => 'invalid' ) ), 403 );
$user = 20;
check( ! str_contains( interaction( $other ), 'Map Keeper' ), 'Another player saw the rename' );
check( false === RolePlace_Character_Requests::cancel( $retire['request_uuid'], 1, wp_generate_uuid4() ), 'Another player cancelled the request' );
$user = 10;
check( str_contains( submit( $cancel ), get_permalink( 42 ) ) && 'cancelled' === request_row( $retire['request_uuid'] )->status, 'Could not cancel own request' );
check( ! preg_grep( '/roleplace_(presence|messages)/', $wpdb->queries ), 'Requests touched conversation' );
check( false === RolePlace_Character_Requests::approve( $rename['request_uuid'], 1, 'No', '', wp_generate_uuid4() ), 'Player moderated a request' );

$user = 30;
$html = queue();
check( false === RolePlace_Character_Requests::reject( $rename['request_uuid'], 1, '   ', 'Only a note', wp_generate_uuid4() ), 'Missing public reason accepted' );
check( str_contains( $html, 'A fictional note' ) && ! str_contains( $html, $retire['request_uuid'] ), 'Queue missing note or includes closed request' );
$assign = fields( $html, 'value="assign"' ) + array( 'moderation_action' => 'assign' );
submit( array_replace( $assign, array( '_wpnonce' => 'invalid' ) ), 403 );
$url = submit( $assign, 302 );
check( str_contains( $url, 'admin.php?page=roleplace-character-requests' ) && str_contains( $url, 'assigned' ), 'Assignment redirect or feedback missing' );
check( 30 === request_row( $rename['request_uuid'] )->assigned_user_id, 'Not assigned' );
$_GET['roleplace_result'] = 'assigned';
check( str_contains( queue(), 'notice-success' ) && str_contains( queue(), 'Host 30' ), 'Missing assignment notice or moderator' );
$_GET['roleplace_result'] = 'stale';
check( str_contains( queue(), 'notice-warning' ), 'Missing conflict notice' );
$_GET['roleplace_result'] = '<script>unsafe</script>';
check( ! str_contains( queue(), 'unsafe' ), 'Untrusted notice reflected' );
unset( $_GET['roleplace_result'] );
$user = 31;
$stale = RolePlace_Character_Requests::reject( $rename['request_uuid'], 1, 'Lost race', '', wp_generate_uuid4() );
check( 'stale_request' === $stale['code'], 'Stale decision accepted' );
$approve = fields( queue(), 'value="approve"' ) + array( 'moderation_action' => 'approve', 'public_reason' => 'Welcome aboard', 'private_note' => 'Hidden context' );
check( str_contains( submit( $approve, 302 ), 'approved' ), 'Second moderator could not approve' );
check( 2 === count( RolePlace_Audit::for_command( $approve['command_uuid'] ) ), 'Missing rename events' );
check( 'Map Keeper' === $wpdb->get_var( 'SELECT name FROM wp_roleplace_character_name_history WHERE character_id = 1 AND current_guard = 1' ), 'Name history missing' );
$user = 10;
$stale_form = fields( interaction( $mara ), 'value="retire"' );
submit( $stale_form + array( 'confirm_retirement' => '1' ) );
check( 2 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_roleplace_character_requests' ), 'Old character version accepted' );
$mara = $wpdb->get_row( 'SELECT * FROM wp_roleplace_characters WHERE id = 1' );
$html = interaction( $mara );
check( str_contains( $html, 'Welcome aboard' ) && ! str_contains( $html, 'Hidden context' ), 'Missing public reason or leaked moderator note' );
$collision = create_request( 'rename', 'Juniper' );
$user = 30;
$conflict = RolePlace_Character_Requests::approve( $collision, 1, 'Yes', '', wp_generate_uuid4() );
check( 'name_unavailable' === $conflict['code'] && 'open' === request_row( $collision )->status, 'Unavailable name approved' );
$reject = fields( queue(), 'value="reject"' ) + array( 'moderation_action' => 'reject', 'public_reason' => 'Already taken' );
check( str_contains( submit( $reject, 302 ), 'rejected' ) && 'rejected' === request_row( $collision )->status, 'Rejection failed' );
$user = 10;
$old_form = fields( interaction( $mara ), 'value="rename"' );
$pending = create_request( 'rename', 'Lantern' );
$leaving = create_request( 'retire' );
$user = 30;
$decision = wp_generate_uuid4();
check( 'completed' === RolePlace_Character_Requests::approve( $leaving, 1, 'Safe travels', 'Host only', $decision )['state'], 'Retirement failed' );
check( 'cancelled' === request_row( $pending )->status && null === request_row( $pending )->open_guard && 2 === request_row( $pending )->version, 'Rename left open' );
check( 3 === count( RolePlace_Audit::for_command( $decision ) ), 'Missing retirement audit trail' );
$user = 10;
$html = interaction( null, 'needs_character' );
check( str_contains( $html, 'Safe travels' ) && str_contains( $html, 'Map Keeper' ) && ! str_contains( $html, 'Host only' ), 'Retired history or privacy failure' );
$new = character( 10, 'Harbor' );
check( 'request_rate_limit' === RolePlace_Character_Requests::create( 'retire', '', '', wp_generate_uuid4(), wp_generate_uuid4() )['code'], 'Hourly limit lost across characters' );
$wpdb->query( "UPDATE wp_roleplace_character_requests SET created_at = '2020-01-01 00:00:00'" );
submit( $old_form + array( 'requested_name' => 'Wrong character' ) );
check( ! $wpdb->get_var( "SELECT COUNT(*) FROM wp_roleplace_character_requests WHERE status = 'open'" ), 'Old form targeted replacement character' );
$wpdb->query( "UPDATE wp_roleplace_character_requests SET resolved_at = '2020-01-02 00:00:00' WHERE public_reason = 'Welcome aboard'" );
$latest = create_request( 'retire' );
RolePlace_Character_Requests::cancel( $latest, 1, wp_generate_uuid4() );
$html = interaction( $new );
check( ! str_contains( $html, 'Welcome aboard' ) && str_contains( $html, 'Safe travels' ), 'Five-outcome history did not retain the latest decisions' );

$user = 20;
$unrelated = create_request( 'rename', 'Fox' );
$user = 10;
$direct_rename = create_request( 'rename', 'Birch' );
$direct_retire = create_request( 'retire' );
$user = 30;
$direct = wp_generate_uuid4();
check( 'completed' === RolePlace_Characters::retire( $new->uuid, 1, 'Closed', '', $direct )['state'], 'Direct retirement failed' );
foreach ( array( $direct_rename, $direct_retire ) as $id ) {
	$row = request_row( $id );
	check( 'cancelled' === $row->status && $row->public_reason && null === $row->open_guard, 'Direct retirement left request open' );
}
check( 3 === count( RolePlace_Audit::for_command( $direct ) ) && 'open' === request_row( $unrelated )->status, 'Wrong direct retirement scope or events' );

foreach ( array( 'START TRANSACTION', "AND (expires_at IS NULL", 'SELECT COUNT(*)', 'INSERT INTO `wp_roleplace_character_requests`', 'SET status = \'completed\'', 'INSERT INTO `wp_roleplace_audit_events`', 'COMMIT' ) as $failure ) {
	$user = 10;
	$wpdb = new Request_Database();
	$owner = character( 10, 'Wren' );
	$wpdb->fail_on = $failure;
	$uuid = wp_generate_uuid4();
	$command = wp_generate_uuid4();
	$result = RolePlace_Character_Requests::create( 'rename', 'Dove', '', $uuid, $command );
	$wpdb->fail_on = '';
	check( 'completed' !== ( $result['state'] ?? '' ) && ! $wpdb->get_var( 'SELECT COUNT(*) FROM wp_roleplace_character_requests' ), "False success on $failure" );
	check( 'completed' === RolePlace_Character_Requests::create( 'rename', 'Dove', '', $uuid, $command )['state'], 'Retry failed after ' . $failure );
}
$leave = create_request( 'retire' );
$wpdb->fail_on = 'FROM `wp_roleplace_character_requests`';
$html = interaction( $owner );
check( str_contains( $html, 'unavailable' ) && ! str_contains( $html, 'Simulated database detail' ) && str_contains( $html, 'Continue' ), 'History read failure misreported' );
$wpdb->fail_on = '';
$user = 30;
foreach ( array( 'SET status = \'cancelled\'', 'character_request.cancelled', 'character.retired', 'character_request.approved', 'COMMIT' ) as $failure ) {
	$wpdb->queries = array();
	$wpdb->fail_on = $failure;
	$command = wp_generate_uuid4();
	$result = RolePlace_Character_Requests::approve( $leave, 1, 'Approved', '', $command );
	$wpdb->fail_on = '';
	check( 'completed' !== ( $result['state'] ?? '' ) && in_array( 'ROLLBACK', $wpdb->queries, true ), "False success on $failure" );
	check( 'active' === $wpdb->get_var( 'SELECT status FROM wp_roleplace_characters' ) && 'open' === request_row( $uuid )->status && 'open' === request_row( $leave )->status, "Partial retirement on $failure" );
	check( ! RolePlace_Audit::for_command( $command ), "Partial audit trail on $failure" );
}
$wpdb->fail_on = 'WHERE name_key =';
$lookup = RolePlace_Character_Requests::approve( $uuid, 1, 'Name check', '', wp_generate_uuid4() );
$wpdb->fail_on = '';
check( false === $lookup && 'open' === request_row( $uuid )->status, 'An unavailable name lookup allowed approval' );
$wpdb->fail_on = 'character_request.cancelled';
$result = RolePlace_Characters::retire( $owner->uuid, 1, 'Retire', '', wp_generate_uuid4() );
$wpdb->fail_on = '';
check( false === $result && 'active' === $wpdb->get_var( 'SELECT status FROM wp_roleplace_characters' ) && 'open' === request_row( $leave )->status, 'Partial direct retirement' );
$direct_change = RolePlace_Characters::rename( $owner->uuid, 1, 'Songbird', 'New name', '', wp_generate_uuid4() );
check( 'completed' === $direct_change['state'] && 'Songbird' === $wpdb->get_var( 'SELECT name FROM wp_roleplace_characters' ), 'Direct rename failed' );
check( 'open' === request_row( $uuid )->status && 'open' === request_row( $leave )->status, 'Direct rename closed pending requests' );
check( 'stale_character' === RolePlace_Characters::retire( $owner->uuid, 1, 'Old form', '', wp_generate_uuid4() )['code'], 'Stale direct retirement succeeded' );
$user = 10;
$wpdb->query( 'UPDATE wp_roleplace_character_requests SET requesting_user_id = NULL' );
check( '' === RolePlace_Request_Views::player( null ), 'Detached requests shown to previous owner' );
echo "Character request forms, permissions, history, moderation and rollback checks passed.\n";
