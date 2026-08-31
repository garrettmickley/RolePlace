<?php

class RolePlace_Archive_Test extends WP_UnitTestCase {
	private int $user_id;
	private int $place_id;
	private string $message_uuid;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$wpdb->query( "DELETE FROM `{$tables['messages']}`" );
		$wpdb->query( "DELETE FROM `{$tables['commands']}`" );
		$wpdb->query( "DELETE FROM `{$tables['audit_events']}`" );
		$now = gmdate( 'Y-m-d H:i:s' );
		$this->place_id = (int) $wpdb->get_var( "SELECT id FROM `{$tables['places']}` ORDER BY id ASC LIMIT 1" );
		$this->user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->user_id );
		$this->message_uuid = wp_generate_uuid4();
		$wpdb->insert( $tables['messages'], array( 'message_uuid' => $this->message_uuid, 'place_id' => $this->place_id, 'sequence' => 100, 'character_id' => 0, 'character_name' => 'Archivist', 'submission_uuid' => wp_generate_uuid4(), 'action' => 'The archive test message', 'visibility' => 'visible', 'visibility_version' => 1, 'created_at' => $now, 'updated_at' => $now ) );
	}

	public function tear_down(): void {
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$wpdb->query( "DELETE FROM `{$tables['messages']}`" );
		$wpdb->query( "DELETE FROM `{$tables['commands']}`" );
		$wpdb->query( "DELETE FROM `{$tables['audit_events']}`" );
		parent::tear_down();
	}

	public function test_visibility_transition_is_audited_and_replayed(): void {
		$command_uuid = wp_generate_uuid4();
		$hidden = RolePlace_Archive::transition_visibility( $this->message_uuid, 'hidden', 'Needs review', '', $command_uuid );
		$this->assertSame( 'completed', $hidden['state'] );
		$this->assertSame( 'message.hidden', $hidden['code'] );
		$this->assertSame( 'hidden', $this->message()->visibility );
		$this->assertCount( 1, RolePlace_Audit::for_command( $command_uuid ) ?: array() );
	}

	public function test_archive_search_returns_message_uuid_and_visibility(): void {
		$rows = RolePlace_Archive::search();
		$this->assertCount( 1, $rows );
		$this->assertSame( $this->message_uuid, $rows[0]->message_uuid );
		$this->assertSame( 'visible', $rows[0]->visibility );
	}

	private function message(): object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `" . RolePlace_Installer::tables()['messages'] . "` WHERE message_uuid = %s", $this->message_uuid ) );
	}
}
