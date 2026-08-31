<?php

class RolePlace_Schema_Test extends WP_UnitTestCase {
	public function test_tables_are_innodb_with_required_indexes(): void {
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		foreach ( $tables as $table ) {
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
			$this->assertSame( 'innodb', strtolower( (string) $engine ), $table );
		}

		$expected = array(
			'places'     => array( 'PRIMARY', 'place_uuid' ),
			'characters' => array( 'PRIMARY', 'character_uuid', 'character_user', 'character_name_key' ),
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
