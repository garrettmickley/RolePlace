<?php
/** A deliberately small wpdb substitute. The connection never leaves memory. */
defined( 'ROLEPLACE_PRIVACY_CHECK' ) || exit;

final class Privacy_Database {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public array $last_result = array();
	public int $insert_id = 0;
	public PDO $dbh;
	public array $queries = array();
	public array $failures = array();
	public ?string $disconnect = null;
	private bool $suppressed = false;

	public function __construct() {
		$this->dbh = new PDO( 'sqlite::memory:' );
		// Only the columns relevant to erasure are needed. SQLite has no unsigned bigint.
		$this->dbh->exec( "
			CREATE TABLE wp_roleplace_places (id INTEGER PRIMARY KEY);
			INSERT INTO wp_roleplace_places VALUES (1);
			CREATE TABLE wp_roleplace_user_guards (user_id INTEGER PRIMARY KEY, created_at, updated_at);
			CREATE TABLE wp_roleplace_characters (id INTEGER PRIMARY KEY, uuid, user_id, active_user_id, name, name_key UNIQUE,
				status, version DEFAULT 1, retired_at, anonymized_at, updated_at);
			CREATE TABLE wp_roleplace_character_name_history (id INTEGER PRIMARY KEY, character_id, name, name_key, changed_by_user_id);
			CREATE TABLE wp_roleplace_messages (id INTEGER PRIMARY KEY, character_id, character_name, action, dialogue,
				hidden_by_user_id, visibility_private_note);
			CREATE TABLE wp_roleplace_character_requests (id INTEGER PRIMARY KEY, character_id, requesting_user_id, requested_name,
				requested_name_key, participant_note, private_note, assigned_user_id, resolved_by_user_id, status, open_guard,
				version DEFAULT 1, resolved_at, updated_at);
			CREATE TABLE wp_roleplace_reports (id INTEGER PRIMARY KEY, reporting_user_id, reporting_character_id, participant_note,
				private_note, assigned_user_id, resolved_by_user_id, status, resolution_action);
			CREATE TABLE wp_roleplace_suspensions (id INTEGER PRIMARY KEY, user_id, active_user_guard, created_by_user_id,
				resolved_by_user_id, status, version DEFAULT 1, private_note, resolved_at, updated_at);
			CREATE TABLE wp_roleplace_commands (id INTEGER PRIMARY KEY, command_uuid UNIQUE, place_id, actor_user_id, actor_character_id,
				command_type, target_type, target_uuid, status, attempt_count, lease_uuid, lease_expires_at, result_code,
				result_subject_type, result_subject_uuid, result_version, result_payload, last_error_code, created_at, updated_at, completed_at);
			CREATE TABLE wp_roleplace_audit_events (id INTEGER PRIMARY KEY, event_uuid UNIQUE, command_uuid, place_id, actor_user_id,
				actor_label, actor_type, subject_type, subject_id, subject_uuid, subject_user_id, event_type, public_reason,
				private_note, before_state, after_state, created_at);
		" );
	}

	public function suppress_errors( bool $suppress ): bool {
		$previous = $this->suppressed;
		$this->suppressed = $suppress;
		return $previous;
	}

	public function prepare( string $sql, ...$args ): string {
		return preg_replace_callback( '/%[ds]/', function ( $match ) use ( &$args ) {
			$value = array_shift( $args );
			return '%d' === $match[0] ? (string) (int) $value : $this->dbh->quote( (string) $value );
		}, $sql );
	}

	public function insert( $table, $data, $formats = null ) {
		$values = array_map( fn( $v ) => null === $v ? 'NULL' : ( is_int( $v ) ? (string) $v : $this->dbh->quote( $v ) ), $data );
		$result = $this->query( "INSERT INTO `$table` (" . implode( ',', array_keys( $data ) ) . ') VALUES (' . implode( ',', $values ) . ')' );
		$this->insert_id = (int) $this->dbh->lastInsertId();
		return $result;
	}

	public function query( $sql ) {
		$this->last_error  = '';
		$this->last_result = array();
		$this->queries[]   = $sql;
		foreach ( $this->failures as $needle ) {
			if ( str_contains( $sql, $needle ) ) {
				$this->last_error = 'Simulated private database detail';
				return false;
			}
		}
		if ( $this->disconnect && str_contains( $sql, $this->disconnect ) ) {
			// Model a reconnect that reports success on a different connection.
			$this->dbh = new PDO( 'sqlite::memory:' );
			return 0;
		}
		$sql = preg_replace( '/\bIF\(/', 'IIF(', $sql );
		$sql = str_replace(
			array( 'START TRANSACTION', ' FOR UPDATE', 'ON DUPLICATE KEY UPDATE updated_at = VALUES(updated_at)', '18446744000000000000 + id' ),
			array( 'BEGIN', '', 'ON CONFLICT(user_id) DO UPDATE SET updated_at = excluded.updated_at', "'184467440000000000' || printf('%02d', id)" ),
			$sql
		);
		try {
			if ( str_starts_with( $sql, 'SELECT' ) ) {
				$this->last_result = $this->dbh->query( $sql )->fetchAll( PDO::FETCH_OBJ );
				return count( $this->last_result );
			}
			return $this->dbh->exec( $sql );
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			fwrite( STDERR, $this->last_error . PHP_EOL );
			return false;
		}
	}

	public function get_results( $sql ) {
		$this->query( $sql );
		return $this->last_result;
	}

	public function get_row( $sql ) {
		return $this->get_results( $sql )[0] ?? null;
	}

	public function get_var( $sql ) {
		$row = $this->get_row( $sql );
		return $row ? array_values( (array) $row )[0] : null;
	}
}
