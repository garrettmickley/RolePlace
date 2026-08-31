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
