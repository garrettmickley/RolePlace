<?php

class RolePlace_Privacy_Test extends WP_UnitTestCase {
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		foreach ( array( 'audit_events', 'commands', 'reports', 'character_requests', 'suspensions', 'presence', 'messages', 'name_history', 'characters' ) as $key ) $wpdb->query( "DELETE FROM `{$tables[ $key ]}`" );
		foreach ( array( RolePlace_Migration::STATUS_OPTION, RolePlace_Migration::WRITES_OPTION, 'roleplace_schema_version' ) as $option ) delete_option( $option );
		add_option( RolePlace_Migration::STATUS_OPTION, 'complete', '', false );
		add_option( RolePlace_Migration::WRITES_OPTION, '1', '', false );
		add_option( 'roleplace_schema_version', ROLEPLACE_SCHEMA_VERSION, '', false );
	}

	public function test_export_includes_active_and_retired_characters_and_authored_messages(): void {
		global $wpdb;
		$t = RolePlace_Installer::tables();
		$user_id = self::factory()->user->create( array( 'user_email' => 'privacy@example.test' ) );
		$place_id = (int) $wpdb->get_var( "SELECT id FROM `{$t['places']}` ORDER BY id ASC LIMIT 1" );
		$now = gmdate( 'Y-m-d H:i:s' );
		$ids = array();
		foreach ( array( array( 'Active Export', 'active', $user_id ), array( 'Retired Export', 'retired', null ) ) as $index => $spec ) {
			$wpdb->insert( $t['characters'], array( 'uuid' => wp_generate_uuid4(), 'user_id' => $user_id, 'active_user_id' => $spec[2], 'name' => $spec[0], 'name_key' => strtolower( $spec[0] ), 'status' => $spec[1], 'version' => 1, 'retired_at' => $index ? $now : null, 'created_at' => $now, 'updated_at' => $now ) );
			$ids[] = (int) $wpdb->insert_id;
		}
		$sequence = 1 + (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(MAX(sequence), 0) FROM `{$t['messages']}` WHERE place_id = %d", $place_id ) );
		$wpdb->insert( $t['messages'], array( 'message_uuid' => wp_generate_uuid4(), 'place_id' => $place_id, 'sequence' => $sequence, 'character_id' => $ids[1], 'character_name' => 'Retired Export', 'submission_uuid' => wp_generate_uuid4(), 'action' => 'Preserved authored text', 'visibility' => 'visible', 'visibility_version' => 1, 'created_at' => $now, 'updated_at' => $now ) );
		$result = RolePlace_Privacy::export( 'privacy@example.test', 1 );
		$groups = array_count_values( array_column( $result['data'], 'group_id' ) );
		$this->assertSame( 2, $groups['roleplace-character'] );
		$this->assertSame( 1, $groups['roleplace-message'] );
		$this->assertTrue( $result['done'] );
		$wpdb->delete( $t['messages'], array( 'character_id' => $ids[1] ), array( '%d' ) );
		$wpdb->query( 'DELETE FROM `' . $t['characters'] . '` WHERE id IN (' . implode( ',', $ids ) . ')' );
	}

	public function test_erasure_anonymizes_links_and_notes_but_retains_conversation(): void {
		global $wpdb;
		$t = RolePlace_Installer::tables();
		$user_id = self::factory()->user->create( array( 'user_email' => 'erase@example.test' ) );
		$place_id = (int) $wpdb->get_var( "SELECT id FROM `{$t['places']}` ORDER BY id ASC LIMIT 1" );
		$now = gmdate( 'Y-m-d H:i:s' );
		$character_uuid = wp_generate_uuid4();
		$wpdb->insert( $t['characters'], array( 'uuid' => $character_uuid, 'user_id' => $user_id, 'active_user_id' => $user_id, 'name' => 'Personal Name', 'name_key' => 'personal name', 'status' => 'active', 'version' => 1, 'created_at' => $now, 'updated_at' => $now ) );
		$character_id = (int) $wpdb->insert_id;
		$wpdb->insert( $t['name_history'], array( 'character_id' => $character_id, 'history_version' => 1, 'current_guard' => 1, 'name' => 'Personal Name', 'name_key' => 'personal name', 'valid_from' => $now, 'changed_by_user_id' => $user_id, 'change_source' => 'creation', 'created_at' => $now ) );
		$sequence = 1 + (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(MAX(sequence), 0) FROM `{$t['messages']}` WHERE place_id = %d", $place_id ) );
		$message_uuid = wp_generate_uuid4();
		$wpdb->insert( $t['messages'], array( 'message_uuid' => $message_uuid, 'place_id' => $place_id, 'sequence' => $sequence, 'character_id' => $character_id, 'character_name' => 'Personal Name', 'submission_uuid' => wp_generate_uuid4(), 'action' => 'Conversation remains', 'visibility' => 'visible', 'visibility_version' => 1, 'created_at' => $now, 'updated_at' => $now ) );
		$wpdb->insert( $t['character_requests'], array( 'request_uuid' => wp_generate_uuid4(), 'creation_idempotency_uuid' => wp_generate_uuid4(), 'place_id' => $place_id, 'character_id' => $character_id, 'requesting_user_id' => $user_id, 'request_type' => 'rename', 'requested_name' => 'Erase Me', 'requested_name_key' => 'erase me', 'participant_note' => 'Remove this personal note', 'status' => 'open', 'open_guard' => 1, 'version' => 1, 'private_note' => 'Host prose for review', 'created_at' => $now, 'updated_at' => $now ) );
		$result = RolePlace_Privacy::erase( 'erase@example.test', 1 );
		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['items_retained'] );
		$character = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$t['characters']}` WHERE id = %d", $character_id ) );
		$this->assertNotSame( (string) $user_id, (string) $character->user_id );
		$this->assertGreaterThan( '18446744000000000000', (string) $character->user_id );
		$this->assertNull( $character->active_user_id );
		$this->assertSame( 'retired', $character->status );
		$this->assertSame( 'Conversation remains', $wpdb->get_var( $wpdb->prepare( "SELECT action FROM `{$t['messages']}` WHERE message_uuid = %s", $message_uuid ) ) );
		$this->assertStringStartsWith( 'Former participant', (string) $wpdb->get_var( $wpdb->prepare( "SELECT character_name FROM `{$t['messages']}` WHERE message_uuid = %s", $message_uuid ) ) );
		$request = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$t['character_requests']}` WHERE character_id = %d", $character_id ) );
		$this->assertNull( $request->requesting_user_id );
		$this->assertNull( $request->participant_note );
		$this->assertNull( $request->requested_name );
		$this->assertNull( $request->requested_name_key );
		$this->assertSame( 'cancelled', $request->status );
		$this->assertSame( 'Host prose for review', $request->private_note );
		$this->assertNotEmpty( $wpdb->get_var( "SELECT event_uuid FROM `{$t['audit_events']}` WHERE event_type = 'privacy.moderator_note_review_required' ORDER BY id DESC LIMIT 1" ) );
		$event_count = $wpdb->get_var( "SELECT COUNT(*) FROM `{$t['audit_events']}`" );
		$this->assertFalse( RolePlace_Privacy::erase( 'erase@example.test', 1 )['items_removed'] );
		$this->assertSame( $event_count, $wpdb->get_var( "SELECT COUNT(*) FROM `{$t['audit_events']}`" ) );
	}

	private function participate( int $user_id ): int {
		global $wpdb;
		$uuid = wp_generate_uuid4();
		$now  = gmdate( 'Y-m-d H:i:s' );
		$this->assertSame( 1, $wpdb->insert( RolePlace_Installer::tables()['characters'], array(
			'uuid' => $uuid, 'user_id' => $user_id, 'active_user_id' => $user_id,
			'name' => $uuid, 'name_key' => $uuid, 'status' => 'active', 'version' => 1,
			'created_at' => $now, 'updated_at' => $now,
		) ) );
		return (int) $wpdb->insert_id;
	}

	public function test_repeated_erasure_and_account_deletion_process_new_participation(): void {
		global $wpdb;
		$table = RolePlace_Installer::tables()['characters'];
		$email = 'returning@example.test';
		$user  = self::factory()->user->create( array( 'user_email' => $email ) );
		$this->assertFalse( RolePlace_Privacy::erase( $email )['items_removed'] );
		$first = $this->participate( $user );
		$this->assertTrue( RolePlace_Privacy::erase( $email )['items_removed'] );
		$second = $this->participate( $user );
		$this->assertTrue( RolePlace_Privacy::erase( $email )['items_removed'] );
		$third = $this->participate( $user );
		$this->assertTrue( wp_delete_user( $user ) );
		$this->assertSame( 3, (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$table`
			WHERE id IN ($first,$second,$third) AND user_id <> $user AND active_user_id IS NULL
			AND status = 'retired' AND anonymized_at IS NOT NULL AND version = 2" ) );
	}

	public function test_deletion_stops_before_wordpress_removes_the_user_on_failure(): void {
		$user = self::factory()->user->create();
		$this->participate( $user );
		$stop = static fn() => static function ( $message ) {
			throw new RuntimeException( $message );
		};
		update_option( RolePlace_Migration::WRITES_OPTION, '0', false );
		add_filter( 'wp_die_handler', $stop, 99 );
		try {
			wp_delete_user( $user );
			$this->fail( 'WordPress deleted a user without confirming privacy erasure.' );
		} catch ( RuntimeException $error ) {
			$this->assertStringContainsString( 'retry', $error->getMessage() );
		} finally {
			remove_filter( 'wp_die_handler', $stop, 99 );
			update_option( RolePlace_Migration::WRITES_OPTION, '1', false );
		}
		$this->assertNotFalse( get_userdata( $user ) );
		$this->assertTrue( wp_delete_user( $user ) );
	}

	public function test_failed_update_rolls_back_character_and_command_and_allows_retry(): void {
		global $wpdb;
		$t     = RolePlace_Installer::tables();
		$email = 'rollback@example.test';
		$user  = self::factory()->user->create( array( 'user_email' => $email ) );
		$id    = $this->participate( $user );
		$fail  = static fn( $sql ) => str_starts_with( $sql, "UPDATE `{$t['messages']}`" ) ? '' : $sql;
		add_filter( 'query', $fail );
		try {
			$this->assertWPError( RolePlace_Privacy::erase( $email ) );
		} finally {
			remove_filter( 'query', $fail );
		}
		$this->assertSame( $user, (int) $wpdb->get_var( "SELECT active_user_id FROM `{$t['characters']}` WHERE id = $id" ) );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$t['commands']}` WHERE command_type = 'privacy.erase'" ) );
		$this->assertTrue( RolePlace_Privacy::erase( $email )['items_removed'] );
	}

	public function test_competing_erasure_must_wait_for_first_transaction(): void {
		global $wpdb;
		$email = 'competition@example.test';
		$user  = self::factory()->user->create( array( 'user_email' => $email ) );
		$this->participate( $user );
		$second = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$second->set_prefix( $wpdb->prefix );
		$second->suppress_errors( true );
		$this->assertNotFalse( $second->query( 'SET SESSION innodb_lock_wait_timeout = 1' ) );
		$table = RolePlace_Installer::tables()['characters'];
		$first = $wpdb;
		$other_result = null;
		$compete = static function ( $sql ) use ( $first, $second, $user, $table, &$other_result ) {
			global $wpdb;
			if ( $wpdb === $first && null === $other_result && str_starts_with( $sql, "UPDATE `$table`" ) ) {
				// Run the same service on a second connection while the first holds the locks.
				$wpdb = $second;
				try {
					$other_result = RolePlace_Privacy::erase_user( $user );
				} finally {
					$wpdb = $first;
				}
			}
			return $sql;
		};
		add_filter( 'query', $compete );
		try {
			$this->assertTrue( RolePlace_Privacy::erase_user( $user )['items_removed'] );
		} finally {
			remove_filter( 'query', $compete );
			$second->close();
		}
		$this->assertWPError( $other_result );
		$this->assertFalse( RolePlace_Privacy::erase_user( $user )['items_removed'] );
		$audit = RolePlace_Installer::tables()['audit_events'];
		$this->assertSame( 1, (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$audit` WHERE event_type = 'privacy.account_erased'" ) );
	}
}
