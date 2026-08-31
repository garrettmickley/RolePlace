<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Installer {
	public const STATUS_OPTION = 'roleplace_install_status';
	public const ERROR_OPTION  = 'roleplace_install_error';

	public static function tables(): array {
		global $wpdb;
		return array(
			'places'     => $wpdb->prefix . 'roleplace_places',
			'characters' => $wpdb->prefix . 'roleplace_characters',
			'messages'   => $wpdb->prefix . 'roleplace_messages',
			'presence'   => $wpdb->prefix . 'roleplace_presence',
		);
	}

	public static function activate(): void {
		update_option( self::STATUS_OPTION, 'upgrading', false );
		delete_option( self::ERROR_OPTION );

		try {
			RolePlace_Migration::run();
		} catch ( Throwable $error ) {
			$message = sanitize_text_field( $error->getMessage() );
			update_option( self::STATUS_OPTION, 'failed', false );
			update_option( self::ERROR_OPTION, $message, false );
			deactivate_plugins( plugin_basename( ROLEPLACE_FILE ), true );
			wp_die(
				esc_html( sprintf( __( 'RolePlace could not be activated: %s', 'roleplace' ), $message ) ),
				esc_html__( 'RolePlace database requirement not met', 'roleplace' ),
				array( 'back_link' => true )
			);
		}
	}

	public static function deactivate(): void {
		// Deactivation intentionally preserves all RolePlace data and capabilities.
	}

	public static function is_ready(): bool {
		return 'ready' === get_option( self::STATUS_OPTION ) && RolePlace_Migration::is_complete();
	}

	public static function maybe_upgrade(): void {
		if ( self::is_ready() ) {
			return;
		}
		try {
			RolePlace_Migration::run();
		} catch ( Throwable $error ) {
			update_option( self::STATUS_OPTION, 'failed', false );
			update_option( self::ERROR_OPTION, sanitize_text_field( $error->getMessage() ), false );
		}
	}

	public static function install_alpha_schema(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$tables  = self::tables();
		foreach ( $tables as $table ) {
			if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
				throw new RuntimeException( 'A RolePlace table name is not safe to use.' );
			}
		}
		$collate = $wpdb->get_charset_collate();
		$sql     = array(
			"CREATE TABLE {$tables['places']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				next_message_sequence bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY place_uuid (uuid)
			) $collate ENGINE=InnoDB;",
			"CREATE TABLE {$tables['characters']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				name varchar(80) NOT NULL,
				name_key varchar(191) NOT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY character_uuid (uuid),
				UNIQUE KEY character_user (user_id),
				UNIQUE KEY character_name_key (name_key)
			) $collate ENGINE=InnoDB;",
			"CREATE TABLE {$tables['messages']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				place_id bigint(20) unsigned NOT NULL,
				sequence bigint(20) unsigned NOT NULL,
				character_id bigint(20) unsigned NOT NULL,
				character_name varchar(80) NOT NULL,
				submission_uuid char(36) NOT NULL,
				action text NULL,
				dialogue text NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY place_sequence (place_id,sequence),
				UNIQUE KEY place_character_submission (place_id,character_id,submission_uuid),
				KEY place_arrival (place_id,created_at,sequence)
			) $collate ENGINE=InnoDB;",
			"CREATE TABLE {$tables['presence']} (
				place_id bigint(20) unsigned NOT NULL,
				character_id bigint(20) unsigned NOT NULL,
				last_seen_sequence bigint(20) unsigned NOT NULL DEFAULT 0,
				first_entered_at datetime NOT NULL,
				last_looked_at datetime NOT NULL,
				last_spoke_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (place_id,character_id)
			) $collate ENGINE=InnoDB;",
		);

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}

		foreach ( $tables as $table ) {
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
			if ( false === $engine || null === $engine ) {
				throw new RuntimeException( sprintf( 'Required table %s was not created.', $table ) );
			}
			if ( 'innodb' !== strtolower( (string) $engine ) ) {
				// Table names come only from self::tables(), never request input.
				if ( false === $wpdb->query( "ALTER TABLE `$table` ENGINE=InnoDB" ) ) {
					throw new RuntimeException( sprintf( 'Could not convert %s to InnoDB.', $table ) );
				}
				$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
				if ( 'innodb' !== strtolower( (string) $engine ) ) {
					throw new RuntimeException( sprintf( 'Table %s is not using InnoDB.', $table ) );
				}
			}
		}

		self::probe_transactions( $tables['places'] );
		self::ensure_place( $tables['places'] );
	}

	public static function verify_schema(): bool {
		global $wpdb;
		$required = array(
			'places'     => array( 'PRIMARY', 'place_uuid' ),
			'characters' => array( 'PRIMARY', 'character_uuid', 'character_user', 'character_name_key' ),
			'messages'   => array( 'PRIMARY', 'place_sequence', 'place_character_submission', 'place_arrival' ),
			'presence'   => array( 'PRIMARY' ),
		);
		foreach ( self::tables() as $key => $table ) {
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
			if ( 'innodb' !== strtolower( (string) $engine ) ) {
				return false;
			}
			$indexes = $wpdb->get_col( "SHOW INDEX FROM `$table`", 2 );
			foreach ( $required[ $key ] as $index ) {
				if ( ! in_array( $index, $indexes, true ) ) {
					return false;
				}
			}
		}
		return true;
	}

	private static function probe_transactions( string $table ): void {
		global $wpdb;
		$rolled = wp_generate_uuid4();
		$kept   = wp_generate_uuid4();
		$now    = gmdate( 'Y-m-d H:i:s' );

		$cleanup = static function () use ( $wpdb, $table, $rolled, $kept ): void {
			$wpdb->query( $wpdb->prepare( "DELETE FROM `$table` WHERE uuid IN (%s, %s)", $rolled, $kept ) );
		};

		try {
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				throw new RuntimeException( 'The database refused to start a transaction.' );
			}
			if ( 1 !== $wpdb->insert( $table, array( 'uuid' => $rolled, 'next_message_sequence' => 0, 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%d', '%s', '%s' ) ) ) {
				throw new RuntimeException( 'The transaction rollback probe could not write.' );
			}
			if ( false === $wpdb->query( 'ROLLBACK' ) || null !== $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `$table` WHERE uuid = %s", $rolled ) ) ) {
				throw new RuntimeException( 'The database did not roll back an InnoDB write.' );
			}

			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				throw new RuntimeException( 'The database refused the commit probe transaction.' );
			}
			if ( 1 !== $wpdb->insert( $table, array( 'uuid' => $kept, 'next_message_sequence' => 0, 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%d', '%s', '%s' ) ) ) {
				throw new RuntimeException( 'The transaction commit probe could not write.' );
			}
			if ( false === $wpdb->query( 'COMMIT' ) || null === $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `$table` WHERE uuid = %s", $kept ) ) ) {
				throw new RuntimeException( 'The database did not commit an InnoDB write.' );
			}
		} finally {
			$wpdb->query( 'ROLLBACK' );
			$cleanup();
			$remaining = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$table` WHERE uuid IN (%s, %s)", $rolled, $kept ) );
			if ( 0 !== (int) $remaining ) {
				throw new RuntimeException( 'The RolePlace transaction probe could not clean up its rows.' );
			}
		}
	}

	private static function ensure_place( string $table ): void {
		global $wpdb;
		$count = $wpdb->get_var( "SELECT COUNT(*) FROM `$table`" );
		if ( false === $count || null === $count ) {
			throw new RuntimeException( 'Could not inspect the RolePlace Place row.' );
		}
		if ( 0 === (int) $count ) {
			$now = gmdate( 'Y-m-d H:i:s' );
			if ( 1 !== $wpdb->insert( $table, array( 'uuid' => wp_generate_uuid4(), 'next_message_sequence' => 0, 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%d', '%s', '%s' ) ) ) {
				throw new RuntimeException( 'Could not create the RolePlace Place row.' );
			}
		}
		if ( 1 !== (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$table`" ) ) {
			throw new RuntimeException( 'RolePlace requires exactly one Place row during alpha.' );
		}
	}

	public static function grant_capabilities(): void {
		foreach ( array( 'subscriber', 'contributor', 'author', 'editor', 'administrator' ) as $role_name ) {
			$role = get_role( $role_name );
			if ( $role && $role->has_cap( 'read' ) ) {
				$role->add_cap( 'roleplace_participate' );
			}
		}
		$administrator = get_role( 'administrator' );
		if ( $administrator ) {
			$administrator->add_cap( 'roleplace_manage_settings' );
		}
	}
}
