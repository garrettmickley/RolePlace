<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Character_Requests {
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_roleplace_character_request', array( self::class, 'handle_create' ) );
		add_action( 'admin_post_roleplace_character_request_cancel', array( self::class, 'handle_cancel' ) );
		add_action( 'admin_post_roleplace_character_request_moderate', array( self::class, 'handle_moderate' ) );
	}

	public static function menu(): void {
		add_submenu_page( 'roleplace', __( 'Role.Place Character Requests', 'roleplace' ), __( 'Character Requests', 'roleplace' ), 'roleplace_moderate', 'roleplace-character-requests', array( self::class, 'render_admin' ) );
	}

	public static function render_admin(): void {
		if ( ! RolePlace_Authorization::can_moderate() ) wp_die( esc_html__( 'You are not allowed to manage Character requests.', 'roleplace' ), '', array( 'response' => 403 ) );
		global $wpdb;
		$table = RolePlace_Installer::tables()['character_requests'];
		$characters = RolePlace_Installer::tables()['characters'];
		$rows = $wpdb->get_results( "SELECT r.*, c.name AS character_name FROM `$table` r INNER JOIN `$characters` c ON c.id = r.character_id WHERE r.status = 'open' ORDER BY r.created_at ASC, r.id ASC LIMIT 100" );
		?><div class="wrap"><h1><?php esc_html_e( 'RolePlace Character Requests', 'roleplace' ); ?></h1><table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Character', 'roleplace' ); ?></th><th><?php esc_html_e( 'Request', 'roleplace' ); ?></th><th><?php esc_html_e( 'Participant note', 'roleplace' ); ?></th><th><?php esc_html_e( 'Moderation', 'roleplace' ); ?></th></tr></thead><tbody><?php foreach ( (array) $rows as $row ) : ?><tr><td><?php echo esc_html( $row->character_name ); ?></td><td><?php echo esc_html( 'rename' === $row->request_type ? sprintf( __( 'Rename to %s', 'roleplace' ), $row->requested_name ) : __( 'Retire', 'roleplace' ) ); ?><?php if ( $row->assigned_user_id ) : ?><br><small><?php echo esc_html( sprintf( __( 'Assigned to user %d', 'roleplace' ), $row->assigned_user_id ) ); ?></small><?php endif; ?></td><td><?php echo esc_html( (string) $row->participant_note ); ?></td><td><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="roleplace_character_request_moderate"><input type="hidden" name="request_uuid" value="<?php echo esc_attr( $row->request_uuid ); ?>"><input type="hidden" name="expected_version" value="<?php echo esc_attr( (string) $row->version ); ?>"><input type="hidden" name="command_uuid" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>"><?php wp_nonce_field( 'roleplace_character_request_moderate' ); ?><label><?php esc_html_e( 'Public reason', 'roleplace' ); ?> <input name="public_reason" maxlength="500" required></label> <label><?php esc_html_e( 'Private note', 'roleplace' ); ?> <input name="private_note" maxlength="2000"></label> <button class="button" formnovalidate name="moderation_action" value="assign"><?php esc_html_e( 'Assign to me', 'roleplace' ); ?></button> <button class="button button-primary" name="moderation_action" value="approve"><?php esc_html_e( 'Approve', 'roleplace' ); ?></button> <button class="button" name="moderation_action" value="reject"><?php esc_html_e( 'Reject', 'roleplace' ); ?></button></form></td></tr><?php endforeach; ?></tbody></table></div><?php
	}

	public static function handle_create(): void {
		self::authorize_post( 'roleplace_character_request' );
		$type = self::post_text( 'request_type', true );
		if ( 'retire' === $type && '1' !== self::post_text( 'confirm_retirement' ) ) {
			self::confirmation( array( 'state' => 'failed', 'code' => 'confirmation_required' ) );
			return;
		}
		$result = self::create(
			$type, self::post_text( 'requested_name' ), self::post_text( 'participant_note' ),
			self::post_text( 'request_uuid', true ), self::post_text( 'command_uuid', true ),
			self::post_text( 'character_uuid', true ), self::post_version( 'character_version' )
		);
		self::confirmation( $result, __( 'Character request submitted.', 'roleplace' ) );
	}

	public static function handle_cancel(): void {
		$version = self::post_version( 'expected_version' );
		self::authorize_post( 'roleplace_character_request_cancel', $version );
		$result = self::cancel( self::post_text( 'request_uuid', true ), $version, self::post_text( 'command_uuid', true ) );
		self::confirmation( $result, __( 'Character request cancelled.', 'roleplace' ) );
	}

	public static function handle_moderate(): void {
		if ( ! RolePlace_Authorization::can_moderate() || ! check_admin_referer( 'roleplace_character_request_moderate' ) ) wp_die( esc_html__( 'The request was not authorized.', 'roleplace' ), '', array( 'response' => 403 ) );
		$action = self::post_text( 'moderation_action', true );
		$args = array( self::post_text( 'request_uuid', true ), isset( $_POST['expected_version'] ) ? absint( $_POST['expected_version'] ) : 0, self::post_text( 'public_reason' ), self::post_text( 'private_note' ), self::post_text( 'command_uuid', true ) );
		$result = 'approve' === $action ? self::approve( ...$args ) : ( 'reject' === $action ? self::reject( ...$args ) : ( 'assign' === $action ? self::assign( $args[0], $args[1], get_current_user_id(), $args[4] ) : false ) );
		$status = is_array( $result ) ? (string) ( $result['state'] ?? 'failed' ) : 'failed';
		wp_safe_redirect( add_query_arg( 'roleplace_result', $status, admin_url( 'tools.php?page=roleplace-character-requests' ) ) );
		exit;
	}
	public static function create( string $request_type, string $requested_name, string $participant_note, string $request_uuid, string $command_uuid, ?string $character_uuid = null, ?int $character_version = null ): array|false {
		global $wpdb;
		if ( ! RolePlace_Authorization::can_participate() || ! in_array( $request_type, array( 'rename', 'retire' ), true ) || ! self::valid_uuid( $request_uuid ) || ! self::valid_uuid( $command_uuid ) || strlen( $participant_note ) > 1000 ) {
			return false;
		}
		$requested_name = self::normalize_name( $requested_name );
		if ( 'rename' === $request_type && ( '' === $requested_name || self::length( $requested_name ) > 80 ) ) {
			return false;
		}
		$user_id = get_current_user_id();
		$character = self::active_character_for_user( $user_id );
		if ( null !== $character_uuid && ( ! $character || $character_uuid !== $character->uuid ) ) {
			return array( 'state' => 'failed', 'code' => 'stale_character' );
		}
		if ( ! $character || ! RolePlace_Locks::ensure_user_guard( $user_id ) ) {
			return false;
		}
		$place_id = self::place_id();
		$claim = RolePlace_Commands::claim( $command_uuid, $place_id, $user_id, (int) $character->id, 'character_request.create', 'character_request', $request_uuid );
		if ( ! $claim || 'claimed' !== $claim['state'] ) {
			return self::claimed_result( $claim );
		}
		$lease = $claim['lease_uuid'];
		$wpdb->query( 'START TRANSACTION' );
		try {
			if ( ! RolePlace_Locks::lock_place() || ! RolePlace_Locks::lock_user( $user_id ) ) {
				throw new RuntimeException( 'coordination_lock' );
			}
			$locked = RolePlace_Locks::lock_character( (int) $character->id );
			if ( ! $locked || 'active' !== $locked->status || (int) $locked->user_id !== $user_id || (int) $locked->active_user_id !== $user_id
				|| $locked->uuid !== ( $character_uuid ?? $character->uuid ) || (int) $locked->version !== ( $character_version ?? (int) $character->version ) ) {
				throw new DomainException( 'stale_character' );
			}
			$table = RolePlace_Installer::tables()['character_requests'];
			$open_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$table` WHERE character_id = %d AND status = 'open' FOR UPDATE", $character->id ) );
			$recent_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$table` WHERE requesting_user_id = %d AND created_at >= %s", $user_id, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) );
			$command = RolePlace_Commands::lock( $command_uuid );
			if ( ! $command || $lease !== $command->lease_uuid ) {
				throw new RuntimeException( 'command_lock' );
			}
			if ( $open_count >= 2 ) {
				throw new DomainException( 'open_request_limit' );
			}
			if ( $recent_count >= max( 1, (int) apply_filters( 'roleplace_character_request_hourly_limit', 5, $user_id ) ) ) {
				throw new DomainException( 'request_rate_limit' );
			}
			$now = gmdate( 'Y-m-d H:i:s' );
			$previous_suppression = $wpdb->suppress_errors( true );
			$inserted = $wpdb->insert( $table, array( 'request_uuid' => $request_uuid, 'creation_idempotency_uuid' => $command_uuid, 'place_id' => $place_id, 'character_id' => (int) $character->id, 'requesting_user_id' => $user_id, 'request_type' => $request_type, 'requested_name' => 'rename' === $request_type ? $requested_name : null, 'requested_name_key' => 'rename' === $request_type ? self::lower( $requested_name ) : null, 'participant_note' => '' !== $participant_note ? $participant_note : null, 'status' => 'open', 'open_guard' => 1, 'version' => 1, 'created_at' => $now, 'updated_at' => $now ) );
			$insert_error = (string) $wpdb->last_error;
			$wpdb->suppress_errors( $previous_suppression );
			if ( 1 !== $inserted ) {
				if ( str_contains( strtolower( $insert_error ), 'duplicate' ) ) {
					throw new DomainException( 'duplicate_open_request' );
				}
				throw new RuntimeException( 'request_insert' );
			}
			$request_id = (int) $wpdb->insert_id;
			$result = array( 'code' => 'character_request.created', 'subject_type' => 'character_request', 'subject_uuid' => $request_uuid, 'version' => 1 );
			if ( ! RolePlace_Commands::complete( $command_uuid, $lease, $result ) || ! RolePlace_Audit::record( array( 'command_uuid' => $command_uuid, 'place_id' => $place_id, 'actor_user_id' => $user_id, 'actor_type' => 'participant', 'event_type' => 'character_request.created', 'subject_type' => 'character_request', 'subject_id' => $request_id, 'subject_uuid' => $request_uuid, 'subject_user_id' => $user_id, 'after_state' => array( 'status' => 'open', 'version' => 1, 'request_type' => $request_type, 'requested_name' => 'rename' === $request_type ? $requested_name : null ) ) ) ) {
				throw new RuntimeException( 'completion_or_audit' );
			}
			$wpdb->query( 'COMMIT' );
			return array( 'state' => 'completed', 'request_uuid' => $request_uuid, 'version' => 1 );
		} catch ( DomainException $error ) {
			$wpdb->query( 'ROLLBACK' );
			RolePlace_Commands::fail_deterministic( $command_uuid, $lease, $error->getMessage(), array( 'code' => $error->getMessage() ) );
			return array( 'state' => 'failed', 'code' => $error->getMessage() );
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			RolePlace_Commands::release_retryable( $command_uuid, $lease, 'character_request_retryable' );
			return false;
		}
	}

	public static function assign( string $request_uuid, int $expected_version, int $assignee_user_id, string $command_uuid ): array|false {
		return self::moderate( $request_uuid, $expected_version, 'assign', '', '', $command_uuid, $assignee_user_id );
	}

	public static function approve( string $request_uuid, int $expected_version, string $public_reason, string $private_note, string $command_uuid ): array|false {
		return self::moderate( $request_uuid, $expected_version, 'approve', $public_reason, $private_note, $command_uuid, null );
	}

	public static function reject( string $request_uuid, int $expected_version, string $public_reason, string $private_note, string $command_uuid ): array|false {
		return self::moderate( $request_uuid, $expected_version, 'reject', $public_reason, $private_note, $command_uuid, null );
	}

	public static function cancel( string $request_uuid, int $expected_version, string $command_uuid ): array|false {
		global $wpdb;
		if ( ! RolePlace_Authorization::can_participate() || ! self::valid_uuid( $command_uuid ) ) return false;
		$request = self::find( $request_uuid );
		$user_id = get_current_user_id();
		$character = $request ? self::character( (int) $request->character_id ) : null;
		if ( ! $request || ! $character || (int) $request->requesting_user_id !== $user_id || (int) $character->user_id !== $user_id || ! RolePlace_Locks::ensure_user_guard( $user_id ) ) return false;
		$claim = RolePlace_Commands::claim( $command_uuid, (int) $request->place_id, $user_id, (int) $character->id, 'character_request.cancel', 'character_request', $request_uuid );
		if ( ! $claim || 'claimed' !== $claim['state'] ) return self::claimed_result( $claim );
		$lease = $claim['lease_uuid'];
		$wpdb->query( 'START TRANSACTION' );
		try {
			if ( ! RolePlace_Locks::lock_place() || ! RolePlace_Locks::lock_user( $user_id ) || ! RolePlace_Locks::lock_character( (int) $character->id ) ) throw new RuntimeException( 'coordination_lock' );
			$table = RolePlace_Installer::tables()['character_requests'];
			$locked = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE id = %d FOR UPDATE", $request->id ) );
			$command = RolePlace_Commands::lock( $command_uuid );
			if ( ! $locked || ! $command || $lease !== $command->lease_uuid ) throw new RuntimeException( 'domain_lock' );
			if ( 'open' !== $locked->status || (int) $locked->version !== $expected_version ) throw new DomainException( 'stale_request' );
			$now = gmdate( 'Y-m-d H:i:s' );
			$new_version = $expected_version + 1;
			if ( 1 !== $wpdb->query( $wpdb->prepare( "UPDATE `$table` SET status = 'cancelled', open_guard = NULL, version = version + 1, public_reason = %s, resolved_by_user_id = %d, resolved_at = %s, updated_at = %s WHERE id = %d AND status = 'open' AND version = %d", __( 'Cancelled by the participant.', 'roleplace' ), $user_id, $now, $now, $locked->id, $expected_version ) ) ) throw new DomainException( 'stale_request' );
			$result = array( 'code' => 'character_request.cancelled', 'subject_type' => 'character_request', 'subject_uuid' => $request_uuid, 'version' => $new_version );
			if ( ! RolePlace_Commands::complete( $command_uuid, $lease, $result ) ) throw new RuntimeException( 'command_completion' );
			if ( ! RolePlace_Audit::record( array( 'command_uuid' => $command_uuid, 'place_id' => (int) $request->place_id, 'actor_user_id' => $user_id, 'actor_type' => 'participant', 'event_type' => 'character_request.cancelled', 'subject_type' => 'character_request', 'subject_id' => (int) $request->id, 'subject_uuid' => $request_uuid, 'subject_user_id' => $user_id, 'public_reason' => __( 'Cancelled by the participant.', 'roleplace' ), 'before_state' => array( 'status' => 'open', 'version' => $expected_version ), 'after_state' => array( 'status' => 'cancelled', 'version' => $new_version ) ) ) ) throw new RuntimeException( 'audit_insert' );
			$wpdb->query( 'COMMIT' );
			return array( 'state' => 'completed', 'code' => 'character_request.cancelled', 'version' => $new_version );
		} catch ( DomainException $error ) {
			$wpdb->query( 'ROLLBACK' );
			RolePlace_Commands::fail_deterministic( $command_uuid, $lease, $error->getMessage(), array( 'code' => $error->getMessage() ) );
			return array( 'state' => 'failed', 'code' => $error->getMessage() );
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			RolePlace_Commands::release_retryable( $command_uuid, $lease, 'character_request_retryable' );
			return false;
		}
	}

	private static function moderate( string $request_uuid, int $expected_version, string $action, string $public_reason, string $private_note, string $command_uuid, ?int $assignee_user_id ): array|false {
		global $wpdb;
		if ( ! RolePlace_Authorization::can_moderate() || ! self::valid_uuid( $command_uuid ) || ! in_array( $action, array( 'assign', 'approve', 'reject' ), true ) || ( 'assign' !== $action && ( '' === trim( $public_reason ) || strlen( $public_reason ) > 500 || strlen( $private_note ) > 2000 ) ) ) {
			return false;
		}
		$request = self::find( $request_uuid );
		if ( ! $request ) {
			return false;
		}
		$character = self::character( (int) $request->character_id );
		if ( ! $character || ! RolePlace_Locks::ensure_user_guard( (int) $character->user_id ) ) {
			return false;
		}
		$command_type = 'character_request.' . $action;
		$claim = RolePlace_Commands::claim( $command_uuid, (int) $request->place_id, get_current_user_id(), null, $command_type, 'character_request', $request_uuid );
		if ( ! $claim || 'claimed' !== $claim['state'] ) {
			return self::claimed_result( $claim );
		}
		$lease = $claim['lease_uuid'];
		$wpdb->query( 'START TRANSACTION' );
		try {
			if ( ! RolePlace_Locks::lock_place() || ! RolePlace_Locks::lock_user( (int) $character->user_id ) ) {
				throw new RuntimeException( 'coordination_lock' );
			}
			$locked_character = RolePlace_Locks::lock_character( (int) $character->id );
			$table = RolePlace_Installer::tables()['character_requests'];
			$locked_request = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE id = %d FOR UPDATE", $request->id ) );
			$command = RolePlace_Commands::lock( $command_uuid );
			if ( ! $locked_character || ! $locked_request || ! $command || $lease !== $command->lease_uuid ) {
				throw new RuntimeException( 'domain_lock' );
			}
			if ( 'open' !== $locked_request->status || (int) $locked_request->version !== $expected_version ) {
				throw new DomainException( 'stale_request' );
			}
			$now = gmdate( 'Y-m-d H:i:s' );
			$character_event = null;
			if ( 'assign' === $action ) {
				$new_version = $expected_version + 1;
				$updated = $wpdb->query( $wpdb->prepare( "UPDATE `$table` SET assigned_user_id = %d, version = version + 1, updated_at = %s WHERE id = %d AND status = 'open' AND version = %d", $assignee_user_id, $now, $locked_request->id, $expected_version ) );
				if ( 1 !== $updated ) throw new DomainException( 'stale_request' );
				$event = 'character_request.assigned';
			} else {
				if ( 'approve' === $action ) {
					$character_event = self::apply_approved_change( $locked_request, $locked_character, $now, $public_reason, $private_note );
				}
				$status = 'approve' === $action ? 'approved' : 'rejected';
				$new_version = $expected_version + 1;
				$updated = $wpdb->query( $wpdb->prepare( "UPDATE `$table` SET status = %s, open_guard = NULL, version = version + 1, public_reason = %s, private_note = %s, resolved_by_user_id = %d, resolved_at = %s, updated_at = %s WHERE id = %d AND status = 'open' AND version = %d", $status, $public_reason, '' !== $private_note ? $private_note : null, get_current_user_id(), $now, $now, $locked_request->id, $expected_version ) );
				if ( 1 !== $updated ) throw new DomainException( 'stale_request' );
				$event = 'character_request.' . $status;
			}
			$result = array( 'code' => $event, 'subject_type' => 'character_request', 'subject_uuid' => $request_uuid, 'version' => $new_version );
			if ( ! RolePlace_Commands::complete( $command_uuid, $lease, $result ) ) throw new RuntimeException( 'command_completion' );
			if ( $character_event && ! RolePlace_Audit::record( array_merge( $character_event, array( 'command_uuid' => $command_uuid ) ) ) ) throw new RuntimeException( 'character_audit' );
			if ( ! RolePlace_Audit::record( array( 'command_uuid' => $command_uuid, 'place_id' => (int) $request->place_id, 'actor_user_id' => get_current_user_id(), 'actor_type' => 'moderator', 'event_type' => $event, 'subject_type' => 'character_request', 'subject_id' => (int) $request->id, 'subject_uuid' => $request_uuid, 'subject_user_id' => (int) $character->user_id, 'public_reason' => $public_reason, 'private_note' => $private_note, 'before_state' => array( 'status' => 'open', 'version' => $expected_version ), 'after_state' => array( 'status' => 'assign' === $action ? 'open' : ( 'approve' === $action ? 'approved' : 'rejected' ), 'version' => $new_version, 'assigned_user_id' => $assignee_user_id ) ) ) ) throw new RuntimeException( 'audit_insert' );
			$wpdb->query( 'COMMIT' );
			return array( 'state' => 'completed', 'code' => $event, 'version' => $new_version );
		} catch ( DomainException $error ) {
			$wpdb->query( 'ROLLBACK' );
			RolePlace_Commands::fail_deterministic( $command_uuid, $lease, $error->getMessage(), array( 'code' => $error->getMessage() ) );
			return array( 'state' => 'failed', 'code' => $error->getMessage() );
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			RolePlace_Commands::release_retryable( $command_uuid, $lease, 'character_request_retryable' );
			return false;
		}
	}

	private static function apply_approved_change( object $request, object $character, string $now, string $public_reason, string $private_note ): array {
		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$new_version = (int) $character->version + 1;
		if ( 'rename' === $request->request_type ) {
			$duplicate = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$tables['characters']}` WHERE name_key = %s AND id <> %d LIMIT 1", $request->requested_name_key, $character->id ) );
			if ( null !== $duplicate ) throw new DomainException( 'name_unavailable' );
			$changed = $wpdb->query( $wpdb->prepare( "UPDATE `{$tables['characters']}` SET name = %s, name_key = %s, version = version + 1, updated_at = %s WHERE id = %d AND status = 'active' AND version = %d", $request->requested_name, $request->requested_name_key, $now, $character->id, $character->version ) );
			if ( 1 !== $changed ) throw new DomainException( 'stale_character' );
			if ( 1 !== $wpdb->query( $wpdb->prepare( "UPDATE `{$tables['name_history']}` SET current_guard = NULL, valid_until = %s WHERE character_id = %d AND current_guard = 1", $now, $character->id ) ) ) throw new RuntimeException( 'history_close' );
			if ( 1 !== $wpdb->insert( $tables['name_history'], array( 'character_id' => (int) $character->id, 'history_version' => $new_version, 'current_guard' => 1, 'name' => $request->requested_name, 'name_key' => $request->requested_name_key, 'valid_from' => $now, 'changed_by_user_id' => get_current_user_id(), 'change_source' => 'request_approval', 'created_at' => $now ) ) ) throw new RuntimeException( 'history_insert' );
			$event = 'character.renamed';
			$after = array( 'name' => $request->requested_name, 'status' => 'active', 'version' => $new_version );
		} else {
			$changed = $wpdb->query( $wpdb->prepare( "UPDATE `{$tables['characters']}` SET status = 'retired', active_user_id = NULL, version = version + 1, retired_at = %s, updated_at = %s WHERE id = %d AND status = 'active' AND version = %d", $now, $now, $character->id, $character->version ) );
			if ( 1 !== $changed ) throw new DomainException( 'stale_character' );
			$event = 'character.retired';
			$after = array( 'name' => $character->name, 'status' => 'retired', 'version' => $new_version );
		}
		return array( 'place_id' => (int) $request->place_id, 'actor_user_id' => get_current_user_id(), 'actor_type' => 'moderator', 'event_type' => $event, 'subject_type' => 'character', 'subject_id' => (int) $character->id, 'subject_uuid' => $character->uuid, 'subject_user_id' => (int) $character->user_id, 'public_reason' => $public_reason, 'private_note' => $private_note, 'before_state' => array( 'name' => $character->name, 'status' => 'active', 'version' => (int) $character->version ), 'after_state' => $after );
	}

	private static function active_character_for_user( int $user_id ): object|false|null { global $wpdb; return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM `' . RolePlace_Installer::tables()['characters'] . '` WHERE active_user_id = %d AND status = \'active\'', $user_id ) ); }
	private static function character( int $id ): object|false|null { global $wpdb; return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM `' . RolePlace_Installer::tables()['characters'] . '` WHERE id = %d', $id ) ); }
	private static function find( string $uuid ): object|false|null { global $wpdb; return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM `' . RolePlace_Installer::tables()['character_requests'] . '` WHERE request_uuid = %s', $uuid ) ); }
	private static function place_id(): int { global $wpdb; return (int) $wpdb->get_var( 'SELECT id FROM `' . RolePlace_Installer::tables()['places'] . '` ORDER BY id ASC LIMIT 1' ); }
	private static function claimed_result( array|false $claim ): array|false { return $claim ? array( 'state' => $claim['state'], 'command' => $claim['command'] ?? null ) : false; }
	private static function normalize_name( string $name ): string { return trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $name ) ) ?? '' ); }
	private static function lower( string $value ): string { return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value ); }
	private static function length( string $value ): int { return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value ); }
	private static function valid_uuid( string $value ): bool { return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value ); }
	private static function post_version( string $key ): int {
		$value = $_POST[ $key ] ?? '';
		return is_string( $value ) && preg_match( '/^[1-9][0-9]*$/D', $value ) ? (int) $value : 0;
	}

	private static function authorize_post( string $action, int $version = 0 ): void {
		$uuid = self::post_text( 'request_uuid', true );
		$moderating = 'roleplace_character_request_moderate' === $action;
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! self::valid_uuid( $uuid )
			|| ! wp_verify_nonce( self::post_text( '_wpnonce' ), "$action:$uuid:$version" )
			|| ! ( $moderating ? RolePlace_Authorization::can_moderate() : RolePlace_Authorization::can_participate() ) ) {
			wp_die( esc_html__( 'This request was not authorized. Reload the page and try again.', 'roleplace' ), '', array( 'response' => 403 ) );
		}
	}

	private static function post_text( string $key, bool $key_value = false ): string {
		$value = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '';
		return $key_value ? sanitize_key( $value ) : sanitize_textarea_field( $value );
	}

	private static function confirmation( array|false $result, string $success = '' ): void {
		nocache_headers();
		header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0', true );
		$code = $result['code'] ?? $result['command']->result_code ?? $result['state'] ?? '';
		$message = 'completed' === ( $result['state'] ?? '' ) ? $success : match ( $code ) {
			'confirmation_required' => __( 'Please confirm that you understand what retirement means.', 'roleplace' ),
			'duplicate_open_request', 'open_request_limit' => __( 'You already have a pending request of this kind.', 'roleplace' ),
			'request_rate_limit' => __( 'You have reached the hourly request limit. Please try again later.', 'roleplace' ),
			'stale_character', 'stale_request' => __( 'Your character or request has changed. Check its current status before trying again.', 'roleplace' ),
			'pending' => __( 'This request is still processing. Check its status before trying again.', 'roleplace' ),
			default => __( 'The request could not be confirmed. Check its status and try again if needed.', 'roleplace' ),
		};
		$page_id = RolePlace_Settings::page_id();
		$link = $page_id && 'publish' === get_post_status( $page_id ) ? get_permalink( $page_id ) : false;
		$html = '<p>' . esc_html( $message ) . '</p><p>' . esc_html__( 'Your place in the conversation has not changed.', 'roleplace' ) . '</p>';
		if ( $link ) {
			$html .= '<p><a href="' . esc_url( $link ) . '">' . esc_html__( 'Return to the Place', 'roleplace' ) . '</a></p>';
		}
		wp_die( $html, esc_html__( 'Character request', 'roleplace' ), array( 'response' => 200 ) );
	}
}
