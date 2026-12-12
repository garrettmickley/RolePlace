<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Request_Views {
	/** Only the requesting account can see outcomes, including after retirement. */
	public static function player( ?object $character ): string {
		global $wpdb;
		$user_id = get_current_user_id();
		if ( ! RolePlace_Authorization::can_participate() || ( $character && (int) $character->user_id !== $user_id ) ) {
			return '';
		}

		$tables = RolePlace_Installer::tables();
		$select = $wpdb->prepare(
			"SELECT r.request_uuid, r.request_type, r.requested_name, r.status, r.version,
				r.public_reason, r.created_at, r.resolved_at, c.name AS character_name
			FROM `{$tables['character_requests']}` r INNER JOIN `{$tables['characters']}` c ON c.id = r.character_id
			WHERE r.requesting_user_id = %d AND c.user_id = %d",
			$user_id, $user_id
		);
		$open = self::rows( "$select AND r.status = 'open' ORDER BY r.created_at ASC, r.id ASC" );
		$closed = self::rows( "$select AND r.status IN ('approved','rejected','cancelled') ORDER BY r.resolved_at DESC, r.id DESC LIMIT 5" );
		if ( false === $open || false === $closed ) {
			return '<p class="roleplace-feedback roleplace-feedback--error" role="alert">' .
				esc_html__( 'Character requests are temporarily unavailable. Try again later.', 'roleplace' ) . '</p>';
		}
		if ( ! $character && ! $open && ! $closed ) {
			return '';
		}

		$pending = array_column( $open, 'request_type' );
		ob_start();
		?>
		<details class="roleplace-requests"<?php if ( ! $character ) echo ' open'; ?>>
			<summary><?php echo esc_html( $character ? __( 'Manage your character', 'roleplace' ) : __( 'Your character requests', 'roleplace' ) ); ?></summary>
			<?php if ( $open ) : ?>
				<h3><?php esc_html_e( 'Open requests', 'roleplace' ); ?></h3>
				<?php self::history( $open ); ?>
			<?php endif; ?>
			<?php if ( $character ) : ?>
				<?php if ( ! in_array( 'rename', $pending, true ) ) self::create_form( $character, 'rename' ); ?>
				<?php if ( ! in_array( 'retire', $pending, true ) ) self::create_form( $character, 'retire' ); ?>
			<?php endif; ?>
			<?php if ( $closed ) : ?>
				<h3><?php esc_html_e( 'Recent outcomes', 'roleplace' ); ?></h3>
				<?php self::history( $closed ); ?>
			<?php endif; ?>
		</details>
		<?php
		return (string) ob_get_clean();
	}

	private static function rows( string $sql ): array|false {
		global $wpdb;
		$count = $wpdb->query( $sql );
		return false !== $count && '' === $wpdb->last_error && is_array( $wpdb->last_result ) && count( $wpdb->last_result ) === $count
			? $wpdb->last_result : false;
	}

	private static function description( object $request ): string {
		return 'rename' === $request->request_type
			? sprintf( __( 'Rename to %s', 'roleplace' ), $request->requested_name )
			: __( 'Retirement', 'roleplace' );
	}

	private static function history( array $requests ): void {
		$labels = array(
			'open'      => __( 'Pending', 'roleplace' ),
			'approved'  => __( 'Approved', 'roleplace' ),
			'rejected'  => __( 'Rejected', 'roleplace' ),
			'cancelled' => __( 'Cancelled', 'roleplace' ),
		);
		?>
		<ul class="roleplace-request-history">
			<?php foreach ( $requests as $request ) : ?>
				<li>
					<strong><?php echo esc_html( $request->character_name ); ?></strong>
					<?php echo esc_html( self::description( $request ) ); ?>
					<br><?php echo esc_html( $labels[ $request->status ] ); ?>
					<small><?php echo esc_html( ( $request->resolved_at ?? $request->created_at ) . ' UTC' ); ?></small>
					<?php if ( 'open' === $request->status ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php self::fields( 'roleplace_character_request_cancel', $request->request_uuid, (int) $request->version ); ?>
							<button type="submit"><?php esc_html_e( 'Cancel request', 'roleplace' ); ?></button>
						</form>
					<?php elseif ( null !== $request->public_reason ) : ?>
						<p><?php echo esc_html( $request->public_reason ); ?></p>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
	}

	private static function create_form( object $character, string $type ): void {
		$rename = 'rename' === $type;
		?>
		<form class="roleplace-form roleplace-request-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php self::fields( 'roleplace_character_request', wp_generate_uuid4() ); ?>
			<input type="hidden" name="character_uuid" value="<?php echo esc_attr( $character->uuid ); ?>">
			<input type="hidden" name="character_version" value="<?php echo esc_attr( (string) $character->version ); ?>">
			<input type="hidden" name="request_type" value="<?php echo esc_attr( $type ); ?>">
			<fieldset>
				<legend><?php echo esc_html( sprintf( $rename ? __( 'Rename %s', 'roleplace' ) : __( 'Retire %s', 'roleplace' ), $character->name ) ); ?></legend>
				<?php if ( $rename ) : ?>
					<label><?php esc_html_e( 'Proposed name', 'roleplace' ); ?>
						<input type="text" name="requested_name" maxlength="80" required>
					</label>
					<p><?php esc_html_e( 'A moderator will check availability when reviewing your request.', 'roleplace' ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'Once approved, you can create a new character. This name stays reserved and past messages keep their bylines.', 'roleplace' ); ?></p>
					<label><input type="checkbox" name="confirm_retirement" value="1" required>
						<?php esc_html_e( 'I understand that retirement ends play as this character and cancels any pending rename.', 'roleplace' ); ?>
					</label>
				<?php endif; ?>
				<label><?php esc_html_e( 'Message to the moderator (optional)', 'roleplace' ); ?>
					<textarea name="participant_note" rows="2" maxlength="1000"></textarea>
				</label>
				<button type="submit"><?php echo esc_html( $rename ? __( 'Request rename', 'roleplace' ) : __( 'Request retirement', 'roleplace' ) ); ?></button>
			</fieldset>
		</form>
		<?php
	}

	private static function fields( string $action, string $uuid, int $version = 0 ): void {
		?>
		<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
		<input type="hidden" name="request_uuid" value="<?php echo esc_attr( $uuid ); ?>">
		<input type="hidden" name="command_uuid" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
		<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( "$action:$uuid:$version" ) ); ?>">
		<?php if ( $version ) : ?>
			<input type="hidden" name="expected_version" value="<?php echo esc_attr( (string) $version ); ?>">
		<?php endif; ?>
		<?php
	}

	public static function queue(): void {
		if ( ! RolePlace_Authorization::can_moderate() ) {
			wp_die( esc_html__( 'You are not allowed to manage character requests.', 'roleplace' ), '', array( 'response' => 403 ) );
		}

		global $wpdb;
		$tables = RolePlace_Installer::tables();
		$page = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$rows = self::rows( $wpdb->prepare(
			"SELECT r.request_uuid, r.request_type, r.requested_name, r.version, r.created_at,
				r.assigned_user_id, r.participant_note, c.name AS character_name
			FROM `{$tables['character_requests']}` r INNER JOIN `{$tables['characters']}` c ON c.id = r.character_id
			WHERE r.status = 'open' ORDER BY r.created_at ASC, r.id ASC LIMIT 101 OFFSET %d",
			( $page - 1 ) * 100
		) );
		$url = admin_url( 'admin.php?page=roleplace-character-requests' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Character Requests', 'roleplace' ); ?></h1>
			<?php self::queue_notice(); ?>
			<?php if ( false === $rows ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'The queue could not be loaded. Please try again.', 'roleplace' ); ?></p></div>
			<?php elseif ( ! $rows ) : ?>
				<p><?php esc_html_e( 'No open requests on this page.', 'roleplace' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Any moderator can decide an assigned request. Approving retirement also cancels a pending rename.', 'roleplace' ); ?></p>
				<table class="widefat striped">
					<thead><tr>
						<th scope="col"><?php esc_html_e( 'Character and request', 'roleplace' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Player message', 'roleplace' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Moderator', 'roleplace' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Decision', 'roleplace' ); ?></th>
					</tr></thead>
					<tbody>
						<?php foreach ( array_slice( $rows, 0, 100 ) as $row ) : ?>
							<?php $assignee = $row->assigned_user_id ? get_userdata( (int) $row->assigned_user_id ) : false; ?>
							<tr>
								<th scope="row">
									<strong><?php echo esc_html( $row->character_name ); ?></strong>
									<br><?php echo esc_html( self::description( $row ) ); ?>
									<br><small><?php echo esc_html( $row->created_at . ' UTC' ); ?></small>
								</th>
								<td><?php echo nl2br( esc_html( (string) $row->participant_note ) ); ?></td>
								<td>
									<?php echo esc_html( $assignee ? $assignee->display_name : __( 'Unassigned', 'roleplace' ) ); ?>
									<?php if ( (int) $row->assigned_user_id !== get_current_user_id() ) : ?>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
											<?php self::moderation_fields( $row, $page ); ?>
											<button class="button" name="moderation_action" value="assign"><?php esc_html_e( 'Assign to me', 'roleplace' ); ?></button>
										</form>
									<?php endif; ?>
								</td>
								<td>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<?php self::moderation_fields( $row, $page ); ?>
										<label><?php esc_html_e( 'Public reason shown to the player', 'roleplace' ); ?>
											<textarea class="widefat" name="public_reason" maxlength="500" rows="2" required></textarea>
										</label>
										<label><?php esc_html_e( 'Private moderator note (optional)', 'roleplace' ); ?>
											<textarea class="widefat" name="private_note" maxlength="2000" rows="2"></textarea>
										</label>
										<button class="button button-primary" name="moderation_action" value="approve"><?php esc_html_e( 'Approve', 'roleplace' ); ?></button>
										<button class="button" name="moderation_action" value="reject"><?php esc_html_e( 'Reject', 'roleplace' ); ?></button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
			<?php if ( $page > 1 ) : ?>
				<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $page - 1, $url ) ); ?>"><?php esc_html_e( 'Previous page', 'roleplace' ); ?></a>
			<?php endif; ?>
			<?php if ( $rows && count( $rows ) > 100 ) : ?>
				<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $page + 1, $url ) ); ?>"><?php esc_html_e( 'Next page', 'roleplace' ); ?></a>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function moderation_fields( object $row, int $page ): void {
		self::fields( 'roleplace_character_request_moderate', $row->request_uuid, (int) $row->version );
		echo '<input type="hidden" name="paged" value="' . esc_attr( (string) $page ) . '">';
	}

	private static function queue_notice(): void {
		$code = $_GET['roleplace_result'] ?? '';
		$message = match ( $code ) {
			'assigned' => __( 'The request is assigned to you.', 'roleplace' ),
			'approved' => __( 'Request approved. The character has been updated.', 'roleplace' ),
			'rejected' => __( 'Request rejected. The player can see your reason.', 'roleplace' ),
			'stale' => __( 'The request or character has changed. Check the updated queue before acting again.', 'roleplace' ),
			'name_unavailable' => __( 'That name is unavailable. The request remains open.', 'roleplace' ),
			'pending' => __( 'This action is still processing. Check the queue again shortly.', 'roleplace' ),
			'failed' => __( 'The action could not be confirmed. Check the request and your entries before trying again.', 'roleplace' ),
			default => '',
		};
		if ( '' !== $message ) {
			$class = in_array( $code, array( 'assigned', 'approved', 'rejected' ), true ) ? 'notice-success' : 'notice-warning';
			echo '<div class="notice ' . esc_attr( $class ) . '"><p>' . esc_html( $message ) . '</p></div>';
		}
	}
}
