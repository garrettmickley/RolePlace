<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Migration {
	public const TARGET_OPTION     = 'roleplace_migration_target';
	public const STATUS_OPTION     = 'roleplace_migration_status';
	public const STAGE_OPTION      = 'roleplace_migration_stage';
	public const ERROR_OPTION      = 'roleplace_migration_error';
	public const STARTED_OPTION    = 'roleplace_migration_started_at';
	public const UPDATED_OPTION    = 'roleplace_migration_updated_at';
	public const WRITES_OPTION     = 'roleplace_beta_writes_enabled';
	public const LOCK_OPTION       = 'roleplace_migration_lock';
	private const LOCK_TTL_SECONDS = 300;

	public static function is_complete(): bool {
		return 'complete' === get_option( self::STATUS_OPTION )
			&& ROLEPLACE_SCHEMA_VERSION === (string) get_option( 'roleplace_schema_version' );
	}

	public static function beta_writes_enabled(): bool {
		return self::is_complete() && '1' === (string) get_option( self::WRITES_OPTION, '0' );
	}

	public static function run(): void {
		if ( self::is_complete() ) {
			// Earlier activations could leave a completed install marked as upgrading.
			if ( 'upgrading' === get_option( RolePlace_Installer::STATUS_OPTION ) && self::beta_writes_enabled() ) {
				update_option( RolePlace_Installer::STATUS_OPTION, 'ready', false );
			}
			return;
		}

		$owner = wp_generate_uuid4();
		if ( ! self::claim_lock( $owner ) ) {
			return;
		}

		try {
			self::start();
			foreach ( self::stages() as $stage => $callbacks ) {
				if ( ! self::verify_stage( $callbacks ) ) {
					call_user_func( $callbacks['apply'] );
				}
				if ( ! self::verify_stage( $callbacks ) ) {
					throw new RuntimeException( sprintf( 'Migration stage %s did not pass verification.', $stage ) );
				}
				update_option( self::STAGE_OPTION, $stage, false );
				update_option( self::UPDATED_OPTION, gmdate( 'Y-m-d H:i:s' ), false );
				self::refresh_lock( $owner );
			}

			if ( ! RolePlace_Installer::verify_schema() ) {
				throw new RuntimeException( 'The completed RolePlace schema did not pass final verification.' );
			}
			RolePlace_Installer::grant_capabilities();
			update_option( 'roleplace_schema_version', ROLEPLACE_SCHEMA_VERSION, false );
			update_option( self::STATUS_OPTION, 'complete', false );
			update_option( self::WRITES_OPTION, '1', false );
			delete_option( self::ERROR_OPTION );
			delete_option( RolePlace_Installer::ERROR_OPTION );
			update_option( RolePlace_Installer::STATUS_OPTION, 'ready', false );
		} catch ( Throwable $error ) {
			update_option( self::STATUS_OPTION, 'failed', false );
			update_option( self::WRITES_OPTION, '0', false );
			update_option( self::ERROR_OPTION, sanitize_text_field( $error->getMessage() ), false );
			update_option( RolePlace_Installer::STATUS_OPTION, 'failed', false );
			update_option( RolePlace_Installer::ERROR_OPTION, sanitize_text_field( $error->getMessage() ), false );
			throw $error;
		} finally {
			self::release_lock( $owner );
		}
	}

	private static function stages(): array {
		return array(
			'00_alpha_schema' => array(
				'apply'  => array( 'RolePlace_Installer', 'install_alpha_schema' ),
				'verify' => array( 'RolePlace_Installer', 'verify_alpha_schema' ),
			),
			'10_beta_additive_schema' => array(
				'apply'  => array( 'RolePlace_Installer', 'install_beta_additive_schema' ),
				'verify' => array( 'RolePlace_Installer', 'verify_beta_additive_schema' ),
			),
			'20_message_uuid_backfill' => array(
				'apply'  => array( 'RolePlace_Installer', 'backfill_message_uuids' ),
				'verify' => array( 'RolePlace_Installer', 'verify_message_uuids' ),
			),
			'30_character_lifecycle_backfill' => array(
				'apply'  => array( 'RolePlace_Installer', 'backfill_character_lifecycle' ),
				'verify' => array( 'RolePlace_Installer', 'verify_character_lifecycle' ),
			),
			'35_active_character_constraint_swap' => array(
				'apply'  => array( 'RolePlace_Installer', 'swap_character_constraint' ),
				'verify' => array( 'RolePlace_Installer', 'verify_character_constraint' ),
			),
			'40_workflow_backfills' => array(
				'apply'  => array( 'RolePlace_Installer', 'backfill_workflow_guards' ),
				'verify' => array( 'RolePlace_Installer', 'verify_workflow_guards' ),
			),
			'45_supporting_indexes' => array(
				'apply'  => array( 'RolePlace_Installer', 'install_beta_indexes' ),
				'verify' => array( 'RolePlace_Installer', 'verify_beta_indexes' ),
			),
		);
	}

	private static function verify_stage( array $callbacks ): bool {
		return true === call_user_func( $callbacks['verify'] );
	}

	private static function start(): void {
		$now = gmdate( 'Y-m-d H:i:s' );
		update_option( RolePlace_Installer::STATUS_OPTION, 'upgrading', false );
		update_option( self::TARGET_OPTION, ROLEPLACE_SCHEMA_VERSION, false );
		update_option( self::STATUS_OPTION, 'running', false );
		update_option( self::WRITES_OPTION, '0', false );
		if ( ! get_option( self::STARTED_OPTION ) ) {
			update_option( self::STARTED_OPTION, $now, false );
		}
		update_option( self::UPDATED_OPTION, $now, false );
	}

	private static function claim_lock( string $owner ): bool {
		$now  = time();
		$lock = array( 'owner' => $owner, 'expires' => $now + self::LOCK_TTL_SECONDS );
		if ( add_option( self::LOCK_OPTION, $lock, '', false ) ) {
			return true;
		}

		$current = get_option( self::LOCK_OPTION );
		if ( ! is_array( $current ) || (int) ( $current['expires'] ?? 0 ) >= $now ) {
			return false;
		}
		delete_option( self::LOCK_OPTION );
		return add_option( self::LOCK_OPTION, $lock, '', false );
	}

	private static function refresh_lock( string $owner ): void {
		$current = get_option( self::LOCK_OPTION );
		if ( ! is_array( $current ) || ( $current['owner'] ?? '' ) !== $owner ) {
			throw new RuntimeException( 'The RolePlace migration lock was lost.' );
		}
		$current['expires'] = time() + self::LOCK_TTL_SECONDS;
		update_option( self::LOCK_OPTION, $current, false );
	}

	private static function release_lock( string $owner ): void {
		$current = get_option( self::LOCK_OPTION );
		if ( is_array( $current ) && ( $current['owner'] ?? '' ) === $owner ) {
			delete_option( self::LOCK_OPTION );
		}
	}
}
