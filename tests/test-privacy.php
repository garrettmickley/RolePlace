<?php

class RolePlace_Privacy_Test extends WP_UnitTestCase {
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
}
