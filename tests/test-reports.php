<?php

class RolePlace_Reports_Test extends WP_UnitTestCase {
	private int $user_id;
	private object $character;
	private string $message_uuid;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$wpdb->query( "DELETE FROM `{$tables['reports']}`" );
		$wpdb->query( "DELETE FROM `{$tables['messages']}`" );
		$this->user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user = get_user_by( 'id', $this->user_id );
		$user->add_cap( 'roleplace_participate' );
		wp_set_current_user( $this->user_id );
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( $tables['characters'], array( 'uuid' => wp_generate_uuid4(), 'user_id' => $this->user_id, 'active_user_id' => $this->user_id, 'name' => 'Reporter', 'name_key' => 'reporter', 'status' => 'active', 'version' => 1, 'created_at' => $now, 'updated_at' => $now ) );
		$this->character = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$tables['characters']}` WHERE user_id = %d", $this->user_id ) );
		$this->message_uuid = wp_generate_uuid4();
		$place_id = (int) $wpdb->get_var( "SELECT id FROM `{$tables['places']}` ORDER BY id ASC LIMIT 1" );
		$wpdb->insert( $tables['messages'], array( 'message_uuid' => $this->message_uuid, 'place_id' => $place_id, 'sequence' => 500, 'character_id' => $this->character->id, 'character_name' => 'Other', 'submission_uuid' => wp_generate_uuid4(), 'action' => 'A delivered reportable action.', 'visibility' => 'hidden', 'visibility_version' => 2, 'created_at' => $now, 'updated_at' => $now ) );
	}

	public function tear_down(): void {
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$wpdb->query( "DELETE FROM `{$tables['reports']}`" );
		$wpdb->query( "DELETE FROM `{$tables['messages']}`" );
		$wpdb->query( "DELETE FROM `{$tables['characters']}` WHERE user_id = " . (int) $this->user_id );
		parent::tear_down();
	}

	public function test_valid_delivery_token_can_report_message_hidden_after_delivery(): void {
		global $wpdb;
		$place = $wpdb->get_row( "SELECT * FROM `" . RolePlace_Installer::tables()['places'] . "` ORDER BY id ASC LIMIT 1" );
		$token = RolePlace_Reports::delivery_token( $this->message_uuid, $place->uuid, $this->character->uuid, $this->user_id );
		$result = RolePlace_Reports::create( $token, 'inappropriate_content', 'Please review this.', wp_generate_uuid4() );
		$this->assertSame( 'created', $result['state'] );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT message_visibility_at_report FROM `" . RolePlace_Installer::tables()['reports'] . "` WHERE report_uuid = %s", $result['report_uuid'] ) );
		$this->assertSame( 'hidden', $row->message_visibility_at_report );
	}

	public function test_altered_and_cross_user_tokens_are_rejected(): void {
		global $wpdb;
		$place = $wpdb->get_row( "SELECT * FROM `" . RolePlace_Installer::tables()['places'] . "` ORDER BY id ASC LIMIT 1" );
		$token = RolePlace_Reports::delivery_token( $this->message_uuid, $place->uuid, $this->character->uuid, $this->user_id );
		$this->assertFalse( RolePlace_Reports::create( $token . 'x', 'spam', '', wp_generate_uuid4() ) );
		$other = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $other );
		$this->assertFalse( RolePlace_Reports::create( $token, 'spam', '', wp_generate_uuid4() ) );
	}
}
