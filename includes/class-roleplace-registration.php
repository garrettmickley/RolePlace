<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Registration {
	public const ACKNOWLEDGEMENT_FIELD = 'roleplace_age_policy_acknowledgement';

	public static function register(): void {
		add_action( 'register_form', array( self::class, 'render_acknowledgement' ) );
		add_filter( 'registration_errors', array( self::class, 'validate_acknowledgement' ), 10, 3 );
	}

	public static function render_acknowledgement(): void {
		if ( ! RolePlace_Settings::requires_age_policy_acknowledgement() ) {
			return;
		}

		$privacy_policy_url = get_privacy_policy_url();
		$checked            = isset( $_POST[ self::ACKNOWLEDGEMENT_FIELD ] ) && '1' === wp_unslash( $_POST[ self::ACKNOWLEDGEMENT_FIELD ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WordPress validates the native registration request.
		?>
		<p class="roleplace-registration-acknowledgement">
			<label for="<?php echo esc_attr( self::ACKNOWLEDGEMENT_FIELD ); ?>">
				<input type="checkbox" name="<?php echo esc_attr( self::ACKNOWLEDGEMENT_FIELD ); ?>" id="<?php echo esc_attr( self::ACKNOWLEDGEMENT_FIELD ); ?>" value="1" <?php checked( $checked ); ?> required>
				<?php
				if ( $privacy_policy_url ) {
					printf(
						wp_kses_post( __( 'I am at least 18 years old and agree to this site\'s <a href="%s" target="_blank" rel="noopener noreferrer">Privacy Policy</a>.', 'roleplace' ) ),
						esc_url( $privacy_policy_url )
					);
				} else {
					esc_html_e( 'I am at least 18 years old and agree to this site\'s policies.', 'roleplace' );
				}
				?>
			</label>
		</p>
		<?php
	}

	public static function validate_acknowledgement( WP_Error $errors, string $sanitized_user_login, string $user_email ): WP_Error {
		$acknowledged = isset( $_POST[ self::ACKNOWLEDGEMENT_FIELD ] ) && '1' === wp_unslash( $_POST[ self::ACKNOWLEDGEMENT_FIELD ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WordPress validates the native registration request.
		if ( RolePlace_Settings::requires_age_policy_acknowledgement() && ! $acknowledged ) {
			$errors->add( 'roleplace_age_policy_required', __( '<strong>Error:</strong> You must confirm that you are at least 18 years old and agree to the site policies.', 'roleplace' ) );
		}

		return $errors;
	}
}
