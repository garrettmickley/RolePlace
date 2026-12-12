<?php
/** Standalone regression checks with fictional data. Do not load WordPress. */
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

define( 'ROLEPLACE_PRIVACY_CHECK', true );
define( 'ABSPATH', __DIR__ . '/' );
define( 'ROLEPLACE_SCHEMA_VERSION', '2' );
require dirname( __DIR__ ) . '/fixtures/privacy-database.php';
foreach ( array( 'installer', 'migration', 'authorization', 'locks', 'commands', 'audit', 'privacy', 'plugin' ) as $class ) {
	require dirname( __DIR__, 2 ) . "/includes/class-roleplace-$class.php";
}

class WP_Error {
	public function __construct( public string $code, public string $message ) {}
	public function get_error_message() { return $this->message; }
	public function get_error_code() { return $this->code; }
}
class Deletion_Stopped extends RuntimeException {}
function wp_die( $message, ...$args ) { throw new Deletion_Stopped( $message ); }
function is_wp_error( $result ) { return $result instanceof WP_Error; }
function __( $text, $domain ) { return $text; }
function esc_html__( $text, $domain ) { return $text; }
function esc_html( $text ) { return $text; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_generate_uuid4() {
	static $counter = 0;
	return sprintf( '00000000-0000-4000-8000-%012d', ++$counter );
}
function get_option( $key, $default = false ) {
	global $enabled;
	return match ( $key ) {
		'roleplace_schema_version'       => ROLEPLACE_SCHEMA_VERSION,
		'roleplace_migration_status'     => 'complete',
		'roleplace_beta_writes_enabled'  => $enabled ? '1' : '0',
		default                          => $default,
	};
}
function get_user_by( $field, $email ) {
	global $wpdb;
	if ( 'lookup-error@example.test' === $email ) {
		$wpdb->last_error = 'Simulated private database detail';
	}
	return 'player@example.test' === $email ? (object) array( 'ID' => 7 ) : false;
}
// The old deletion hook silently skips accounts without a usable email.
function get_userdata( $id ) { return false; }

function check( $ok, $description ) {
	global $failed;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $description . PHP_EOL;
	if ( ! $ok ) {
		++$failed;
	}
}

function fixture(): Privacy_Database {
	$db = new Privacy_Database();
	$db->dbh->exec( "
		INSERT INTO wp_roleplace_characters (id, uuid, user_id, active_user_id, name, name_key, status) VALUES
			(1, 'first', 7, 7, 'Finn', 'finn', 'active'), (2, 'past', 7, NULL, 'Old', 'old', 'retired'),
			(3, 'other', 8, 8, 'Lark', 'lark', 'active');
		INSERT INTO wp_roleplace_character_name_history VALUES (1,1,'Finn','finn',7),(2,3,'Lark','lark',7);
		INSERT INTO wp_roleplace_messages VALUES (1,1,'Finn','waves','Hello',8,NULL),(2,3,'Lark','nods','Hi',7,'Check context');
		INSERT INTO wp_roleplace_character_requests (id,character_id,requesting_user_id,requested_name,requested_name_key,
			participant_note,private_note,assigned_user_id,resolved_by_user_id,status,open_guard) VALUES
			(1,1,7,'Alias','alias','Remove','Review',8,NULL,'open',1),
			(2,3,8,'Keep','keep','Other','Private',7,7,'approved',NULL),
			(3,2,7,'Past','past','Erase',NULL,NULL,7,'cancelled',NULL),
			(4,90,NULL,'Legacy','legacy',NULL,NULL,NULL,NULL,'cancelled',NULL);
		INSERT INTO wp_roleplace_reports VALUES (1,7,1,'Remove','Review',8,8,'resolved','hide_message'),
			(2,8,3,'Keep',NULL,7,7,'dismissed','none');
		INSERT INTO wp_roleplace_suspensions (id,user_id,active_user_guard,created_by_user_id,resolved_by_user_id,status)
			VALUES (1,7,7,8,NULL,'active'),(2,8,NULL,7,7,'lifted');
		INSERT INTO wp_roleplace_commands (command_uuid,actor_user_id,actor_character_id,status)
			VALUES ('earlier',7,1,'completed');
		INSERT INTO wp_roleplace_audit_events (id,actor_user_id,actor_label,subject_user_id,subject_type,before_state,after_state)
			VALUES (1,8,'Host',7,'character',NULL,'{\"requested_name\":\"Alias\"}'),
			(2,7,'Finn',8,'report','{\"assigned_user_id\":7}',NULL),
			(3,8,'Other',8,'report','{\"assigned_user_id\":\"7\",\"status\":\"resolved\"}',NULL),
			(4,8,'Other',8,'report','{\"assigned_user_id\":77}',NULL);
	" );
	return $db;
}

function erase_player() {
	return RolePlace_Privacy::erase( 'player@example.test' );
}

function rejoin() {
	global $wpdb;
	$wpdb->dbh->exec( "INSERT INTO wp_roleplace_characters (id,uuid,user_id,active_user_id,name,name_key,status)
		VALUES (4,'again',7,7,'New','new','active')" );
}

function snapshot(): array {
	global $wpdb;
	$rows = array();
	foreach ( RolePlace_Installer::tables() as $key => $table ) {
		if ( 'presence' !== $key ) {
			$rows[ $key ] = $wpdb->dbh->query( "SELECT * FROM `$table` ORDER BY 1" )->fetchAll( PDO::FETCH_ASSOC );
		}
	}
	return $rows;
}

$failed  = 0;
$enabled = true;
$wpdb    = fixture();
$legacy  = RolePlace_Audit::event_uuid( 'roleplace-privacy-7', 'privacy.erase', 'user', '7' );
$wpdb->insert( 'wp_roleplace_commands', array(
	'command_uuid' => $legacy, 'command_type' => 'privacy.erase', 'place_id' => 1,
	'target_type' => 'user', 'target_uuid' => $legacy, 'status' => 'completed',
) );
$result = erase_player();
$after  = snapshot();
check( is_array( $result ) && $result['items_removed'] && $result['items_retained'] && $result['done'], 'Erase despite a completed legacy command.' );
check( 2 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_roleplace_characters WHERE status='retired' AND user_id<>7 AND active_user_id IS NULL AND anonymized_at IS NOT NULL" ), 'Anonymize active and retired characters.' );
check( 'Finn' !== $after['name_history'][0]['name'] && 'finn' !== $after['name_history'][0]['name_key'] && 'Finn' !== $after['messages'][0]['character_name'] && 'waves' === $after['messages'][0]['action'] && 'Hello' === $after['messages'][0]['dialogue'], 'Retain conversation text without name snapshots.' );
$requests = $after['character_requests'];
check( 'cancelled' === $requests[0]['status'] && null === $requests[0]['open_guard'] && null === $requests[0]['participant_note'] && null === $requests[0]['requesting_user_id'] &&
	null === $requests[0]['requested_name'] && null === $requests[0]['requested_name_key'] && null === $requests[2]['requested_name'] && null === $requests[2]['requested_name_key'], 'Clear requested names and keys on pending and closed requests.' );
check( 'Legacy' === $requests[3]['requested_name'] && 'Keep' === $requests[1]['requested_name'] && 'Other' === $requests[1]['participant_note'] && 'Lark' === $after['characters'][2]['name'], 'Leave other players and detached historical requests intact.' );
check( null === $after['reports'][0]['participant_note'] && null === $after['reports'][0]['reporting_user_id'] && 'hide_message' === $after['reports'][0]['resolution_action'] &&
	'lifted' === $after['suspensions'][0]['status'] && null === $after['suspensions'][0]['active_user_guard'] && null === $after['suspensions'][0]['user_id'], 'Preserve decisions, lift suspensions and remove participant links.' );
check( 'Review' === $requests[0]['private_note'] && 'Review' === $after['reports'][0]['private_note'] && in_array( 'privacy.moderator_note_review_required', array_column( $after['audit_events'], 'event_type' ), true ), 'Flag retained private notes for host review.' );
check( null === $requests[1]['assigned_user_id'] && null === $requests[2]['resolved_by_user_id'] && null === $after['reports'][1]['resolved_by_user_id'] &&
	null === $after['suspensions'][1]['created_by_user_id'] && null === $after['messages'][1]['hidden_by_user_id'] && null === $after['name_history'][1]['changed_by_user_id'] &&
	null === $after['commands'][0]['actor_user_id'] && null === $after['commands'][0]['actor_character_id'], 'Remove moderator and command identifiers without erasing other participants.' );
$audit = $after['audit_events'];
check( null === $audit[0]['subject_user_id'] && ! str_contains( (string) $audit[0]['after_state'], 'Alias' ) && null === $audit[1]['actor_user_id'] && 'Finn' !== $audit[1]['actor_label'] &&
	! str_contains( (string) $audit[1]['before_state'], '7' ) && ! str_contains( (string) $audit[2]['before_state'], '7' ) &&
	str_contains( $audit[3]['before_state'], '77' ), 'Redact identifying audit snapshots, including historical assignments.' );

$repeat = erase_player();
check( is_array( $repeat ) && ! $repeat['items_removed'] && $repeat['done'] && $after === snapshot(), 'No new work means no duplicate commands, events or version changes.' );
rejoin();
$again = erase_player();
check( is_array( $again ) && $again['items_removed'] && 0 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_roleplace_characters WHERE user_id=7' ) &&
	2 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_roleplace_audit_events WHERE event_type='privacy.account_erased'" ), 'A later request erases new activity with a fresh operation ID.' );

$wpdb = new Privacy_Database();
$empty = snapshot();
check( ! RolePlace_Privacy::erase( 'missing@example.test' )['items_removed'] && ! erase_player()['items_removed'] && snapshot() === $empty, 'Unknown and empty accounts leave no records.' );
check( is_wp_error( RolePlace_Privacy::erase( 'lookup-error@example.test' ) ), 'A failed lookup is not a missing account.' );
RolePlace_Plugin::delete_user( 7 );
check( $empty === snapshot(), 'Allow deletion after verifying absence of linked data.' );
$wpdb->dbh->exec( "INSERT INTO wp_roleplace_reports (id,reporting_user_id,assigned_user_id,participant_note,private_note)
	VALUES (1,8,7,'Other player','Review')" );
$moderation = erase_player();
$report = snapshot()['reports'][0];
check( $moderation['items_removed'] && null === $report['assigned_user_id'] && 8 === $report['reporting_user_id'] &&
	'Other player' === $report['participant_note'] && 'Review' === $report['private_note'], 'Handle moderation-only accounts without touching the reporter.' );
$wpdb = fixture();
$enabled = false;
check( is_wp_error( erase_player() ) && ! $wpdb->queries, 'Disabled processing returns an error without database writes.' );
$enabled = true;

foreach ( array(
	'START TRANSACTION', 'FROM `wp_roleplace_places`', 'FROM `wp_roleplace_user_guards`', 'FROM `wp_roleplace_characters`',
	'FROM `wp_roleplace_character_requests`', 'FROM `wp_roleplace_audit_events`', 'UPDATE `wp_roleplace_characters`',
	'UPDATE `wp_roleplace_character_name_history`', 'UPDATE `wp_roleplace_messages`', 'UPDATE `wp_roleplace_reports`',
	'UPDATE `wp_roleplace_character_requests`', 'UPDATE `wp_roleplace_suspensions`', 'UPDATE `wp_roleplace_audit_events`',
	'INSERT INTO `wp_roleplace_commands`', "SET status = 'completed'", 'INSERT INTO `wp_roleplace_audit_events`',
	'DELETE FROM `wp_roleplace_user_guards`', 'COMMIT',
) as $needle ) {
	$wpdb = fixture();
	$wpdb->failures = array( $needle );
	$before = snapshot();
	$result = erase_player();
	$rollback = in_array( 'ROLLBACK', $wpdb->queries, true );
	check( is_wp_error( $result ) && $before === snapshot() && ( 'START TRANSACTION' === $needle ? 1 === count( $wpdb->queries ) : $rollback ) &&
		! str_contains( $result->get_error_message(), 'private database detail' ) &&
		( 'COMMIT' !== $needle || 'roleplace_erasure_uncertain' === $result->get_error_code() ), "Handle failure at $needle." );
}
$wpdb->failures = array();
check( erase_player()['items_removed'], 'A failed transaction leaves the account eligible for retry.' );
$wpdb = fixture();
$wpdb->failures = array( 'UPDATE `wp_roleplace_reports`', 'ROLLBACK' );
$result = erase_player();
check( is_wp_error( $result ) && 'roleplace_erasure_uncertain' === $result->get_error_code(), 'A failed rollback requires verification.' );
foreach ( array( 'UPDATE `wp_roleplace_reports`', 'COMMIT' ) as $step ) {
	$wpdb = fixture();
	$wpdb->disconnect = $step;
	$result = erase_player();
	check( is_wp_error( $result ) && 'roleplace_erasure_uncertain' === $result->get_error_code(), "Detect lost connection during $step." );
}

$wpdb = fixture();
erase_player();
rejoin();
RolePlace_Plugin::delete_user( 7 );
check( 0 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_roleplace_characters WHERE user_id=7' ), 'Delete by numeric ID after new participation, without an email.' );
RolePlace_Plugin::delete_user( 7 );
$wpdb = fixture();
$wpdb->failures = array( 'COMMIT' );
try {
	RolePlace_Plugin::delete_user( 7 );
	check( false, 'Stop deletion on an unconfirmed commit.' );
} catch ( Deletion_Stopped $error ) {
	check( ! str_contains( $error->getMessage(), 'private database detail' ) && str_contains( strtolower( $error->getMessage() ), 'retry' ), 'Stop deletion with a safe retry message.' );
}
$wpdb->failures = array();
RolePlace_Plugin::delete_user( 7 );
check( 0 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_roleplace_characters WHERE user_id=7' ), 'Allow deletion after the underlying problem is resolved.' );
exit( $failed ? 1 : 0 );
