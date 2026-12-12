<?php

defined( 'ABSPATH' ) || exit;

/** One attempt, including its command and audit trail, on a single connection. */
final class RolePlace_Erasure {
	private array $tables;
	private array $events = array();
	private bool $review_notes = false;
	private ?object $connection = null;

	public function __construct( private int $user_id ) {
		$this->tables = RolePlace_Installer::tables();
	}

	/** True if records changed, false for a verified empty account. */
	public function run(): bool|WP_Error {
		global $wpdb;
		$previous   = $wpdb->suppress_errors( true );
		$started    = false;
		$committing = false;
		try {
			$this->connection = $wpdb->dbh;
			$this->query( 'START TRANSACTION' );
			$started = true;

			$place = RolePlace_Locks::lock_place();
			$this->check( $place && (int) $place->id > 0 );
			$this->check( RolePlace_Locks::ensure_user_guard( $this->user_id ) );
			$this->check( (bool) RolePlace_Locks::lock_user( $this->user_id ) );

			$removed = $this->remove_links();
			if ( $removed ) {
				$this->record_erasure( (int) $place->id );
			}

			// Do not leave an identifying guard behind, even for an empty account.
			$this->write( "DELETE FROM `{$this->tables['user_guards']}`", "user_id = $this->user_id", 1 );
			$committing = true;
			$this->query( 'COMMIT' );
			return $removed;
		} catch ( Throwable $error ) {
			// wpdb may transparently retry a query on a new connection. A rollback
			// there cannot establish what happened to the original transaction.
			$uncertain = $committing || ! $this->same_connection();
			if ( $started && $this->same_connection() ) {
				try {
					$this->query( 'ROLLBACK' );
				} catch ( Throwable $rollback_error ) {
					$uncertain = true;
				}
			}
			if ( $uncertain ) {
				return new WP_Error( 'roleplace_erasure_uncertain', __( 'Role.Place could not confirm the erasure outcome. Verify the stored records before you retry.', 'roleplace' ) );
			}
			return new WP_Error( 'roleplace_erasure_failed', __( 'Role.Place could not complete erasure. Resolve the database issue and retry.', 'roleplace' ) );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	private function same_connection(): bool {
		global $wpdb;
		return $this->connection && $this->connection === $wpdb->dbh;
	}

	private function check( bool $ok ): void {
		global $wpdb;
		if ( ! $ok || ! $this->same_connection() || '' !== $wpdb->last_error ) {
			throw new RuntimeException( 'Privacy database operation failed' );
		}
	}

	/** wpdb returns zero for a successful transaction statement or an empty result. */
	private function query( string $sql, ?int $expected = null ): int {
		global $wpdb;
		if ( ! $this->same_connection() ) {
			throw new RuntimeException( 'Lost privacy database connection' );
		}
		$result = $wpdb->query( $sql );
		$this->check( false !== $result && ( null === $expected || $expected === $result ) );
		return (int) $result;
	}

	private function rows( string $sql ): array {
		global $wpdb;
		$count = $this->query( $sql );
		$this->check( is_array( $wpdb->last_result ) && $count === count( $wpdb->last_result ) );
		return $wpdb->last_result;
	}

	/** Prevent wpdb from replaying an identifying update outside our transaction after a reconnect. */
	private function write( string $statement, string $where, ?int $expected = null ): int {
		$sql = "$statement WHERE ($where)";
		if ( $this->connection instanceof mysqli ) {
			$sql .= ' AND CONNECTION_ID() = ' . (int) $this->connection->thread_id;
		}
		return $this->query( $sql, $expected );
	}

	private function remove_links(): bool {
		$t    = $this->tables;
		$user = $this->user_id;
		$now  = gmdate( 'Y-m-d H:i:s' );
		$characters = $this->rows( "SELECT id, uuid, status FROM `{$t['characters']}`
			WHERE user_id = $user OR active_user_id = $user ORDER BY id FOR UPDATE" );
		$ids = implode( ',', array_map( 'intval', array_column( $characters, 'id' ) ) );

		// Participant-owned rows lose their personal content. On someone else's
		// record only the matching moderator reference may be removed.
		$requests = "requesting_user_id = $user";
		$reports  = "reporting_user_id = $user";
		$commands = "actor_user_id = $user";
		if ( '' !== $ids ) {
			$requests .= " OR character_id IN ($ids)";
			$reports  .= " OR reporting_character_id IN ($ids)";
			$commands .= " OR actor_character_id IN ($ids)";
		}
		$suspensions = "user_id = $user OR active_user_guard = $user";
		$moderator   = "assigned_user_id = $user OR resolved_by_user_id = $user";
		$creator     = "created_by_user_id = $user OR resolved_by_user_id = $user";
		$messages    = "hidden_by_user_id = $user";
		if ( '' !== $ids ) {
			$messages .= " OR character_id IN ($ids)";
		}
		$this->check_notes( 'character_requests', "($requests) OR $moderator" );
		$this->check_notes( 'messages', $messages, 'visibility_private_note' );
		$this->check_notes( 'reports', "($reports) OR $moderator" );
		$this->check_notes( 'suspensions', "($suspensions) OR $creator" );

		foreach ( $characters as $character ) {
			$this->anonymize_character( $character, $now );
		}

		$changed  = $this->write( "UPDATE `{$t['name_history']}` SET changed_by_user_id = NULL", "changed_by_user_id = $user" );
		$changed += $this->write( "UPDATE `{$t['messages']}` SET hidden_by_user_id = NULL", "hidden_by_user_id = $user" );
		$changed += $this->write( "UPDATE `{$t['character_requests']}` SET
			version = version + IF(status = 'open', 1, 0), resolved_at = IF(status = 'open', '$now', resolved_at),
			status = IF(status = 'open', 'cancelled', status), requesting_user_id = NULL, participant_note = NULL,
			requested_name = NULL, requested_name_key = NULL, open_guard = NULL, updated_at = '$now'", $requests );
		$changed += $this->write( "UPDATE `{$t['reports']}` SET reporting_user_id = NULL, participant_note = NULL", $reports );
		foreach ( array( 'character_requests', 'reports' ) as $key ) {
			$changed += $this->write( "UPDATE `{$t[ $key ]}` SET assigned_user_id = NULLIF(assigned_user_id, $user),
				resolved_by_user_id = NULLIF(resolved_by_user_id, $user)", $moderator );
		}
		$changed += $this->write( "UPDATE `{$t['suspensions']}` SET
			version = version + IF(status = 'active', 1, 0), resolved_at = IF(status = 'active', '$now', resolved_at),
			status = IF(status = 'active', 'lifted', status), user_id = NULL, active_user_guard = NULL, updated_at = '$now'", $suspensions );
		$changed += $this->write( "UPDATE `{$t['suspensions']}` SET created_by_user_id = NULLIF(created_by_user_id, $user),
			resolved_by_user_id = NULLIF(resolved_by_user_id, $user)", $creator );
		$changed += $this->write( "UPDATE `{$t['commands']}` SET actor_user_id = NULLIF(actor_user_id, $user), actor_character_id = NULL", $commands );
		$changed += $this->redact_audit();
		return ! empty( $characters ) || $changed > 0;
	}

	private function check_notes( string $key, string $where, string $column = 'private_note' ): void {
		$table = $this->tables[ $key ];
		$rows  = $this->rows( "SELECT id FROM `$table` WHERE ($where) AND $column IS NOT NULL AND $column <> '' LIMIT 1 FOR UPDATE" );
		if ( $rows ) {
			$this->review_notes = true;
		}
	}

	private function anonymize_character( object $character, string $now ): void {
		global $wpdb;
		$t    = $this->tables;
		$id   = (int) $character->id;
		$name = sprintf( __( 'Former participant %d', 'roleplace' ), $id );
		$key  = 'former-participant-' . $id;
		$this->write( $wpdb->prepare( "UPDATE `{$t['characters']}` SET user_id = 18446744000000000000 + id,
			active_user_id = NULL, name = %s, name_key = %s, status = 'retired', version = version + 1,
			retired_at = COALESCE(retired_at, %s), anonymized_at = %s, updated_at = %s",
			$name, $key, $now, $now, $now ), "id = $id", 1 );
		$this->write( $wpdb->prepare( "UPDATE `{$t['name_history']}` SET name = %s, name_key = %s", $name, $key ), "character_id = $id" );
		$this->write( $wpdb->prepare( "UPDATE `{$t['messages']}` SET character_name = %s", $name ), "character_id = $id" );
		$this->events[] = array(
			'event_type' => 'privacy.character_anonymized', 'subject_type' => 'character',
			'subject_id' => $id, 'subject_uuid' => $character->uuid,
			'before_state' => array( 'status' => $character->status, 'user_associated' => true ),
			'after_state' => array( 'status' => 'retired', 'user_associated' => false ),
		);
	}

	private function redact_audit(): int {
		global $wpdb;
		$table = $this->tables['audit_events'];
		$user  = $this->user_id;
		// An assignee can appear in a snapshot even when another moderator acted.
		$rows = $this->rows( "SELECT id, actor_user_id, subject_user_id, subject_type, subject_id,
			before_state, after_state, private_note IS NOT NULL AS has_note FROM `$table`
			WHERE actor_user_id = $user OR subject_user_id = $user OR (subject_type = 'user' AND subject_id = $user)
			OR before_state LIKE '%\"assigned_user_id\"%' OR after_state LIKE '%\"assigned_user_id\"%'
			ORDER BY id FOR UPDATE" );
		$changed = 0;
		foreach ( $rows as $row ) {
			$fields = array();
			if ( (int) $row->actor_user_id === $user ) {
				$fields[] = 'actor_user_id = NULL';
				$fields[] = 'actor_label = NULL';
			}
			$subject = (int) $row->subject_user_id === $user;
			if ( 'user' === $row->subject_type && (int) $row->subject_id === $user ) {
				$fields[] = 'subject_id = NULL';
				$subject  = true;
			}
			if ( $subject ) {
				$fields[] = 'subject_user_id = NULL';
			}
			foreach ( array( 'before_state', 'after_state' ) as $column ) {
				if ( null === $row->$column ) {
					continue;
				}
				$state = json_decode( $row->$column, true, 512, JSON_THROW_ON_ERROR );
				$original = $state;
				if ( $subject ) {
					unset( $state['name'], $state['name_key'], $state['requested_name'], $state['requested_name_key'], $state['participant_note'] );
				}
				if ( (int) ( $state['assigned_user_id'] ?? 0 ) === $user ) {
					unset( $state['assigned_user_id'] );
				}
				if ( $state !== $original ) {
					$fields[] = $wpdb->prepare( "$column = %s", json_encode( $state, JSON_THROW_ON_ERROR ) );
				}
			}
			if ( $fields ) {
				$this->review_notes = $this->review_notes || $row->has_note;
				$this->write( "UPDATE `$table` SET " . implode( ', ', $fields ), 'id = ' . (int) $row->id, 1 );
				++$changed;
			}
		}
		return $changed;
	}

	private function record_erasure( int $place_id ): void {
		// Claim only real work, inside the transaction. A rollback removes the
		// claim too. An older completion must never authorize a later request.
		$uuid  = wp_generate_uuid4();
		$claim = RolePlace_Commands::claim( $uuid, $place_id, null, null, 'privacy.erase', 'user', $uuid );
		$this->check( $claim && 'claimed' === $claim['state'] && empty( $claim['recovered'] ) );
		if ( $this->review_notes ) {
			$this->events[] = array(
				'event_type' => 'privacy.moderator_note_review_required', 'subject_type' => 'user', 'subject_uuid' => $uuid,
				'after_state' => array( 'review_required' => true ),
				'private_note' => 'Review retained moderator notes for identifying details.',
			);
		}
		$this->events[] = array(
			'event_type' => 'privacy.account_erased', 'subject_type' => 'user', 'subject_uuid' => $uuid,
			'after_state' => array( 'user_associated' => false, 'conversation_retained' => true, 'audit_retained' => true ),
		);
		foreach ( $this->events as $ordinal => $event ) {
			$this->check( (bool) RolePlace_Audit::record( $event + array(
				'command_uuid' => $uuid, 'ordinal' => $ordinal, 'place_id' => $place_id, 'actor_type' => 'system',
			) ) );
		}
		$this->check( RolePlace_Commands::complete( $uuid, $claim['lease_uuid'], array(
			'code' => 'privacy.erased', 'subject_type' => 'user', 'subject_uuid' => $uuid, 'version' => 1,
		) ) );
	}
}
