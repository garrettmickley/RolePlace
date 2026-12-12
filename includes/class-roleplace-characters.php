<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Characters {
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_roleplace_character_moderate', array( self::class, 'handle_moderate' ) );
	}

	public static function menu(): void {
		add_submenu_page( 'roleplace', __( 'RolePlace Characters', 'roleplace' ), __( 'Characters', 'roleplace' ), 'roleplace_moderate', 'roleplace-characters', array( self::class, 'render_admin' ) );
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
		wp_safe_redirect( add_query_arg( 'roleplace_result', $status, admin_url( 'admin.php?page=roleplace-characters' ) ) );
		exit;
	}
	public static function rename( string $character_uuid, int $expected_version, string $name, string $public_reason, string $private_note, string $command_uuid, string $source = 'moderation' ): array|false {
		$name = self::normalize_name( $name );
		if ( '' === $name || self::length( $name ) > 80 ) {
			return false;
		}
		return self::mutate( $character_uuid, $expected_version, $name, $public_reason, $private_note, $command_uuid, $source );
	}

	public static function retire( string $character_uuid, int $expected_version, string $public_reason, string $private_note, string $command_uuid, string $source = 'moderation' ): array|false {
		return self::mutate( $character_uuid, $expected_version, null, $public_reason, $private_note, $command_uuid, $source );
	}

	private static function mutate(
		string $uuid, int $expected_version, ?string $name, string $reason, string $note, string $command_uuid, string $source
	): array|false {
		if ( ! RolePlace_Authorization::can_moderate() || ! self::valid_uuid( $command_uuid )
			|| '' === trim( $reason ) || strlen( $reason ) > 500 || strlen( $note ) > 2000 ) {
			return false;
		}
		$character = self::find( $uuid );
		$place_id = self::place_id();
		if ( ! $character || ! $place_id || ! $character->user_id || ! RolePlace_Locks::ensure_user_guard( (int) $character->user_id ) ) {
			return false;
		}
		$type = null === $name ? 'character.retire' : 'character.rename';
		$claim = RolePlace_Commands::claim( $command_uuid, $place_id, get_current_user_id(), null, $type, 'character', $character->uuid );
		if ( ! $claim || 'claimed' !== $claim['state'] ) {
			return $claim ? array( 'state' => $claim['state'], 'command' => $claim['command'] ?? null ) : false;
		}
		$change = static function ( object $locked, string $lease, array $open ) use ( $name, $reason, $note, $command_uuid, $source, $place_id ): array {
			$key = null === $name ? null : self::lower( $name );
			$result = self::apply_locked_change( $locked, $open, $name, $key, $reason, $note, $command_uuid, $source, $place_id, gmdate( 'Y-m-d H:i:s' ) );
			if ( ! RolePlace_Commands::complete( $command_uuid, $lease, $result ) ) {
				throw new RuntimeException( 'command_completion' );
			}
			$response = array( 'state' => 'completed', 'code' => $result['code'], 'version' => $result['version'] );
			if ( null !== $name ) {
				$response['name'] = $name;
			}
			return $response;
		};
		return RolePlace_Character_Transaction::run(
			$character, $place_id, $command_uuid, $claim['lease_uuid'], $change, $expected_version, null === $name
		);
	}

	/** @internal Both moderation paths hold the character and any competing requests locked. */
	public static function apply_locked_change(
		object $character, array $other_requests, ?string $name, ?string $key, string $reason, string $note,
		string $command_uuid, string $source, int $place_id, string $now
	): array {
		global $wpdb;
		if ( ! RolePlace_Authorization::can_moderate() ) {
			throw new RuntimeException( 'moderation_not_allowed' );
		}
		$tables = RolePlace_Installer::tables();
		$version = (int) $character->version + 1;
		$actor = get_current_user_id();
		if ( null !== $name ) {
			$matches = $wpdb->query( $wpdb->prepare(
				"SELECT id FROM `{$tables['characters']}` WHERE name_key = %s AND id <> %d LIMIT 1",
				$key, $character->id
			) );
			if ( false === $matches ) {
				throw new RuntimeException( 'name_lookup' );
			}
			if ( $matches ) {
				throw new DomainException( 'name_unavailable' );
			}
			RolePlace_Character_Transaction::update_one( $wpdb->prepare(
				"UPDATE `{$tables['characters']}` SET name = %s, name_key = %s, version = version + 1, updated_at = %s
				WHERE id = %d AND status = 'active' AND version = %d",
				$name, $key, $now, $character->id, $character->version
			) );
			RolePlace_Character_Transaction::update_one( $wpdb->prepare(
				"UPDATE `{$tables['name_history']}` SET current_guard = NULL, valid_until = %s WHERE character_id = %d AND current_guard = 1",
				$now, $character->id
			) );
			if ( 1 !== $wpdb->insert( $tables['name_history'], array(
				'character_id' => (int) $character->id, 'history_version' => $version, 'current_guard' => 1,
				'name' => $name, 'name_key' => $key, 'valid_from' => $now, 'changed_by_user_id' => $actor,
				'change_source' => $source, 'created_at' => $now,
			) ) ) {
				throw new RuntimeException( 'history_insert' );
			}
			$event = 'character.renamed';
			$after = array( 'name' => $name, 'status' => 'active', 'version' => $version );
		} else {
			RolePlace_Character_Transaction::update_one( $wpdb->prepare(
				"UPDATE `{$tables['characters']}` SET status = 'retired', active_user_id = NULL, version = version + 1, retired_at = %s, updated_at = %s
				WHERE id = %d AND status = 'active' AND version = %d",
				$now, $now, $character->id, $character->version
			) );
			RolePlace_Character_Requests::cancel_on_retirement( $other_requests, $command_uuid, $now );
			$event = 'character.retired';
			$after = array( 'name' => $character->name, 'status' => 'retired', 'version' => $version, 'source' => $source );
		}
		if ( ! RolePlace_Audit::record( array(
			'command_uuid' => $command_uuid, 'place_id' => $place_id, 'actor_user_id' => $actor, 'actor_type' => 'moderator',
			'event_type' => $event, 'subject_type' => 'character', 'subject_id' => (int) $character->id,
			'subject_uuid' => $character->uuid, 'subject_user_id' => (int) $character->user_id,
			'public_reason' => $reason, 'private_note' => $note,
			'before_state' => array( 'name' => $character->name, 'status' => 'active', 'version' => (int) $character->version ),
			'after_state' => $after,
		) ) ) {
			throw new RuntimeException( 'character_audit' );
		}
		return array( 'code' => $event, 'subject_type' => 'character', 'subject_uuid' => $character->uuid, 'version' => $version );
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
