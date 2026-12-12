<?php

class RolePlace_Reports_Test extends WP_UnitTestCase {
	private int $user_id;
	private int $moderator_id;
	private object $character;
	private string $message_uuid;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$wpdb->query( "DELETE FROM `{$tables['reports']}`" );
		$wpdb->query( "DELETE FROM `{$tables['messages']}`" );
		$wpdb->query( "DELETE FROM `{$tables['characters']}` WHERE name_key = 'reporter' OR name_key LIKE 'reporter %'" );
		$wpdb->query( "DELETE FROM `{$tables['commands']}`" );
		$wpdb->query( "DELETE FROM `{$tables['audit_events']}`" );
		foreach ( array( RolePlace_Migration::STATUS_OPTION, RolePlace_Migration::WRITES_OPTION, 'roleplace_schema_version' ) as $option ) delete_option( $option );
		add_option( RolePlace_Migration::STATUS_OPTION, 'complete', '', false );
		add_option( RolePlace_Migration::WRITES_OPTION, '1', '', false );
		add_option( 'roleplace_schema_version', ROLEPLACE_SCHEMA_VERSION, '', false );
		$this->moderator_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_user_by( 'id', $this->moderator_id )->add_cap( 'roleplace_moderate' );
		$this->user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user = get_user_by( 'id', $this->user_id );
		$user->add_cap( 'roleplace_participate' );
		wp_set_current_user( $this->user_id );
		$now = gmdate( 'Y-m-d H:i:s' );
		$name = 'Reporter ' . $this->user_id;
		$wpdb->insert( $tables['characters'], array( 'uuid' => wp_generate_uuid4(), 'user_id' => $this->user_id, 'active_user_id' => $this->user_id, 'name' => $name, 'name_key' => strtolower( $name ), 'status' => 'active', 'version' => 1, 'created_at' => $now, 'updated_at' => $now ) );
		$this->character = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$tables['characters']}` WHERE user_id = %d", $this->user_id ) );
		$this->message_uuid = wp_generate_uuid4();
		$place_id = (int) $wpdb->get_var( "SELECT id FROM `{$tables['places']}` ORDER BY id ASC LIMIT 1" );
		$wpdb->insert( $tables['messages'], array( 'message_uuid' => $this->message_uuid, 'place_id' => $place_id, 'sequence' => 500, 'character_id' => $this->character->id, 'character_name' => 'Other', 'submission_uuid' => wp_generate_uuid4(), 'action' => 'A delivered reportable action.', 'visibility' => 'hidden', 'visibility_version' => 2, 'created_at' => $now, 'updated_at' => $now ) );
	}

	public function tear_down(): void {
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$wpdb->query( "DELETE FROM `{$tables['reports']}`" );
		$wpdb->query( "DELETE FROM `{$tables['messages']}`" );
		$wpdb->query( "DELETE FROM `{$tables['characters']}` WHERE user_id = " . (int) $this->user_id );
		parent::tear_down();
	}

	public function test_valid_delivery_token_can_report_message_hidden_after_delivery(): void {
		global $wpdb;
		$place = $wpdb->get_row( "SELECT * FROM `" . RolePlace_Installer::tables()['places'] . "` ORDER BY id ASC LIMIT 1" );
		$token = RolePlace_Reports::delivery_token( $this->message_uuid, $place->uuid, $this->character->uuid, $this->user_id );
		$result = RolePlace_Reports::create( $token, 'inappropriate_content', 'Please review this.', wp_generate_uuid4() );
		$this->assertSame( 'created', $result['state'] );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT message_visibility_at_report FROM `" . RolePlace_Installer::tables()['reports'] . "` WHERE report_uuid = %s", $result['report_uuid'] ) );
		$this->assertSame( 'hidden', $row->message_visibility_at_report );
	}

	public function test_duplicate_report_and_conflict_after_archive_restore(): void {
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$place = $wpdb->get_row( "SELECT * FROM `{$tables['places']}` ORDER BY id ASC LIMIT 1" );
		$token = RolePlace_Reports::delivery_token( $this->message_uuid, $place->uuid, $this->character->uuid, $this->user_id );
		$key = wp_generate_uuid4();
		$report = RolePlace_Reports::create( $token, 'spam', 'Test report', $key );
		$repeat = RolePlace_Reports::create( $token, 'spam', 'Test report', $key );
		$this->assertSame( 'existing', $repeat['state'] );
		$this->assertSame( $report['report_uuid'], $repeat['report_uuid'] );
		wp_set_current_user( $this->moderator_id );
		RolePlace_Archive::transition_visibility( $this->message_uuid, 'visible', 'Restored', '', wp_generate_uuid4(), 2 );
		$result = RolePlace_Reports::resolve( $report['report_uuid'], 1, 'hide_message', 'Old decision', '', wp_generate_uuid4(), 2 );
		$this->assertSame( 'stale_message', $result['code'] );
		$this->assertSame( 'open', $wpdb->get_var( "SELECT status FROM `{$tables['reports']}`" ) );
		$this->assertSame( 'visible', $wpdb->get_var( "SELECT visibility FROM `{$tables['messages']}`" ) );
	}

	public function test_altered_and_cross_user_tokens_are_rejected(): void {
		global $wpdb;
		$place = $wpdb->get_row( "SELECT * FROM `" . RolePlace_Installer::tables()['places'] . "` ORDER BY id ASC LIMIT 1" );
		$token = RolePlace_Reports::delivery_token( $this->message_uuid, $place->uuid, $this->character->uuid, $this->user_id );
		$this->assertFalse( RolePlace_Reports::create( $token . 'x', 'spam', '', wp_generate_uuid4() ) );
		$other = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $other );
		$this->assertFalse( RolePlace_Reports::create( $token, 'spam', '', wp_generate_uuid4() ) );
	}

	public function test_assignment_keeps_report_open_and_increments_version(): void {
		$report_uuid = $this->create_report();
		wp_set_current_user( $this->moderator_id );
		$result = RolePlace_Reports::assign( $report_uuid, 1, $this->moderator_id, wp_generate_uuid4() );
		$this->assertSame( 'completed', $result['state'] );
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM `' . RolePlace_Installer::tables()['reports'] . '` WHERE report_uuid = %s', $report_uuid ) );
		$this->assertSame( 'open', $row->status );
		$this->assertSame( 1, (int) $row->open_guard );
		$this->assertSame( 2, (int) $row->version );
		$this->assertSame( $this->moderator_id, (int) $row->assigned_user_id );
	}

	public function test_resolution_can_hide_message_and_emits_two_events(): void {
		global $wpdb;
		$wpdb->update( RolePlace_Installer::tables()['messages'], array( 'visibility' => 'visible' ), array( 'message_uuid' => $this->message_uuid ) );
		$report_uuid = $this->create_report();
		wp_set_current_user( $this->moderator_id );
		$command_uuid = wp_generate_uuid4();
		$result = RolePlace_Reports::resolve( $report_uuid, 1, 'hide_message', 'Confirmed policy violation', 'Host context', $command_uuid );
		$this->assertSame( 'completed', $result['state'] );
		$report = $wpdb->get_row( $wpdb->prepare( 'SELECT status, open_guard, resolution_action, version FROM `' . RolePlace_Installer::tables()['reports'] . '` WHERE report_uuid = %s', $report_uuid ) );
		$this->assertSame( 'resolved', $report->status );
		$this->assertNull( $report->open_guard );
		$this->assertSame( 'hide_message', $report->resolution_action );
		$this->assertSame( 2, (int) $report->version );
		$this->assertSame( 'hidden', $wpdb->get_var( $wpdb->prepare( 'SELECT visibility FROM `' . RolePlace_Installer::tables()['messages'] . '` WHERE message_uuid = %s', $this->message_uuid ) ) );
		$this->assertCount( 2, RolePlace_Audit::for_command( $command_uuid ) );
	}

	public function test_dismissal_rejects_stale_followup(): void {
		$report_uuid = $this->create_report();
		wp_set_current_user( $this->moderator_id );
		$this->assertSame( 'completed', RolePlace_Reports::dismiss( $report_uuid, 1, 'No violation found', '', wp_generate_uuid4() )['state'] );
		$stale = RolePlace_Reports::resolve( $report_uuid, 1, 'none', 'Too late', '', wp_generate_uuid4() );
		$this->assertSame( 'failed', $stale['state'] );
		$this->assertSame( 'stale_report', $stale['code'] );
	}

	private function create_report(): string {
		global $wpdb;
		wp_set_current_user( $this->user_id );
		$place = $wpdb->get_row( "SELECT * FROM `" . RolePlace_Installer::tables()['places'] . "` ORDER BY id ASC LIMIT 1" );
		$result = RolePlace_Reports::create( RolePlace_Reports::delivery_token( $this->message_uuid, $place->uuid, $this->character->uuid, $this->user_id ), 'harassment', 'Please review.', wp_generate_uuid4() );
		return (string) $result['report_uuid'];
	}
}
