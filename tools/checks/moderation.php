<?php
require __DIR__ . '/../fixtures/wordpress-stubs.php';

function admin_screen( callable $render ): string {
	ob_start();
	try {
		$render();
		return ob_get_contents();
	} finally {
		ob_end_clean();
	}
}

$archive = array( RolePlace_Archive::class, 'render' );
$reports = array( RolePlace_Reports::class, 'render_admin' );
$tables = RolePlace_Installer::tables();
$owner = character( 10, 'Juniper' );
$action = str_repeat( 'paces ', 65 ) . "pauses\n\n<em>last action</em>";
$dialogue = str_repeat( 'hello ', 65 ) . "wait\r\n<script>last words</script>";
$cases = array( array( $action, $dialogue ), array( $action, null ), array( null, $dialogue ), array( '0', str_repeat( 'a', 900 ) ) );
foreach ( $cases as $i => [ $act, $say ] ) {
	$message = wp_generate_uuid4();
	$report = wp_generate_uuid4();
	$wpdb->insert( $tables['messages'], array(
		'place_id' => 1, 'message_uuid' => $message, 'sequence' => $i + 1, 'character_name' => 'Mara',
		'action' => $act, 'dialogue' => $say, 'visibility' => 'visible', 'visibility_version' => 1, 'created_at' => '2026-01-01 10:00:00',
	) );
	$wpdb->insert( $tables['reports'], array(
		'place_id' => 1, 'report_uuid' => $report, 'message_id' => $wpdb->insert_id, 'message_uuid' => $message,
		'reporting_user_id' => 10, 'reporting_character_id' => $owner->id, 'message_visibility_at_report' => 'visible',
		'status' => 'open', 'version' => 1, 'open_guard' => 1, 'category' => 'other', 'participant_note' => 'Please check',
	) );
}

foreach ( array( $archive, $reports ) as $screen ) {
	$user = 10;
	$queries = count( $wpdb->queries );
	try {
		admin_screen( $screen );
		throw new RuntimeException( 'Player accessed moderator screen' );
	} catch ( Request_Response $response ) {
		check( 403 === $response->getCode() && $queries === count( $wpdb->queries ), 'Message lookup before permission check' );
	}
	$user = 30;
	$html = admin_screen( $screen );
	preg_match_all( '~<details[^>]*>\s*<summary>(.*?)</summary>(.*?)</details>~s', $html, $matches );
	check( count( $cases ) === count( $matches[0] ), 'Missing keyboard disclosure on ' . $screen[0] );
	foreach ( $matches[1] as $preview ) {
		check( strlen( $preview ) < 400 && ! str_contains( $preview, 'last words' ), 'Preview did not stay compact' );
	}
	$full = implode( '', $matches[2] );
	check( ! str_contains( $html, '<script>' ) && ! str_contains( $html, '<em>' ), 'Moderator markup was interpreted as HTML' );
	check( 2 === substr_count( $full, nl2br( esc_html( $action ) ) ) && 2 === substr_count( $full, nl2br( esc_html( $dialogue ) ) ), 'Lost text, line breaks or single-field messages' );
	check( 3 === substr_count( $full, '<strong>Action</strong>' ) && 3 === substr_count( $full, '<strong>Dialogue</strong>' ), 'Missing or empty field labels' );
	check( str_contains( $full, '>0<' ) && str_contains( $full, str_repeat( 'a', 900 ) ), 'Zero or long unbroken text lost' );
	check( str_contains( $html, $screen === $archive ? 'roleplace_message_visibility' : 'roleplace_moderate_report' ), 'Missing moderation controls' );
}

function moderate_form( array $form, callable $screen, string $expected, string $notice ): void {
	$url = submit( $form, 302 );
	parse_str( parse_url( $url, PHP_URL_QUERY ), $_GET );
	check( $expected === ( $_GET['roleplace_result'] ?? null ) && ! str_contains( $url, 'Confidential' ), "Expected safe $expected redirect" );
	$html = admin_screen( $screen );
	check( str_contains( $html, "notice-$notice" ) && ! str_contains( $html, 'Confidential' ), "Missing $expected notice or private note exposed" );
	$_GET = array();
}

$characters = array( RolePlace_Characters::class, 'render_admin' );
$suspensions = array( RolePlace_Suspensions::class, 'render' );
foreach ( array( $archive, $reports, $characters, $suspensions ) as $screen ) {
	foreach ( array( '<script>unknown</script>', array( 'failed' ), 'unknown' ) as $unknown ) {
		$_GET['roleplace_result'] = $unknown;
		$html = admin_screen( $screen );
		check( ! str_contains( $html, 'class="notice ' ) && ! str_contains( $html, 'unknown' ), 'Unknown result displayed' );
	}
	$_GET = array();
}

$reason = array( 'public_reason' => 'Reviewed', 'private_note' => 'Confidential' );
// Keep a report form open across a hide and restore in Archive.
$old_report = fields( admin_screen( $reports ), 'value="' . $report . '"' ) + $reason + array( 'moderation_action' => 'resolve', 'resolution_action' => 'hide_message' );
$hide = fields( admin_screen( $archive ), 'value="roleplace_message_visibility"' ) + $reason;
moderate_form( $hide, $archive, 'message.hidden', 'success' );
moderate_form( $hide, $archive, 'duplicate', 'info' );
check( 1 === count( RolePlace_Audit::for_command( $hide['command_uuid'] ) ), 'Duplicate hide event' );
$restore = fields( admin_screen( $archive ), 'value="visible"' ) + $reason;
moderate_form( $restore, $archive, 'message.restored', 'success' );
$hide['command_uuid'] = wp_generate_uuid4();
moderate_form( $hide, $archive, 'stale', 'warning' );
moderate_form( $old_report, $reports, 'stale', 'warning' );
check( 'visible' === $wpdb->get_var( "SELECT visibility FROM wp_roleplace_messages WHERE id = 4" ), 'Stale archive action changed visibility' );
$busy = fields( admin_screen( $archive ), 'value="roleplace_message_visibility"' ) + $reason;
RolePlace_Commands::claim( $busy['command_uuid'], 1, 30, null, 'message.visibility', 'message', $busy['message_uuid'] );
moderate_form( $busy, $archive, 'pending', 'info' );

$assign = fields( admin_screen( $reports ), 'value="assign"' ) + array( 'moderation_action' => 'assign' );
moderate_form( $assign, $reports, 'report.assigned', 'success' );
$assign['command_uuid'] = wp_generate_uuid4();
moderate_form( $assign, $reports, 'stale', 'warning' );
moderate_form( $assign, $reports, 'stale', 'warning' );
$resolve = fields( admin_screen( $reports ), 'value="resolve"' ) + $reason + array( 'moderation_action' => 'resolve', 'resolution_action' => 'hide_message' );
foreach ( array( 'START TRANSACTION', 'UPDATE `wp_roleplace_reports`', 'COMMIT' ) as $fail ) {
	$wpdb->fail_on = $fail;
	moderate_form( $resolve, $reports, 'failed', 'error' );
	$wpdb->fail_on = '';
	check( 'open' === $wpdb->get_var( 'SELECT status FROM wp_roleplace_reports WHERE id = 1' ), 'Report partially resolved' );
	check( 'visible' === $wpdb->get_var( 'SELECT visibility FROM wp_roleplace_messages WHERE id = 1' ), 'Message partially hidden' );
}
moderate_form( $resolve, $reports, 'report.resolved', 'success' );
moderate_form( $resolve, $reports, 'duplicate', 'info' );
$dismiss = fields( admin_screen( $reports ), 'value="dismiss"' ) + $reason + array( 'moderation_action' => 'dismiss' );
moderate_form( $dismiss, $reports, 'report.dismissed', 'success' );

$rename = fields( admin_screen( $characters ), 'value="rename"' ) + $reason + array( 'moderation_action' => 'rename', 'new_name' => 'Scout' );
moderate_form( $rename, $characters, 'character.renamed', 'success' );
$rename['command_uuid'] = wp_generate_uuid4();
moderate_form( $rename, $characters, 'stale', 'warning' );
moderate_form( array_replace( $rename, array( 'public_reason' => '' ) ), $characters, 'failed', 'error' );

$pause = fields( admin_screen( $suspensions ), 'value="roleplace_create_suspension"' ) + $reason + array( 'user_id' => '20' );
moderate_form( $pause, $suspensions, 'suspension.created', 'success' );
$again = fields( admin_screen( $suspensions ), 'value="roleplace_create_suspension"' ) + $reason + array( 'user_id' => '20' );
moderate_form( $again, $suspensions, 'active_suspension', 'warning' );
$lift = fields( admin_screen( $suspensions ), 'value="roleplace_lift_suspension"' ) + $reason;
$wpdb->fail_on = 'COMMIT';
moderate_form( $lift, $suspensions, 'failed', 'error' );
$wpdb->fail_on = '';
moderate_form( $lift, $suspensions, 'suspension.lifted', 'success' );
$lift['command_uuid'] = wp_generate_uuid4();
moderate_form( $lift, $suspensions, 'stale', 'warning' );

$user = 10;
$wpdb->queries = array();
$place = $wpdb->get_var( 'SELECT uuid FROM wp_roleplace_places' );
$token = RolePlace_Reports::delivery_token( $message, $place, $owner->uuid, $user );
$form = array(
	'action' => 'roleplace_create_report', '_roleplace_report_nonce' => wp_create_nonce( 'roleplace_create_report' ),
	'token' => $token, 'category' => 'other', 'note' => 'Test note', 'idempotency_uuid' => wp_generate_uuid4(),
);
$wpdb->query( 'DELETE FROM wp_roleplace_reports' );
$confirmation = submit( $form );
check( str_contains( $confirmation, get_permalink() ) && str_contains( $confirmation, 'recorded' ), 'Missing nested Place link' );
check( str_contains( submit( $form ), 'already' ) && 1 === $wpdb->get_var( 'SELECT COUNT(*) FROM wp_roleplace_reports' ), 'Duplicate report created' );
for ( $id = 5; $id <= 8; ++$id ) {
	$wpdb->insert( $tables['reports'], array( 'message_id' => $id, 'reporting_user_id' => 10, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
}
check( str_contains( submit( $form ), 'already' ), 'Rate limiting obscured a successful retry' );
$bad = array_replace( $form, array( '_roleplace_report_nonce' => 'expired' ) );
check( str_contains( submit( $bad, 400 ), get_permalink() ), 'Missing failure return link' );
foreach ( array( 'place_page' => 0, 'place_status' => 'draft', 'place_type' => 'post', 'place_url' => 'https://outside.invalid/', 'place_page_missing' => 77 ) as $key => $value ) {
	$key = 'place_page_missing' === $key ? 'place_page' : $key;
	$GLOBALS[ $key ] = $value;
	$html = submit( $bad, 400 );
	check( str_contains( $html, 'href="' . home_url( '/' ) . '"' ) && ! str_contains( $html, 'outside.invalid' ), "Unsafe report fallback for $key" );
	unset( $GLOBALS[ $key ] );
}
check( ! preg_grep( '/roleplace_presence|UPDATE .*roleplace_messages/', $wpdb->queries ), 'Report confirmation consumed conversation' );

echo "Full message and permission checks passed in Reports and Archive.\n";
echo "Moderation outcomes, stale versions, retries and duplicate submissions passed.\n";
echo "Report confirmations use the published Place or a safe home link without consuming conversation.\n";
