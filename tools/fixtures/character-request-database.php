<?php
/** Minimal wpdb for fictional players and moderators. No site or persistent connection. */
defined( 'ROLEPLACE_REQUEST_CHECK' ) || exit;

final class Request_Database {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 0;
	public PDO $dbh;
	public array $queries = array();
	public string $fail_on = '';
	private bool $suppressed = false;
	public array $last_result = array();

	public function __construct() {
		$this->dbh = new PDO( 'sqlite::memory:' );
		$this->dbh->exec( "
			CREATE TABLE wp_roleplace_places (id INTEGER PRIMARY KEY, uuid);
			INSERT INTO wp_roleplace_places VALUES (1, '00000000-0000-4000-8000-900000000001');
			CREATE TABLE wp_roleplace_messages (id INTEGER PRIMARY KEY, place_id, message_uuid UNIQUE, sequence, character_name,
				action, dialogue, visibility, visibility_version, hidden_at, hidden_by_user_id, visibility_public_reason,
				visibility_private_note, updated_at, created_at);
			CREATE TABLE wp_roleplace_reports (id INTEGER PRIMARY KEY, report_uuid UNIQUE, creation_idempotency_uuid,
				place_id, message_id, message_uuid, message_visibility_at_report, reporting_user_id, reporting_character_id,
				category, participant_note, status, open_guard, version, created_at, updated_at, assigned_user_id,
				resolution_action, public_reason, private_note, resolved_by_user_id, resolved_at,
				UNIQUE (reporting_character_id, message_id, open_guard));
			CREATE TABLE wp_roleplace_user_guards (user_id INTEGER PRIMARY KEY, created_at, updated_at);
			CREATE TABLE wp_roleplace_suspensions (id INTEGER PRIMARY KEY, suspension_uuid UNIQUE, place_id, user_id,
				active_user_guard UNIQUE, status, version, public_reason, private_note, starts_at, expires_at, created_by_user_id,
				created_at, updated_at, resolved_by_user_id, resolved_at);
			CREATE TABLE wp_roleplace_characters (id INTEGER PRIMARY KEY, uuid, user_id, active_user_id UNIQUE,
				name, name_key UNIQUE, status, version, updated_at, retired_at);
			CREATE TABLE wp_roleplace_character_name_history (id INTEGER PRIMARY KEY, character_id, history_version,
				current_guard, name, name_key, valid_from, valid_until, changed_by_user_id, change_source, created_at,
				UNIQUE (character_id, current_guard));
			CREATE TABLE wp_roleplace_character_requests (id INTEGER PRIMARY KEY, request_uuid UNIQUE,
				creation_idempotency_uuid, place_id, character_id, requesting_user_id, request_type, requested_name,
				requested_name_key, participant_note, status, open_guard, version, public_reason, private_note,
				assigned_user_id, resolved_by_user_id, created_at, updated_at, resolved_at,
				UNIQUE (character_id, request_type, open_guard));
			CREATE TABLE wp_roleplace_commands (id INTEGER PRIMARY KEY, command_uuid UNIQUE, place_id, actor_user_id,
				actor_character_id, command_type, target_type, target_uuid, status, attempt_count, lease_uuid,
				lease_expires_at, result_code, result_subject_type, result_subject_uuid, result_version, result_payload,
				last_error_code, created_at, updated_at, completed_at);
			CREATE TABLE wp_roleplace_audit_events (id INTEGER PRIMARY KEY, event_uuid UNIQUE, command_uuid, place_id,
				actor_user_id, actor_label, actor_type, subject_type, subject_id, subject_uuid, subject_user_id,
				event_type, public_reason, private_note, before_state, after_state, created_at);
		" );
	}

	public function suppress_errors( bool $value ): bool {
		$old = $this->suppressed;
		$this->suppressed = $value;
		return $old;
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
		$this->last_error = '';
		$this->last_result = array();
		$this->queries[] = $sql;
		if ( '' !== $this->fail_on && str_contains( $sql, $this->fail_on ) ) {
			$this->last_error = 'Simulated database detail';
			return false;
		}
		$sql = str_replace(
			array( 'START TRANSACTION', ' FOR UPDATE', 'ON DUPLICATE KEY UPDATE updated_at = VALUES(updated_at)' ),
			array( 'BEGIN', '', 'ON CONFLICT(user_id) DO UPDATE SET updated_at = excluded.updated_at' ),
			$sql
		);
		try {
			if ( str_starts_with( ltrim( $sql ), 'SELECT' ) ) {
				$this->last_result = $this->dbh->query( $sql )->fetchAll( PDO::FETCH_OBJ );
				return count( $this->last_result );
			}
			return $this->dbh->exec( $sql );
		} catch ( PDOException $error ) {
			if ( ! str_contains( $error->getMessage(), 'UNIQUE constraint failed' ) ) {
				throw $error;
			}
			$this->last_error = 'Duplicate entry';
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
