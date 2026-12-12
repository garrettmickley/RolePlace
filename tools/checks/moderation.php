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
echo "Full message and permission checks passed in Reports and Archive.\n";
