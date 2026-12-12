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
		RolePlace_Request_Views::queue();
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
		$version = self::post_version( 'expected_version' );
		self::authorize_post( 'roleplace_character_request_moderate', $version );
		$action = self::post_text( 'moderation_action', true );
		$uuid = self::post_text( 'request_uuid', true );
		$command = self::post_text( 'command_uuid', true );
		$reason = self::post_text( 'public_reason' );
		$note = self::post_text( 'private_note' );
		$result = match ( $action ) {
			'approve' => self::approve( $uuid, $version, $reason, $note, $command ),
			'reject'  => self::reject( $uuid, $version, $reason, $note, $command ),
			'assign'  => self::assign( $uuid, $version, get_current_user_id(), $command ),
			default   => false,
		};
		$code = $result['code'] ?? $result['command']->result_code ?? $result['state'] ?? 'failed';
		$notice = match ( $code ) {
			'character_request.approved' => 'approved',
			'character_request.rejected' => 'rejected',
			'character_request.assigned' => 'assigned',
			'stale_character', 'stale_request' => 'stale',
			'name_unavailable', 'pending' => $code,
			default => 'failed',
		};
		$url = add_query_arg( 'roleplace_result', $notice, admin_url( 'admin.php?page=roleplace-character-requests' ) );
		$page = self::post_version( 'paged' );
		wp_safe_redirect( $page > 1 ? add_query_arg( 'paged', $page, $url ) : $url );
		exit;
	}

	public static function create(
		string $request_type, string $requested_name, string $participant_note, string $request_uuid,
		string $command_uuid, ?string $character_uuid = null, ?int $character_version = null
	): array|false {
		global $wpdb;
		if ( ! RolePlace_Authorization::can_participate() || ! in_array( $request_type, array( 'rename', 'retire' ), true )
			|| ! self::valid_uuid( $request_uuid ) || ! self::valid_uuid( $command_uuid ) || self::length( $participant_note ) > 1000 ) {
			return false;
		}
		$requested_name = self::normalize_name( $requested_name );
		if ( 'rename' === $request_type && ( '' === $requested_name || self::length( $requested_name ) > 80 ) ) {
			return false;
		}
		$user_id = get_current_user_id();
		$character = self::active_character_for_user( $user_id );
		if ( '' !== $wpdb->last_error ) {
			return false;
		}
		if ( null !== $character_uuid && ( ! $character || $character_uuid !== $character->uuid ) ) {
			return array( 'state' => 'failed', 'code' => 'stale_character' );
		}
		$place_id = self::place_id();
		if ( ! $character || ! $place_id || (int) $character->user_id !== $user_id || ! RolePlace_Locks::ensure_user_guard( $user_id ) ) {
			return false;
		}
		$claim = RolePlace_Commands::claim( $command_uuid, $place_id, $user_id, (int) $character->id, 'character_request.create', 'character_request', $request_uuid );
		if ( ! $claim || 'claimed' !== $claim['state'] ) {
			return self::claimed_result( $claim );
		}
		$create = static function ( object $locked, string $lease, array $open ) use (
			$request_type, $requested_name, $participant_note, $user_id, $place_id, $command_uuid, $request_uuid
		): array {
			global $wpdb;
			if ( in_array( $request_type, array_column( $open, 'request_type' ), true ) ) {
				throw new DomainException( 'duplicate_open_request' );
			}
			if ( count( $open ) >= 2 ) {
				throw new DomainException( 'open_request_limit' );
			}
			$table = RolePlace_Installer::tables()['character_requests'];
			$recent = $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM `$table` WHERE requesting_user_id = %d AND created_at >= %s",
				$user_id, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS )
			) );
			if ( ! is_numeric( $recent ) || '' !== $wpdb->last_error ) {
				throw new RuntimeException( 'request_count' );
			}
			if ( (int) $recent >= max( 1, (int) apply_filters( 'roleplace_character_request_hourly_limit', 5, $user_id ) ) ) {
				throw new DomainException( 'request_rate_limit' );
			}

			$now = gmdate( 'Y-m-d H:i:s' );
			$name = 'rename' === $request_type ? $requested_name : null;
			$inserted = $wpdb->insert( $table, array(
				'request_uuid' => $request_uuid, 'creation_idempotency_uuid' => $command_uuid, 'place_id' => $place_id,
				'character_id' => (int) $locked->id, 'requesting_user_id' => $user_id, 'request_type' => $request_type,
				'requested_name' => $name, 'requested_name_key' => null === $name ? null : self::lower( $name ),
				'participant_note' => '' !== $participant_note ? $participant_note : null, 'status' => 'open',
				'open_guard' => 1, 'version' => 1, 'created_at' => $now, 'updated_at' => $now,
			) );
			if ( 1 !== $inserted ) {
				if ( str_contains( strtolower( $wpdb->last_error ), 'duplicate' ) ) {
					throw new DomainException( 'duplicate_open_request' );
				}
				throw new RuntimeException( 'request_insert' );
			}
			$request_id = (int) $wpdb->insert_id;
			$result = array( 'code' => 'character_request.created', 'subject_type' => 'character_request', 'subject_uuid' => $request_uuid, 'version' => 1 );
			if ( ! RolePlace_Commands::complete( $command_uuid, $lease, $result ) || ! RolePlace_Audit::record( array(
				'command_uuid' => $command_uuid, 'place_id' => $place_id, 'actor_user_id' => $user_id, 'actor_type' => 'participant',
				'event_type' => 'character_request.created', 'subject_type' => 'character_request', 'subject_id' => $request_id,
				'subject_uuid' => $request_uuid, 'subject_user_id' => $user_id,
				'after_state' => array( 'status' => 'open', 'version' => 1, 'request_type' => $request_type, 'requested_name' => $name ),
			) ) ) {
				throw new RuntimeException( 'completion_or_audit' );
			}
			return array( 'state' => 'completed', 'request_uuid' => $request_uuid, 'version' => 1 );
		};
		return RolePlace_Character_Transaction::run( $character, $place_id, $command_uuid, $claim['lease_uuid'], $create, $character_version ?? (int) $character->version );
	}

	public static function assign( string $request_uuid, int $expected_version, int $assignee_user_id, string $command_uuid ): array|false {
		if ( $assignee_user_id !== get_current_user_id() ) {
			return false;
		}
		return self::change( $request_uuid, $expected_version, 'assign', '', '', $command_uuid );
	}

	public static function approve( string $request_uuid, int $expected_version, string $public_reason, string $private_note, string $command_uuid ): array|false {
		return self::change( $request_uuid, $expected_version, 'approve', $public_reason, $private_note, $command_uuid );
	}

	public static function reject( string $request_uuid, int $expected_version, string $public_reason, string $private_note, string $command_uuid ): array|false {
		return self::change( $request_uuid, $expected_version, 'reject', $public_reason, $private_note, $command_uuid );
	}

	public static function cancel( string $request_uuid, int $expected_version, string $command_uuid ): array|false {
		return self::change( $request_uuid, $expected_version, 'cancel', __( 'Cancelled by the participant.', 'roleplace' ), '', $command_uuid );
	}

	private static function change(
		string $request_uuid, int $expected_version, string $action, string $reason, string $note, string $command_uuid
	): array|false {
		$player = 'cancel' === $action;
		if ( ! ( $player ? RolePlace_Authorization::can_participate() : RolePlace_Authorization::can_moderate() )
			|| ! self::valid_uuid( $request_uuid ) || ! self::valid_uuid( $command_uuid ) || $expected_version < 1
			|| ( 'assign' !== $action && ( '' === trim( $reason ) || self::length( $reason ) > 500 || self::length( $note ) > 2000 ) ) ) {
			return false;
		}
		$request = self::find( $request_uuid );
		$character = $request ? self::character( (int) $request->character_id ) : null;
		$user_id = get_current_user_id();
		$owner = (int) ( $request->requesting_user_id ?? 0 );
		if ( ! $character || ! $owner || (int) $character->user_id !== $owner || ( $player && $owner !== $user_id )
			|| ! RolePlace_Locks::ensure_user_guard( $owner ) ) {
			return false;
		}
		$place_id = (int) $request->place_id;
		$claim = RolePlace_Commands::claim(
			$command_uuid, $place_id, $user_id, $player ? (int) $character->id : null,
			'character_request.' . $action, 'character_request', $request_uuid
		);
		if ( ! $claim || 'claimed' !== $claim['state'] ) {
			return self::claimed_result( $claim );
		}
		$change = static function ( object $locked, string $lease, array $open ) use (
			$request_uuid, $expected_version, $action, $reason, $note, $command_uuid, $player
		): array {
			$row = $open[ $request_uuid ] ?? null;
			if ( ! $row || (int) $row->version !== $expected_version ) {
				throw new DomainException( 'stale_request' );
			}
			$now = gmdate( 'Y-m-d H:i:s' );
			if ( 'approve' === $action ) {
				if ( 'active' !== $locked->status || (int) $locked->active_user_id !== (int) $locked->user_id ) {
					throw new DomainException( 'stale_character' );
				}
				$rename = 'rename' === $row->request_type;
				if ( ( $rename && ( null === $row->requested_name || null === $row->requested_name_key ) )
					|| ( ! $rename && 'retire' !== $row->request_type ) ) {
					throw new RuntimeException( 'invalid_request' );
				}
				unset( $open[ $request_uuid ] );
				RolePlace_Characters::apply_locked_change(
					$locked, $open, $rename ? $row->requested_name : null, $rename ? $row->requested_name_key : null,
					$reason, $note, $command_uuid, 'request_approval', (int) $row->place_id, $now
				);
			}
			$status = match ( $action ) {
				'assign' => 'assigned', 'approve' => 'approved', 'reject' => 'rejected', 'cancel' => 'cancelled',
			};
			self::update_request( $row, $status, $reason, $note, $player ? 'participant' : 'moderator', $command_uuid, $now );
			$result = array( 'code' => 'character_request.' . $status, 'subject_type' => 'character_request', 'subject_uuid' => $request_uuid, 'version' => $expected_version + 1 );
			if ( ! RolePlace_Commands::complete( $command_uuid, $lease, $result ) ) {
				throw new RuntimeException( 'command_completion' );
			}
			return array( 'state' => 'completed', 'code' => $result['code'], 'version' => $result['version'] );
		};
		return RolePlace_Character_Transaction::run( $character, $place_id, $command_uuid, $claim['lease_uuid'], $change );
	}

	/** @internal Called only inside a retirement transaction with the open request rows locked. */
	public static function cancel_on_retirement( array $open, string $command_uuid, string $now ): void {
		if ( ! RolePlace_Authorization::can_moderate() ) {
			throw new RuntimeException( 'retirement_not_allowed' );
		}
		$reason = __( 'Cancelled because this character has retired.', 'roleplace' );
		foreach ( $open as $row ) {
			self::update_request( $row, 'cancelled', $reason, '', 'moderator', $command_uuid, $now );
		}
	}

	private static function update_request(
		object $row, string $outcome, string $reason, string $note, string $actor, string $command_uuid, string $now
	): void {
		global $wpdb;
		$table = RolePlace_Installer::tables()['character_requests'];
		$user_id = get_current_user_id();
		$version = (int) $row->version;
		$assign = 'assigned' === $outcome;
		$where = $wpdb->prepare( "WHERE id = %d AND status = 'open' AND version = %d", $row->id, $version );
		if ( $assign ) {
			$sql = $wpdb->prepare(
				"UPDATE `$table` SET assigned_user_id = %d, version = version + 1, updated_at = %s $where",
				$user_id, $now
			);
		} else {
			$sql = $wpdb->prepare(
				"UPDATE `$table` SET status = %s, open_guard = NULL, version = version + 1, public_reason = %s,
				private_note = NULLIF(%s, ''), resolved_by_user_id = %d, resolved_at = %s, updated_at = %s $where",
				$outcome, $reason, $note, $user_id, $now, $now
			);
		}
		RolePlace_Character_Transaction::update_one( $sql );
		if ( ! RolePlace_Audit::record( array(
			'command_uuid' => $command_uuid, 'place_id' => (int) $row->place_id, 'actor_user_id' => $user_id, 'actor_type' => $actor,
			'event_type' => 'character_request.' . $outcome, 'subject_type' => 'character_request', 'subject_id' => (int) $row->id,
			'subject_uuid' => $row->request_uuid, 'subject_user_id' => (int) $row->requesting_user_id, 'public_reason' => $reason, 'private_note' => $note,
			'before_state' => array( 'status' => 'open', 'version' => $version ),
			'after_state' => array( 'status' => $assign ? 'open' : $outcome, 'version' => $version + 1, 'assigned_user_id' => $assign ? $user_id : $row->assigned_user_id ),
		) ) ) {
			throw new RuntimeException( 'request_audit' );
		}
	}

	private static function active_character_for_user( int $user_id ): object|false|null { global $wpdb; return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM `' . RolePlace_Installer::tables()['characters'] . '` WHERE active_user_id = %d AND status = \'active\'', $user_id ) ); }
	private static function character( int $id ): object|false|null { global $wpdb; return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM `' . RolePlace_Installer::tables()['characters'] . '` WHERE id = %d', $id ) ); }
	private static function find( string $uuid ): object|false|null { global $wpdb; return $wpdb->get_row( $wpdb->prepare( 'SELECT place_id, character_id, requesting_user_id FROM `' . RolePlace_Installer::tables()['character_requests'] . '` WHERE request_uuid = %s', $uuid ) ); }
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
