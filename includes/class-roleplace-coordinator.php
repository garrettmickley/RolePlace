<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Coordinator {
	private RolePlace_Result $result;
	private bool $prepared = false;

	public function __construct() {
		$this->result = new RolePlace_Result();
	}

	public function result(): RolePlace_Result {
		return $this->result;
	}

	public function prepare(): void {
		if ( $this->prepared ) {
			return;
		}
		$this->prepared = true;

		$page_id = RolePlace_Settings::page_id();
		$page    = $page_id ? get_post( $page_id ) : null;
		if ( ! RolePlace_Installer::is_ready() ) {
			$this->result = new RolePlace_Result( 'maintenance' );
			return;
		}
		if ( ! $page || 'publish' !== $page->post_status ) {
			$this->result = new RolePlace_Result( 'configuration_error' );
			return;
		}

		if ( ! $this->is_main_place_request( $page_id ) ) {
			return;
		}

		$this->send_private_headers();

		$found = RolePlace_Plugin::find_required_blocks( $page->post_content );
		if ( ! $found['conversation'] || ! $found['interaction'] ) {
			$this->result = new RolePlace_Result( 'configuration_error' );
			return;
		}

		if ( $this->is_speculative() ) {
			$this->result = new RolePlace_Result( 'speculative' );
			return;
		}
		if ( ! is_user_logged_in() ) {
			$this->result = new RolePlace_Result( 'logged_out' );
			return;
		}
		$suspension = RolePlace_Suspensions::effective_for_user( get_current_user_id() );
		if ( is_object( $suspension ) ) {
			$this->result = new RolePlace_Result( 'suspended', array( 'suspension_reason' => (string) $suspension->public_reason, 'suspension_expires_at' => (string) $suspension->expires_at ) );
			return;
		}
		if ( ! $this->can_participate() ) {
			$this->result = new RolePlace_Result( 'ineligible' );
			return;
		}

		$method = strtoupper( sanitize_text_field( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) );
		if ( ! in_array( $method, array( 'GET', 'POST' ), true ) ) {
			$this->result = new RolePlace_Result( 'invalid_request', array( 'errors' => array( __( 'This request method is not supported.', 'roleplace' ) ) ) );
			return;
		}

		$action = '';
		if ( 'POST' === $method ) {
			if ( ! isset( $_POST['roleplace_action'] ) || ! is_string( $_POST['roleplace_action'] ) ) {
				$this->result = $this->failed_result( __( 'The request was malformed. Nothing was posted.', 'roleplace' ), array( 'character' => $this->find_character( get_current_user_id() ) ) );
				return;
			}
			$action = sanitize_key( wp_unslash( $_POST['roleplace_action'] ) );
			if ( ! in_array( $action, array( 'create_character', 'interact' ), true ) ) {
				$this->result = $this->failed_result( __( 'The request was not recognized. Nothing was posted.', 'roleplace' ), array( 'character' => $this->find_character( get_current_user_id() ) ) );
				return;
			}
		}

		$character = $this->find_character( get_current_user_id() );
		if ( false === $character ) {
			$this->result = $this->database_failure( 'character lookup', array(), 'error' );
			return;
		}
		if ( null === $character && 'POST' === $method && 'create_character' === $action ) {
			$this->result = $this->create_character();
			return;
		}
		if ( null === $character ) {
			$this->result = new RolePlace_Result( 'needs_character' );
			return;
		}
		if ( 'POST' === $method && 'create_character' === $action ) {
			$this->result = $this->failed_result( __( 'This account already has a Character. No conversation was consumed.', 'roleplace' ), array( 'character' => $character ) );
			return;
		}

		$this->result = $this->conversation( $character, $method );
	}

	private function is_main_place_request( int $page_id ): bool {
		global $wp_query;
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		if ( is_feed() || is_search() || is_embed() || is_preview() || is_customize_preview() ) {
			return false;
		}
		if ( ! $wp_query || ! $wp_query->is_main_query() || ! is_page( $page_id ) || get_queried_object_id() !== $page_id ) {
			return false;
		}
		return true;
	}

	private function send_private_headers(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( headers_sent() ) {
			return;
		}
		nocache_headers();
		header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0', true );
		header( 'Pragma: no-cache', true );
		header( 'Expires: Wed, 11 Jan 1984 05:00:00 GMT', true );
		header( 'Surrogate-Control: no-store', true );
		header( 'Vary: Cookie', false );
	}

	private function is_speculative(): bool {
		foreach ( array( 'HTTP_SEC_PURPOSE', 'HTTP_PURPOSE', 'HTTP_X_PURPOSE' ) as $key ) {
			$value = strtolower( (string) ( $_SERVER[ $key ] ?? '' ) );
			if ( preg_match( '/(?:^|[;,\s])(?:prefetch|prerender)(?:$|[;,\s])/', $value ) ) {
				return true;
			}
		}
		return false;
	}

	private function can_participate(): bool {
		return RolePlace_Authorization::can_participate();
	}

	private function find_character( int $user_id ): object|false|null {
		global $wpdb;
		$table            = RolePlace_Installer::tables()['characters'];
		$wpdb->last_error = '';
		$row               = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE active_user_id = %d AND status = 'active'", $user_id ) );
		if ( '' !== $wpdb->last_error ) {
			return false;
		}
		return $row ?: null;
	}

	private function create_character(): RolePlace_Result {
		global $wpdb;
		$raw_name = isset( $_POST['roleplace_character_name'] ) && is_string( $_POST['roleplace_character_name'] ) ? wp_unslash( $_POST['roleplace_character_name'] ) : '';
		$name     = $this->normalize_name( $raw_name );
		$args     = array( 'character_name' => $name );

		if ( ! isset( $_POST['_roleplace_character_nonce'] ) || ! is_string( $_POST['_roleplace_character_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_roleplace_character_nonce'] ) ), 'roleplace_create_character' ) ) {
			return $this->failed_result( __( 'The Character form expired. Your Character was not created.', 'roleplace' ), $args, 'needs_character' );
		}
		if ( '' === $name ) {
			return $this->failed_result( __( 'Enter a Character Name using visible text.', 'roleplace' ), $args, 'needs_character' );
		}
		if ( $this->length( $name ) > 80 ) {
			return $this->failed_result( __( 'Character Names may contain at most 80 characters.', 'roleplace' ), $args, 'needs_character' );
		}

		$tables   = RolePlace_Installer::tables();
		$name_key = $this->lower( $name );
		$now      = gmdate( 'Y-m-d H:i:s' );
		$user_id  = get_current_user_id();
		if ( ! RolePlace_Locks::ensure_user_guard( $user_id ) ) {
			return $this->database_failure( 'character guard creation', $args, 'needs_character' );
		}

		if ( ! $this->begin() ) {
			return $this->database_failure( 'character transaction start', $args, 'needs_character' );
		}
		try {
			$place = $this->locked_place();
			if ( ! $place ) {
				throw new RuntimeException( 'place lock' );
			}
			if ( ! RolePlace_Locks::lock_user( $user_id ) ) {
				throw new RuntimeException( 'user guard lock' );
			}
			$existing_user = $this->checked_row( $wpdb->prepare( "SELECT id FROM `{$tables['characters']}` WHERE active_user_id = %d AND status = 'active'", $user_id ) );
			if ( false === $existing_user ) {
				throw new RuntimeException( 'character user lookup' );
			}
			if ( $existing_user ) {
				$this->rollback();
				$character = $this->find_character( $user_id );
				return $this->failed_result( __( 'This account already has a Character. No conversation was consumed.', 'roleplace' ), array( 'character' => $character ), $character ? 'ready' : 'needs_character' );
			}
			$existing_name = $this->checked_row( $wpdb->prepare( "SELECT id FROM `{$tables['characters']}` WHERE name_key = %s", $name_key ) );
			if ( false === $existing_name ) {
				throw new RuntimeException( 'character name lookup' );
			}
			if ( $existing_name ) {
				$this->rollback();
				return $this->failed_result( __( 'That Character Name is unavailable.', 'roleplace' ), $args, 'needs_character' );
			}

			$character_uuid = wp_generate_uuid4();
			$inserted = $wpdb->insert(
				$tables['characters'],
				array( 'uuid' => $character_uuid, 'user_id' => $user_id, 'active_user_id' => $user_id, 'name' => $name, 'name_key' => $name_key, 'status' => 'active', 'version' => 1, 'created_at' => $now, 'updated_at' => $now ),
				array( '%s', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s' )
			);
			if ( 1 !== $inserted ) {
				throw new RuntimeException( 'character insert' );
			}
			$character_id = (int) $wpdb->insert_id;
			$history = $wpdb->insert(
				$tables['name_history'],
				array( 'character_id' => $character_id, 'history_version' => 1, 'current_guard' => 1, 'name' => $name, 'name_key' => $name_key, 'valid_from' => $now, 'valid_until' => null, 'changed_by_user_id' => $user_id, 'change_source' => 'creation', 'created_at' => $now ),
				array( '%d', '%d', '%d', '%s', '%s', '%s', null, '%d', '%s', '%s' )
			);
			if ( 1 !== $history ) {
				throw new RuntimeException( 'name history insert' );
			}
			$presence     = $wpdb->insert(
				$tables['presence'],
				array( 'place_id' => (int) $place->id, 'character_id' => $character_id, 'last_seen_sequence' => (int) $place->next_message_sequence, 'first_entered_at' => $now, 'last_looked_at' => $now, 'last_spoke_at' => null ),
				array( '%d', '%d', '%d', '%s', '%s', null )
			);
			if ( 1 !== $presence ) {
				throw new RuntimeException( 'presence insert' );
			}
			$messages = $this->arrival_messages( (int) $place->id, (int) $place->next_message_sequence, time() );
			if ( false === $messages ) {
				throw new RuntimeException( 'arrival delivery' );
			}
			if ( ! $this->commit() ) {
				throw new RuntimeException( 'character commit' );
			}
			$character = (object) array( 'id' => $character_id, 'uuid' => $character_uuid, 'name' => $name, 'user_id' => $user_id, 'version' => 1 );
			return new RolePlace_Result( 'arrival', array( 'messages' => $messages, 'character' => $character, 'notice' => __( 'Your Character entered the Place.', 'roleplace' ) ) );
		} catch ( Throwable $error ) {
			$database_error = (string) $wpdb->last_error;
			$this->rollback();
			if ( str_contains( strtolower( $database_error ), 'duplicate' ) ) {
				$character = $this->find_character( $user_id );
				if ( is_object( $character ) ) {
					return $this->failed_result( __( 'This account already has a Character. No conversation was consumed.', 'roleplace' ), array( 'character' => $character ), 'ready' );
				}
				$wpdb->last_error = '';
				$name_exists      = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$tables['characters']}` WHERE name_key = %s", $name_key ) );
				if ( '' === $wpdb->last_error && null !== $name_exists ) {
					return $this->failed_result( __( 'That Character Name is unavailable.', 'roleplace' ), $args, 'needs_character' );
				}
			}
			return $this->database_failure( $error->getMessage(), $args, 'needs_character', $database_error );
		}
	}

	private function conversation( object $character, string $method ): RolePlace_Result {
		global $wpdb;
		$action          = '';
		$dialogue        = '';
		$submission_uuid = '';
		$is_post         = 'POST' === $method;

		if ( $is_post ) {
			$action   = $this->normalize_message_field( $_POST['roleplace_action_text'] ?? null );
			$dialogue = $this->normalize_message_field( $_POST['roleplace_dialogue_text'] ?? null );
			$args     = array( 'character' => $character, 'action' => $action, 'dialogue' => $dialogue );
			if ( null === $action || null === $dialogue ) {
				return $this->failed_result( __( 'The form was malformed. Nothing was posted.', 'roleplace' ), $args, 'ready' );
			}
			if ( ! isset( $_POST['_roleplace_interaction_nonce'] ) || ! is_string( $_POST['_roleplace_interaction_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_roleplace_interaction_nonce'] ) ), 'roleplace_interact' ) ) {
				return $this->failed_result( __( 'The form expired. Your message was not posted.', 'roleplace' ), $args, 'ready' );
			}
			$submission_uuid = isset( $_POST['roleplace_submission_uuid'] ) && is_string( $_POST['roleplace_submission_uuid'] ) ? strtolower( sanitize_text_field( wp_unslash( $_POST['roleplace_submission_uuid'] ) ) ) : '';
			if ( ! $this->valid_uuid( $submission_uuid ) ) {
				return $this->failed_result( __( 'The form identifier was invalid. Your message was not posted.', 'roleplace' ), $args, 'ready' );
			}
			if ( $this->length( $action ) > (int) apply_filters( 'roleplace_action_max_length', ROLEPLACE_ACTION_MAX_LENGTH ) || $this->length( $dialogue ) > (int) apply_filters( 'roleplace_dialogue_max_length', ROLEPLACE_DIALOGUE_MAX_LENGTH ) ) {
				return $this->failed_result( __( 'Your Action or Dialogue is too long. Nothing was posted.', 'roleplace' ), $args, 'ready' );
			}
		}

		$tables = RolePlace_Installer::tables();
		$now_ts = time();
		$now    = gmdate( 'Y-m-d H:i:s', $now_ts );
		if ( ! RolePlace_Locks::ensure_user_guard( (int) $character->user_id ) ) {
			return $this->database_failure( 'conversation guard creation', array( 'character' => $character ), 'ready' );
		}
		if ( ! $this->begin() ) {
			return $this->database_failure( 'conversation transaction start', array( 'character' => $character, 'action' => (string) $action, 'dialogue' => (string) $dialogue ), 'ready' );
		}

		try {
			$place = $this->locked_place();
			if ( ! $place ) {
				throw new RuntimeException( 'place lock' );
			}
			if ( ! RolePlace_Locks::lock_user( (int) $character->user_id ) ) {
				throw new RuntimeException( 'user guard lock' );
			}
			$presence = $this->checked_row( $wpdb->prepare( "SELECT * FROM `{$tables['presence']}` WHERE place_id = %d AND character_id = %d FOR UPDATE", $place->id, $character->id ) );
			if ( false === $presence ) {
				throw new RuntimeException( 'presence lock' );
			}
			$is_new   = ! $presence;
			$is_stale = $presence && ( $now_ts - strtotime( $presence->last_looked_at . ' UTC' ) > (int) apply_filters( 'roleplace_presence_timeout_seconds', ROLEPLACE_PRESENCE_TIMEOUT_SECONDS ) );

			$new_message = false;
			if ( $is_post && ( '' !== $action || '' !== $dialogue ) ) {
				$duplicate = $this->checked_row( $wpdb->prepare( "SELECT id FROM `{$tables['messages']}` WHERE place_id = %d AND character_id = %d AND submission_uuid = %s", $place->id, $character->id, $submission_uuid ) );
				if ( false === $duplicate ) {
					throw new RuntimeException( 'submission lookup' );
				}
				if ( ! $duplicate ) {
					$throttle = max( 0, (int) apply_filters( 'roleplace_post_throttle_seconds', 2 ) );
					if ( $presence && $presence->last_spoke_at && $now_ts - strtotime( $presence->last_spoke_at . ' UTC' ) < $throttle ) {
						$this->rollback();
						return $this->failed_result( __( 'Please wait a moment before posting again. Your message was not posted.', 'roleplace' ), array( 'character' => $character, 'action' => $action, 'dialogue' => $dialogue ), 'ready' );
					}
					if ( (int) $place->next_message_sequence >= PHP_INT_MAX - 1 ) {
						throw new RuntimeException( 'sequence overflow' );
					}
					$next = (int) $place->next_message_sequence + 1;
					$updated = $wpdb->query( $wpdb->prepare( "UPDATE `{$tables['places']}` SET next_message_sequence = %d, updated_at = %s WHERE id = %d", $next, $now, $place->id ) );
					if ( 1 !== $updated ) {
						throw new RuntimeException( 'sequence update' );
					}
					$inserted = $wpdb->insert(
						$tables['messages'],
						array( 'message_uuid' => wp_generate_uuid4(), 'place_id' => (int) $place->id, 'sequence' => $next, 'character_id' => (int) $character->id, 'character_name' => $character->name, 'submission_uuid' => $submission_uuid, 'action' => '' !== $action ? $action : null, 'dialogue' => '' !== $dialogue ? $dialogue : null, 'visibility' => 'visible', 'visibility_version' => 1, 'created_at' => $now, 'updated_at' => $now ),
						array( '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
					);
					if ( 1 !== $inserted ) {
						throw new RuntimeException( 'message insert' );
					}
					$place->next_message_sequence = $next;
					$new_message = true;
				}
			}

			$upper = (int) $place->next_message_sequence;
			if ( $is_new || $is_stale ) {
				$messages = $this->arrival_messages( (int) $place->id, $upper, $now_ts );
				$horizon  = $upper;
				$state    = 'arrival';
			} else {
				$limit    = max( 0, (int) apply_filters( 'roleplace_returning_batch_limit', 0 ) );
				$delivery = $this->returning_messages( (int) $place->id, (int) $presence->last_seen_sequence, $upper, $limit );
				$messages = false === $delivery ? false : $delivery['messages'];
				$horizon  = false === $delivery ? $upper : (int) $delivery['horizon'];
				$state    = 'ready';
			}
			if ( false === $messages ) {
				throw new RuntimeException( 'delivery query' );
			}

			if ( $is_new ) {
				$presence_write = $wpdb->insert( $tables['presence'], array( 'place_id' => (int) $place->id, 'character_id' => (int) $character->id, 'last_seen_sequence' => $horizon, 'first_entered_at' => $now, 'last_looked_at' => $now, 'last_spoke_at' => $new_message ? $now : null ), array( '%d', '%d', '%d', '%s', '%s', '%s' ) );
			} else {
				$sql = $new_message
					? $wpdb->prepare( "UPDATE `{$tables['presence']}` SET last_seen_sequence = %d, last_looked_at = %s, last_spoke_at = %s WHERE place_id = %d AND character_id = %d", $horizon, $now, $now, $place->id, $character->id )
					: $wpdb->prepare( "UPDATE `{$tables['presence']}` SET last_seen_sequence = %d, last_looked_at = %s WHERE place_id = %d AND character_id = %d", $horizon, $now, $place->id, $character->id );
				$presence_write = $wpdb->query( $sql );
			}
			if ( false === $presence_write || ( $is_new && 1 !== $presence_write ) ) {
				throw new RuntimeException( 'presence update' );
			}
			if ( ! $this->commit() ) {
				throw new RuntimeException( 'conversation commit' );
			}
			return new RolePlace_Result( $state, array( 'messages' => $messages, 'character' => $character, 'notice' => $new_message ? __( 'Your message was posted.', 'roleplace' ) : '' ) );
		} catch ( Throwable $error ) {
			$database_error = (string) $wpdb->last_error;
			$this->rollback();
			return $this->database_failure( $error->getMessage(), array( 'character' => $character, 'action' => (string) $action, 'dialogue' => (string) $dialogue ), 'ready', $database_error );
		}
	}

	private function arrival_messages( int $place_id, int $upper, int $now_ts ): array|false {
		global $wpdb;
		$table  = RolePlace_Installer::tables()['messages'];
		$limit  = max( 0, (int) apply_filters( 'roleplace_first_arrival_message_limit', ROLEPLACE_FIRST_ARRIVAL_MESSAGE_LIMIT ) );
		$window = max( 0, (int) apply_filters( 'roleplace_first_arrival_window_seconds', ROLEPLACE_FIRST_ARRIVAL_WINDOW_SECONDS ) );
		$since  = gmdate( 'Y-m-d H:i:s', $now_ts - $window );
		if ( 0 === $limit ) {
			return array();
		}
		$rows = $this->checked_results( $wpdb->prepare( "SELECT message_uuid, sequence, character_name, action, dialogue, created_at FROM `$table` WHERE place_id = %d AND sequence <= %d AND created_at >= %s AND visibility = 'visible' ORDER BY sequence DESC LIMIT %d", $place_id, $upper, $since, $limit ) );
		return false === $rows ? false : array_reverse( $rows );
	}

	private function returning_messages( int $place_id, int $lower, int $upper, int $limit ): array|false {
		global $wpdb;
		$table = RolePlace_Installer::tables()['messages'];
		$rows = $this->checked_results( $wpdb->prepare( "SELECT message_uuid, sequence, character_name, action, dialogue, visibility, created_at FROM `$table` WHERE place_id = %d AND sequence > %d AND sequence <= %d ORDER BY sequence ASC", $place_id, $lower, $upper ) );
		if ( false === $rows ) {
			return false;
		}
		$messages = array();
		$horizon = $lower;
		foreach ( $rows as $row ) {
			if ( 'hidden' === $row->visibility ) {
				$horizon = (int) $row->sequence;
				continue;
			}
			if ( $limit > 0 && count( $messages ) >= $limit ) {
				break;
			}
			unset( $row->visibility );
			$messages[] = $row;
			$horizon = (int) $row->sequence;
		}
		if ( $horizon < $upper && ( 0 === $limit || count( $messages ) < $limit ) ) {
			$horizon = $upper;
		}
		return array( 'messages' => $messages, 'horizon' => $horizon );
	}

	private function locked_place(): object|false {
		global $wpdb;
		$table = RolePlace_Installer::tables()['places'];
		$row   = $this->checked_row( "SELECT * FROM `$table` ORDER BY id ASC LIMIT 1 FOR UPDATE" );
		return $row ?: false;
	}

	private function begin(): bool {
		global $wpdb;
		$wpdb->last_error = '';
		return false !== $wpdb->query( 'START TRANSACTION' );
	}

	private function commit(): bool {
		global $wpdb;
		return false !== $wpdb->query( 'COMMIT' );
	}

	private function rollback(): void {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' );
	}

	private function checked_row( string $sql ): object|false|null {
		global $wpdb;
		$wpdb->last_error = '';
		$row               = $wpdb->get_row( $sql );
		return '' !== $wpdb->last_error ? false : $row;
	}

	private function checked_results( string $sql ): array|false {
		global $wpdb;
		$wpdb->last_error = '';
		$rows              = $wpdb->get_results( $sql );
		return '' !== $wpdb->last_error || ! is_array( $rows ) ? false : $rows;
	}

	private function failed_result( string $message, array $args = array(), string $state = 'error' ): RolePlace_Result {
		$args['errors'] = array( $message );
		return new RolePlace_Result( $state, $args );
	}

	private function database_failure( string $operation, array $args, string $state, string $database_error = '' ): RolePlace_Result {
		$this->log_database_error( $operation, $database_error );
		return $this->failed_result( __( 'RolePlace encountered a temporary problem. Nothing was posted or consumed; please try again.', 'roleplace' ), $args, $state );
	}

	private function log_database_error( string $operation, string $database_error = '' ): void {
		global $wpdb;
		$details = '' !== $database_error ? $database_error : (string) $wpdb->last_error;
		error_log( sprintf( 'RolePlace database failure during %s: %s', sanitize_text_field( $operation ), sanitize_text_field( $details ) ) );
	}

	private function normalize_name( string $value ): string {
		$value = wp_strip_all_tags( $value, true );
		$value = preg_replace( '/[\p{Cc}\p{Cf}\p{Z}]+/u', ' ', $value );
		return trim( is_string( $value ) ? $value : '' );
	}

	private function normalize_message_field( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		return trim( sanitize_textarea_field( wp_unslash( $value ) ) );
	}

	private function lower( string $value ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}

	private function length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}

	private function valid_uuid( string $uuid ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid );
	}
}
