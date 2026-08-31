<?php

class RolePlace_Lifecycle_Test extends WP_UnitTestCase {
	private int $user_id;
	private object $character;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$wpdb->query( "DELETE FROM `{$tables['presence']}`" );
		$wpdb->query( "DELETE FROM `{$tables['messages']}`" );
		$wpdb->query( "DELETE FROM `{$tables['characters']}`" );
		$wpdb->query( "UPDATE `{$tables['places']}` SET next_message_sequence = 0" );

		$this->user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $this->user_id );
		$user = get_user_by( 'id', $this->user_id );
		$user->add_cap( 'roleplace_participate' );
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( $tables['characters'], array( 'uuid' => wp_generate_uuid4(), 'user_id' => $this->user_id, 'active_user_id' => $this->user_id, 'name' => 'Feral Shado', 'name_key' => 'feral shado', 'status' => 'active', 'version' => 1, 'created_at' => $now, 'updated_at' => $now ) );
		$this->character = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$tables['characters']}` WHERE user_id = %d", $this->user_id ) );
		$wpdb->insert( $tables['name_history'], array( 'character_id' => $this->character->id, 'history_version' => 1, 'current_guard' => 1, 'name' => 'Feral Shado', 'name_key' => 'feral shado', 'valid_from' => $now, 'change_source' => 'creation', 'created_at' => $now ) );
	}

	public function test_first_look_creates_presence_and_returns_walk_in_batch(): void {
		$this->insert_message( 1, 'Silent Wolf', 'leans against the bar.', null );
		$result = $this->invoke_conversation( 'GET' );
		$this->assertSame( 'arrival', $result->state );
		$this->assertCount( 1, $result->messages );
		$this->assertSame( 'Silent Wolf', $result->messages[0]->character_name );
		$this->assertSame( 1, $this->horizon() );
	}

	public function test_typing_window_returns_other_messages_and_own_confirmation(): void {
		$this->invoke_conversation( 'GET' );
		$this->insert_message( 1, 'Silent Wolf', null, 'Hello.' );
		$this->insert_message( 2, 'Kashia Bexx', 'enters.', null );

		$_POST = array(
			'roleplace_action'             => 'interact',
			'roleplace_action_text'        => 'raises a mug.',
			'roleplace_dialogue_text'      => 'Good to see you.',
			'roleplace_submission_uuid'    => wp_generate_uuid4(),
			'_roleplace_interaction_nonce' => wp_create_nonce( 'roleplace_interact' ),
		);
		$result = $this->invoke_conversation( 'POST' );
		$this->assertSame( array( 1, 2, 3 ), array_map( 'intval', wp_list_pluck( $result->messages, 'sequence' ) ) );
		$this->assertSame( 3, $this->horizon() );
	}

	public function test_failed_nonce_does_not_advance_or_reveal(): void {
		$this->invoke_conversation( 'GET' );
		$this->insert_message( 1, 'Silent Wolf', null, 'Unseen.' );
		$_POST = array(
			'roleplace_action_text'        => '',
			'roleplace_dialogue_text'      => 'This must fail.',
			'roleplace_submission_uuid'    => wp_generate_uuid4(),
			'_roleplace_interaction_nonce' => 'expired',
		);
		$result = $this->invoke_conversation( 'POST' );
		$this->assertNotEmpty( $result->errors );
		$this->assertEmpty( $result->messages );
		$this->assertSame( 0, $this->horizon() );
	}

	public function test_returning_limit_counts_visible_rows_and_advances_hidden_rows(): void {
		$this->invoke_conversation( 'GET' );
		$this->insert_message_with_visibility( 1, 'Hidden one', 'hidden' );
		$this->insert_message_with_visibility( 2, 'Visible one', 'visible' );
		$this->insert_message_with_visibility( 3, 'Hidden two', 'hidden' );
		$this->insert_message_with_visibility( 4, 'Visible two', 'visible' );
		add_filter( 'roleplace_returning_batch_limit', static fn(): int => 1 );
		$result = $this->invoke_conversation( 'GET' );
		remove_all_filters( 'roleplace_returning_batch_limit' );
		$this->assertSame( array( 2 ), array_map( 'intval', wp_list_pluck( $result->messages, 'sequence' ) ) );
		$this->assertSame( 3, $this->horizon() );
		$result = $this->invoke_conversation( 'GET' );
		$this->assertSame( array( 4 ), array_map( 'intval', wp_list_pluck( $result->messages, 'sequence' ) ) );
		$this->assertSame( 4, $this->horizon() );
	}

	public function test_unlimited_return_consumes_a_stream_of_only_hidden_rows(): void {
		$this->invoke_conversation( 'GET' );
		$this->insert_message_with_visibility( 1, 'Hidden one', 'hidden' );
		$this->insert_message_with_visibility( 2, 'Hidden two', 'hidden' );
		$result = $this->invoke_conversation( 'GET' );
		$this->assertEmpty( $result->messages );
		$this->assertSame( 2, $this->horizon() );
	}

	private function invoke_conversation( string $method ): RolePlace_Result {
		$coordinator = new RolePlace_Coordinator();
		$method_ref  = new ReflectionMethod( $coordinator, 'conversation' );
		return $method_ref->invoke( $coordinator, $this->character, $method );
	}

	private function insert_message( int $sequence, string $name, ?string $action, ?string $dialogue ): void {
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$place  = $wpdb->get_row( "SELECT * FROM `{$tables['places']}` ORDER BY id ASC LIMIT 1" );
		$wpdb->update( $tables['places'], array( 'next_message_sequence' => $sequence ), array( 'id' => $place->id ) );
		$wpdb->insert( $tables['messages'], array( 'place_id' => $place->id, 'sequence' => $sequence, 'character_id' => $this->character->id, 'character_name' => $name, 'submission_uuid' => wp_generate_uuid4(), 'action' => $action, 'dialogue' => $dialogue, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
	}

	private function insert_message_with_visibility( int $sequence, string $name, string $visibility ): void {
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$place  = $wpdb->get_row( "SELECT * FROM `{$tables['places']}` ORDER BY id ASC LIMIT 1" );
		$wpdb->update( $tables['places'], array( 'next_message_sequence' => $sequence ), array( 'id' => $place->id ) );
		$wpdb->insert( $tables['messages'], array( 'message_uuid' => wp_generate_uuid4(), 'place_id' => $place->id, 'sequence' => $sequence, 'character_id' => $this->character->id, 'character_name' => $name, 'submission_uuid' => wp_generate_uuid4(), 'visibility' => $visibility, 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) );
	}

	private function horizon(): int {
		global $wpdb;
		$table = RolePlace_Installer::tables()['presence'];
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT last_seen_sequence FROM `$table` WHERE character_id = %d", $this->character->id ) );
	}
}
