<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Privacy {
	private const PAGE_SIZE = 100;

	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
	}

	public static function erasers( array $erasers ): array {
		$erasers['roleplace'] = array( 'eraser_friendly_name' => __( 'RolePlace', 'roleplace' ), 'callback' => array( self::class, 'erase' ) );
		return $erasers;
	}

	public static function exporters( array $exporters ): array {
		$exporters['roleplace'] = array( 'exporter_friendly_name' => __( 'RolePlace', 'roleplace' ), 'callback' => array( self::class, 'export' ) );
		return $exporters;
	}

	public static function export( string $email_address, int $page = 1 ): array {
		$user = get_user_by( 'email', $email_address );
		if ( ! $user ) return array( 'data' => array(), 'done' => true );
		$items = self::export_items( (int) $user->ID );
		$offset = max( 0, $page - 1 ) * self::PAGE_SIZE;
		return array( 'data' => array_slice( $items, $offset, self::PAGE_SIZE ), 'done' => $offset + self::PAGE_SIZE >= count( $items ) );
	}

	private static function export_items( int $user_id ): array {
		global $wpdb;
		$t = RolePlace_Installer::tables();
		$items = array();
		$characters = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$t['characters']}` WHERE user_id = %d ORDER BY created_at ASC, id ASC", $user_id ) );
		$character_ids = array_map( static fn( object $row ): int => (int) $row->id, (array) $characters );
		foreach ( (array) $characters as $row ) {
			$items[] = self::item( 'roleplace-character', 'character-' . $row->uuid, __( 'RolePlace Character', 'roleplace' ), array( 'Name' => $row->name, 'Status' => $row->status, 'Created' => $row->created_at, 'Retired' => $row->retired_at ) );
		}
		if ( $character_ids ) {
			$id_list = implode( ',', array_map( 'intval', $character_ids ) );
			foreach ( (array) $wpdb->get_results( "SELECT * FROM `{$t['name_history']}` WHERE character_id IN ($id_list) ORDER BY character_id ASC, history_version ASC, id ASC" ) as $row ) $items[] = self::item( 'roleplace-character-name', 'name-history-' . $row->id, __( 'RolePlace Character Name History', 'roleplace' ), array( 'Character ID' => $row->character_id, 'Name' => $row->name, 'From' => $row->valid_from, 'Until' => $row->valid_until ) );
			foreach ( (array) $wpdb->get_results( "SELECT * FROM `{$t['messages']}` WHERE character_id IN ($id_list) ORDER BY created_at ASC, id ASC" ) as $row ) $items[] = self::item( 'roleplace-message', 'message-' . $row->message_uuid, __( 'RolePlace Message', 'roleplace' ), array( 'Character name snapshot' => $row->character_name, 'Action' => $row->action, 'Dialogue' => $row->dialogue, 'Visibility' => $row->visibility, 'Created' => $row->created_at ) );
		}
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$t['reports']}` WHERE reporting_user_id = %d ORDER BY created_at ASC, id ASC", $user_id ) ) as $row ) $items[] = self::item( 'roleplace-report', 'report-' . $row->report_uuid, __( 'RolePlace Report', 'roleplace' ), array( 'Message UUID' => $row->message_uuid, 'Category' => $row->category, 'Participant note' => $row->participant_note, 'Status' => $row->status, 'Outcome' => $row->resolution_action, 'Public reason' => $row->public_reason, 'Created' => $row->created_at, 'Resolved' => $row->resolved_at ) );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$t['character_requests']}` WHERE requesting_user_id = %d ORDER BY created_at ASC, id ASC", $user_id ) ) as $row ) $items[] = self::item( 'roleplace-character-request', 'character-request-' . $row->request_uuid, __( 'RolePlace Character Request', 'roleplace' ), array( 'Type' => $row->request_type, 'Requested name' => $row->requested_name, 'Participant note' => $row->participant_note, 'Status' => $row->status, 'Public reason' => $row->public_reason, 'Created' => $row->created_at, 'Resolved' => $row->resolved_at ) );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$t['suspensions']}` WHERE user_id = %d ORDER BY created_at ASC, id ASC", $user_id ) ) as $row ) $items[] = self::item( 'roleplace-suspension', 'suspension-' . $row->suspension_uuid, __( 'RolePlace Suspension', 'roleplace' ), array( 'Status' => $row->status, 'Public reason' => $row->public_reason, 'Starts' => $row->starts_at, 'Expires' => $row->expires_at, 'Resolved' => $row->resolved_at ) );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$t['audit_events']}` WHERE subject_user_id = %d OR actor_user_id = %d ORDER BY created_at ASC, id ASC", $user_id, $user_id ) ) as $row ) $items[] = self::item( 'roleplace-audit', 'audit-' . $row->event_uuid, __( 'RolePlace Audit Record', 'roleplace' ), array( 'Event' => $row->event_type, 'Subject type' => $row->subject_type, 'Public reason' => $row->public_reason, 'Before state' => $row->before_state, 'After state' => $row->after_state, 'Created' => $row->created_at ) );
		return $items;
	}

	private static function item( string $group_id, string $item_id, string $group_label, array $values ): array {
		$data = array();
		foreach ( $values as $name => $value ) if ( null !== $value && '' !== $value ) $data[] = array( 'name' => $name, 'value' => (string) $value );
		return array( 'group_id' => $group_id, 'group_label' => $group_label, 'item_id' => $item_id, 'data' => $data );
	}

	public static function erase( string $email_address, int $page = 1 ): array {
		global $wpdb;
		if ( $page > 1 ) return array( 'items_removed' => false, 'items_retained' => true, 'messages' => array(), 'done' => true );
		$user = get_user_by( 'email', $email_address );
		if ( ! $user || ! RolePlace_Authorization::feature_enabled( 'privacy' ) ) return array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true );
		$user_id = (int) $user->ID;
		if ( ! RolePlace_Locks::ensure_user_guard( $user_id ) ) return self::erase_failure();
		$t = RolePlace_Installer::tables();
		$place_id = (int) $wpdb->get_var( "SELECT id FROM `{$t['places']}` ORDER BY id ASC LIMIT 1" );
		$command_uuid = RolePlace_Audit::event_uuid( 'roleplace-privacy-' . $user_id, 'privacy.erase', 'user', (string) $user_id );
		$claim = RolePlace_Commands::claim( $command_uuid, $place_id, null, null, 'privacy.erase', 'user', $command_uuid );
		if ( ! $claim ) return self::erase_failure();
		if ( 'completed' === $claim['state'] ) return self::erase_success();
		if ( 'claimed' !== $claim['state'] ) return self::erase_failure( __( 'A RolePlace erasure for this account is already in progress.', 'roleplace' ) );
		$lease = $claim['lease_uuid'];
		$wpdb->query( 'START TRANSACTION' );
		try {
			if ( ! RolePlace_Locks::lock_place() || ! RolePlace_Locks::lock_user( $user_id ) ) throw new RuntimeException( 'privacy_coordination_lock' );
			$characters = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$t['characters']}` WHERE user_id = %d ORDER BY id ASC FOR UPDATE", $user_id ) );
			$character_ids = array_map( static fn( object $row ): int => (int) $row->id, (array) $characters );
			$id_list = $character_ids ? implode( ',', array_map( 'intval', $character_ids ) ) : '0';
			$wpdb->get_results( "SELECT id FROM `{$t['character_requests']}` WHERE requesting_user_id = $user_id OR character_id IN ($id_list) ORDER BY id ASC FOR UPDATE" );
			$wpdb->get_results( "SELECT id FROM `{$t['messages']}` WHERE character_id IN ($id_list) ORDER BY id ASC FOR UPDATE" );
			$wpdb->get_results( "SELECT id FROM `{$t['reports']}` WHERE reporting_user_id = $user_id OR reporting_character_id IN ($id_list) ORDER BY id ASC FOR UPDATE" );
			$wpdb->get_results( "SELECT id FROM `{$t['suspensions']}` WHERE user_id = $user_id ORDER BY id ASC FOR UPDATE" );
			$command = RolePlace_Commands::lock( $command_uuid );
			if ( ! $command || $lease !== $command->lease_uuid ) throw new RuntimeException( 'privacy_command_lock' );
			$now = gmdate( 'Y-m-d H:i:s' );
			$events = array();
			foreach ( (array) $characters as $character ) {
				$anonymous_name = sprintf( __( 'Former participant %d', 'roleplace' ), $character->id );
				$name_key = 'former-participant-' . $character->id;
				if ( false === $wpdb->query( $wpdb->prepare( "UPDATE `{$t['characters']}` SET user_id = 18446744000000000000 + id, active_user_id = NULL, name = %s, name_key = %s, status = 'retired', version = version + 1, retired_at = COALESCE(retired_at, %s), anonymized_at = %s, updated_at = %s WHERE id = %d", $anonymous_name, $name_key, $now, $now, $now, $character->id ) ) ) throw new RuntimeException( 'privacy_character' );
				$wpdb->query( $wpdb->prepare( "UPDATE `{$t['name_history']}` SET name = %s, name_key = %s, changed_by_user_id = NULL WHERE character_id = %d", $anonymous_name, $name_key, $character->id ) );
				$wpdb->query( $wpdb->prepare( "UPDATE `{$t['messages']}` SET character_name = %s WHERE character_id = %d", $anonymous_name, $character->id ) );
				$events[] = array( 'event_type' => 'privacy.character_anonymized', 'subject_type' => 'character', 'subject_id' => (int) $character->id, 'subject_uuid' => $character->uuid, 'before_state' => array( 'status' => $character->status, 'user_associated' => true ), 'after_state' => array( 'status' => 'retired', 'user_associated' => false ) );
			}
			$note_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$t['reports']}` WHERE (reporting_user_id = $user_id OR reporting_character_id IN ($id_list)) AND private_note IS NOT NULL" );
			$note_count += (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$t['character_requests']}` WHERE (requesting_user_id = $user_id OR character_id IN ($id_list)) AND private_note IS NOT NULL" );
			$note_count += (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$t['suspensions']}` WHERE user_id = $user_id AND private_note IS NOT NULL" );
			$wpdb->query( "UPDATE `{$t['reports']}` SET reporting_user_id = NULL, participant_note = NULL WHERE reporting_user_id = $user_id OR reporting_character_id IN ($id_list)" );
			$wpdb->query( "UPDATE `{$t['character_requests']}` SET version = version + IF(status = 'open', 1, 0), resolved_at = IF(status = 'open', '$now', resolved_at), status = IF(status = 'open', 'cancelled', status), requesting_user_id = NULL, participant_note = NULL, open_guard = NULL, updated_at = '$now' WHERE requesting_user_id = $user_id OR character_id IN ($id_list)" );
			$wpdb->query( "UPDATE `{$t['suspensions']}` SET version = version + IF(status = 'active', 1, 0), resolved_at = IF(status = 'active', '$now', resolved_at), status = IF(status = 'active', 'lifted', status), user_id = NULL, active_user_guard = NULL, updated_at = '$now' WHERE user_id = $user_id" );
			$wpdb->query( "UPDATE `{$t['commands']}` SET actor_user_id = NULL, actor_character_id = IF(actor_character_id IN ($id_list), NULL, actor_character_id) WHERE actor_user_id = $user_id OR actor_character_id IN ($id_list)" );
			$redacted_state = wp_json_encode( array( 'privacy' => 'state redacted during account erasure' ) );
			$wpdb->query( $wpdb->prepare( "UPDATE `{$t['audit_events']}` SET actor_label = IF(actor_user_id = %d, %s, actor_label), before_state = IF(subject_user_id = %d, %s, before_state), after_state = IF(subject_user_id = %d, %s, after_state), actor_user_id = IF(actor_user_id = %d, NULL, actor_user_id), subject_user_id = IF(subject_user_id = %d, NULL, subject_user_id) WHERE actor_user_id = %d OR subject_user_id = %d", $user_id, __( 'Former moderator', 'roleplace' ), $user_id, $redacted_state, $user_id, $redacted_state, $user_id, $user_id, $user_id, $user_id ) );
			if ( $note_count > 0 ) $events[] = array( 'event_type' => 'privacy.moderator_note_review_required', 'subject_type' => 'user', 'subject_uuid' => $command_uuid, 'private_note' => sprintf( '%d retained moderator note(s) require explicit Host review.', $note_count ), 'after_state' => array( 'review_required' => true, 'note_count' => $note_count ) );
			if ( ! RolePlace_Commands::complete( $command_uuid, $lease, array( 'code' => 'privacy.erased', 'subject_type' => 'user', 'subject_uuid' => $command_uuid, 'version' => 1 ) ) ) throw new RuntimeException( 'privacy_completion' );
			$events[] = array( 'event_type' => 'privacy.account_erased', 'subject_type' => 'user', 'subject_uuid' => $command_uuid, 'after_state' => array( 'user_associated' => false, 'character_owner_sentinel' => 'per-character reserved high-range ID', 'conversation_retained' => true, 'audit_retained' => true ) );
			foreach ( $events as $ordinal => $event ) if ( ! RolePlace_Audit::record( array_merge( $event, array( 'command_uuid' => $command_uuid, 'ordinal' => $ordinal, 'place_id' => $place_id, 'actor_type' => 'system' ) ) ) ) throw new RuntimeException( 'privacy_audit' );
			$wpdb->query( 'COMMIT' );
			return self::erase_success();
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			RolePlace_Commands::release_retryable( $command_uuid, $lease, 'privacy_retryable' );
			return self::erase_failure();
		}
	}

	private static function erase_success(): array {
		return array( 'items_removed' => true, 'items_retained' => true, 'messages' => array( __( 'RolePlace removed account links and participant-authored notes. Conversation and structured moderation history were retained in anonymized form. Retained moderator prose may require explicit Host review; this tool does not guarantee legal compliance.', 'roleplace' ) ), 'done' => true );
	}

	private static function erase_failure( string $message = '' ): array {
		return array( 'items_removed' => false, 'items_retained' => true, 'messages' => array( $message ?: __( 'RolePlace could not safely complete anonymization. No partial erasure was committed.', 'roleplace' ) ), 'done' => true );
	}

}
