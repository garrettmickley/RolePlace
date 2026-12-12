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
}
