<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Characters {
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_roleplace_character_moderate', array( self::class, 'handle_moderate' ) );
	}

	public static function menu(): void {
		add_management_page( __( 'RolePlace Characters', 'roleplace' ), __( 'RolePlace Characters', 'roleplace' ), 'roleplace_moderate', 'roleplace-characters', array( self::class, 'render_admin' ) );
	}

	public static function render_admin(): void {
		if ( ! RolePlace_Authorization::can_moderate() ) wp_die( esc_html__( 'You are not allowed to manage Characters.', 'roleplace' ), '', array( 'response' => 403 ) );
		global $wpdb;
		$table = RolePlace_Installer::tables()['characters'];
		$rows = $wpdb->get_results( "SELECT * FROM `$table` WHERE status = 'active' ORDER BY name_key ASC, id ASC LIMIT 100" );
		?><div class="wrap"><h1><?php esc_html_e( 'RolePlace Characters', 'roleplace' ); ?></h1><table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Character', 'roleplace' ); ?></th><th><?php esc_html_e( 'Moderation', 'roleplace' ); ?></th></tr></thead><tbody><?php foreach ( (array) $rows as $row ) : ?><tr><td><?php echo esc_html( $row->name ); ?></td><td><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="roleplace_character_moderate"><input type="hidden" name="character_uuid" value="<?php echo esc_attr( $row->uuid ); ?>"><input type="hidden" name="expected_version" value="<?php echo esc_attr( (string) $row->version ); ?>"><input type="hidden" name="command_uuid" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>"><?php wp_nonce_field( 'roleplace_character_moderate' ); ?><label><?php esc_html_e( 'New name', 'roleplace' ); ?> <input name="new_name" maxlength="80"></label> <label><?php esc_html_e( 'Public reason', 'roleplace' ); ?> <input name="public_reason" maxlength="500" required></label> <label><?php esc_html_e( 'Private note', 'roleplace' ); ?> <input name="private_note" maxlength="2000"></label> <button class="button" name="moderation_action" value="rename"><?php esc_html_e( 'Rename', 'roleplace' ); ?></button> <button class="button" name="moderation_action" value="retire"><?php esc_html_e( 'Retire', 'roleplace' ); ?></button></form></td></tr><?php endforeach; ?></tbody></table></div><?php
	}

	public static function handle_moderate(): void {
		if ( ! RolePlace_Authorization::can_moderate() || ! check_admin_referer( 'roleplace_character_moderate' ) ) wp_die( esc_html__( 'The Character action was not authorized.', 'roleplace' ), '', array( 'response' => 403 ) );
		$post = static fn( string $key ): string => isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : '';
		$action = sanitize_key( $post( 'moderation_action' ) );
		$common = array( $post( 'character_uuid' ), isset( $_POST['expected_version'] ) ? absint( $_POST['expected_version'] ) : 0 );
		$result = 'rename' === $action ? self::rename( ...array_merge( $common, array( $post( 'new_name' ), $post( 'public_reason' ), $post( 'private_note' ), $post( 'command_uuid' ) ) ) ) : ( 'retire' === $action ? self::retire( ...array_merge( $common, array( $post( 'public_reason' ), $post( 'private_note' ), $post( 'command_uuid' ) ) ) ) : false );
		$status = is_array( $result ) ? (string) ( $result['state'] ?? 'failed' ) : 'failed';
		wp_safe_redirect( add_query_arg( 'roleplace_result', $status, admin_url( 'tools.php?page=roleplace-characters' ) ) );
		exit;
	}
	public static function rename( string $character_uuid, int $expected_version, string $name, string $public_reason, string $private_note, string $command_uuid, string $source = 'moderation' ): array|false {
		$name = self::normalize_name( $name );
		if ( ! RolePlace_Authorization::can_moderate() || ! self::valid_uuid( $command_uuid ) || '' === $name || self::length( $name ) > 80 || '' === trim( $public_reason ) || strlen( $public_reason ) > 500 || strlen( $private_note ) > 2000 ) {
			return false;
		}
		$character = self::find( $character_uuid );
		if ( ! $character || ! RolePlace_Locks::ensure_user_guard( (int) $character->user_id ) ) {
			return false;
		}
		return self::mutate( $character, $expected_version, $command_uuid, 'character.rename', function ( object $locked, string $lease ) use ( $name, $public_reason, $private_note, $command_uuid, $source ): array {
			global $wpdb;
			$tables = RolePlace_Installer::tables();
			$name_key = self::lower( $name );
			$duplicate = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$tables['characters']}` WHERE name_key = %s AND id <> %d LIMIT 1", $name_key, $locked->id ) );
			if ( null !== $duplicate ) {
				throw new DomainException( 'name_unavailable' );
			}
			$now = gmdate( 'Y-m-d H:i:s' );
			$new_version = (int) $locked->version + 1;
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE `{$tables['characters']}` SET name = %s, name_key = %s, version = version + 1, updated_at = %s WHERE id = %d AND status = 'active' AND version = %d", $name, $name_key, $now, $locked->id, $locked->version ) );
			if ( 1 !== $updated ) {
				throw new DomainException( 'stale_character' );
			}
			$closed = $wpdb->query( $wpdb->prepare( "UPDATE `{$tables['name_history']}` SET current_guard = NULL, valid_until = %s WHERE character_id = %d AND current_guard = 1", $now, $locked->id ) );
			if ( 1 !== $closed ) {
				throw new RuntimeException( 'name_history_close' );
			}
			$inserted = $wpdb->insert( $tables['name_history'], array( 'character_id' => (int) $locked->id, 'history_version' => $new_version, 'current_guard' => 1, 'name' => $name, 'name_key' => $name_key, 'valid_from' => $now, 'changed_by_user_id' => get_current_user_id(), 'change_source' => $source, 'created_at' => $now ) );
			if ( 1 !== $inserted ) {
				throw new RuntimeException( 'name_history_insert' );
			}
			$result = array( 'code' => 'character.renamed', 'subject_type' => 'character', 'subject_uuid' => $locked->uuid, 'version' => $new_version );
			if ( ! RolePlace_Commands::complete( $command_uuid, $lease, $result ) ) {
				throw new RuntimeException( 'command_completion' );
			}
			if ( ! RolePlace_Audit::record( array( 'command_uuid' => $command_uuid, 'place_id' => self::place_id(), 'actor_user_id' => get_current_user_id(), 'actor_type' => 'moderator', 'event_type' => 'character.renamed', 'subject_type' => 'character', 'subject_id' => (int) $locked->id, 'subject_uuid' => $locked->uuid, 'subject_user_id' => (int) $locked->user_id, 'public_reason' => $public_reason, 'private_note' => $private_note, 'before_state' => array( 'name' => $locked->name, 'status' => $locked->status, 'version' => (int) $locked->version ), 'after_state' => array( 'name' => $name, 'status' => 'active', 'version' => $new_version ) ) ) ) {
				throw new RuntimeException( 'audit_insert' );
			}
			return array( 'state' => 'completed', 'code' => 'character.renamed', 'version' => $new_version, 'name' => $name );
		} );
	}

	public static function retire( string $character_uuid, int $expected_version, string $public_reason, string $private_note, string $command_uuid, string $source = 'moderation' ): array|false {
		if ( ! RolePlace_Authorization::can_moderate() || ! self::valid_uuid( $command_uuid ) || '' === trim( $public_reason ) || strlen( $public_reason ) > 500 || strlen( $private_note ) > 2000 ) {
			return false;
		}
		$character = self::find( $character_uuid );
		if ( ! $character || ! RolePlace_Locks::ensure_user_guard( (int) $character->user_id ) ) {
			return false;
		}
		return self::mutate( $character, $expected_version, $command_uuid, 'character.retire', function ( object $locked, string $lease ) use ( $public_reason, $private_note, $command_uuid, $source ): array {
			global $wpdb;
			$tables = RolePlace_Installer::tables();
			$now = gmdate( 'Y-m-d H:i:s' );
			$new_version = (int) $locked->version + 1;
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE `{$tables['characters']}` SET status = 'retired', active_user_id = NULL, version = version + 1, retired_at = %s, updated_at = %s WHERE id = %d AND status = 'active' AND version = %d", $now, $now, $locked->id, $locked->version ) );
			if ( 1 !== $updated ) {
				throw new DomainException( 'stale_character' );
			}
			$result = array( 'code' => 'character.retired', 'subject_type' => 'character', 'subject_uuid' => $locked->uuid, 'version' => $new_version );
			if ( ! RolePlace_Commands::complete( $command_uuid, $lease, $result ) ) {
				throw new RuntimeException( 'command_completion' );
			}
			if ( ! RolePlace_Audit::record( array( 'command_uuid' => $command_uuid, 'place_id' => self::place_id(), 'actor_user_id' => get_current_user_id(), 'actor_type' => 'moderator', 'event_type' => 'character.retired', 'subject_type' => 'character', 'subject_id' => (int) $locked->id, 'subject_uuid' => $locked->uuid, 'subject_user_id' => (int) $locked->user_id, 'public_reason' => $public_reason, 'private_note' => $private_note, 'before_state' => array( 'name' => $locked->name, 'status' => 'active', 'version' => (int) $locked->version ), 'after_state' => array( 'name' => $locked->name, 'status' => 'retired', 'version' => $new_version, 'source' => $source ) ) ) ) {
				throw new RuntimeException( 'audit_insert' );
			}
			return array( 'state' => 'completed', 'code' => 'character.retired', 'version' => $new_version );
		} );
	}

	private static function mutate( object $character, int $expected_version, string $command_uuid, string $command_type, callable $transition ): array|false {
		global $wpdb;
		$place_id = self::place_id();
		$claim = RolePlace_Commands::claim( $command_uuid, $place_id, get_current_user_id(), null, $command_type, 'character', $character->uuid );
		if ( ! $claim || 'claimed' !== $claim['state'] ) {
			return $claim ? array( 'state' => $claim['state'], 'command' => $claim['command'] ?? null ) : false;
		}
		$lease = $claim['lease_uuid'];
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			RolePlace_Commands::release_retryable( $command_uuid, $lease, 'transaction_start' );
			return false;
		}
		try {
			if ( ! RolePlace_Locks::lock_place() || ! RolePlace_Locks::lock_user( (int) $character->user_id ) ) {
				throw new RuntimeException( 'coordination_lock' );
			}
			$locked = RolePlace_Locks::lock_character( (int) $character->id );
			$command = RolePlace_Commands::lock( $command_uuid );
			if ( ! $locked || ! $command || $lease !== $command->lease_uuid ) {
				throw new RuntimeException( 'domain_lock' );
			}
			if ( 'active' !== $locked->status || (int) $locked->version !== $expected_version ) {
				throw new DomainException( 'stale_character' );
			}
			$result = $transition( $locked, $lease );
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'commit' );
			}
			return $result;
		} catch ( DomainException $error ) {
			$wpdb->query( 'ROLLBACK' );
			RolePlace_Commands::fail_deterministic( $command_uuid, $lease, $error->getMessage(), array( 'code' => $error->getMessage() ) );
			return array( 'state' => 'failed', 'code' => $error->getMessage() );
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			RolePlace_Commands::release_retryable( $command_uuid, $lease, 'character_retryable' );
			return false;
		}
	}

	private static function find( string $uuid ): object|false|null {
		global $wpdb;
		$table = RolePlace_Installer::tables()['characters'];
		$wpdb->last_error = '';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE uuid = %s", $uuid ) );
		return '' !== $wpdb->last_error ? false : $row;
	}

	private static function place_id(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT id FROM `' . RolePlace_Installer::tables()['places'] . '` ORDER BY id ASC LIMIT 1' );
	}

	private static function normalize_name( string $name ): string {
		return trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $name ) ) ?? '' );
	}

	private static function lower( string $value ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}

	private static function length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}

	private static function valid_uuid( string $value ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value );
	}
}
