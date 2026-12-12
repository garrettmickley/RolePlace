<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Suspensions {
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_roleplace_create_suspension', array( self::class, 'handle_create' ) );
		add_action( 'admin_post_roleplace_lift_suspension', array( self::class, 'handle_lift' ) );
		add_action( 'roleplace_expire_suspensions', array( self::class, 'expire_due' ) );
		if ( ! wp_next_scheduled( 'roleplace_expire_suspensions' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'roleplace_expire_suspensions' );
		}
	}

	public static function menu(): void {
		add_submenu_page( 'roleplace', __( 'RolePlace Suspensions', 'roleplace' ), __( 'Suspensions', 'roleplace' ), 'roleplace_moderate', 'roleplace-suspensions', array( self::class, 'render' ) );
	}

	public static function render(): void {
		if ( ! RolePlace_Authorization::can_moderate() ) {
			wp_die( esc_html__( 'You are not allowed to manage RolePlace suspensions.', 'roleplace' ), '', array( 'response' => 403 ) );
		}
		global $wpdb;
		$table = RolePlace_Installer::tables()['suspensions'];
		$rows = $wpdb->get_results( "SELECT * FROM `$table` WHERE status = 'active' ORDER BY created_at ASC, id ASC LIMIT 100" );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'RolePlace Suspensions', 'roleplace' ); ?></h1>
			<?php RolePlace_Moderation::notice( 'suspensions' ); ?>
			<h2><?php esc_html_e( 'Suspend a participant', 'roleplace' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="roleplace_create_suspension">
				<input type="hidden" name="command_uuid" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<input type="hidden" name="suspension_uuid" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<?php wp_nonce_field( 'roleplace_create_suspension' ); ?>
				<p><label><?php esc_html_e( 'WordPress user ID', 'roleplace' ); ?> <input type="number" min="1" name="user_id" required></label></p>
				<p><label><?php esc_html_e( 'Ends at (optional, UTC)', 'roleplace' ); ?> <input type="datetime-local" name="expires_at"></label></p>
				<p><label><?php esc_html_e( 'Public reason', 'roleplace' ); ?><br><textarea name="public_reason" maxlength="500" rows="3" required></textarea></label></p>
				<p><label><?php esc_html_e( 'Private moderator note', 'roleplace' ); ?><br><textarea name="private_note" maxlength="2000" rows="3"></textarea></label></p>
				<p><button class="button button-primary" type="submit"><?php esc_html_e( 'Suspend participant', 'roleplace' ); ?></button></p>
			</form>
			<h2><?php esc_html_e( 'Active suspensions', 'roleplace' ); ?></h2>
			<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'User', 'roleplace' ); ?></th><th><?php esc_html_e( 'Reason', 'roleplace' ); ?></th><th><?php esc_html_e( 'Expiry', 'roleplace' ); ?></th><th><?php esc_html_e( 'Action', 'roleplace' ); ?></th></tr></thead><tbody>
			<?php foreach ( (array) $rows as $row ) : ?>
				<tr><td><?php echo esc_html( (string) $row->user_id ); ?></td><td><?php echo esc_html( $row->public_reason ); ?></td><td><?php echo esc_html( $row->expires_at ?: __( 'Indefinite', 'roleplace' ) ); ?></td><td>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="roleplace_lift_suspension"><input type="hidden" name="suspension_uuid" value="<?php echo esc_attr( $row->suspension_uuid ); ?>"><input type="hidden" name="expected_version" value="<?php echo esc_attr( (string) $row->version ); ?>"><input type="hidden" name="command_uuid" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
						<?php wp_nonce_field( 'roleplace_lift_suspension' ); ?><label><?php esc_html_e( 'Public reason', 'roleplace' ); ?> <input type="text" name="public_reason" maxlength="500" required></label> <label><?php esc_html_e( 'Private note', 'roleplace' ); ?> <input type="text" name="private_note" maxlength="2000"></label> <button class="button" type="submit"><?php esc_html_e( 'Lift', 'roleplace' ); ?></button>
					</form>
				</td></tr>
			<?php endforeach; ?>
			</tbody></table>
		</div>
		<?php
	}

	public static function handle_create(): void {
		self::authorize_post( 'roleplace_create_suspension' );
		$user_id = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
		$raw_expiry = isset( $_POST['expires_at'] ) && is_string( $_POST['expires_at'] ) ? sanitize_text_field( wp_unslash( $_POST['expires_at'] ) ) : '';
		$expires_at = '' === $raw_expiry ? null : strtotime( $raw_expiry . ' UTC' );
		$result = false === $expires_at ? false : self::create( $user_id, $expires_at, self::post_text( 'public_reason' ), self::post_text( 'private_note' ), self::post_text( 'suspension_uuid' ), self::post_text( 'command_uuid' ) );
		RolePlace_Moderation::redirect( 'suspensions', $result );
	}

	public static function handle_lift(): void {
		self::authorize_post( 'roleplace_lift_suspension' );
		$result = self::lift( self::post_text( 'suspension_uuid' ), isset( $_POST['expected_version'] ) ? absint( $_POST['expected_version'] ) : 0, self::post_text( 'public_reason' ), self::post_text( 'private_note' ), self::post_text( 'command_uuid' ) );
		RolePlace_Moderation::redirect( 'suspensions', $result );
	}

	public static function effective_for_user( int $user_id ): object|false|null {
		global $wpdb;
		$table = RolePlace_Installer::tables()['suspensions'];
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE user_id = %d AND status = 'active' ORDER BY id DESC LIMIT 1", $user_id ) );
		if ( '' !== $wpdb->last_error ) return false;
		if ( ! $row ) return null;
		if ( $row->expires_at && strtotime( $row->expires_at . ' UTC' ) <= time() ) {
			self::expire( $row );
			return null;
		}
		return $row;
	}

	public static function create( int $user_id, ?int $expires_at, string $public_reason, string $private_note, string $suspension_uuid, string $command_uuid ): array|false {
		global $wpdb;
		if ( ! RolePlace_Authorization::can_moderate() || $user_id < 1 || ! get_user_by( 'id', $user_id ) || '' === trim( $public_reason ) || strlen( $public_reason ) > 500 || strlen( $private_note ) > 2000 || ! self::valid_uuid( $suspension_uuid ) || ! self::valid_uuid( $command_uuid ) ) return false;
		if ( false === self::effective_for_user( $user_id ) ) return false;
		if ( ! RolePlace_Locks::ensure_user_guard( $user_id ) ) return false;
		$place_id = self::place_id();
		$claim = RolePlace_Commands::claim( $command_uuid, $place_id, get_current_user_id(), null, 'suspension.create', 'suspension', $suspension_uuid );
		if ( ! $claim || 'claimed' !== $claim['state'] ) return $claim ? array( 'state' => $claim['state'] ) : false;
		$lease = $claim['lease_uuid'];
		$connection = $wpdb->dbh;
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			RolePlace_Commands::release_retryable( $command_uuid, $lease, 'transaction_start' );
			return false;
		}
		try {
			if ( ! RolePlace_Locks::lock_place() || ! RolePlace_Locks::lock_user( $user_id ) ) { throw new RuntimeException( 'suspension lock' ); }
			$table = RolePlace_Installer::tables()['suspensions'];
			$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE place_id = %d AND active_user_guard = %d FOR UPDATE", $place_id, $user_id ) );
			if ( '' !== $wpdb->last_error ) throw new RuntimeException( 'suspension lookup' );
			$command = RolePlace_Commands::lock( $command_uuid );
			if ( ! $command || $lease !== $command->lease_uuid ) { throw new RuntimeException( 'command lock' ); }
			if ( $existing ) throw new DomainException( 'active_suspension' );
			$now = gmdate( 'Y-m-d H:i:s' );
			if ( 1 !== $wpdb->insert( $table, array( 'suspension_uuid' => $suspension_uuid, 'place_id' => $place_id, 'user_id' => $user_id, 'active_user_guard' => $user_id, 'status' => 'active', 'version' => 1, 'public_reason' => $public_reason, 'private_note' => '' !== $private_note ? $private_note : null, 'starts_at' => $now, 'expires_at' => $expires_at ? gmdate( 'Y-m-d H:i:s', $expires_at ) : null, 'created_by_user_id' => get_current_user_id(), 'created_at' => $now, 'updated_at' => $now ) ) ) { throw new RuntimeException( 'suspension insert' ); }
			if ( ! RolePlace_Commands::complete( $command_uuid, $lease, array( 'code' => 'suspension.created', 'subject_type' => 'suspension', 'subject_uuid' => $suspension_uuid, 'version' => 1 ) ) ) { throw new RuntimeException( 'command completion' ); }
			if ( ! RolePlace_Audit::record( array( 'command_uuid' => $command_uuid, 'place_id' => $place_id, 'actor_user_id' => get_current_user_id(), 'actor_type' => 'moderator', 'event_type' => 'suspension.created', 'subject_type' => 'suspension', 'subject_uuid' => $suspension_uuid, 'subject_user_id' => $user_id, 'public_reason' => $public_reason, 'private_note' => $private_note, 'after_state' => array( 'status' => 'active', 'version' => 1, 'expires_at' => $expires_at ) ) ) ) { throw new RuntimeException( 'audit insert' ); }
			if ( $connection !== $wpdb->dbh || false === $wpdb->query( 'COMMIT' ) || $connection !== $wpdb->dbh ) { throw new RuntimeException( 'commit' ); }
			return array( 'state' => 'completed', 'code' => 'suspension.created', 'suspension_uuid' => $suspension_uuid );
		} catch ( DomainException $error ) {
			return self::conflict( $command_uuid, $lease, $error->getMessage() );
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			RolePlace_Commands::release_retryable( $command_uuid, $lease, 'suspension_retryable' );
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'RolePlace suspension creation failed: ' . $error->getMessage() );
			}
			return false;
		}
	}

	public static function lift( string $suspension_uuid, int $expected_version, string $public_reason, string $private_note, string $command_uuid ): array|false {
		global $wpdb;
		if ( ! RolePlace_Authorization::can_moderate() || '' === trim( $public_reason ) || strlen( $public_reason ) > 500 || strlen( $private_note ) > 2000 || ! self::valid_uuid( $command_uuid ) ) return false;
		$table = RolePlace_Installer::tables()['suspensions'];
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE suspension_uuid = %s", $suspension_uuid ) );
		if ( ! $row || ! RolePlace_Locks::ensure_user_guard( (int) $row->user_id ) ) return false;
		$claim = RolePlace_Commands::claim( $command_uuid, (int) $row->place_id, get_current_user_id(), null, 'suspension.lift', 'suspension', $suspension_uuid );
		if ( ! $claim || 'claimed' !== $claim['state'] ) return $claim ? array( 'state' => $claim['state'] ) : false;
		$lease = $claim['lease_uuid'];
		$connection = $wpdb->dbh;
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			RolePlace_Commands::release_retryable( $command_uuid, $lease, 'transaction_start' );
			return false;
		}
		try {
			if ( ! RolePlace_Locks::lock_place() || ! RolePlace_Locks::lock_user( (int) $row->user_id ) ) {
				throw new RuntimeException( 'suspension_lock' );
			}
			$locked = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE id = %d FOR UPDATE", $row->id ) );
			$command = RolePlace_Commands::lock( $command_uuid );
			if ( ! $locked || ! $command || $lease !== $command->lease_uuid || $connection !== $wpdb->dbh ) {
				throw new RuntimeException( 'suspension_command' );
			}
			if ( 'active' !== $locked->status || (int) $locked->version !== $expected_version ) {
				throw new DomainException( 'stale_suspension' );
			}
			$now = gmdate( 'Y-m-d H:i:s' );
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE `$table` SET status = 'lifted', active_user_guard = NULL, version = version + 1, public_reason = %s, private_note = %s, resolved_by_user_id = %d, resolved_at = %s, updated_at = %s WHERE id = %d AND status = 'active' AND version = %d", $public_reason, $private_note, get_current_user_id(), $now, $now, $locked->id, $expected_version ) );
			if ( false === $updated ) throw new RuntimeException( 'suspension_update' );
			if ( 1 !== $updated ) throw new DomainException( 'stale_suspension' );
			$new_version = $expected_version + 1;
			if ( ! RolePlace_Commands::complete( $command_uuid, $lease, array( 'code' => 'suspension.lifted', 'subject_type' => 'suspension', 'subject_uuid' => $suspension_uuid, 'version' => $new_version ) ) ) throw new RuntimeException( 'command completion' );
			if ( ! RolePlace_Audit::record( array( 'command_uuid' => $command_uuid, 'place_id' => (int) $row->place_id, 'actor_user_id' => get_current_user_id(), 'actor_type' => 'moderator', 'event_type' => 'suspension.lifted', 'subject_type' => 'suspension', 'subject_uuid' => $suspension_uuid, 'subject_user_id' => (int) $row->user_id, 'public_reason' => $public_reason, 'private_note' => $private_note, 'before_state' => array( 'status' => 'active', 'version' => $expected_version ), 'after_state' => array( 'status' => 'lifted', 'version' => $new_version ) ) ) ) throw new RuntimeException( 'audit insert' );
			if ( $connection !== $wpdb->dbh || false === $wpdb->query( 'COMMIT' ) || $connection !== $wpdb->dbh ) {
				throw new RuntimeException( 'suspension_commit' );
			}
			return array( 'state' => 'completed', 'code' => 'suspension.lifted', 'version' => $new_version );
		} catch ( DomainException $error ) {
			return self::conflict( $command_uuid, $lease, $error->getMessage() );
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			RolePlace_Commands::release_retryable( $command_uuid, $lease, 'suspension_retryable' );
			return false;
		}
	}

	private static function conflict( string $command_uuid, string $lease, string $code ): array|false {
		global $wpdb;
		if ( false === $wpdb->query( 'ROLLBACK' ) || ! RolePlace_Commands::fail_deterministic( $command_uuid, $lease, $code, array( 'code' => $code ) ) ) {
			return false;
		}
		return array( 'state' => 'failed', 'code' => $code );
	}

	public static function expire_due(): void {
		global $wpdb;
		$table = RolePlace_Installer::tables()['suspensions'];
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `$table` WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at <= %s ORDER BY id ASC LIMIT 100", gmdate( 'Y-m-d H:i:s' ) ) );
		foreach ( $rows as $row ) self::expire( $row );
	}

	private static function expire( object $row ): bool {
		global $wpdb;
		if ( ! RolePlace_Locks::ensure_user_guard( (int) $row->user_id ) ) return false;
		$command_uuid = wp_generate_uuid4();
		$claim = RolePlace_Commands::claim( $command_uuid, (int) $row->place_id, null, null, 'suspension.expire', 'suspension', $row->suspension_uuid );
		if ( ! $claim || 'claimed' !== $claim['state'] ) return false;
		$lease = $claim['lease_uuid'];
		$wpdb->query( 'START TRANSACTION' );
		try {
			RolePlace_Locks::lock_place(); RolePlace_Locks::lock_user( (int) $row->user_id );
			$table = RolePlace_Installer::tables()['suspensions'];
			$locked = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE id = %d FOR UPDATE", $row->id ) ); RolePlace_Commands::lock( $command_uuid );
			$now = gmdate( 'Y-m-d H:i:s' );
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE `$table` SET status = 'expired', active_user_guard = NULL, version = version + 1, resolved_at = %s, updated_at = %s WHERE id = %d AND status = 'active' AND version = %d AND expires_at <= %s", $now, $now, $locked->id, $locked->version, $now ) );
			if ( 1 !== $updated ) throw new RuntimeException( 'expiry race' );
			$new_version = (int) $locked->version + 1;
			RolePlace_Commands::complete( $command_uuid, $lease, array( 'code' => 'suspension.expired', 'subject_type' => 'suspension', 'subject_uuid' => $row->suspension_uuid, 'version' => $new_version ) );
			RolePlace_Audit::record( array( 'command_uuid' => $command_uuid, 'place_id' => (int) $row->place_id, 'actor_type' => 'system', 'event_type' => 'suspension.expired', 'subject_type' => 'suspension', 'subject_uuid' => $row->suspension_uuid, 'subject_user_id' => (int) $row->user_id, 'before_state' => array( 'status' => 'active', 'version' => (int) $locked->version ), 'after_state' => array( 'status' => 'expired', 'version' => $new_version ) ) );
			$wpdb->query( 'COMMIT' ); return true;
		} catch ( Throwable $error ) { $wpdb->query( 'ROLLBACK' ); RolePlace_Commands::release_retryable( $command_uuid, $lease, 'expiry_retryable' ); return false; }
	}

	private static function place_id(): int { global $wpdb; return (int) $wpdb->get_var( 'SELECT id FROM `' . RolePlace_Installer::tables()['places'] . '` ORDER BY id ASC LIMIT 1' ); }
	private static function valid_uuid( string $value ): bool { return 1 === preg_match( '/^[0-9a-f-]{36}$/i', $value ); }

	private static function authorize_post( string $action ): void {
		if ( ! RolePlace_Authorization::can_moderate() || ! check_admin_referer( $action ) ) {
			wp_die( esc_html__( 'The suspension request was not authorized.', 'roleplace' ), '', array( 'response' => 403 ) );
		}
	}

	private static function post_text( string $key ): string {
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}
}
