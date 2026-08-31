<?php

class RolePlace_Suspensions_Test extends WP_UnitTestCase {
	private int $moderator_id;
	private int $participant_id;

	public function set_up(): void {
		parent::set_up();
		delete_option( RolePlace_Migration::STATUS_OPTION );
		delete_option( RolePlace_Migration::WRITES_OPTION );
		delete_option( 'roleplace_schema_version' );
		add_option( RolePlace_Migration::STATUS_OPTION, 'complete', '', false );
		add_option( RolePlace_Migration::WRITES_OPTION, '1', '', false );
		add_option( 'roleplace_schema_version', ROLEPLACE_SCHEMA_VERSION, '', false );
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$wpdb->query( "DELETE FROM `{$tables['suspensions']}`" );
		$wpdb->query( "DELETE FROM `{$tables['commands']}`" );
		$wpdb->query( "DELETE FROM `{$tables['audit_events']}`" );
		$this->moderator_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_user_by( 'id', $this->moderator_id )->add_cap( 'roleplace_moderate' );
		$this->participant_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_user_by( 'id', $this->participant_id )->add_cap( 'roleplace_participate' );
		wp_set_current_user( $this->moderator_id );
	}

	public function tear_down(): void {
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$wpdb->query( "DELETE FROM `{$tables['suspensions']}`" );
		$wpdb->query( "DELETE FROM `{$tables['commands']}`" );
		$wpdb->query( "DELETE FROM `{$tables['audit_events']}`" );
		parent::tear_down();
	}

	public function test_indefinite_suspension_blocks_participation_until_lifted(): void {
		$this->assertTrue( RolePlace_Authorization::beta_enabled(), 'Beta write gate should be enabled.' );
		$this->assertTrue( current_user_can( 'roleplace_moderate' ), 'Moderator capability should be present.' );
		$this->assertTrue( RolePlace_Authorization::can_moderate() );
		$suspension_uuid = wp_generate_uuid4();
		$result = RolePlace_Suspensions::create( $this->participant_id, null, 'Community safety review', '', $suspension_uuid, wp_generate_uuid4() );
		$this->assertSame( 'completed', $result['state'] );
		wp_set_current_user( $this->participant_id );
		$this->assertFalse( RolePlace_Authorization::can_participate() );
		wp_set_current_user( $this->moderator_id );
		$this->assertSame( 'completed', RolePlace_Suspensions::lift( $suspension_uuid, 1, 'Access restored', '', wp_generate_uuid4() )['state'] );
		wp_set_current_user( $this->participant_id );
		$this->assertTrue( RolePlace_Authorization::can_participate() );
	}

	public function test_elapsed_timed_suspension_expires_lazily_and_clears_guard(): void {
		global $wpdb;
		$this->assertTrue( RolePlace_Authorization::beta_enabled(), 'Beta write gate should be enabled.' );
		$this->assertTrue( current_user_can( 'roleplace_moderate' ), 'Moderator capability should be present.' );
		$this->assertTrue( RolePlace_Authorization::can_moderate() );
		$suspension_uuid = wp_generate_uuid4();
		$this->assertSame( 'completed', RolePlace_Suspensions::create( $this->participant_id, time() - 1, 'Short pause', '', $suspension_uuid, wp_generate_uuid4() )['state'] );
		wp_set_current_user( $this->participant_id );
		$this->assertTrue( RolePlace_Authorization::can_participate() );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT status, active_user_guard FROM `" . RolePlace_Installer::tables()['suspensions'] . "` WHERE suspension_uuid = %s", $suspension_uuid ) );
		$this->assertSame( 'expired', $row->status );
		$this->assertNull( $row->active_user_guard );
	}
}
