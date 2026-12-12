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

	public function test_old_form_cannot_hide_a_restored_message(): void {
		$command = wp_generate_uuid4();
		RolePlace_Archive::transition_visibility( $this->message_uuid, 'hidden', 'Review', '', $command, 1 );
		$repeat = RolePlace_Archive::transition_visibility( $this->message_uuid, 'hidden', 'Review', '', $command, 1 );
		$this->assertSame( 'completed', $repeat['state'] );
		$this->assertCount( 1, RolePlace_Audit::for_command( $command ) );
		RolePlace_Archive::transition_visibility( $this->message_uuid, 'visible', 'Restored', '', wp_generate_uuid4(), 2 );
		$result = RolePlace_Archive::transition_visibility( $this->message_uuid, 'hidden', 'Old form', '', wp_generate_uuid4(), 1 );
		$this->assertSame( 'stale_message', $result['code'] );
		$this->assertSame( 'visible', $this->message()->visibility );
		$this->assertSame( 3, (int) $this->message()->visibility_version );
	}

	public function test_archive_search_returns_message_uuid_and_visibility(): void {
		$rows = RolePlace_Archive::search();
		$this->assertCount( 1, $rows );
		$this->assertSame( $this->message_uuid, $rows[0]->message_uuid );
		$this->assertSame( 'visible', $rows[0]->visibility );
	}

	public function test_archive_load_is_bounded_and_cursor_order_is_stable(): void {
		global $wpdb;
		$table = RolePlace_Installer::tables()['messages'];
		$now = gmdate( 'Y-m-d H:i:s' );
		for ( $sequence = 101; $sequence <= 249; ++$sequence ) {
			$wpdb->insert( $table, array( 'message_uuid' => wp_generate_uuid4(), 'place_id' => $this->place_id, 'sequence' => $sequence, 'character_id' => 0, 'character_name' => 'Load Test', 'submission_uuid' => wp_generate_uuid4(), 'action' => 'Bounded archive row ' . $sequence, 'visibility' => 'visible', 'visibility_version' => 1, 'created_at' => $now, 'updated_at' => $now ) );
		}
		$first = RolePlace_Archive::search( '', 100 );
		$this->assertCount( 100, $first );
		$last = end( $first );
		$cursor = strtotime( $last->created_at . ' UTC' ) . ':' . $last->id;
		$second = RolePlace_Archive::search( '', 100, $cursor );
		$this->assertCount( 50, $second );
		$this->assertLessThan( (int) $last->id, (int) $second[0]->id );
		$this->assertSame( array(), RolePlace_Archive::search( '*' ) );
		$this->assertSame( array(), RolePlace_Archive::search( str_repeat( 'x', 101 ) ) );
	}

	private function message(): object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `" . RolePlace_Installer::tables()['messages'] . "` WHERE message_uuid = %s", $this->message_uuid ) );
	}
}
