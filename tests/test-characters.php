<?php

class RolePlace_Characters_Test extends WP_UnitTestCase {
	private int $moderator_id;
	private int $owner_id;
	private object $character;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		foreach ( array( 'audit_events', 'commands', 'presence', 'name_history', 'character_requests', 'characters' ) as $key ) {
			$wpdb->query( "DELETE FROM `{$tables[ $key ]}`" );
		}
		delete_option( RolePlace_Migration::STATUS_OPTION );
		delete_option( RolePlace_Migration::WRITES_OPTION );
		delete_option( 'roleplace_schema_version' );
		add_option( RolePlace_Migration::STATUS_OPTION, 'complete', '', false );
		add_option( RolePlace_Migration::WRITES_OPTION, '1', '', false );
		add_option( 'roleplace_schema_version', ROLEPLACE_SCHEMA_VERSION, '', false );
		$this->moderator_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_user_by( 'id', $this->moderator_id )->add_cap( 'roleplace_moderate' );
		$this->owner_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$now = gmdate( 'Y-m-d H:i:s' );
		$uuid = wp_generate_uuid4();
		$wpdb->insert( $tables['characters'], array( 'uuid' => $uuid, 'user_id' => $this->owner_id, 'active_user_id' => $this->owner_id, 'name' => 'Original Name', 'name_key' => 'original name', 'status' => 'active', 'version' => 1, 'created_at' => $now, 'updated_at' => $now ) );
		$id = (int) $wpdb->insert_id;
		$wpdb->insert( $tables['name_history'], array( 'character_id' => $id, 'history_version' => 1, 'current_guard' => 1, 'name' => 'Original Name', 'name_key' => 'original name', 'valid_from' => $now, 'changed_by_user_id' => $this->owner_id, 'change_source' => 'creation', 'created_at' => $now ) );
		$this->character = (object) array( 'id' => $id, 'uuid' => $uuid );
		wp_set_current_user( $this->moderator_id );
	}

	public function test_direct_rename_updates_history_and_audit_atomically(): void {
		global $wpdb;
		$command_uuid = wp_generate_uuid4();
		$result = RolePlace_Characters::rename( $this->character->uuid, 1, 'New Name', 'Host-approved rename', 'Context', $command_uuid );
		$this->assertSame( 'completed', $result['state'] );
		$this->assertSame( 2, $result['version'] );
		$tables = RolePlace_Installer::tables();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT name, version FROM `{$tables['characters']}` WHERE id = %d", $this->character->id ) );
		$this->assertSame( 'New Name', $row->name );
		$this->assertSame( 2, (int) $row->version );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$tables['name_history']}` WHERE character_id = %d AND current_guard = 1 AND history_version = 2", $this->character->id ) ) );
		$this->assertCount( 1, RolePlace_Audit::for_command( $command_uuid ) );
	}

	public function test_stale_rename_is_deterministically_failed_without_change(): void {
		$result = RolePlace_Characters::rename( $this->character->uuid, 2, 'Never Applied', 'Rename', '', wp_generate_uuid4() );
		$this->assertSame( 'failed', $result['state'] );
		$this->assertSame( 'stale_character', $result['code'] );
		$this->assertSame( 'failed', RolePlace_Commands::find( $this->command_uuid_from_last_row() )->status );
	}

	public function test_retirement_releases_active_owner_for_replacement(): void {
		global $wpdb;
		$result = RolePlace_Characters::retire( $this->character->uuid, 1, 'Character retired', '', wp_generate_uuid4() );
		$this->assertSame( 'completed', $result['state'] );
		$tables = RolePlace_Installer::tables();
		$retired = $wpdb->get_row( $wpdb->prepare( "SELECT status, active_user_id, version FROM `{$tables['characters']}` WHERE id = %d", $this->character->id ) );
		$this->assertSame( 'retired', $retired->status );
		$this->assertNull( $retired->active_user_id );
		$now = gmdate( 'Y-m-d H:i:s' );
		$this->assertSame( 1, $wpdb->insert( $tables['characters'], array( 'uuid' => wp_generate_uuid4(), 'user_id' => $this->owner_id, 'active_user_id' => $this->owner_id, 'name' => 'Replacement', 'name_key' => 'replacement', 'status' => 'active', 'version' => 1, 'created_at' => $now, 'updated_at' => $now ) ) );
		$this->assertSame( 2, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$tables['characters']}` WHERE user_id = %d", $this->owner_id ) ) );
	}

	private function command_uuid_from_last_row(): string {
		global $wpdb;
		$table = RolePlace_Installer::tables()['commands'];
		return (string) $wpdb->get_var( "SELECT command_uuid FROM `$table` ORDER BY id DESC LIMIT 1" );
	}
}
