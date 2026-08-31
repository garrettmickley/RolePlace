<?php

class RolePlace_Commands_Test extends WP_UnitTestCase {
	public function tear_down(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM `' . RolePlace_Installer::tables()['commands'] . '`' );
		parent::tear_down();
	}

	public function test_command_claim_completion_and_replay_are_idempotent(): void {
		$uuid = wp_generate_uuid4();
		$claim = RolePlace_Commands::claim( $uuid, 1, 7, null, 'test.command', 'test', wp_generate_uuid4() );
		$this->assertSame( 'claimed', $claim['state'] );
		$this->assertTrue( RolePlace_Commands::complete( $uuid, $claim['lease_uuid'], array( 'code' => 'ok', 'subject_type' => 'test', 'subject_uuid' => 'subject', 'version' => 1 ) ) );
		$replay = RolePlace_Commands::claim( $uuid, 1, 7, null, 'test.command', 'test', RolePlace_Commands::find( $uuid )->target_uuid );
		$this->assertSame( 'completed', $replay['state'] );
		$this->assertSame( 'ok', $replay['command']->result_code );
	}

	public function test_command_binding_rejects_reuse_for_another_target(): void {
		$uuid = wp_generate_uuid4();
		$this->assertIsArray( RolePlace_Commands::claim( $uuid, 1, 7, null, 'test.command', 'test', 'target-a' ) );
		$this->assertFalse( RolePlace_Commands::claim( $uuid, 1, 7, null, 'test.command', 'test', 'target-b' ) );
	}
}
