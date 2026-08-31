<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Locks {
	public static function ensure_user_guard( int $user_id ): bool {
		global $wpdb;
		$table = RolePlace_Installer::tables()['user_guards'];
		$now   = gmdate( 'Y-m-d H:i:s' );
		$wpdb->last_error = '';
		$result = $wpdb->query( $wpdb->prepare( "INSERT INTO `$table` (user_id, created_at, updated_at) VALUES (%d, %s, %s) ON DUPLICATE KEY UPDATE updated_at = VALUES(updated_at)", $user_id, $now, $now ) );
		return false !== $result && '' === $wpdb->last_error;
	}

	public static function lock_user( int $user_id ): object|false {
		global $wpdb;
		$table = RolePlace_Installer::tables()['user_guards'];
		$wpdb->last_error = '';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE user_id = %d FOR UPDATE", $user_id ) );
		return '' !== $wpdb->last_error || ! $row ? false : $row;
	}

	public static function lock_place(): object|false {
		global $wpdb;
		$table = RolePlace_Installer::tables()['places'];
		$wpdb->last_error = '';
		$row = $wpdb->get_row( "SELECT * FROM `$table` ORDER BY id ASC LIMIT 1 FOR UPDATE" );
		return '' !== $wpdb->last_error || ! $row ? false : $row;
	}

	public static function lock_character( int $character_id ): object|false|null {
		global $wpdb;
		$table = RolePlace_Installer::tables()['characters'];
		$wpdb->last_error = '';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE id = %d FOR UPDATE", $character_id ) );
		return '' !== $wpdb->last_error ? false : $row;
	}

	public static function lock_presence( int $place_id, int $character_id ): object|false|null {
		global $wpdb;
		$table = RolePlace_Installer::tables()['presence'];
		$wpdb->last_error = '';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE place_id = %d AND character_id = %d FOR UPDATE", $place_id, $character_id ) );
		return '' !== $wpdb->last_error ? false : $row;
	}

	public static function lock_message( string $message_uuid, int $place_id ): object|false|null {
		global $wpdb;
		$table = RolePlace_Installer::tables()['messages'];
		$wpdb->last_error = '';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE message_uuid = %s AND place_id = %d FOR UPDATE", $message_uuid, $place_id ) );
		return '' !== $wpdb->last_error ? false : $row;
	}
}
