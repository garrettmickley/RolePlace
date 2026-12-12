<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Archive {
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_roleplace_message_visibility', array( self::class, 'handle_visibility' ) );
	}

	public static function menu(): void {
		add_submenu_page( 'roleplace', __( 'RolePlace Archive', 'roleplace' ), __( 'Archive', 'roleplace' ), 'roleplace_moderate', 'roleplace-archive', array( self::class, 'render' ) );
	}

	public static function search( string $query = '', int $page_size = 50, ?string $cursor = null ): array|false {
		global $wpdb;
		$table = RolePlace_Installer::tables()['messages'];
		$page_size = in_array( $page_size, array( 25, 50, 100 ), true ) ? $page_size : 50;
		$place = self::place_id();
		if ( ! $place || ( $query !== '' && ( strlen( $query ) > 100 || count( preg_split( '/\s+/', trim( $query ) ) ) > 5 || str_contains( $query, '*' ) || str_contains( $query, '%' ) ) ) ) {
			return array();
		}
		$where  = array( $wpdb->prepare( 'place_id = %d', $place ) );
		$args   = array();
		if ( '' !== trim( $query ) ) {
			$where[] = 'MATCH(character_name, action, dialogue) AGAINST (%s IN NATURAL LANGUAGE MODE)';
			$args[]  = trim( $query );
		}
		if ( $cursor ) {
			$parts = explode( ':', $cursor, 2 );
			if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) || ! ctype_digit( $parts[1] ) ) {
				return array();
			}
			$where[] = '(created_at < %s OR (created_at = %s AND id < %d))';
			$args[] = gmdate( 'Y-m-d H:i:s', (int) $parts[0] );
			$args[] = gmdate( 'Y-m-d H:i:s', (int) $parts[0] );
			$args[] = (int) $parts[1];
		}
		$sql = 'SELECT id, message_uuid, sequence, character_name, action, dialogue, visibility, visibility_version, created_at FROM `' . $table . '` WHERE ' . implode( ' AND ', $where ) . ' ORDER BY created_at DESC, id DESC LIMIT %d';
		$args[] = $page_size;
		$prepared = $wpdb->prepare( $sql, ...$args );
		$wpdb->last_error = '';
		$rows = $wpdb->get_results( $prepared );
		return '' !== $wpdb->last_error || ! is_array( $rows ) ? false : $rows;
	}

	public static function transition_visibility( string $message_uuid, string $target, string $public_reason, string $private_note, string $command_uuid, ?int $expected_version = null ): array|false {
		global $wpdb;
		if ( ! RolePlace_Authorization::can_moderate() || ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD', $command_uuid ) || ! in_array( $target, array( 'visible', 'hidden' ), true ) || '' === trim( $public_reason ) || strlen( $public_reason ) > 500 || strlen( $private_note ) > 2000 ) {
			return false;
		}
		$place_id = self::place_id();
		$message = self::find_message( $message_uuid, $place_id );
		if ( ! $message ) {
			return false;
		}
		$claimed = RolePlace_Commands::claim( $command_uuid, $place_id, get_current_user_id(), null, 'message.visibility', 'message', $message_uuid );
		if ( ! $claimed || 'claimed' !== $claimed['state'] ) {
			return $claimed ? array( 'state' => $claimed['state'], 'command' => $claimed['command'] ?? null ) : false;
		}
		$lease = $claimed['lease_uuid'];
		$connection = $wpdb->dbh;
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			RolePlace_Commands::release_retryable( $command_uuid, $lease, 'transaction_start' );
			return false;
		}
		try {
			$place = RolePlace_Locks::lock_place();
			$locked = RolePlace_Locks::lock_message( $message_uuid, $place_id );
			$command = RolePlace_Commands::lock( $command_uuid );
			if ( ! $place || ! $locked || ! $command || 'pending' !== $command->status || $lease !== $command->lease_uuid ) {
				throw new RuntimeException( 'stale visibility command' );
			}
			if ( null !== $expected_version && (int) $locked->visibility_version !== $expected_version ) {
				if ( false === $wpdb->query( 'ROLLBACK' ) || ! RolePlace_Commands::fail_deterministic( $command_uuid, $lease, 'stale_message', array( 'code' => 'stale_message' ) ) ) {
					return false;
				}
				return array( 'state' => 'failed', 'code' => 'stale_message' );
			}
			if ( $locked->visibility === $target ) {
				if ( ! RolePlace_Commands::complete( $command_uuid, $lease, array( 'code' => 'already_' . $target, 'subject_type' => 'message', 'subject_uuid' => $message_uuid, 'version' => (int) $locked->visibility_version ) ) || $connection !== $wpdb->dbh || false === $wpdb->query( 'COMMIT' ) || $connection !== $wpdb->dbh ) {
					throw new RuntimeException( 'visibility completion' );
				}
				return array( 'state' => 'completed', 'code' => 'already_' . $target );
			}
			$now = gmdate( 'Y-m-d H:i:s' );
			$event = 'hidden' === $target ? 'message.hidden' : 'message.restored';
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE `" . RolePlace_Installer::tables()['messages'] . "` SET visibility = %s, visibility_version = visibility_version + 1, hidden_at = NULLIF(%s, ''), hidden_by_user_id = %d, visibility_public_reason = %s, visibility_private_note = %s, updated_at = %s WHERE id = %d AND visibility_version = %d", $target, 'hidden' === $target ? $now : null, get_current_user_id(), $public_reason, '' !== $private_note ? $private_note : null, $now, $locked->id, $locked->visibility_version ) );
			if ( 1 !== $updated ) {
				throw new RuntimeException( 'stale visibility update' );
			}
			$new_version = (int) $locked->visibility_version + 1;
			if ( ! RolePlace_Commands::complete( $command_uuid, $lease, array( 'code' => $event, 'subject_type' => 'message', 'subject_uuid' => $message_uuid, 'version' => $new_version ) ) ) {
				throw new RuntimeException( 'command completion' );
			}
			if ( ! RolePlace_Audit::record( array( 'command_uuid' => $command_uuid, 'place_id' => $place_id, 'actor_user_id' => get_current_user_id(), 'actor_type' => 'moderator', 'event_type' => $event, 'subject_type' => 'message', 'subject_id' => (int) $locked->id, 'subject_uuid' => $message_uuid, 'public_reason' => $public_reason, 'private_note' => $private_note, 'before_state' => array( 'visibility' => $locked->visibility, 'version' => (int) $locked->visibility_version ), 'after_state' => array( 'visibility' => $target, 'version' => $new_version ) ) ) ) {
				throw new RuntimeException( 'audit insert' );
			}
			if ( $connection !== $wpdb->dbh || false === $wpdb->query( 'COMMIT' ) || $connection !== $wpdb->dbh ) {
				throw new RuntimeException( 'visibility commit' );
			}
			return array( 'state' => 'completed', 'code' => $event, 'version' => $new_version );
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			RolePlace_Commands::release_retryable( $command_uuid, $lease, 'visibility_retryable' );
			return false;
		}
	}

	private static function find_message( string $uuid, int $place_id ): object|false|null {
		global $wpdb;
		$table = RolePlace_Installer::tables()['messages'];
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE message_uuid = %s AND place_id = %d", $uuid, $place_id ) );
	}

	private static function place_id(): int {
		global $wpdb;
		$table = RolePlace_Installer::tables()['places'];
		return (int) $wpdb->get_var( "SELECT id FROM `$table` ORDER BY id ASC LIMIT 1" );
	}

	public static function render(): void {
		if ( ! RolePlace_Authorization::can_moderate() ) {
			wp_die( esc_html__( 'You are not allowed to view the RolePlace archive.', 'roleplace' ), '', array( 'response' => 403 ) );
		}
		$query = isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$cursor = isset( $_GET['cursor'] ) && is_string( $_GET['cursor'] ) ? sanitize_text_field( wp_unslash( $_GET['cursor'] ) ) : null;
		$rows = self::search( $query, 50, $cursor );
		$next = count( (array) $rows ) === 50 ? end( $rows ) : null;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'RolePlace Archive', 'roleplace' ); ?></h1>
			<?php RolePlace_Moderation::notice( 'archive' ); ?>
			<form method="get" role="search">
				<input type="hidden" name="page" value="roleplace-archive">
				<label for="roleplace-archive-search" class="screen-reader-text"><?php esc_html_e( 'Search archive', 'roleplace' ); ?></label>
				<input id="roleplace-archive-search" type="search" name="s" value="<?php echo esc_attr( $query ); ?>" maxlength="100">
				<button class="button"><?php esc_html_e( 'Search', 'roleplace' ); ?></button>
			</form>
			<table class="widefat striped">
				<caption class="screen-reader-text"><?php esc_html_e( 'RolePlace private message archive', 'roleplace' ); ?></caption>
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'When', 'roleplace' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Character', 'roleplace' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Content', 'roleplace' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Visibility', 'roleplace' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Action', 'roleplace' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( (array) $rows as $row ) : ?>
					<tr>
						<td><?php echo esc_html( $row->created_at ); ?></td>
						<td><?php echo esc_html( $row->character_name ); ?></td>
						<td><?php RolePlace_Moderation::message( $row, 30 ); ?></td>
						<td><?php echo esc_html( $row->visibility ); ?></td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="roleplace_message_visibility">
								<input type="hidden" name="message_uuid" value="<?php echo esc_attr( $row->message_uuid ); ?>">
								<input type="hidden" name="expected_version" value="<?php echo esc_attr( (string) $row->visibility_version ); ?>">
								<input type="hidden" name="target" value="<?php echo esc_attr( 'hidden' === $row->visibility ? 'visible' : 'hidden' ); ?>">
								<input type="hidden" name="command_uuid" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
								<input type="text" name="public_reason" maxlength="500" required aria-label="<?php esc_attr_e( 'Reason', 'roleplace' ); ?>">
								<button class="button" type="submit"><?php echo esc_html( 'hidden' === $row->visibility ? __( 'Restore', 'roleplace' ) : __( 'Hide', 'roleplace' ) ); ?></button>
								<?php wp_nonce_field( 'roleplace_message_visibility' ); ?>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( $next ) : ?>
				<?php $next_cursor = strtotime( $next->created_at . ' UTC' ) . ':' . $next->id; ?>
				<p><a class="button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'roleplace-archive', 's' => $query, 'cursor' => $next_cursor ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Older messages', 'roleplace' ); ?></a></p>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function handle_visibility(): void {
		if ( ! RolePlace_Authorization::can_moderate() || ! check_admin_referer( 'roleplace_message_visibility' ) ) {
			wp_die( esc_html__( 'The visibility request was not authorized.', 'roleplace' ), '', array( 'response' => 403 ) );
		}
		$post = static fn( string $key ): string => isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : '';
		$version = $post( 'expected_version' );
		$result = ctype_digit( $version ) && (int) $version > 0 ? self::transition_visibility(
			$post( 'message_uuid' ), sanitize_key( $post( 'target' ) ), $post( 'public_reason' ), '', $post( 'command_uuid' ), (int) $version
		) : false;
		RolePlace_Moderation::redirect( 'archive', $result );
	}
}
