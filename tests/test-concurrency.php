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
