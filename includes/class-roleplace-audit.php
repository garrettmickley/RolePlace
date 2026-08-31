<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Audit {
	public static function record( array $event ): object|false {
		global $wpdb;
		$table = RolePlace_Installer::tables()['audit_events'];
		$command_uuid = isset( $event['command_uuid'] ) ? (string) $event['command_uuid'] : '';
		$event_type   = (string) ( $event['event_type'] ?? '' );
		$subject_type = (string) ( $event['subject_type'] ?? '' );
		$subject_uuid = (string) ( $event['subject_uuid'] ?? '' );
		$ordinal      = (int) ( $event['ordinal'] ?? 0 );
		$event_uuid   = self::event_uuid( $command_uuid, $event_type, $subject_type, $subject_uuid, $ordinal );
		$now          = gmdate( 'Y-m-d H:i:s' );
		$values       = array(
			'event_uuid' => $event_uuid,
			'command_uuid' => '' !== $command_uuid ? $command_uuid : null,
			'place_id' => (int) ( $event['place_id'] ?? 0 ),
			'actor_user_id' => isset( $event['actor_user_id'] ) ? (int) $event['actor_user_id'] : null,
			'actor_label' => isset( $event['actor_label'] ) ? (string) $event['actor_label'] : null,
			'actor_type' => (string) ( $event['actor_type'] ?? 'system' ),
			'subject_type' => $subject_type,
			'subject_id' => isset( $event['subject_id'] ) ? (int) $event['subject_id'] : null,
			'subject_uuid' => '' !== $subject_uuid ? $subject_uuid : null,
			'subject_user_id' => isset( $event['subject_user_id'] ) ? (int) $event['subject_user_id'] : null,
			'event_type' => $event_type,
			'public_reason' => isset( $event['public_reason'] ) ? (string) $event['public_reason'] : null,
			'private_note' => isset( $event['private_note'] ) ? (string) $event['private_note'] : null,
			'before_state' => self::json( $event['before_state'] ?? null ),
			'after_state' => self::json( $event['after_state'] ?? null ),
			'created_at' => $now,
		);
		$formats = array( '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' );
		$previous_suppression = $wpdb->suppress_errors( true );
		$inserted = $wpdb->insert( $table, $values, $formats );
		$wpdb->suppress_errors( $previous_suppression );
		if ( 1 === $inserted ) {
			return self::find( $event_uuid );
		}
		return self::find( $event_uuid );
	}

	public static function find( string $event_uuid ): object|false|null {
		global $wpdb;
		$table = RolePlace_Installer::tables()['audit_events'];
		$wpdb->last_error = '';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE event_uuid = %s", $event_uuid ) );
		return '' !== $wpdb->last_error ? false : $row;
	}

	public static function for_command( string $command_uuid ): array|false {
		global $wpdb;
		$table = RolePlace_Installer::tables()['audit_events'];
		$wpdb->last_error = '';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `$table` WHERE command_uuid = %s ORDER BY id ASC", $command_uuid ) );
		return '' !== $wpdb->last_error || ! is_array( $rows ) ? false : $rows;
	}

	public static function event_uuid( string $command_uuid, string $event_type, string $subject_type, string $subject_uuid, int $ordinal = 0 ): string {
		$hash = sha1( 'roleplace-audit|' . $command_uuid . '|' . $event_type . '|' . $subject_type . '|' . $subject_uuid . '|' . $ordinal );
		$clock = sprintf( '%02x', ( hexdec( substr( $hash, 16, 2 ) ) & 0x3f ) | 0x80 );
		return substr( $hash, 0, 8 ) . '-' . substr( $hash, 8, 4 ) . '-5' . substr( $hash, 13, 3 ) . '-' . $clock . substr( $hash, 18, 2 ) . '-' . substr( $hash, 20, 12 );
	}

	private static function json( mixed $value ): ?string {
		if ( null === $value ) {
			return null;
		}
		$json = wp_json_encode( $value );
		return is_string( $json ) ? $json : null;
	}
}
