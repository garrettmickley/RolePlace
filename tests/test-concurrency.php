<?php

class RolePlace_Concurrency_Test extends WP_UnitTestCase {
	public function test_place_lock_blocks_an_independent_connection(): void {
		if ( ! extension_loaded( 'mysqli' ) || ! defined( 'MYSQLI_ASYNC' ) ) {
			$this->markTestSkipped( 'mysqli async queries are required.' );
		}

		global $wpdb;
		$table = RolePlace_Installer::tables()['places'];
		$first = $this->connection();
		$second = $this->connection();
		$this->assertTrue( $first->query( 'START TRANSACTION' ) );
		$this->assertInstanceOf( mysqli_result::class, $first->query( "SELECT id FROM `$table` ORDER BY id LIMIT 1 FOR UPDATE" ) );
		$this->assertTrue( $second->query( "UPDATE `$table` SET updated_at = updated_at WHERE id = (SELECT id FROM (SELECT id FROM `$table` ORDER BY id LIMIT 1) p)", MYSQLI_ASYNC ) );

		$read = array( $second );
		$error = $reject = array();
		$this->assertSame( 0, mysqli_poll( $read, $error, $reject, 0, 100000 ), 'The competing write should still be blocked after 100ms.' );
		$this->assertTrue( $first->rollback() );

		$read = array( $second );
		$error = $reject = array();
		$this->assertSame( 1, mysqli_poll( $read, $error, $reject, 2 ) );
		$this->assertNotFalse( $second->reap_async_query() );
		$first->close();
		$second->close();
	}

	public function test_expiry_serializes_replacement_suspension_across_connections(): void {
		if ( ! extension_loaded( 'mysqli' ) || ! defined( 'MYSQLI_ASYNC' ) ) {
			$this->markTestSkipped( 'mysqli async queries are required.' );
		}

		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$place_id = (int) $wpdb->get_var( "SELECT id FROM `{$tables['places']}` ORDER BY id ASC LIMIT 1" );
		$user_id = 889000;
		$now = gmdate( 'Y-m-d H:i:s' );
		$old_uuid = wp_generate_uuid4();
		$new_uuid = wp_generate_uuid4();
		$setup = $this->connection();
		$this->assertTrue( $setup->query( "DELETE FROM `{$tables['suspensions']}` WHERE user_id = $user_id" ) );
		$this->assertTrue( $setup->query( "INSERT INTO `{$tables['user_guards']}` (user_id, created_at, updated_at) VALUES ($user_id, '$now', '$now') ON DUPLICATE KEY UPDATE updated_at = VALUES(updated_at)" ) );
		$this->assertTrue( $setup->query( "INSERT INTO `{$tables['suspensions']}` (suspension_uuid, place_id, user_id, active_user_guard, status, version, public_reason, starts_at, expires_at, created_at, updated_at) VALUES ('$old_uuid', $place_id, $user_id, $user_id, 'active', 1, 'Timed suspension', '$now', '$now', '$now', '$now')" ) );
		$setup->close();

		$expiry = $this->connection();
		$replacement = $this->connection();
		$this->assertTrue( $expiry->query( 'START TRANSACTION' ) );
		$this->assertInstanceOf( mysqli_result::class, $expiry->query( "SELECT id FROM `{$tables['places']}` WHERE id = $place_id FOR UPDATE" ) );
		$this->assertInstanceOf( mysqli_result::class, $expiry->query( "SELECT user_id FROM `{$tables['user_guards']}` WHERE user_id = $user_id FOR UPDATE" ) );
		$this->assertTrue( $expiry->query( "UPDATE `{$tables['suspensions']}` SET status = 'expired', active_user_guard = NULL, version = version + 1, resolved_at = '$now', updated_at = '$now' WHERE suspension_uuid = '$old_uuid' AND status = 'active' AND version = 1" ) );

		$this->assertTrue( $replacement->query( 'START TRANSACTION' ) );
		$this->assertTrue( $replacement->query( "SELECT id FROM `{$tables['places']}` WHERE id = $place_id FOR UPDATE", MYSQLI_ASYNC ) );
		$read = array( $replacement );
		$error = $reject = array();
		$this->assertSame( 0, mysqli_poll( $read, $error, $reject, 0, 100000 ), 'Replacement must wait for the expiry transaction.' );
		$this->assertTrue( $expiry->commit() );
		$read = array( $replacement );
		$error = $reject = array();
		$this->assertSame( 1, mysqli_poll( $read, $error, $reject, 2 ) );
		$this->assertInstanceOf( mysqli_result::class, $replacement->reap_async_query() );
		$this->assertInstanceOf( mysqli_result::class, $replacement->query( "SELECT user_id FROM `{$tables['user_guards']}` WHERE user_id = $user_id FOR UPDATE" ) );
		$this->assertTrue( $replacement->query( "INSERT INTO `{$tables['suspensions']}` (suspension_uuid, place_id, user_id, active_user_guard, status, version, public_reason, starts_at, created_at, updated_at) VALUES ('$new_uuid', $place_id, $user_id, $user_id, 'active', 1, 'Replacement suspension', '$now', '$now', '$now')" ) );
		$this->assertTrue( $replacement->commit() );
		$expiry->close();
		$replacement->close();
		$cleanup = $this->connection();
		$count = $cleanup->query( "SELECT COUNT(*) AS active_count FROM `{$tables['suspensions']}` WHERE place_id = $place_id AND user_id = $user_id AND status = 'active' AND active_user_guard = $user_id" );
		$this->assertInstanceOf( mysqli_result::class, $count );
		$this->assertSame( 1, (int) $count->fetch_object()->active_count );
		$this->assertTrue( $cleanup->query( "DELETE FROM `{$tables['suspensions']}` WHERE user_id = $user_id" ) );
		$cleanup->close();
	}

	public function test_request_approval_serializes_against_direct_character_moderation(): void {
		$this->require_async_mysqli();
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$place_id = (int) $wpdb->get_var( "SELECT id FROM `{$tables['places']}` ORDER BY id ASC LIMIT 1" );
		$user_id = 889100;
		$now = gmdate( 'Y-m-d H:i:s' );
		$character_uuid = wp_generate_uuid4();
		$request_uuid = wp_generate_uuid4();
		$setup = $this->connection();
		$setup->query( "DELETE FROM `{$tables['character_requests']}` WHERE requesting_user_id = $user_id" );
		$setup->query( "DELETE FROM `{$tables['characters']}` WHERE user_id = $user_id" );
		$this->assertTrue( $setup->query( "INSERT INTO `{$tables['user_guards']}` (user_id, created_at, updated_at) VALUES ($user_id, '$now', '$now') ON DUPLICATE KEY UPDATE updated_at = VALUES(updated_at)" ) );
		$this->assertTrue( $setup->query( "INSERT INTO `{$tables['characters']}` (uuid, user_id, active_user_id, name, name_key, status, version, created_at, updated_at) VALUES ('$character_uuid', $user_id, $user_id, 'Race Character', 'race character', 'active', 1, '$now', '$now')" ) );
		$character_id = (int) $setup->insert_id;
		$this->assertTrue( $setup->query( "INSERT INTO `{$tables['character_requests']}` (request_uuid, creation_idempotency_uuid, place_id, character_id, requesting_user_id, request_type, requested_name, requested_name_key, status, open_guard, version, created_at, updated_at) VALUES ('$request_uuid', '" . wp_generate_uuid4() . "', $place_id, $character_id, $user_id, 'rename', 'Approved Race', 'approved race', 'open', 1, 1, '$now', '$now')" ) );
		$setup->close();

		$approval = $this->connection();
		$direct = $this->connection();
		$this->assertTrue( $approval->query( 'START TRANSACTION' ) );
		$this->assertInstanceOf( mysqli_result::class, $approval->query( "SELECT id FROM `{$tables['places']}` WHERE id = $place_id FOR UPDATE" ) );
		$this->assertInstanceOf( mysqli_result::class, $approval->query( "SELECT user_id FROM `{$tables['user_guards']}` WHERE user_id = $user_id FOR UPDATE" ) );
		$this->assertInstanceOf( mysqli_result::class, $approval->query( "SELECT id FROM `{$tables['characters']}` WHERE id = $character_id FOR UPDATE" ) );
		$this->assertInstanceOf( mysqli_result::class, $approval->query( "SELECT id FROM `{$tables['character_requests']}` WHERE request_uuid = '$request_uuid' FOR UPDATE" ) );
		$this->assertTrue( $approval->query( "UPDATE `{$tables['characters']}` SET name = 'Approved Race', name_key = 'approved race', version = 2, updated_at = '$now' WHERE id = $character_id AND version = 1" ) );
		$this->assertTrue( $approval->query( "UPDATE `{$tables['character_requests']}` SET status = 'approved', open_guard = NULL, version = 2, resolved_at = '$now', updated_at = '$now' WHERE request_uuid = '$request_uuid' AND version = 1" ) );
		$this->assertTrue( $direct->query( 'START TRANSACTION' ) );
		$this->assertTrue( $direct->query( "SELECT id FROM `{$tables['places']}` WHERE id = $place_id FOR UPDATE", MYSQLI_ASYNC ) );
		$this->assert_async_blocked( $direct, 'Direct moderation must wait for request approval.' );
		$this->assertTrue( $approval->commit() );
		$this->reap_async( $direct );
		$this->assertInstanceOf( mysqli_result::class, $direct->query( "SELECT user_id FROM `{$tables['user_guards']}` WHERE user_id = $user_id FOR UPDATE" ) );
		$locked = $direct->query( "SELECT version, name FROM `{$tables['characters']}` WHERE id = $character_id FOR UPDATE" )->fetch_object();
		$this->assertSame( 2, (int) $locked->version );
		$this->assertSame( 'Approved Race', $locked->name );
		$this->assertTrue( $direct->rollback() );
		$approval->close();
		$direct->close();
		$this->cleanup_character_race( $tables, $user_id );
	}

	public function test_retirement_serializes_replacement_character_creation(): void {
		$this->require_async_mysqli();
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$place_id = (int) $wpdb->get_var( "SELECT id FROM `{$tables['places']}` ORDER BY id ASC LIMIT 1" );
		$user_id = 889200;
		$now = gmdate( 'Y-m-d H:i:s' );
		$old_uuid = wp_generate_uuid4();
		$new_uuid = wp_generate_uuid4();
		$setup = $this->connection();
		$setup->query( "DELETE FROM `{$tables['characters']}` WHERE user_id = $user_id" );
		$this->assertTrue( $setup->query( "INSERT INTO `{$tables['user_guards']}` (user_id, created_at, updated_at) VALUES ($user_id, '$now', '$now') ON DUPLICATE KEY UPDATE updated_at = VALUES(updated_at)" ) );
		$this->assertTrue( $setup->query( "INSERT INTO `{$tables['characters']}` (uuid, user_id, active_user_id, name, name_key, status, version, created_at, updated_at) VALUES ('$old_uuid', $user_id, $user_id, 'Old Race', 'old race', 'active', 1, '$now', '$now')" ) );
		$character_id = (int) $setup->insert_id;
		$setup->close();
		$retirement = $this->connection();
		$replacement = $this->connection();
		$this->assertTrue( $retirement->query( 'START TRANSACTION' ) );
		$this->assertInstanceOf( mysqli_result::class, $retirement->query( "SELECT id FROM `{$tables['places']}` WHERE id = $place_id FOR UPDATE" ) );
		$this->assertInstanceOf( mysqli_result::class, $retirement->query( "SELECT user_id FROM `{$tables['user_guards']}` WHERE user_id = $user_id FOR UPDATE" ) );
		$this->assertInstanceOf( mysqli_result::class, $retirement->query( "SELECT id FROM `{$tables['characters']}` WHERE id = $character_id FOR UPDATE" ) );
		$this->assertTrue( $retirement->query( "UPDATE `{$tables['characters']}` SET status = 'retired', active_user_id = NULL, version = 2, retired_at = '$now', updated_at = '$now' WHERE id = $character_id AND version = 1" ) );
		$this->assertTrue( $replacement->query( 'START TRANSACTION' ) );
		$this->assertTrue( $replacement->query( "SELECT id FROM `{$tables['places']}` WHERE id = $place_id FOR UPDATE", MYSQLI_ASYNC ) );
		$this->assert_async_blocked( $replacement, 'Replacement creation must wait for retirement.' );
		$this->assertTrue( $retirement->commit() );
		$this->reap_async( $replacement );
		$this->assertInstanceOf( mysqli_result::class, $replacement->query( "SELECT user_id FROM `{$tables['user_guards']}` WHERE user_id = $user_id FOR UPDATE" ) );
		$this->assertTrue( $replacement->query( "INSERT INTO `{$tables['characters']}` (uuid, user_id, active_user_id, name, name_key, status, version, created_at, updated_at) VALUES ('$new_uuid', $user_id, $user_id, 'New Race', 'new race', 'active', 1, '$now', '$now')" ) );
		$this->assertTrue( $replacement->commit() );
		$check = $this->connection();
		$count = $check->query( "SELECT COUNT(*) AS active_count FROM `{$tables['characters']}` WHERE user_id = $user_id AND status = 'active' AND active_user_id = $user_id" )->fetch_object();
		$this->assertSame( 1, (int) $count->active_count );
		$check->close();
		$retirement->close();
		$replacement->close();
		$this->cleanup_character_race( $tables, $user_id );
	}

	public function test_open_character_request_guard_rejects_independent_duplicate(): void {
		$this->require_async_mysqli();
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$place_id = (int) $wpdb->get_var( "SELECT id FROM `{$tables['places']}` ORDER BY id ASC LIMIT 1" );
		$user_id = 889300;
		$now = gmdate( 'Y-m-d H:i:s' );
		$character_uuid = wp_generate_uuid4();
		$setup = $this->connection();
		$setup->query( "DELETE FROM `{$tables['characters']}` WHERE user_id = $user_id" );
		$this->assertTrue( $setup->query( "INSERT INTO `{$tables['characters']}` (uuid, user_id, active_user_id, name, name_key, status, version, created_at, updated_at) VALUES ('$character_uuid', $user_id, $user_id, 'Request Race', 'request race', 'active', 1, '$now', '$now')" ) );
		$character_id = (int) $setup->insert_id;
		$setup->close();
		$first = $this->connection();
		$second = $this->connection();
		$first_request = wp_generate_uuid4();
		$second_request = wp_generate_uuid4();
		$this->assertTrue( $first->query( 'START TRANSACTION' ) );
		$this->assertTrue( $first->query( "INSERT INTO `{$tables['character_requests']}` (request_uuid, creation_idempotency_uuid, place_id, character_id, requesting_user_id, request_type, requested_name, requested_name_key, status, open_guard, version, created_at, updated_at) VALUES ('$first_request', '" . wp_generate_uuid4() . "', $place_id, $character_id, $user_id, 'rename', 'First Race', 'first race', 'open', 1, 1, '$now', '$now')" ) );
		$this->assertTrue( $second->query( "INSERT INTO `{$tables['character_requests']}` (request_uuid, creation_idempotency_uuid, place_id, character_id, requesting_user_id, request_type, requested_name, requested_name_key, status, open_guard, version, created_at, updated_at) VALUES ('$second_request', '" . wp_generate_uuid4() . "', $place_id, $character_id, $user_id, 'rename', 'Second Race', 'second race', 'open', 1, 1, '$now', '$now')", MYSQLI_ASYNC ) );
		$this->assert_async_blocked( $second, 'The duplicate open request must wait on the unique guard.' );
		$this->assertTrue( $first->commit() );
		$read = array( $second );
		$error = $reject = array();
		$this->assertSame( 1, mysqli_poll( $read, $error, $reject, 2 ) );
		$this->assertFalse( $second->reap_async_query(), 'The second insert must lose with a duplicate-key error.' );
		$this->assertSame( 1062, $second->errno );
		$first->close();
		$second->close();
		$this->cleanup_character_race( $tables, $user_id );
	}

	public function test_retirement_cancellation_wins_against_competing_rename_decision(): void {
		$this->require_async_mysqli();
		$table = RolePlace_Installer::tables()['character_requests'];
		$uuid = wp_generate_uuid4();
		$command = wp_generate_uuid4();
		$first = $this->connection();
		$second = $this->connection();
		try {
			$this->assertTrue( $first->query( "INSERT INTO `$table` (request_uuid, creation_idempotency_uuid, place_id, character_id, requesting_user_id, request_type, status, open_guard, version, created_at, updated_at) VALUES ('$uuid', '$command', 1, 889400, 889400, 'rename', 'open', 1, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())" ) );
			$this->assertTrue( $first->query( 'START TRANSACTION' ) );
			$this->assertTrue( $first->query( "UPDATE `$table` SET status = 'cancelled', open_guard = NULL, version = version + 1 WHERE request_uuid = '$uuid' AND status = 'open' AND version = 1" ) );
			$this->assertTrue( $second->query( "UPDATE `$table` SET status = 'approved', open_guard = NULL, version = version + 1 WHERE request_uuid = '$uuid' AND status = 'open' AND version = 1", MYSQLI_ASYNC ) );
			$this->assert_async_blocked( $second, 'Competing decision must wait for retirement.' );
			$this->assertTrue( $first->commit() );
			$read = array( $second );
			$error = $reject = array();
			$this->assertSame( 1, mysqli_poll( $read, $error, $reject, 2 ) );
			$this->assertTrue( $second->reap_async_query() );
			$this->assertSame( 0, $second->affected_rows );
			$this->assertSame( 'cancelled', $first->query( "SELECT status FROM `$table` WHERE request_uuid = '$uuid'" )->fetch_object()->status );
		} finally {
			$first->rollback();
			$second->close();
			$first->query( "DELETE FROM `$table` WHERE request_uuid = '$uuid'" );
			$first->close();
		}
	}

	private function require_async_mysqli(): void {
		if ( ! extension_loaded( 'mysqli' ) || ! defined( 'MYSQLI_ASYNC' ) ) $this->markTestSkipped( 'mysqli async queries are required.' );
	}

	private function assert_async_blocked( mysqli $connection, string $message ): void {
		$read = array( $connection );
		$error = $reject = array();
		$this->assertSame( 0, mysqli_poll( $read, $error, $reject, 0, 100000 ), $message );
	}

	private function reap_async( mysqli $connection ): void {
		$read = array( $connection );
		$error = $reject = array();
		$this->assertSame( 1, mysqli_poll( $read, $error, $reject, 2 ) );
		$this->assertInstanceOf( mysqli_result::class, $connection->reap_async_query() );
	}

	private function cleanup_character_race( array $tables, int $user_id ): void {
		$cleanup = $this->connection();
		$cleanup->query( "DELETE r FROM `{$tables['character_requests']}` r INNER JOIN `{$tables['characters']}` c ON c.id = r.character_id WHERE c.user_id = $user_id" );
		$this->assertTrue( $cleanup->query( "DELETE FROM `{$tables['characters']}` WHERE user_id = $user_id" ) );
		$cleanup->close();
	}

	private function connection(): mysqli {
		$host = DB_HOST;
		$port = ini_get( 'mysqli.default_port' );
		$socket = ini_get( 'mysqli.default_socket' ) ?: null;
		if ( str_contains( $host, ':' ) && ! str_starts_with( $host, '/' ) ) {
			list( $host, $endpoint ) = explode( ':', $host, 2 );
			if ( str_starts_with( $endpoint, '/' ) ) {
				$socket = $endpoint;
			} else {
				$port = $endpoint;
			}
		}
		$connection = new mysqli( $host, DB_USER, DB_PASSWORD, DB_NAME, (int) $port, $socket );
		$this->assertSame( 0, $connection->connect_errno, (string) $connection->connect_error );
		return $connection;
	}
}
