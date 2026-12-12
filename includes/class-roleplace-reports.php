<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Reports {
	private const TOKEN_TTL = 86400;
	private const CATEGORIES = array( 'harassment', 'inappropriate_content', 'spam', 'other' );

	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'rest_routes' ) );
		add_action( 'admin_post_roleplace_create_report', array( self::class, 'handle_fallback' ) );
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_roleplace_moderate_report', array( self::class, 'handle_moderation' ) );
	}

	public static function menu(): void {
		add_submenu_page( 'roleplace', __( 'RolePlace Reports', 'roleplace' ), __( 'Reports', 'roleplace' ), 'roleplace_moderate', 'roleplace-reports', array( self::class, 'render_admin' ) );
	}

	public static function assign( string $report_uuid, int $expected_version, int $assignee_user_id, string $command_uuid ): array|false {
		return self::moderate( $report_uuid, $expected_version, 'assign', 'none', '', '', $command_uuid, $assignee_user_id );
	}

	public static function resolve( string $report_uuid, int $expected_version, string $resolution_action, string $public_reason, string $private_note, string $command_uuid, ?int $visibility_version = null ): array|false {
		return self::moderate( $report_uuid, $expected_version, 'resolve', $resolution_action, $public_reason, $private_note, $command_uuid, null, $visibility_version );
	}

	public static function dismiss( string $report_uuid, int $expected_version, string $public_reason, string $private_note, string $command_uuid ): array|false {
		return self::moderate( $report_uuid, $expected_version, 'dismiss', 'none', $public_reason, $private_note, $command_uuid, null );
	}

	private static function moderate( string $report_uuid, int $expected_version, string $action, string $resolution_action, string $public_reason, string $private_note, string $command_uuid, ?int $assignee_user_id, ?int $visibility_version = null ): array|false {
		global $wpdb;
		if ( ! RolePlace_Authorization::can_moderate() || ! self::valid_uuid( $command_uuid ) || ! in_array( $action, array( 'assign', 'resolve', 'dismiss' ), true ) || ! in_array( $resolution_action, array( 'none', 'hide_message' ), true ) || ( 'assign' !== $action && ( '' === trim( $public_reason ) || strlen( $public_reason ) > 500 || strlen( $private_note ) > 2000 ) ) ) return false;
		$t = RolePlace_Installer::tables();
		$report = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$t['reports']}` WHERE report_uuid = %s", $report_uuid ) );
		if ( ! $report ) return false;
		$user_id = (int) $report->reporting_user_id;
		if ( $user_id && ! RolePlace_Locks::ensure_user_guard( $user_id ) ) return false;
		$command_type = 'report.' . $action;
		$claim = RolePlace_Commands::claim( $command_uuid, (int) $report->place_id, get_current_user_id(), null, $command_type, 'report', $report_uuid );
		if ( ! $claim || 'claimed' !== $claim['state'] ) return $claim ? array( 'state' => $claim['state'], 'command' => $claim['command'] ?? null ) : false;
		$lease = $claim['lease_uuid'];
		$connection = $wpdb->dbh;
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			RolePlace_Commands::release_retryable( $command_uuid, $lease, 'transaction_start' );
			return false;
		}
		try {
			if ( ! RolePlace_Locks::lock_place() || ( $user_id && ! RolePlace_Locks::lock_user( $user_id ) ) ) throw new RuntimeException( 'report_coordination_lock' );
			$character = RolePlace_Locks::lock_character( (int) $report->reporting_character_id );
			$message = RolePlace_Locks::lock_message( $report->message_uuid, (int) $report->place_id );
			$locked = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$t['reports']}` WHERE id = %d FOR UPDATE", $report->id ) );
			$command = RolePlace_Commands::lock( $command_uuid );
			if ( ! $character || ! $message || ! $locked || ! $command || $lease !== $command->lease_uuid || $wpdb->dbh !== $connection ) throw new RuntimeException( 'report_domain_lock' );
			if ( 'open' !== $locked->status || (int) $locked->version !== $expected_version ) throw new DomainException( 'stale_report' );
			$now = gmdate( 'Y-m-d H:i:s' );
			$new_version = $expected_version + 1;
			$message_event = null;
			if ( 'assign' === $action ) {
				$updated = $wpdb->query( $wpdb->prepare( "UPDATE `{$t['reports']}` SET assigned_user_id = %d, version = version + 1, updated_at = %s WHERE id = %d AND status = 'open' AND version = %d", $assignee_user_id, $now, $locked->id, $expected_version ) );
				$event_type = 'report.assigned';
				$status = 'open';
			} else {
				$status = 'resolve' === $action ? 'resolved' : 'dismissed';
				if ( 'resolve' === $action && 'hide_message' === $resolution_action && null !== $visibility_version && (int) $message->visibility_version !== $visibility_version ) {
					throw new DomainException( 'stale_message' );
				}
				if ( 'resolve' === $action && 'hide_message' === $resolution_action && 'visible' === $message->visibility ) {
					$message_version = (int) $message->visibility_version + 1;
					$hidden = $wpdb->query( $wpdb->prepare( "UPDATE `{$t['messages']}` SET visibility = 'hidden', visibility_version = visibility_version + 1, hidden_at = %s, hidden_by_user_id = %d, visibility_public_reason = %s, visibility_private_note = %s, updated_at = %s WHERE id = %d AND visibility = 'visible' AND visibility_version = %d", $now, get_current_user_id(), $public_reason, '' !== $private_note ? $private_note : null, $now, $message->id, $message->visibility_version ) );
					if ( false === $hidden ) throw new RuntimeException( 'message_update' );
					if ( 1 !== $hidden ) throw new DomainException( 'stale_message' );
					$message_event = array( 'event_type' => 'message.hidden', 'subject_type' => 'message', 'subject_id' => (int) $message->id, 'subject_uuid' => $message->message_uuid, 'before_state' => array( 'visibility' => 'visible', 'version' => (int) $message->visibility_version ), 'after_state' => array( 'visibility' => 'hidden', 'version' => $message_version ) );
				}
				$updated = $wpdb->query( $wpdb->prepare( "UPDATE `{$t['reports']}` SET status = %s, open_guard = NULL, version = version + 1, resolution_action = %s, public_reason = %s, private_note = %s, resolved_by_user_id = %d, resolved_at = %s, updated_at = %s WHERE id = %d AND status = 'open' AND version = %d", $status, $resolution_action, $public_reason, '' !== $private_note ? $private_note : null, get_current_user_id(), $now, $now, $locked->id, $expected_version ) );
				$event_type = 'report.' . $status;
			}
			if ( false === $updated ) throw new RuntimeException( 'report_update' );
			if ( 1 !== $updated ) throw new DomainException( 'stale_report' );
			if ( ! RolePlace_Commands::complete( $command_uuid, $lease, array( 'code' => $event_type, 'subject_type' => 'report', 'subject_uuid' => $report_uuid, 'version' => $new_version ) ) ) throw new RuntimeException( 'report_command_completion' );
			if ( $message_event && ! RolePlace_Audit::record( array_merge( $message_event, array( 'command_uuid' => $command_uuid, 'place_id' => (int) $report->place_id, 'actor_user_id' => get_current_user_id(), 'actor_type' => 'moderator', 'public_reason' => $public_reason, 'private_note' => $private_note ) ) ) ) throw new RuntimeException( 'message_audit' );
			if ( ! RolePlace_Audit::record( array( 'command_uuid' => $command_uuid, 'place_id' => (int) $report->place_id, 'actor_user_id' => get_current_user_id(), 'actor_type' => 'moderator', 'event_type' => $event_type, 'subject_type' => 'report', 'subject_id' => (int) $report->id, 'subject_uuid' => $report_uuid, 'subject_user_id' => $user_id ?: null, 'public_reason' => $public_reason, 'private_note' => $private_note, 'before_state' => array( 'status' => 'open', 'version' => $expected_version, 'assigned_user_id' => $locked->assigned_user_id ), 'after_state' => array( 'status' => $status, 'version' => $new_version, 'assigned_user_id' => $assignee_user_id, 'resolution_action' => $resolution_action ) ) ) ) throw new RuntimeException( 'report_audit' );
			if ( $connection !== $wpdb->dbh || false === $wpdb->query( 'COMMIT' ) || $connection !== $wpdb->dbh ) {
				throw new RuntimeException( 'report_commit' );
			}
			return array( 'state' => 'completed', 'code' => $event_type, 'version' => $new_version );
		} catch ( DomainException $error ) {
			if ( false === $wpdb->query( 'ROLLBACK' ) || ! RolePlace_Commands::fail_deterministic( $command_uuid, $lease, $error->getMessage(), array( 'code' => $error->getMessage() ) ) ) {
				return false;
			}
			return array( 'state' => 'failed', 'code' => $error->getMessage() );
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			RolePlace_Commands::release_retryable( $command_uuid, $lease, 'report_retryable' );
			return false;
		}
	}

	public static function delivery_token( string $message_uuid, string $place_uuid, string $character_uuid, int $user_id, ?int $issued_at = null ): string {
		$issued = $issued_at ?: time();
		$payload = array( 'v' => 1, 'action' => 'roleplace_report_message', 'message' => $message_uuid, 'place' => $place_uuid, 'character' => $character_uuid, 'user' => $user_id, 'iat' => $issued, 'exp' => $issued + self::TOKEN_TTL, 'nonce' => wp_generate_uuid4() );
		$encoded = self::encode( wp_json_encode( $payload ) );
		return $encoded . '.' . self::encode( hash_hmac( 'sha256', $encoded, self::key(), true ) );
	}

	public static function create( string $token, string $category, string $note, string $idempotency_uuid ): array|false {
		global $wpdb;
		if ( ! RolePlace_Authorization::can_participate() || ! self::valid_uuid( $idempotency_uuid ) || ! in_array( $category, self::CATEGORIES, true ) || strlen( $note ) > 1000 ) {
			return false;
		}
		$claims = self::verify_token( $token );
		if ( ! $claims || (int) $claims['user'] !== get_current_user_id() ) {
			return false;
		}
		$tables = RolePlace_Installer::tables();
		$place  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$tables['places']}` WHERE uuid = %s", $claims['place'] ) );
		$message = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$tables['messages']}` WHERE message_uuid = %s AND place_id = %d", $claims['message'], $place ? $place->id : 0 ) );
		$character = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$tables['characters']}` WHERE uuid = %s AND active_user_id = %d AND status = 'active'", $claims['character'], get_current_user_id() ) );
		if ( ! $place || ! $message || ! $character ) {
			return false;
		}
		// A retry of an accepted submission is still a duplicate at the rate limit.
		$existing = $wpdb->get_row( $wpdb->prepare(
			"SELECT report_uuid, message_id, reporting_character_id FROM `{$tables['reports']}`
			WHERE reporting_user_id = %d AND creation_idempotency_uuid = %s",
			get_current_user_id(), $idempotency_uuid
		) );
		if ( '' !== $wpdb->last_error ) return false;
		if ( $existing ) {
			return (int) $existing->message_id === (int) $message->id && (int) $existing->reporting_character_id === (int) $character->id
				? array( 'state' => 'existing', 'report_uuid' => $existing->report_uuid ) : false;
		}
		$open_sql = $wpdb->prepare(
			"SELECT report_uuid FROM `{$tables['reports']}` WHERE reporting_character_id = %d AND message_id = %d AND status = 'open'",
			$character->id, $message->id
		);
		$existing = $wpdb->get_row( $open_sql );
		if ( '' !== $wpdb->last_error ) return false;
		if ( $existing ) return array( 'state' => 'existing', 'report_uuid' => $existing->report_uuid );
		$recent = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$tables['reports']}` WHERE reporting_user_id = %d AND created_at >= %s", get_current_user_id(), gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) );
		if ( ! is_numeric( $recent ) || (int) $recent >= 5 ) return false;
		$open = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$tables['reports']}` WHERE reporting_user_id = %d AND status = 'open'", get_current_user_id() ) );
		if ( ! is_numeric( $open ) || (int) $open >= 10 ) return false;
		$report_uuid = wp_generate_uuid4();
		$now = gmdate( 'Y-m-d H:i:s' );
		$inserted = $wpdb->insert( $tables['reports'], array( 'report_uuid' => $report_uuid, 'creation_idempotency_uuid' => $idempotency_uuid, 'place_id' => (int) $place->id, 'message_id' => (int) $message->id, 'message_uuid' => $message->message_uuid, 'message_visibility_at_report' => $message->visibility, 'reporting_user_id' => get_current_user_id(), 'reporting_character_id' => (int) $character->id, 'category' => $category, 'participant_note' => '' !== $note ? $note : null, 'status' => 'open', 'open_guard' => 1, 'version' => 1, 'created_at' => $now, 'updated_at' => $now ) );
		if ( 1 !== $inserted ) {
			$existing = $wpdb->get_row( $open_sql );
			return $existing ? array( 'state' => 'existing', 'report_uuid' => $existing->report_uuid ) : false;
		}
		return array( 'state' => 'created', 'report_uuid' => $report_uuid );
	}

	public static function rest_routes(): void {
		register_rest_route( 'roleplace/v1', '/report', array( 'methods' => 'POST', 'permission_callback' => static fn(): bool => is_user_logged_in(), 'callback' => static function ( WP_REST_Request $request ): WP_REST_Response { $result = self::create( (string) $request->get_param( 'token' ), sanitize_key( (string) $request->get_param( 'category' ) ), sanitize_textarea_field( (string) $request->get_param( 'note' ) ), sanitize_text_field( (string) $request->get_param( 'idempotency_uuid' ) ) ); return new WP_REST_Response( $result ?: array( 'state' => 'rejected' ), $result ? 200 : 400 ); } ) );
	}

	public static function handle_fallback(): void {
		$nonce_ok = isset( $_POST['_roleplace_report_nonce'] ) && is_string( $_POST['_roleplace_report_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_roleplace_report_nonce'] ) ), 'roleplace_create_report' );
		$result = $nonce_ok ? self::create( sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) ), sanitize_key( wp_unslash( $_POST['category'] ?? '' ) ), sanitize_textarea_field( wp_unslash( $_POST['note'] ?? '' ) ), sanitize_text_field( wp_unslash( $_POST['idempotency_uuid'] ?? '' ) ) ) : false;
		$status = match ( $result['state'] ?? '' ) {
			'created' => __( 'Your report was recorded for moderator review.', 'roleplace' ),
			'existing' => __( 'Your report was already received. No duplicate report was created.', 'roleplace' ),
			default => __( 'The report could not be recorded. The message may no longer be reportable, or the form may have expired.', 'roleplace' ),
		};
		$page = RolePlace_Settings::page_id();
		$url = $page && 'page' === get_post_type( $page ) && 'publish' === get_post_status( $page ) ? get_permalink( $page ) : false;
		$place = $url ? wp_validate_redirect( $url, '' ) : '';
		$link = $place ? __( 'Return to the Place', 'roleplace' ) : __( 'Return to the site homepage', 'roleplace' );
		nocache_headers();
		header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0', true );
		wp_die(
			'<p>' . esc_html( $status ) . '</p><p><a href="' . esc_url( $place ?: home_url( '/' ) ) . '">' . esc_html( $link ) . '</a></p>',
			esc_html__( 'RolePlace report', 'roleplace' ), array( 'response' => $result ? 200 : 400 )
		);
	}

	public static function render_admin(): void {
		if ( ! RolePlace_Authorization::can_moderate() ) wp_die( esc_html__( 'You are not allowed to manage reports.', 'roleplace' ), '', array( 'response' => 403 ) );
		global $wpdb;
		$t = RolePlace_Installer::tables();
		$rows = $wpdb->get_results( "SELECT r.*, m.character_name, m.action, m.dialogue, m.visibility AS current_visibility, m.visibility_version FROM `{$t['reports']}` r INNER JOIN `{$t['messages']}` m ON m.id = r.message_id AND m.place_id = r.place_id WHERE r.status = 'open' ORDER BY r.created_at ASC, r.id ASC LIMIT 100" );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'RolePlace Reports', 'roleplace' ); ?></h1>
			<?php RolePlace_Moderation::notice( 'reports' ); ?>
			<table class="widefat striped">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Message', 'roleplace' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Report', 'roleplace' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Moderation', 'roleplace' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( (array) $rows as $row ) : ?>
					<tr>
						<td>
							<strong><?php echo esc_html( $row->character_name ); ?></strong>
							<?php RolePlace_Moderation::message( $row, 40 ); ?>
							<small><?php echo esc_html( sprintf( __( 'Current visibility is %1$s. It was %2$s when reported.', 'roleplace' ), $row->current_visibility, $row->message_visibility_at_report ) ); ?></small>
						</td>
						<td>
							<?php echo esc_html( $row->category ); ?><br><?php echo esc_html( (string) $row->participant_note ); ?>
							<?php if ( $row->assigned_user_id ) : ?>
								<br><small><?php echo esc_html( sprintf( __( 'Assigned to user %d', 'roleplace' ), $row->assigned_user_id ) ); ?></small>
							<?php endif; ?>
						</td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="roleplace_moderate_report">
								<input type="hidden" name="report_uuid" value="<?php echo esc_attr( $row->report_uuid ); ?>">
								<input type="hidden" name="visibility_version" value="<?php echo esc_attr( (string) $row->visibility_version ); ?>">
								<input type="hidden" name="expected_version" value="<?php echo esc_attr( (string) $row->version ); ?>">
								<input type="hidden" name="command_uuid" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
								<?php wp_nonce_field( 'roleplace_moderate_report' ); ?>
								<label><?php esc_html_e( 'Public reason', 'roleplace' ); ?> <input name="public_reason" maxlength="500" required></label>
								<label><?php esc_html_e( 'Private note', 'roleplace' ); ?> <input name="private_note" maxlength="2000"></label>
								<label><?php esc_html_e( 'Resolution', 'roleplace' ); ?>
									<select name="resolution_action">
										<option value="none"><?php esc_html_e( 'No message change', 'roleplace' ); ?></option>
										<option value="hide_message"><?php esc_html_e( 'Hide message', 'roleplace' ); ?></option>
									</select>
								</label>
								<button class="button" formnovalidate name="moderation_action" value="assign"><?php esc_html_e( 'Assign to me', 'roleplace' ); ?></button>
								<button class="button button-primary" name="moderation_action" value="resolve"><?php esc_html_e( 'Resolve', 'roleplace' ); ?></button>
								<button class="button" name="moderation_action" value="dismiss"><?php esc_html_e( 'Dismiss', 'roleplace' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	public static function handle_moderation(): void {
		if ( ! RolePlace_Authorization::can_moderate() || ! check_admin_referer( 'roleplace_moderate_report' ) ) wp_die( esc_html__( 'The report action was not authorized.', 'roleplace' ), '', array( 'response' => 403 ) );
		$post = static fn( string $key ): string => isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : '';
		$report_uuid = $post( 'report_uuid' );
		$version = isset( $_POST['expected_version'] ) ? absint( $_POST['expected_version'] ) : 0;
		$command_uuid = $post( 'command_uuid' );
		$action = sanitize_key( $post( 'moderation_action' ) );
		$reason = $post( 'public_reason' );
		$note = $post( 'private_note' );
		$result = match ( $action ) {
			'assign' => self::assign( $report_uuid, $version, get_current_user_id(), $command_uuid ),
			'resolve' => self::resolve(
				$report_uuid, $version, sanitize_key( $post( 'resolution_action' ) ), $reason, $note, $command_uuid,
				(int) $post( 'visibility_version' )
			),
			'dismiss' => self::dismiss( $report_uuid, $version, $reason, $note, $command_uuid ),
			default => false,
		};
		RolePlace_Moderation::redirect( 'reports', $result );
	}

	private static function verify_token( string $token ): array|false {
		$parts = explode( '.', $token, 2 );
		if ( 2 !== count( $parts ) ) return false;
		$expected = self::encode( hash_hmac( 'sha256', $parts[0], self::key(), true ) );
		if ( ! hash_equals( $expected, $parts[1] ) ) return false;
		$json = base64_decode( strtr( $parts[0], '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $parts[0] ) % 4 ) % 4 ), true );
		$claims = is_string( $json ) ? json_decode( $json, true ) : null;
		return is_array( $claims ) && 1 === (int) ( $claims['v'] ?? 0 ) && 'roleplace_report_message' === ( $claims['action'] ?? '' ) && (int) ( $claims['exp'] ?? 0 ) >= time() && (int) ( $claims['iat'] ?? 0 ) <= time() && self::valid_uuid( (string) ( $claims['message'] ?? '' ) ) && self::valid_uuid( (string) ( $claims['place'] ?? '' ) ) && self::valid_uuid( (string) ( $claims['character'] ?? '' ) ) ? $claims : false;
	}

	private static function encode( ?string $value ): string { return rtrim( strtr( base64_encode( (string) $value ), '+/', '-_' ), '=' ); }
	private static function key(): string { return hash_hmac( 'sha256', 'roleplace-report-token', wp_salt( 'auth' ), true ); }
	private static function valid_uuid( string $value ): bool { return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value ); }
}
