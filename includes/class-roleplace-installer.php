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
			'user_guards' => $wpdb->prefix . 'roleplace_user_guards',
			'name_history' => $wpdb->prefix . 'roleplace_character_name_history',
			'character_requests' => $wpdb->prefix . 'roleplace_character_requests',
			'reports'     => $wpdb->prefix . 'roleplace_reports',
			'suspensions' => $wpdb->prefix . 'roleplace_suspensions',
			'commands'    => $wpdb->prefix . 'roleplace_commands',
			'audit_events' => $wpdb->prefix . 'roleplace_audit_events',
		);
	}

	public static function alpha_tables(): array {
		return array_intersect_key( self::tables(), array_flip( array( 'places', 'characters', 'messages', 'presence' ) ) );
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

		$tables  = self::alpha_tables();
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

	public static function install_beta_additive_schema(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$tables  = self::tables();
		$collate = $wpdb->get_charset_collate();
		$sql     = array(
			"CREATE TABLE {$tables['characters']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				user_id bigint(20) unsigned NULL,
				active_user_id bigint(20) unsigned NULL,
				name varchar(80) NOT NULL,
				name_key varchar(191) NOT NULL,
				status varchar(16) NOT NULL DEFAULT 'active',
				version bigint(20) unsigned NOT NULL DEFAULT 1,
				retired_at datetime NULL DEFAULT NULL,
				anonymized_at datetime NULL DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY character_uuid (uuid),
				UNIQUE KEY character_user (user_id),
				UNIQUE KEY character_name_key (name_key)
			) $collate ENGINE=InnoDB;",
			"CREATE TABLE {$tables['messages']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				message_uuid char(36) NULL DEFAULT NULL,
				place_id bigint(20) unsigned NOT NULL,
				sequence bigint(20) unsigned NOT NULL,
				character_id bigint(20) unsigned NOT NULL,
				character_name varchar(80) NOT NULL,
				submission_uuid char(36) NOT NULL,
				action text NULL,
				dialogue text NULL,
				visibility varchar(16) NOT NULL DEFAULT 'visible',
				visibility_version bigint(20) unsigned NOT NULL DEFAULT 1,
				hidden_at datetime NULL DEFAULT NULL,
				hidden_by_user_id bigint(20) unsigned NULL DEFAULT NULL,
				visibility_public_reason varchar(500) NULL DEFAULT NULL,
				visibility_private_note varchar(2000) NULL DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY place_sequence (place_id,sequence),
				UNIQUE KEY place_character_submission (place_id,character_id,submission_uuid),
				KEY place_arrival (place_id,created_at,sequence)
			) $collate ENGINE=InnoDB;",
			"CREATE TABLE {$tables['user_guards']} (
				user_id bigint(20) unsigned NOT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (user_id)
			) $collate ENGINE=InnoDB;",
			"CREATE TABLE {$tables['name_history']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				character_id bigint(20) unsigned NOT NULL,
				history_version bigint(20) unsigned NOT NULL,
				current_guard tinyint unsigned NULL DEFAULT NULL,
				name varchar(80) NOT NULL,
				name_key varchar(191) NOT NULL,
				valid_from datetime NOT NULL,
				valid_until datetime NULL DEFAULT NULL,
				changed_by_user_id bigint(20) unsigned NULL DEFAULT NULL,
				change_source varchar(24) NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id)
			) $collate ENGINE=InnoDB;",
			"CREATE TABLE {$tables['character_requests']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				request_uuid char(36) NOT NULL,
				creation_idempotency_uuid char(36) NOT NULL,
				place_id bigint(20) unsigned NOT NULL,
				character_id bigint(20) unsigned NOT NULL,
				requesting_user_id bigint(20) unsigned NULL DEFAULT NULL,
				request_type varchar(16) NOT NULL,
				requested_name varchar(80) NULL DEFAULT NULL,
				requested_name_key varchar(191) NULL DEFAULT NULL,
				participant_note varchar(1000) NULL DEFAULT NULL,
				status varchar(16) NOT NULL DEFAULT 'open',
				open_guard tinyint unsigned NULL DEFAULT 1,
				version bigint(20) unsigned NOT NULL DEFAULT 1,
				assigned_user_id bigint(20) unsigned NULL DEFAULT NULL,
				public_reason varchar(500) NULL DEFAULT NULL,
				private_note varchar(2000) NULL DEFAULT NULL,
				resolved_by_user_id bigint(20) unsigned NULL DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				resolved_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (id)
			) $collate ENGINE=InnoDB;",
			"CREATE TABLE {$tables['reports']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				report_uuid char(36) NOT NULL,
				creation_idempotency_uuid char(36) NOT NULL,
				place_id bigint(20) unsigned NOT NULL,
				message_id bigint(20) unsigned NOT NULL,
				message_uuid char(36) NOT NULL,
				message_visibility_at_report varchar(16) NOT NULL,
				reporting_user_id bigint(20) unsigned NULL DEFAULT NULL,
				reporting_character_id bigint(20) unsigned NOT NULL,
				category varchar(32) NOT NULL,
				participant_note varchar(1000) NULL DEFAULT NULL,
				status varchar(16) NOT NULL DEFAULT 'open',
				open_guard tinyint unsigned NULL DEFAULT 1,
				version bigint(20) unsigned NOT NULL DEFAULT 1,
				assigned_user_id bigint(20) unsigned NULL DEFAULT NULL,
				resolution_action varchar(32) NULL DEFAULT NULL,
				public_reason varchar(500) NULL DEFAULT NULL,
				private_note varchar(2000) NULL DEFAULT NULL,
				resolved_by_user_id bigint(20) unsigned NULL DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				resolved_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (id)
			) $collate ENGINE=InnoDB;",
			"CREATE TABLE {$tables['suspensions']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				suspension_uuid char(36) NOT NULL,
				place_id bigint(20) unsigned NOT NULL,
				user_id bigint(20) unsigned NULL DEFAULT NULL,
				active_user_guard bigint(20) unsigned NULL DEFAULT NULL,
				status varchar(16) NOT NULL DEFAULT 'active',
				version bigint(20) unsigned NOT NULL DEFAULT 1,
				public_reason varchar(500) NOT NULL,
				private_note varchar(2000) NULL DEFAULT NULL,
				starts_at datetime NOT NULL,
				expires_at datetime NULL DEFAULT NULL,
				created_by_user_id bigint(20) unsigned NULL DEFAULT NULL,
				resolved_by_user_id bigint(20) unsigned NULL DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				resolved_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (id)
			) $collate ENGINE=InnoDB;",
			"CREATE TABLE {$tables['commands']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				command_uuid char(36) NOT NULL,
				place_id bigint(20) unsigned NOT NULL,
				actor_user_id bigint(20) unsigned NULL DEFAULT NULL,
				actor_character_id bigint(20) unsigned NULL DEFAULT NULL,
				command_type varchar(64) NOT NULL,
				target_type varchar(32) NOT NULL,
				target_uuid char(36) NOT NULL,
				status varchar(16) NOT NULL DEFAULT 'pending',
				attempt_count int unsigned NOT NULL DEFAULT 0,
				lease_uuid char(36) NULL DEFAULT NULL,
				lease_expires_at datetime NULL DEFAULT NULL,
				last_error_code varchar(64) NULL DEFAULT NULL,
				result_code varchar(64) NULL DEFAULT NULL,
				result_subject_type varchar(32) NULL DEFAULT NULL,
				result_subject_uuid char(36) NULL DEFAULT NULL,
				result_version bigint(20) unsigned NULL DEFAULT NULL,
				result_payload text NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				completed_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (id)
			) $collate ENGINE=InnoDB;",
			"CREATE TABLE {$tables['audit_events']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				event_uuid char(36) NOT NULL,
				command_uuid char(36) NULL DEFAULT NULL,
				place_id bigint(20) unsigned NOT NULL,
				actor_user_id bigint(20) unsigned NULL DEFAULT NULL,
				actor_label varchar(191) NULL DEFAULT NULL,
				actor_type varchar(16) NOT NULL,
				subject_type varchar(32) NOT NULL,
				subject_id bigint(20) unsigned NULL DEFAULT NULL,
				subject_uuid char(36) NULL DEFAULT NULL,
				subject_user_id bigint(20) unsigned NULL DEFAULT NULL,
				event_type varchar(64) NOT NULL,
				public_reason varchar(500) NULL DEFAULT NULL,
				private_note varchar(2000) NULL DEFAULT NULL,
				before_state text NULL,
				after_state text NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id)
			) $collate ENGINE=InnoDB;",
		);

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}
	}

	public static function verify_beta_additive_schema(): bool {
		global $wpdb;
		$required_columns = array(
			'characters' => array( 'active_user_id', 'status', 'version', 'retired_at', 'anonymized_at' ),
			'messages'   => array( 'message_uuid', 'visibility', 'visibility_version', 'hidden_at', 'hidden_by_user_id', 'visibility_public_reason', 'visibility_private_note', 'updated_at' ),
		);
		foreach ( $required_columns as $key => $columns ) {
			$actual = $wpdb->get_col( "SHOW COLUMNS FROM `" . self::tables()[ $key ] . '`', 0 );
			if ( array_diff( $columns, $actual ) ) {
				return false;
			}
		}
		foreach ( array_diff_key( self::tables(), self::alpha_tables() ) as $table ) {
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
			if ( 'innodb' !== strtolower( (string) $engine ) ) {
				return false;
			}
		}
		return true;
	}

	public static function verify_alpha_schema(): bool {
		global $wpdb;
		$required = array(
			'places'     => array( 'PRIMARY', 'place_uuid' ),
			'characters' => array( 'PRIMARY', 'character_uuid', 'character_user', 'character_name_key' ),
			'messages'   => array( 'PRIMARY', 'place_sequence', 'place_character_submission', 'place_arrival' ),
			'presence'   => array( 'PRIMARY' ),
		);
		foreach ( self::alpha_tables() as $key => $table ) {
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

	public static function verify_schema(): bool {
		return self::verify_core_schema()
			&& self::verify_beta_additive_schema()
			&& self::verify_message_uuids()
			&& self::verify_character_lifecycle()
			&& self::verify_character_constraint()
			&& self::verify_workflow_guards()
			&& self::verify_beta_indexes();
	}

	private static function verify_core_schema(): bool {
		global $wpdb;
		foreach ( self::alpha_tables() as $table ) {
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
			if ( 'innodb' !== strtolower( (string) $engine ) ) {
				return false;
			}
		}
		return 1 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . self::tables()['places'] . '`' );
	}

	public static function backfill_message_uuids(): void {
		global $wpdb;
		$table = self::tables()['messages'];
		do {
			$ids = $wpdb->get_col( "SELECT id FROM `$table` WHERE message_uuid IS NULL OR message_uuid = '' ORDER BY id LIMIT 100" );
			if ( '' !== $wpdb->last_error ) {
				throw new RuntimeException( 'Could not inspect messages for UUID backfill.' );
			}
			foreach ( $ids as $id ) {
				$updated = $wpdb->query( $wpdb->prepare( "UPDATE `$table` SET message_uuid = %s, updated_at = COALESCE(updated_at, created_at) WHERE id = %d AND (message_uuid IS NULL OR message_uuid = '')", wp_generate_uuid4(), $id ) );
				if ( false === $updated ) {
					throw new RuntimeException( 'Could not backfill a message UUID.' );
				}
			}
		} while ( $ids );
		$wpdb->query( "UPDATE `$table` SET updated_at = created_at WHERE updated_at IS NULL" );
	}

	public static function verify_message_uuids(): bool {
		global $wpdb;
		$table = self::tables()['messages'];
		$missing = $wpdb->get_var( "SELECT COUNT(*) FROM `$table` WHERE message_uuid IS NULL OR message_uuid = '' OR updated_at IS NULL" );
		$duplicates = $wpdb->get_var( "SELECT COUNT(*) FROM (SELECT message_uuid FROM `$table` WHERE message_uuid IS NOT NULL GROUP BY message_uuid HAVING COUNT(*) > 1) duplicate_messages" );
		return '' === $wpdb->last_error && 0 === (int) $missing && 0 === (int) $duplicates;
	}

	public static function backfill_character_lifecycle(): void {
		global $wpdb;
		$tables = self::tables();
		$now    = gmdate( 'Y-m-d H:i:s' );
		if ( false === $wpdb->query( "UPDATE `{$tables['characters']}` SET status = 'active', version = GREATEST(version, 1), active_user_id = user_id WHERE active_user_id IS NULL AND user_id IS NOT NULL AND status = 'active'" ) ) {
			throw new RuntimeException( 'Could not backfill active Character ownership.' );
		}
		if ( false === $wpdb->query( "INSERT INTO `{$tables['user_guards']}` (user_id, created_at, updated_at) SELECT DISTINCT user_id, '$now', '$now' FROM `{$tables['characters']}` WHERE user_id IS NOT NULL ON DUPLICATE KEY UPDATE updated_at = VALUES(updated_at)" ) ) {
			throw new RuntimeException( 'Could not backfill user coordination guards.' );
		}
		$sql = "INSERT INTO `{$tables['name_history']}` (character_id, history_version, current_guard, name, name_key, valid_from, valid_until, changed_by_user_id, change_source, created_at)
			SELECT c.id, 1, 1, c.name, c.name_key, c.created_at, NULL, c.user_id, 'creation', c.created_at
			FROM `{$tables['characters']}` c LEFT JOIN `{$tables['name_history']}` h ON h.character_id = c.id
			WHERE h.id IS NULL";
		if ( false === $wpdb->query( $sql ) ) {
			throw new RuntimeException( 'Could not backfill Character name history.' );
		}
	}

	public static function verify_character_lifecycle(): bool {
		global $wpdb;
		$tables = self::tables();
		$invalid = $wpdb->get_var( "SELECT COUNT(*) FROM `{$tables['characters']}` WHERE status = 'active' AND (user_id IS NULL OR active_user_id IS NULL OR active_user_id <> user_id)" );
		$duplicate = $wpdb->get_var( "SELECT COUNT(*) FROM (SELECT active_user_id FROM `{$tables['characters']}` WHERE active_user_id IS NOT NULL GROUP BY active_user_id HAVING COUNT(*) > 1) duplicate_active" );
		$missing_history = $wpdb->get_var( "SELECT COUNT(*) FROM `{$tables['characters']}` c LEFT JOIN `{$tables['name_history']}` h ON h.character_id = c.id AND h.current_guard = 1 WHERE h.id IS NULL" );
		$missing_guards = $wpdb->get_var( "SELECT COUNT(*) FROM `{$tables['characters']}` c LEFT JOIN `{$tables['user_guards']}` g ON g.user_id = c.user_id WHERE c.user_id IS NOT NULL AND g.user_id IS NULL" );
		return '' === $wpdb->last_error && 0 === (int) $invalid && 0 === (int) $duplicate && 0 === (int) $missing_history && 0 === (int) $missing_guards;
	}

	public static function swap_character_constraint(): void {
		$table = self::tables()['characters'];
		self::add_index( $table, 'active_user', 'UNIQUE KEY `active_user` (`active_user_id`)' );
		self::drop_index( $table, 'character_user' );
		self::add_index( $table, 'owner_history', 'KEY `owner_history` (`user_id`,`status`,`id`)' );
	}

	public static function verify_character_constraint(): bool {
		global $wpdb;
		$table   = self::tables()['characters'];
		$indexes = self::index_map( $table );
		return isset( $indexes['active_user'] ) && 0 === (int) $indexes['active_user']['non_unique']
			&& ! isset( $indexes['character_user'] )
			&& isset( $indexes['owner_history'] ) && 1 === (int) $indexes['owner_history']['non_unique'];
	}

	public static function backfill_workflow_guards(): void {
		global $wpdb;
		$tables = self::tables();
		$queries = array(
			"UPDATE `{$tables['reports']}` SET open_guard = CASE WHEN status = 'open' THEN 1 ELSE NULL END, version = GREATEST(version, 1)",
			"UPDATE `{$tables['character_requests']}` SET open_guard = CASE WHEN status = 'open' THEN 1 ELSE NULL END, version = GREATEST(version, 1)",
			"UPDATE `{$tables['suspensions']}` SET active_user_guard = CASE WHEN status = 'active' THEN user_id ELSE NULL END, version = GREATEST(version, 1)",
		);
		foreach ( $queries as $query ) {
			if ( false === $wpdb->query( $query ) ) {
				throw new RuntimeException( 'Could not backfill workflow guards.' );
			}
		}
	}

	public static function verify_workflow_guards(): bool {
		global $wpdb;
		$tables = self::tables();
		$checks = array(
			"SELECT COUNT(*) FROM `{$tables['reports']}` WHERE (status = 'open') <> (open_guard = 1)",
			"SELECT COUNT(*) FROM `{$tables['character_requests']}` WHERE (status = 'open') <> (open_guard = 1)",
			"SELECT COUNT(*) FROM `{$tables['suspensions']}` WHERE (status = 'active') <> (active_user_guard <=> user_id)",
		);
		foreach ( $checks as $query ) {
			if ( 0 !== (int) $wpdb->get_var( $query ) || '' !== $wpdb->last_error ) {
				return false;
			}
		}
		return true;
	}

	public static function install_beta_indexes(): void {
		$tables = self::tables();
		$indexes = array(
			array( $tables['messages'], 'message_uuid', 'UNIQUE KEY `message_uuid` (`message_uuid`)' ),
			array( $tables['messages'], 'archive_time', 'KEY `archive_time` (`place_id`,`created_at`,`id`)' ),
			array( $tables['messages'], 'archive_character', 'KEY `archive_character` (`place_id`,`character_id`,`created_at`,`id`)' ),
			array( $tables['messages'], 'delivery_visibility', 'KEY `delivery_visibility` (`place_id`,`sequence`,`visibility`)' ),
			array( $tables['messages'], 'archive_text', 'FULLTEXT KEY `archive_text` (`character_name`,`action`,`dialogue`)' ),
			array( $tables['name_history'], 'character_version', 'UNIQUE KEY `character_version` (`character_id`,`history_version`)' ),
			array( $tables['name_history'], 'character_current', 'UNIQUE KEY `character_current` (`character_id`,`current_guard`)' ),
			array( $tables['name_history'], 'name_lookup', 'KEY `name_lookup` (`name_key`,`id`)' ),
			array( $tables['character_requests'], 'request_uuid', 'UNIQUE KEY `request_uuid` (`request_uuid`)' ),
			array( $tables['character_requests'], 'open_request_guard', 'UNIQUE KEY `open_request_guard` (`character_id`,`request_type`,`open_guard`)' ),
			array( $tables['character_requests'], 'request_queue', 'KEY `request_queue` (`status`,`created_at`,`id`)' ),
			array( $tables['reports'], 'report_uuid', 'UNIQUE KEY `report_uuid` (`report_uuid`)' ),
			array( $tables['reports'], 'open_report_guard', 'UNIQUE KEY `open_report_guard` (`reporting_character_id`,`message_id`,`open_guard`)' ),
			array( $tables['reports'], 'report_queue', 'KEY `report_queue` (`status`,`created_at`,`id`)' ),
			array( $tables['suspensions'], 'suspension_uuid', 'UNIQUE KEY `suspension_uuid` (`suspension_uuid`)' ),
			array( $tables['suspensions'], 'active_place_user', 'UNIQUE KEY `active_place_user` (`place_id`,`active_user_guard`)' ),
			array( $tables['suspensions'], 'expiry_queue', 'KEY `expiry_queue` (`status`,`expires_at`,`id`)' ),
			array( $tables['commands'], 'command_uuid', 'UNIQUE KEY `command_uuid` (`command_uuid`)' ),
			array( $tables['commands'], 'command_status', 'KEY `command_status` (`status`,`lease_expires_at`,`updated_at`,`id`)' ),
			array( $tables['audit_events'], 'event_uuid', 'UNIQUE KEY `event_uuid` (`event_uuid`)' ),
			array( $tables['audit_events'], 'audit_command', 'KEY `audit_command` (`command_uuid`,`id`)' ),
			array( $tables['audit_events'], 'audit_time', 'KEY `audit_time` (`place_id`,`created_at`,`id`)' ),
		);
		foreach ( $indexes as $index ) {
			self::add_index( $index[0], $index[1], $index[2] );
		}
	}

	public static function verify_beta_indexes(): bool {
		$tables = self::tables();
		$required = array(
			'messages' => array( 'message_uuid', 'archive_time', 'archive_character', 'delivery_visibility', 'archive_text' ),
			'name_history' => array( 'character_version', 'character_current', 'name_lookup' ),
			'character_requests' => array( 'request_uuid', 'open_request_guard', 'request_queue' ),
			'reports' => array( 'report_uuid', 'open_report_guard', 'report_queue' ),
			'suspensions' => array( 'suspension_uuid', 'active_place_user', 'expiry_queue' ),
			'commands' => array( 'command_uuid', 'command_status' ),
			'audit_events' => array( 'event_uuid', 'audit_command', 'audit_time' ),
		);
		foreach ( $required as $key => $names ) {
			$actual = self::index_map( $tables[ $key ] );
			if ( array_diff( $names, array_keys( $actual ) ) ) {
				return false;
			}
		}
		return true;
	}

	private static function index_map( string $table ): array {
		global $wpdb;
		$rows = $wpdb->get_results( "SHOW INDEX FROM `$table`" );
		$map  = array();
		foreach ( $rows as $row ) {
			$map[ $row->Key_name ] = array( 'non_unique' => $row->Non_unique );
		}
		return $map;
	}

	private static function add_index( string $table, string $name, string $definition ): void {
		global $wpdb;
		if ( isset( self::index_map( $table )[ $name ] ) ) {
			return;
		}
		if ( false === $wpdb->query( "ALTER TABLE `$table` ADD $definition" ) ) {
			throw new RuntimeException( sprintf( 'Could not add index %s.', $name ) );
		}
	}

	private static function drop_index( string $table, string $name ): void {
		global $wpdb;
		if ( ! isset( self::index_map( $table )[ $name ] ) ) {
			return;
		}
		if ( false === $wpdb->query( "ALTER TABLE `$table` DROP INDEX `$name`" ) ) {
			throw new RuntimeException( sprintf( 'Could not remove index %s.', $name ) );
		}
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
			if ( $role && $role->has_cap( 'read' ) && ! $role->has_cap( 'roleplace_participate' ) ) {
				$role->add_cap( 'roleplace_participate' );
			}
		}
		$administrator = get_role( 'administrator' );
		if ( $administrator ) {
			if ( ! $administrator->has_cap( 'roleplace_manage_settings' ) ) {
				$administrator->add_cap( 'roleplace_manage_settings' );
			}
			if ( ! $administrator->has_cap( 'roleplace_moderate' ) ) {
				$administrator->add_cap( 'roleplace_moderate' );
			}
		}
	}
}
