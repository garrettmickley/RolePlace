<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Authorization {
	public static function beta_enabled(): bool {
		return RolePlace_Migration::beta_writes_enabled();
	}

	public static function can_participate(): bool {
		if ( ! self::beta_enabled() || ! is_user_logged_in() || ! current_user_can( 'roleplace_participate' ) ) {
			return false;
		}
		// Only a confirmed absence of a suspension permits participation.
		if ( null !== RolePlace_Suspensions::effective_for_user( get_current_user_id() ) ) {
			return false;
		}
		return (bool) apply_filters( 'roleplace_user_can_participate', true, wp_get_current_user() );
	}

	public static function can_moderate(): bool {
		return self::beta_enabled() && is_user_logged_in() && current_user_can( 'roleplace_moderate' );
	}

	public static function can_manage_settings(): bool {
		return is_user_logged_in() && current_user_can( 'roleplace_manage_settings' );
	}

	public static function feature_enabled( string $feature ): bool {
		$features = array( 'archive', 'reports', 'suspensions', 'privacy' );
		return in_array( $feature, $features, true ) && self::beta_enabled();
	}
}
