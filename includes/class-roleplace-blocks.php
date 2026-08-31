<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Blocks {
	private static ?RolePlace_Coordinator $coordinator = null;
	private static int $interaction_instance = 0;

	public static function register_hooks( RolePlace_Coordinator $coordinator ): void {
		self::$coordinator = $coordinator;
		add_action( 'init', array( self::class, 'register' ) );
	}

	public static function register(): void {
		wp_register_script(
			'roleplace-blocks',
			ROLEPLACE_URL . 'assets/blocks.js',
			array( 'wp-blocks', 'wp-element', 'wp-i18n', 'wp-block-editor' ),
			ROLEPLACE_VERSION,
			true
		);
		wp_register_style( 'roleplace', ROLEPLACE_URL . 'assets/roleplace.css', array(), ROLEPLACE_VERSION );

		register_block_type(
			'roleplace/conversation',
			array(
				'api_version'     => 3,
				'editor_script'   => 'roleplace-blocks',
				'style'           => 'roleplace',
				'editor_style'    => 'roleplace',
				'render_callback' => array( self::class, 'conversation' ),
			)
		);
		register_block_type(
			'roleplace/interaction',
			array(
				'api_version'     => 3,
				'editor_script'   => 'roleplace-blocks',
				'style'           => 'roleplace',
				'editor_style'    => 'roleplace',
				'render_callback' => array( self::class, 'interaction' ),
			)
		);
	}

	public static function conversation(): string {
		$result = self::$coordinator ? self::$coordinator->result() : new RolePlace_Result();
		if ( in_array( $result->state, array( 'inert', 'speculative' ), true ) ) {
			return self::inert_markup();
		}
		if ( 'maintenance' === $result->state ) {
			return '<div class="roleplace roleplace--unavailable"><p>' . esc_html__( 'RolePlace is temporarily unavailable while its data is being prepared.', 'roleplace' ) . '</p></div>';
		}
		if ( 'configuration_error' === $result->state ) {
			return current_user_can( 'roleplace_manage_settings' )
				? '<div class="roleplace roleplace--unavailable"><p>' . esc_html__( 'RolePlace is not configured. Assign a published page containing both RolePlace blocks.', 'roleplace' ) . '</p></div>'
				: self::inert_markup();
		}
		if ( 'logged_out' === $result->state || 'ineligible' === $result->state || 'suspended' === $result->state || 'needs_character' === $result->state ) {
			return '<div class="roleplace roleplace-conversation"><p class="roleplace-empty">' . esc_html__( 'The Place waits around you.', 'roleplace' ) . '</p></div>';
		}

		ob_start();
		?>
		<section class="roleplace roleplace-conversation" aria-label="<?php esc_attr_e( 'Conversation', 'roleplace' ); ?>" aria-live="polite">
			<?php if ( empty( $result->messages ) ) : ?>
				<p class="roleplace-empty"><?php esc_html_e( 'For the moment, the Place is quiet.', 'roleplace' ); ?></p>
			<?php else : ?>
				<ol class="roleplace-messages">
					<?php foreach ( $result->messages as $message ) : ?>
						<li class="roleplace-message">
							<strong class="roleplace-message__character"><?php echo esc_html( $message->character_name ); ?></strong>
							<div class="roleplace-message__content">
								<?php if ( null !== $message->action && '' !== $message->action ) : ?>
									<span class="roleplace-message__action"><span class="screen-reader-text"><?php esc_html_e( 'Action:', 'roleplace' ); ?> </span><?php echo nl2br( esc_html( $message->action ) ); ?></span>
								<?php endif; ?>
								<?php if ( null !== $message->dialogue && '' !== $message->dialogue ) : ?>
									<q class="roleplace-message__dialogue"><span class="screen-reader-text"><?php esc_html_e( 'Dialogue:', 'roleplace' ); ?> </span><?php echo nl2br( esc_html( $message->dialogue ) ); ?></q>
								<?php endif; ?>
							</div>
							<?php if ( ! empty( $message->message_uuid ) && is_object( $result->character ) ) : $tables = RolePlace_Installer::tables(); global $wpdb; $place_row = $wpdb->get_row( "SELECT uuid FROM `{$tables['places']}` ORDER BY id ASC LIMIT 1" ); ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="roleplace-report-form">
									<input type="hidden" name="action" value="roleplace_create_report">
									<input type="hidden" name="message_uuid" value="<?php echo esc_attr( $message->message_uuid ); ?>">
									<input type="hidden" name="token" value="<?php echo esc_attr( RolePlace_Reports::delivery_token( $message->message_uuid, (string) $place_row->uuid, (string) $result->character->uuid, get_current_user_id() ) ); ?>">
									<input type="hidden" name="idempotency_uuid" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
									<label><?php esc_html_e( 'Report', 'roleplace' ); ?> <select name="category"><option value="inappropriate_content"><?php esc_html_e( 'Inappropriate content', 'roleplace' ); ?></option><option value="harassment"><?php esc_html_e( 'Harassment', 'roleplace' ); ?></option><option value="spam"><?php esc_html_e( 'Spam', 'roleplace' ); ?></option><option value="other"><?php esc_html_e( 'Other', 'roleplace' ); ?></option></select></label>
									<textarea name="note" maxlength="1000" rows="2" aria-label="<?php esc_attr_e( 'Report note (optional)', 'roleplace' ); ?>"></textarea>
									<?php wp_nonce_field( 'roleplace_create_report', '_roleplace_report_nonce' ); ?><button type="submit"><?php esc_html_e( 'Report', 'roleplace' ); ?></button>
								</form>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ol>
			<?php endif; ?>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	public static function interaction(): string {
		$result = self::$coordinator ? self::$coordinator->result() : new RolePlace_Result();
		++self::$interaction_instance;
		$suffix = '-' . self::$interaction_instance;
		if ( in_array( $result->state, array( 'inert', 'speculative' ), true ) ) {
			return self::inert_markup();
		}
		if ( 'maintenance' === $result->state ) {
			return '<div class="roleplace roleplace--unavailable"><p>' . esc_html__( 'RolePlace is temporarily unavailable while its data is being prepared.', 'roleplace' ) . '</p></div>';
		}
		if ( 'configuration_error' === $result->state ) {
			return current_user_can( 'roleplace_manage_settings' )
				? '<div class="roleplace roleplace--unavailable"><p>' . esc_html__( 'Complete the RolePlace page configuration before entering.', 'roleplace' ) . '</p></div>'
				: self::inert_markup();
		}
		if ( 'logged_out' === $result->state ) {
			return '<div class="roleplace roleplace-interaction"><p><a href="' . esc_url( wp_login_url( get_permalink() ) ) . '">' . esc_html__( 'Log in to enter this Place.', 'roleplace' ) . '</a></p></div>';
		}
		if ( 'ineligible' === $result->state ) {
			return '<div class="roleplace roleplace--unavailable"><p>' . esc_html__( 'Your account is not currently eligible to participate here.', 'roleplace' ) . '</p></div>';
		}
		if ( 'suspended' === $result->state ) {
			$expiry = '' !== $result->suspension_expires_at ? ' ' . sprintf( __( 'This suspension is scheduled to end at %s UTC.', 'roleplace' ), $result->suspension_expires_at ) : '';
			return '<div class="roleplace roleplace--unavailable"><p>' . esc_html__( 'Your participation is suspended.', 'roleplace' ) . '</p><p>' . esc_html( $result->suspension_reason . $expiry ) . '</p></div>';
		}

		ob_start();
		?>
		<section class="roleplace roleplace-interaction" aria-label="<?php esc_attr_e( 'Interaction', 'roleplace' ); ?>">
			<?php foreach ( $result->errors as $error ) : ?>
				<p class="roleplace-feedback roleplace-feedback--error" role="alert"><?php echo esc_html( $error ); ?></p>
			<?php endforeach; ?>
			<?php if ( $result->notice ) : ?>
				<p class="roleplace-feedback roleplace-feedback--success"><?php echo esc_html( $result->notice ); ?></p>
			<?php endif; ?>

			<?php if ( 'needs_character' === $result->state || null === $result->character ) : ?>
				<form method="post" class="roleplace-form roleplace-character-form">
					<input type="hidden" name="roleplace_action" value="create_character">
					<?php wp_nonce_field( 'roleplace_create_character', '_roleplace_character_nonce' ); ?>
					<p>
						<label for="roleplace-character-name<?php echo esc_attr( $suffix ); ?>"><?php esc_html_e( 'Character Name', 'roleplace' ); ?></label>
						<input id="roleplace-character-name<?php echo esc_attr( $suffix ); ?>" name="roleplace_character_name" type="text" value="<?php echo esc_attr( $result->character_name ); ?>" maxlength="80" required autocomplete="off">
					</p>
					<button type="submit"><?php esc_html_e( 'Enter the Place', 'roleplace' ); ?></button>
				</form>
			<?php else : ?>
				<form method="post" class="roleplace-form roleplace-message-form">
					<input type="hidden" name="roleplace_action" value="interact">
					<input type="hidden" name="roleplace_submission_uuid" value="<?php echo esc_attr( $result->submission_uuid ); ?>">
					<?php wp_nonce_field( 'roleplace_interact', '_roleplace_interaction_nonce' ); ?>
					<p>
						<label for="roleplace-action<?php echo esc_attr( $suffix ); ?>"><?php esc_html_e( 'Action', 'roleplace' ); ?></label>
						<textarea id="roleplace-action<?php echo esc_attr( $suffix ); ?>" name="roleplace_action_text" maxlength="<?php echo esc_attr( (string) apply_filters( 'roleplace_action_max_length', ROLEPLACE_ACTION_MAX_LENGTH ) ); ?>" rows="3"><?php echo esc_textarea( $result->action ); ?></textarea>
					</p>
					<p>
						<label for="roleplace-dialogue<?php echo esc_attr( $suffix ); ?>"><?php esc_html_e( 'Dialogue', 'roleplace' ); ?></label>
						<textarea id="roleplace-dialogue<?php echo esc_attr( $suffix ); ?>" name="roleplace_dialogue_text" maxlength="<?php echo esc_attr( (string) apply_filters( 'roleplace_dialogue_max_length', ROLEPLACE_DIALOGUE_MAX_LENGTH ) ); ?>" rows="3"><?php echo esc_textarea( $result->dialogue ); ?></textarea>
					</p>
					<button type="submit"><?php esc_html_e( 'Continue', 'roleplace' ); ?></button>
				</form>
				<?php echo self::character_request_forms( $result->character ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php endif; ?>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	private static function inert_markup(): string {
		return current_user_can( 'roleplace_manage_settings' )
			? '<div class="roleplace roleplace--inert"><p>' . esc_html__( 'This RolePlace block is inert here. Only the configured published Place page can advance conversation.', 'roleplace' ) . '</p></div>'
			: '';
	}

	private static function character_request_forms( object $character ): string {
		global $wpdb;
		$table = RolePlace_Installer::tables()['character_requests'];
		$open = $wpdb->get_results( $wpdb->prepare( "SELECT request_uuid, request_type, requested_name, version FROM `$table` WHERE character_id = %d AND status = 'open' ORDER BY created_at ASC, id ASC", $character->id ) );
		ob_start();
		?>
		<details class="roleplace-character-requests"><summary><?php esc_html_e( 'Character changes', 'roleplace' ); ?></summary>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="roleplace-form">
				<input type="hidden" name="action" value="roleplace_character_request"><input type="hidden" name="request_uuid" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>"><input type="hidden" name="command_uuid" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>"><?php wp_nonce_field( 'roleplace_character_request' ); ?>
				<p><label><?php esc_html_e( 'Request type', 'roleplace' ); ?> <select name="request_type"><option value="rename"><?php esc_html_e( 'Rename', 'roleplace' ); ?></option><option value="retire"><?php esc_html_e( 'Retire', 'roleplace' ); ?></option></select></label></p>
				<p><label><?php esc_html_e( 'Requested name (for rename)', 'roleplace' ); ?> <input name="requested_name" maxlength="80"></label></p>
				<p><label><?php esc_html_e( 'Note to the Host', 'roleplace' ); ?><br><textarea name="participant_note" maxlength="1000" rows="2"></textarea></label></p>
				<button type="submit"><?php esc_html_e( 'Submit request', 'roleplace' ); ?></button>
			</form>
			<?php foreach ( (array) $open as $request ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="roleplace_character_request_cancel"><input type="hidden" name="request_uuid" value="<?php echo esc_attr( $request->request_uuid ); ?>"><input type="hidden" name="expected_version" value="<?php echo esc_attr( (string) $request->version ); ?>"><input type="hidden" name="command_uuid" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>"><?php wp_nonce_field( 'roleplace_character_request_cancel' ); ?><button type="submit"><?php echo esc_html( sprintf( __( 'Cancel %s request', 'roleplace' ), $request->request_type ) ); ?></button></form><?php endforeach; ?>
		</details>
		<?php
		return (string) ob_get_clean();
	}
}
