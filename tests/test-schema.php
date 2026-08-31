<?php

class RolePlace_Schema_Test extends WP_UnitTestCase {
	public function test_migration_records_verified_completion(): void {
		global $wpdb;
		$this->assertSame( 'complete', get_option( RolePlace_Migration::STATUS_OPTION ) );
		$this->assertSame( ROLEPLACE_SCHEMA_VERSION, (string) get_option( 'roleplace_schema_version' ) );
		$this->assertSame( '1', (string) get_option( RolePlace_Migration::WRITES_OPTION ) );
		$this->assertTrue( RolePlace_Installer::is_ready() );
		$this->assertContains( 'PRIMARY', $wpdb->get_col( 'SHOW INDEX FROM `' . RolePlace_Installer::tables()['user_guards'] . '`', 2 ) );
	}

	public function test_incomplete_migration_enters_maintenance_without_lifecycle(): void {
		$status = get_option( RolePlace_Migration::STATUS_OPTION );
		$writes = get_option( RolePlace_Migration::WRITES_OPTION );
		update_option( RolePlace_Migration::STATUS_OPTION, 'failed', false );
		update_option( RolePlace_Migration::WRITES_OPTION, '0', false );

		$coordinator = new RolePlace_Coordinator();
		$coordinator->prepare();
		$this->assertSame( 'maintenance', $coordinator->result()->state );

		update_option( RolePlace_Migration::STATUS_OPTION, $status, false );
		update_option( RolePlace_Migration::WRITES_OPTION, $writes, false );
	}

	public function test_beta_authorization_is_disabled_by_the_write_gate(): void {
		$this->assertTrue( RolePlace_Authorization::beta_enabled() );
		update_option( RolePlace_Migration::WRITES_OPTION, '0', false );
		$this->assertFalse( RolePlace_Authorization::beta_enabled() );
		$this->assertFalse( RolePlace_Authorization::feature_enabled( 'archive' ) );
		update_option( RolePlace_Migration::WRITES_OPTION, '1', false );
		$this->assertFalse( RolePlace_Authorization::feature_enabled( 'unknown' ) );
	}

	public function test_interrupted_migration_resumes_and_preserves_message_data(): void {
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$place  = $wpdb->get_row( "SELECT id FROM `{$tables['places']}` ORDER BY id ASC LIMIT 1" );
		$text   = 'Legacy message survives the resumable upgrade.';
		$sequence = 1 + (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(MAX(sequence), 0) FROM `{$tables['messages']}` WHERE place_id = %d", $place->id ) );
		$wpdb->insert( $tables['messages'], array( 'place_id' => $place->id, 'sequence' => $sequence, 'character_id' => 1, 'character_name' => 'Legacy', 'submission_uuid' => wp_generate_uuid4(), 'action' => $text, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		$id = (int) $wpdb->insert_id;
		update_option( 'roleplace_schema_version', '1', false );
		update_option( RolePlace_Migration::STATUS_OPTION, 'failed', false );
		update_option( RolePlace_Migration::WRITES_OPTION, '0', false );
		RolePlace_Migration::run();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT message_uuid, action FROM `{$tables['messages']}` WHERE id = %d", $id ) );
		$this->assertSame( $text, $row->action );
		$this->assertNotEmpty( $row->message_uuid );
		$this->assertTrue( RolePlace_Installer::is_ready() );
		$wpdb->delete( $tables['messages'], array( 'id' => $id ), array( '%d' ) );
	}

	public function test_retired_owners_can_repeat_but_active_owner_cannot(): void {
		global $wpdb;
		$table = RolePlace_Installer::tables()['characters'];
		$user  = 777000;
		$now   = gmdate( 'Y-m-d H:i:s' );
		foreach ( array( 'retired one', 'retired two' ) as $name ) {
			$this->assertSame( 1, $wpdb->insert( $table, array( 'uuid' => wp_generate_uuid4(), 'user_id' => $user, 'active_user_id' => null, 'name' => $name, 'name_key' => $name, 'status' => 'retired', 'version' => 1, 'retired_at' => $now, 'created_at' => $now, 'updated_at' => $now ) ) );
		}
		$this->assertSame( 2, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$table` WHERE user_id = %d", $user ) ) );
		$this->assertSame( 1, $wpdb->insert( $table, array( 'uuid' => wp_generate_uuid4(), 'user_id' => $user, 'active_user_id' => $user, 'name' => 'active one', 'name_key' => 'active one', 'status' => 'active', 'version' => 1, 'created_at' => $now, 'updated_at' => $now ) ) );
		$previous_suppression = $wpdb->suppress_errors( true );
		$this->assertFalse( $wpdb->insert( $table, array( 'uuid' => wp_generate_uuid4(), 'user_id' => $user, 'active_user_id' => $user, 'name' => 'active two', 'name_key' => 'active two', 'status' => 'active', 'version' => 1, 'created_at' => $now, 'updated_at' => $now ) ) );
		$wpdb->suppress_errors( $previous_suppression );
		$wpdb->delete( $table, array( 'user_id' => $user ), array( '%d' ) );
	}

	public function test_active_suspension_guard_is_database_enforced(): void {
		global $wpdb;
		$table = RolePlace_Installer::tables()['suspensions'];
		$now   = gmdate( 'Y-m-d H:i:s' );
		$user  = 778000;
		$base  = array( 'suspension_uuid' => wp_generate_uuid4(), 'place_id' => 1, 'user_id' => $user, 'active_user_guard' => $user, 'status' => 'active', 'version' => 1, 'public_reason' => 'test', 'starts_at' => $now, 'created_at' => $now, 'updated_at' => $now );
		$this->assertSame( 1, $wpdb->insert( $table, $base ) );
		$base['suspension_uuid'] = wp_generate_uuid4();
		$previous_suppression = $wpdb->suppress_errors( true );
		$this->assertFalse( $wpdb->insert( $table, $base ) );
		$wpdb->suppress_errors( $previous_suppression );
		$wpdb->delete( $table, array( 'user_id' => $user ), array( '%d' ) );
	}

	public function test_tables_are_innodb_with_required_indexes(): void {
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		foreach ( $tables as $table ) {
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
			$this->assertSame( 'innodb', strtolower( (string) $engine ), $table );
		}
		$this->assertTrue( RolePlace_Installer::verify_beta_additive_schema() );

		$expected = array(
			'places'     => array( 'PRIMARY', 'place_uuid' ),
			'characters' => array( 'PRIMARY', 'character_uuid', 'active_user', 'owner_history', 'character_name_key' ),
			'messages'   => array( 'PRIMARY', 'place_sequence', 'place_character_submission', 'place_arrival' ),
			'presence'   => array( 'PRIMARY' ),
		);
		foreach ( $expected as $key => $indexes ) {
			$actual = $wpdb->get_col( "SHOW INDEX FROM `{$tables[$key]}`", 2 );
			foreach ( $indexes as $index ) {
				$this->assertContains( $index, $actual, "$key.$index" );
			}
		}
	}
}
