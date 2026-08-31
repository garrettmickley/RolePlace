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
