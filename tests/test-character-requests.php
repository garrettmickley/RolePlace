<?php

class RolePlace_Character_Requests_Test extends WP_UnitTestCase {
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
		foreach ( array( RolePlace_Migration::STATUS_OPTION, RolePlace_Migration::WRITES_OPTION, 'roleplace_schema_version' ) as $option ) delete_option( $option );
		add_option( RolePlace_Migration::STATUS_OPTION, 'complete', '', false );
		add_option( RolePlace_Migration::WRITES_OPTION, '1', '', false );
		add_option( 'roleplace_schema_version', ROLEPLACE_SCHEMA_VERSION, '', false );
		$this->moderator_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_user_by( 'id', $this->moderator_id )->add_cap( 'roleplace_moderate' );
		$this->owner_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_user_by( 'id', $this->owner_id )->add_cap( 'roleplace_participate' );
		$now = gmdate( 'Y-m-d H:i:s' );
		$uuid = wp_generate_uuid4();
		$wpdb->insert( $tables['characters'], array( 'uuid' => $uuid, 'user_id' => $this->owner_id, 'active_user_id' => $this->owner_id, 'name' => 'Requestor', 'name_key' => 'requestor', 'status' => 'active', 'version' => 1, 'created_at' => $now, 'updated_at' => $now ) );
		$id = (int) $wpdb->insert_id;
		$wpdb->insert( $tables['name_history'], array( 'character_id' => $id, 'history_version' => 1, 'current_guard' => 1, 'name' => 'Requestor', 'name_key' => 'requestor', 'valid_from' => $now, 'changed_by_user_id' => $this->owner_id, 'change_source' => 'creation', 'created_at' => $now ) );
		$this->character = (object) array( 'id' => $id, 'uuid' => $uuid );
	}

	public function test_open_guard_rejects_concurrent_duplicate_type(): void {
		wp_set_current_user( $this->owner_id );
		$first = RolePlace_Character_Requests::create( 'rename', 'First Choice', '', wp_generate_uuid4(), wp_generate_uuid4() );
		$second = RolePlace_Character_Requests::create( 'rename', 'Second Choice', '', wp_generate_uuid4(), wp_generate_uuid4() );
		$this->assertSame( 'completed', $first['state'] );
		$this->assertSame( 'failed', $second['state'] );
		$this->assertSame( 'duplicate_open_request', $second['code'] );
	}

	public function test_rename_approval_emits_request_and_character_events(): void {
		wp_set_current_user( $this->owner_id );
		$request_uuid = wp_generate_uuid4();
		$this->assertSame( 'completed', RolePlace_Character_Requests::create( 'rename', 'Approved Name', 'Please rename me.', $request_uuid, wp_generate_uuid4() )['state'] );
		wp_set_current_user( $this->moderator_id );
		$command_uuid = wp_generate_uuid4();
		$result = RolePlace_Character_Requests::approve( $request_uuid, 1, 'Approved', 'Reviewed', $command_uuid );
		$this->assertSame( 'completed', $result['state'] );
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$this->assertSame( 'Approved Name', $wpdb->get_var( $wpdb->prepare( "SELECT name FROM `{$tables['characters']}` WHERE id = %d", $this->character->id ) ) );
		$request = $wpdb->get_row( $wpdb->prepare( "SELECT status, open_guard, version FROM `{$tables['character_requests']}` WHERE request_uuid = %s", $request_uuid ) );
		$this->assertSame( 'approved', $request->status );
		$this->assertNull( $request->open_guard );
		$this->assertSame( 2, (int) $request->version );
		$this->assertCount( 2, RolePlace_Audit::for_command( $command_uuid ) );
	}

	public function test_rejection_clears_guard_and_stale_repeat_is_cached_failure(): void {
		wp_set_current_user( $this->owner_id );
		$request_uuid = wp_generate_uuid4();
		RolePlace_Character_Requests::create( 'retire', '', '', $request_uuid, wp_generate_uuid4() );
		wp_set_current_user( $this->moderator_id );
		$this->assertSame( 'completed', RolePlace_Character_Requests::reject( $request_uuid, 1, 'Not approved', '', wp_generate_uuid4() )['state'] );
		$stale = RolePlace_Character_Requests::approve( $request_uuid, 1, 'Too late', '', wp_generate_uuid4() );
		$this->assertSame( 'failed', $stale['state'] );
		$this->assertSame( 'stale_request', $stale['code'] );
	}

	public function test_participant_can_cancel_own_open_request(): void {
		global $wpdb;
		wp_set_current_user( $this->owner_id );
		$request_uuid = wp_generate_uuid4();
		RolePlace_Character_Requests::create( 'retire', '', '', $request_uuid, wp_generate_uuid4() );
		$result = RolePlace_Character_Requests::cancel( $request_uuid, 1, wp_generate_uuid4() );
		$this->assertSame( 'completed', $result['state'] );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, open_guard, version FROM `' . RolePlace_Installer::tables()['character_requests'] . '` WHERE request_uuid = %s', $request_uuid ) );
		$this->assertSame( 'cancelled', $row->status );
		$this->assertNull( $row->open_guard );
		$this->assertSame( 2, (int) $row->version );
	}

	public function test_assignment_keeps_request_open_and_increments_version(): void {
		global $wpdb;
		wp_set_current_user( $this->owner_id );
		$request_uuid = wp_generate_uuid4();
		RolePlace_Character_Requests::create( 'retire', '', '', $request_uuid, wp_generate_uuid4() );
		wp_set_current_user( $this->moderator_id );
		$result = RolePlace_Character_Requests::assign( $request_uuid, 1, $this->moderator_id, wp_generate_uuid4() );
		$this->assertSame( 'completed', $result['state'] );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, open_guard, version, assigned_user_id FROM `' . RolePlace_Installer::tables()['character_requests'] . '` WHERE request_uuid = %s', $request_uuid ) );
		$this->assertSame( 'open', $row->status );
		$this->assertSame( 1, (int) $row->open_guard );
		$this->assertSame( 2, (int) $row->version );
		$this->assertSame( $this->moderator_id, (int) $row->assigned_user_id );
	}

	public function test_player_requests_keep_unread_position_and_remain_private_after_retirement(): void {
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$now = gmdate( 'Y-m-d H:i:s' );
		$presence = array(
			'place_id' => (int) $wpdb->get_var( "SELECT id FROM `{$tables['places']}` ORDER BY id LIMIT 1" ),
			'character_id' => $this->character->id, 'last_seen_sequence' => 7,
			'first_entered_at' => $now, 'last_looked_at' => $now,
		);
		$this->assertSame( 1, $wpdb->insert( $tables['presence'], $presence ) );
		$before = $wpdb->get_row( "SELECT * FROM `{$tables['presence']}`" );
		wp_set_current_user( $this->owner_id );
		$rename = wp_generate_uuid4();
		$retire = wp_generate_uuid4();
		$cancel = wp_generate_uuid4();
		RolePlace_Character_Requests::create( 'retire', '', '', $cancel, wp_generate_uuid4() );
		$this->assertSame( 'completed', RolePlace_Character_Requests::cancel( $cancel, 1, wp_generate_uuid4() )['state'] );
		RolePlace_Character_Requests::create( 'rename', 'Night Watch', '', $rename, wp_generate_uuid4() );
		RolePlace_Character_Requests::create( 'retire', '', '', $retire, wp_generate_uuid4() );
		$this->assertEquals( $before, $wpdb->get_row( "SELECT * FROM `{$tables['presence']}`" ) );

		$other = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_user_by( 'id', $other )->add_cap( 'roleplace_participate' );
		wp_set_current_user( $other );
		$this->assertFalse( RolePlace_Character_Requests::cancel( $rename, 1, wp_generate_uuid4() ) );
		wp_set_current_user( $this->moderator_id );
		$command = wp_generate_uuid4();
		$this->assertSame( 'completed', RolePlace_Character_Requests::approve( $retire, 1, 'Farewell', 'Internal note', $command )['state'] );
		$this->assertCount( 3, RolePlace_Audit::for_command( $command ) );
		$this->assertSame( 'cancelled', $wpdb->get_var( $wpdb->prepare( "SELECT status FROM `{$tables['character_requests']}` WHERE request_uuid = %s", $rename ) ) );
		$this->assertSame( 'stale_request', RolePlace_Character_Requests::approve( $rename, 1, 'Late decision', '', wp_generate_uuid4() )['code'] );

		wp_set_current_user( $this->owner_id );
		$html = RolePlace_Request_Views::player( null );
		$this->assertStringContainsString( 'Farewell', $html );
		$this->assertStringContainsString( 'Night Watch', $html );
		$this->assertStringNotContainsString( 'Internal note', $html );
		wp_set_current_user( $other );
		$this->assertSame( '', RolePlace_Request_Views::player( null ) );
	}

	public function test_direct_retirement_closes_both_requests_and_rejects_stale_form(): void {
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		wp_set_current_user( $this->owner_id );
		RolePlace_Character_Requests::create( 'rename', 'Map Keeper', '', wp_generate_uuid4(), wp_generate_uuid4() );
		RolePlace_Character_Requests::create( 'retire', '', '', wp_generate_uuid4(), wp_generate_uuid4() );
		wp_set_current_user( $this->moderator_id );
		$command = wp_generate_uuid4();
		$result = RolePlace_Characters::retire( $this->character->uuid, 1, 'Host retirement', '', $command );
		$this->assertSame( 'completed', $result['state'] );
		$this->assertCount( 3, RolePlace_Audit::for_command( $command ) );
		$this->assertSame( 2, (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$tables['character_requests']}` WHERE status = 'cancelled' AND version = 2 AND open_guard IS NULL AND public_reason <> ''" ) );
		$now = gmdate( 'Y-m-d H:i:s' );
		$this->assertSame( 1, $wpdb->insert( $tables['characters'], array(
			'uuid' => wp_generate_uuid4(), 'user_id' => $this->owner_id, 'active_user_id' => $this->owner_id,
			'name' => 'Next', 'name_key' => 'next', 'status' => 'active', 'version' => 1, 'created_at' => $now, 'updated_at' => $now,
		) ) );
		wp_set_current_user( $this->owner_id );
		$result = RolePlace_Character_Requests::create( 'retire', '', '', wp_generate_uuid4(), wp_generate_uuid4(), $this->character->uuid, 1 );
		$this->assertSame( 'stale_character', $result['code'] );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$tables['character_requests']}` WHERE status = 'open'" ) );
	}
}
