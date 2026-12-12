<?php

defined( 'ABSPATH' ) || exit;

/** Shared lock order for player requests and direct character changes. */
final class RolePlace_Character_Transaction {
	public static function run(
		object $character, int $place_id, string $command_uuid, string $lease,
		callable $change, ?int $expected_version = null, bool $lock_requests = true
	): array|false {
		global $wpdb;
		$connection = $wpdb->dbh;
		$started = false;
		$previous = $wpdb->suppress_errors( true );
		try {
			if ( ! $connection || false === $wpdb->query( 'START TRANSACTION' ) ) {
				throw new RuntimeException( 'transaction_start' );
			}
			$started = true;
			$place = RolePlace_Locks::lock_place();
			$owner = (int) $character->user_id;
			if ( ! $place || (int) $place->id !== $place_id || ! $owner || ! RolePlace_Locks::lock_user( $owner ) ) {
				throw new RuntimeException( 'coordination_lock' );
			}
			$locked = RolePlace_Locks::lock_character( (int) $character->id );
			if ( ! $locked || $locked->uuid !== $character->uuid || (int) $locked->user_id !== $owner ) {
				throw new RuntimeException( 'character_lock' );
			}
			$open = $lock_requests ? self::open_requests( $locked, $place_id ) : array();
			$command = RolePlace_Commands::lock( $command_uuid );
			if ( ! $command || $lease !== $command->lease_uuid || 'pending' !== $command->status || $connection !== $wpdb->dbh ) {
				throw new RuntimeException( 'command_lock' );
			}
			if ( null !== $expected_version && ( 'active' !== $locked->status || (int) $locked->active_user_id !== $owner || (int) $locked->version !== $expected_version ) ) {
				throw new DomainException( 'stale_character' );
			}

			// A suspension may have arrived while a player waited for the Place lock.
			// Avoid the regular lookup here because it may start an expiry transaction.
			if ( null !== $command->actor_character_id ) {
				$table = RolePlace_Installer::tables()['suspensions'];
				$active = $wpdb->query( $wpdb->prepare(
					"SELECT id FROM `$table` WHERE user_id = %d AND status = 'active' AND (expires_at IS NULL OR expires_at > %s) LIMIT 1",
					$owner, gmdate( 'Y-m-d H:i:s' )
				) );
				if ( 0 !== $active || $connection !== $wpdb->dbh ) {
					throw new RuntimeException( 'participation_unconfirmed' );
				}
			}
			$result = $change( $locked, $lease, $open );
			if ( $connection !== $wpdb->dbh || false === $wpdb->query( 'COMMIT' ) || $connection !== $wpdb->dbh ) {
				throw new RuntimeException( 'commit' );
			}
			return $result;
		} catch ( Throwable $error ) {
			// A rollback on a reconnected session cannot confirm the original outcome.
			if ( $connection !== $wpdb->dbh || ( $started && false === $wpdb->query( 'ROLLBACK' ) ) || $connection !== $wpdb->dbh ) {
				return false;
			}
			if ( $error instanceof DomainException ) {
				$code = $error->getMessage();
				if ( RolePlace_Commands::fail_deterministic( $command_uuid, $lease, $code, array( 'code' => $code ) ) ) {
					return array( 'state' => 'failed', 'code' => $code );
				}
			} else {
				RolePlace_Commands::release_retryable( $command_uuid, $lease, 'character_retryable' );
			}
			return false;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/** A transparent wpdb reconnect must not replay a locked update in autocommit mode. */
	public static function update_one( string $sql ): void {
		global $wpdb;
		$connection = $wpdb->dbh;
		if ( $connection instanceof mysqli ) {
			$sql .= ' AND CONNECTION_ID() = ' . (int) $connection->thread_id;
		}
		if ( 1 !== $wpdb->query( $sql ) || $connection !== $wpdb->dbh ) {
			throw new RuntimeException( 'locked_update' );
		}
	}

	/** Lock both possible requests in the same order, even when only one will change. */
	private static function open_requests( object $character, int $place_id ): array {
		global $wpdb;
		$table = RolePlace_Installer::tables()['character_requests'];
		$count = $wpdb->query( $wpdb->prepare(
			"SELECT id, request_uuid, place_id, requesting_user_id, request_type, requested_name, requested_name_key, version, assigned_user_id
			FROM `$table` WHERE character_id = %d AND status = 'open' ORDER BY id ASC FOR UPDATE",
			$character->id
		) );
		if ( false === $count || '' !== $wpdb->last_error || count( $wpdb->last_result ) !== $count ) {
			throw new RuntimeException( 'request_lock' );
		}
		$open = array();
		foreach ( $wpdb->last_result as $row ) {
			if ( (int) $row->place_id !== $place_id || (int) $row->requesting_user_id !== (int) $character->user_id ) {
				throw new RuntimeException( 'request_owner' );
			}
			$open[ $row->request_uuid ] = $row;
		}
		return $open;
	}
}
