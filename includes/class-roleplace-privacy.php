<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Privacy {
	private const PAGE_SIZE = 100;

	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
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

}
