<?php

defined( 'ABSPATH' ) || exit;

/** Shared controls on the private moderation screens. */
final class RolePlace_Moderation {
	public static function message( object $row, int $words ): void {
		if ( ! RolePlace_Authorization::can_moderate() ) {
			return;
		}
		$action = (string) $row->action;
		$dialogue = (string) $row->dialogue;
		// Bound unbroken text too. Only the summary is shortened.
		$preview = wp_html_excerpt( wp_trim_words( trim( "$action $dialogue" ), $words ), 240, '…' );
		?>
		<details class="roleplace-moderation-message" style="overflow-wrap:anywhere">
			<summary><strong><?php esc_html_e( 'Full message', 'roleplace' ); ?></strong> <?php echo esc_html( $preview ); ?></summary>
			<?php if ( '' !== $action ) : ?>
				<p><strong><?php esc_html_e( 'Action', 'roleplace' ); ?></strong><br><?php echo nl2br( esc_html( $action ) ); ?></p>
			<?php endif; ?>
			<?php if ( '' !== $dialogue ) : ?>
				<p><strong><?php esc_html_e( 'Dialogue', 'roleplace' ); ?></strong><br><?php echo nl2br( esc_html( $dialogue ) ); ?></p>
			<?php endif; ?>
		</details>
		<?php
	}

	/** Only pre-defined outcomes can appear in a redirect or in a notice. */
	public static function redirect( string $screen, array|false $result ): void {
		$code = $result['code'] ?? $result['command']->result_code ?? '';
		$outcome = match ( $result['state'] ?? '' ) {
			'completed' => isset( self::successes( $screen )[ $code ] )
				? ( isset( $result['command'] ) ? 'duplicate' : $code ) : 'failed',
			'pending' => 'pending',
			'failed' => match ( $code ) {
				'stale_character', 'stale_message', 'stale_report', 'stale_suspension' => 'stale',
				'name_unavailable', 'active_suspension' => $code,
				default => 'failed',
			},
			default => 'failed',
		};
		wp_safe_redirect( add_query_arg( 'roleplace_result', $outcome, admin_url( 'admin.php?page=roleplace-' . $screen ) ) );
		exit;
	}

	private static function successes( string $screen ): array {
		return match ( $screen ) {
			'archive' => array(
				'message.hidden' => __( 'Message hidden from future conversation.', 'roleplace' ),
				'message.restored' => __( 'Message restored.', 'roleplace' ),
				'already_hidden' => __( 'The message was already hidden.', 'roleplace' ),
				'already_visible' => __( 'The message was already visible.', 'roleplace' ),
			),
			'reports' => array(
				'report.assigned' => __( 'Report assigned to you.', 'roleplace' ),
				'report.resolved' => __( 'Report resolved.', 'roleplace' ),
				'report.dismissed' => __( 'Report dismissed.', 'roleplace' ),
			),
			'characters' => array(
				'character.renamed' => __( 'Character renamed.', 'roleplace' ),
				'character.retired' => __( 'Character retired. Any open requests have been cancelled.', 'roleplace' ),
			),
			'suspensions' => array(
				'suspension.created' => __( 'Participant suspended.', 'roleplace' ),
				'suspension.lifted' => __( 'Suspension lifted.', 'roleplace' ),
			),
			default => array(),
		};
	}

	public static function notice( string $screen ): void {
		$code = $_GET['roleplace_result'] ?? '';
		if ( ! is_string( $code ) || '' === $code ) {
			return;
		}
		$successes = self::successes( $screen );
		[ $class, $message ] = match ( $code ) {
			'duplicate' => array( 'info', __( 'This submission was already processed. No new change was made.', 'roleplace' ) ),
			'pending' => array( 'info', __( 'This action is still processing. Check the current status before trying again.', 'roleplace' ) ),
			'stale' => array( 'warning', __( 'The record changed while you were reviewing it. Check its current status before trying again.', 'roleplace' ) ),
			'name_unavailable' => array( 'warning', 'characters' === $screen ? __( 'That name is unavailable. Choose a different name.', 'roleplace' ) : '' ),
			'active_suspension' => array( 'warning', 'suspensions' === $screen ? __( 'This participant already has an active suspension.', 'roleplace' ) : '' ),
			'failed' => array( 'error', __( 'The change could not be confirmed. Check the record and your entries before trying again.', 'roleplace' ) ),
			default => array( 'success', $successes[ $code ] ?? '' ),
		};
		if ( '' !== $message ) {
			echo '<div class="notice notice-' . esc_attr( $class ) . '"><p>' . esc_html( $message ) . '</p></div>';
		}
	}
}
