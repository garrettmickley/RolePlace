<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Commands {
	public const LEASE_SECONDS = 300;

	public static function claim( string $command_uuid, int $place_id, ?int $actor_user_id, ?int $actor_character_id, string $command_type, string $target_type, string $target_uuid ): array|false {
		global $wpdb;
		$table = RolePlace_Installer::tables()['commands'];
		$now   = gmdate( 'Y-m-d H:i:s' );
		$lease = wp_generate_uuid4();
		$previous_suppression = $wpdb->suppress_errors( true );
		$inserted = $wpdb->insert( $table, array(
			'command_uuid' => $command_uuid,
			'place_id' => $place_id,
			'actor_user_id' => $actor_user_id,
			'actor_character_id' => $actor_character_id,
			'command_type' => $command_type,
			'target_type' => $target_type,
			'target_uuid' => $target_uuid,
			'status' => 'pending',
			'attempt_count' => 1,
			'lease_uuid' => $lease,
			'lease_expires_at' => gmdate( 'Y-m-d H:i:s', time() + self::LEASE_SECONDS ),
			'created_at' => $now,
			'updated_at' => $now,
		), array( '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' ) );
		$wpdb->suppress_errors( $previous_suppression );
		if ( 1 === $inserted ) {
			return array( 'state' => 'claimed', 'lease_uuid' => $lease, 'id' => (int) $wpdb->insert_id );
		}

		$existing = self::find( $command_uuid );
		if ( ! $existing || (int) $existing->place_id !== $place_id || (int) $existing->actor_character_id !== (int) $actor_character_id || (string) $existing->command_type !== $command_type || (string) $existing->target_type !== $target_type || (string) $existing->target_uuid !== $target_uuid || (int) $existing->actor_user_id !== (int) $actor_user_id ) {
			return false;
		}
		if ( 'completed' === $existing->status || 'failed' === $existing->status ) {
			return array( 'state' => $existing->status, 'command' => $existing );
		}
		if ( $existing->lease_expires_at && strtotime( $existing->lease_expires_at . ' UTC' ) > time() ) {
			return array( 'state' => 'pending', 'command' => $existing );
		}

		$updated = $wpdb->query( $wpdb->prepare( "UPDATE `$table` SET lease_uuid = %s, lease_expires_at = %s, attempt_count = attempt_count + 1, updated_at = %s WHERE id = %d AND status = 'pending' AND (lease_expires_at IS NULL OR lease_expires_at <= %s)", $lease, gmdate( 'Y-m-d H:i:s', time() + self::LEASE_SECONDS ), $now, $existing->id, $now ) );
		if ( 1 !== $updated ) {
			$existing = self::find( $command_uuid );
			return $existing ? array( 'state' => 'pending', 'command' => $existing ) : false;
		}
		return array( 'state' => 'claimed', 'lease_uuid' => $lease, 'id' => (int) $existing->id, 'recovered' => true );
	}

	public static function find( string $command_uuid ): object|false|null {
		global $wpdb;
		$table = RolePlace_Installer::tables()['commands'];
		$wpdb->last_error = '';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE command_uuid = %s", $command_uuid ) );
		return '' !== $wpdb->last_error ? false : $row;
	}

	public static function lock( string $command_uuid ): object|false|null {
		global $wpdb;
		$table = RolePlace_Installer::tables()['commands'];
		$wpdb->last_error = '';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE command_uuid = %s FOR UPDATE", $command_uuid ) );
		return '' !== $wpdb->last_error ? false : $row;
	}

	public static function complete( string $command_uuid, string $lease_uuid, array $result ): bool {
		global $wpdb;
		$table = RolePlace_Installer::tables()['commands'];
		$now   = gmdate( 'Y-m-d H:i:s' );
		$payload = wp_json_encode( $result );
		return 1 === $wpdb->query( $wpdb->prepare( "UPDATE `$table` SET status = 'completed', result_code = %s, result_subject_type = %s, result_subject_uuid = %s, result_version = %d, result_payload = %s, lease_uuid = NULL, lease_expires_at = NULL, completed_at = %s, updated_at = %s WHERE command_uuid = %s AND status = 'pending' AND lease_uuid = %s", (string) ( $result['code'] ?? '' ), (string) ( $result['subject_type'] ?? '' ), (string) ( $result['subject_uuid'] ?? '' ), (int) ( $result['version'] ?? 0 ), is_string( $payload ) ? $payload : '{}', $now, $now, $command_uuid, $lease_uuid ) );
	}

	public static function fail_deterministic( string $command_uuid, string $lease_uuid, string $code, array $result = array() ): bool {
		global $wpdb;
		$table = RolePlace_Installer::tables()['commands'];
		$now   = gmdate( 'Y-m-d H:i:s' );
		$payload = wp_json_encode( $result );
		return 1 === $wpdb->query( $wpdb->prepare( "UPDATE `$table` SET status = 'failed', result_code = %s, result_payload = %s, last_error_code = %s, lease_uuid = NULL, lease_expires_at = NULL, updated_at = %s WHERE command_uuid = %s AND status = 'pending' AND lease_uuid = %s", $code, is_string( $payload ) ? $payload : '{}', $code, $now, $command_uuid, $lease_uuid ) );
	}

	public static function release_retryable( string $command_uuid, string $lease_uuid, string $error_code ): bool {
		global $wpdb;
		$table = RolePlace_Installer::tables()['commands'];
		return 1 === $wpdb->query( $wpdb->prepare( "UPDATE `$table` SET last_error_code = %s, lease_uuid = NULL, lease_expires_at = NULL, updated_at = %s WHERE command_uuid = %s AND status = 'pending' AND lease_uuid = %s", $error_code, gmdate( 'Y-m-d H:i:s' ), $command_uuid, $lease_uuid ) );
	}
}
