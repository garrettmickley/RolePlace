<?php

class RolePlace_Request_Gate_Test extends WP_UnitTestCase {
	private int $page_id;
	private int $user_id;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$wpdb->query( "DELETE FROM `{$tables['presence']}`" );
		$wpdb->query( "DELETE FROM `{$tables['characters']}`" );
		$wpdb->query( "DELETE FROM `{$tables['suspensions']}`" );

		$this->page_id = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:group --><div class="wp-block-group"><!-- wp:roleplace/conversation /--><!-- wp:roleplace/interaction /--></div><!-- /wp:group -->',
			)
		);
		update_option( RolePlace_Settings::PAGE_OPTION, $this->page_id );
		$this->user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user = get_user_by( 'id', $this->user_id );
		$user->add_cap( 'roleplace_participate' );
		wp_set_current_user( $this->user_id );
		$this->go_to( get_permalink( $this->page_id ) );
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	public function tear_down(): void {
		unset( $_SERVER['HTTP_SEC_PURPOSE'], $_SERVER['HTTP_PURPOSE'], $_SERVER['HTTP_X_PURPOSE'] );
		parent::tear_down();
	}

	public function test_speculative_get_is_inert_and_creates_no_presence(): void {
		global $wpdb;
		$_SERVER['HTTP_SEC_PURPOSE'] = 'prefetch;prerender';
		$coordinator = new RolePlace_Coordinator();
		$coordinator->prepare();
		$this->assertSame( 'speculative', $coordinator->result()->state );
		$table = RolePlace_Installer::tables()['presence'];
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$table`" ) );
	}

	public function test_missing_required_block_disables_lifecycle(): void {
		global $wpdb;
		wp_update_post( array( 'ID' => $this->page_id, 'post_content' => '<!-- wp:roleplace/conversation /-->' ) );
		clean_post_cache( $this->page_id );
		$coordinator = new RolePlace_Coordinator();
		$coordinator->prepare();
		$this->assertSame( 'configuration_error', $coordinator->result()->state );
		$table = RolePlace_Installer::tables()['presence'];
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$table`" ) );
	}

	public function test_suspension_returns_public_notice_without_consuming_conversation(): void {
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$place_id = (int) $wpdb->get_var( "SELECT id FROM `{$tables['places']}` ORDER BY id ASC LIMIT 1" );
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( $tables['suspensions'], array( 'suspension_uuid' => wp_generate_uuid4(), 'place_id' => $place_id, 'user_id' => $this->user_id, 'active_user_guard' => $this->user_id, 'status' => 'active', 'version' => 1, 'public_reason' => 'Please contact the Host.', 'starts_at' => $now, 'created_at' => $now, 'updated_at' => $now ) );

		$coordinator = new RolePlace_Coordinator();
		$coordinator->prepare();

		$this->assertSame( 'suspended', $coordinator->result()->state );
		$this->assertSame( 'Please contact the Host.', $coordinator->result()->suspension_reason );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$tables['presence']}`" ) );
	}
}
