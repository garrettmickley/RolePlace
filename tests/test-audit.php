<?php

class RolePlace_Audit_Test extends WP_UnitTestCase {
	public function tear_down(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM `' . RolePlace_Installer::tables()['audit_events'] . '`' );
		parent::tear_down();
	}

	public function test_one_command_can_record_multiple_transition_events(): void {
		$command = wp_generate_uuid4();
		$request_uuid = wp_generate_uuid4();
		$character_uuid = wp_generate_uuid4();
		$first = RolePlace_Audit::record( array( 'command_uuid' => $command, 'place_id' => 1, 'actor_type' => 'moderator', 'event_type' => 'request.approved', 'subject_type' => 'request', 'subject_uuid' => $request_uuid, 'ordinal' => 0, 'after_state' => array( 'status' => 'approved' ) ) );
		$second = RolePlace_Audit::record( array( 'command_uuid' => $command, 'place_id' => 1, 'actor_type' => 'moderator', 'event_type' => 'character.renamed', 'subject_type' => 'character', 'subject_uuid' => $character_uuid, 'ordinal' => 1, 'after_state' => array( 'status' => 'active' ) ) );
		$this->assertInstanceOf( stdClass::class, $first );
		$this->assertInstanceOf( stdClass::class, $second );
		$this->assertNotSame( $first->event_uuid, $second->event_uuid );
		$this->assertSame( 'request.approved', $first->event_type );
		$this->assertSame( 'request', $first->subject_type );
		$this->assertSame( 'character.renamed', $second->event_type );
		$this->assertSame( 'character', $second->subject_type );
		$this->assertCount( 2, RolePlace_Audit::for_command( $command ) );
		$this->assertSame( $first->event_uuid, RolePlace_Audit::record( array( 'command_uuid' => $command, 'place_id' => 1, 'actor_type' => 'moderator', 'event_type' => 'request.approved', 'subject_type' => 'request', 'subject_uuid' => $request_uuid, 'ordinal' => 0 ) )->event_uuid );
	}
}
