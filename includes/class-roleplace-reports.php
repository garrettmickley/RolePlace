<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Reports {
	private const TOKEN_TTL = 86400;
	private const CATEGORIES = array( 'harassment', 'inappropriate_content', 'spam', 'other' );

	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'rest_routes' ) );
		add_action( 'admin_post_roleplace_create_report', array( self::class, 'handle_fallback' ) );
	}

	public static function delivery_token( string $message_uuid, string $place_uuid, string $character_uuid, int $user_id, ?int $issued_at = null ): string {
		$issued = $issued_at ?: time();
		$payload = array( 'v' => 1, 'action' => 'roleplace_report_message', 'message' => $message_uuid, 'place' => $place_uuid, 'character' => $character_uuid, 'user' => $user_id, 'iat' => $issued, 'exp' => $issued + self::TOKEN_TTL, 'nonce' => wp_generate_uuid4() );
		$encoded = self::encode( wp_json_encode( $payload ) );
		return $encoded . '.' . self::encode( hash_hmac( 'sha256', $encoded, self::key(), true ) );
	}

	public static function create( string $token, string $category, string $note, string $idempotency_uuid ): array|false {
		global $wpdb;
		if ( ! RolePlace_Authorization::can_participate() || ! self::valid_uuid( $idempotency_uuid ) || ! in_array( $category, self::CATEGORIES, true ) || strlen( $note ) > 1000 ) {
			return false;
		}
		$claims = self::verify_token( $token );
		if ( ! $claims || (int) $claims['user'] !== get_current_user_id() ) {
			return false;
		}
		$tables = RolePlace_Installer::tables();
		$place  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$tables['places']}` WHERE uuid = %s", $claims['place'] ) );
		$message = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$tables['messages']}` WHERE message_uuid = %s AND place_id = %d", $claims['message'], $place ? $place->id : 0 ) );
		$character = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$tables['characters']}` WHERE uuid = %s AND active_user_id = %d AND status = 'active'", $claims['character'], get_current_user_id() ) );
		if ( ! $place || ! $message || ! $character ) {
			return false;
		}
		$recent = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$tables['reports']}` WHERE reporting_user_id = %d AND created_at >= %s", get_current_user_id(), gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) );
		$open = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$tables['reports']}` WHERE reporting_user_id = %d AND status = 'open'", get_current_user_id() ) );
		if ( (int) $recent >= 5 || (int) $open >= 10 ) {
			return false;
		}
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$tables['reports']}` WHERE reporting_user_id = %d AND creation_idempotency_uuid = %s", get_current_user_id(), $idempotency_uuid ) );
		if ( $existing ) {
			return array( 'state' => 'existing', 'report_uuid' => $existing->report_uuid );
		}
		$report_uuid = wp_generate_uuid4();
		$now = gmdate( 'Y-m-d H:i:s' );
		$inserted = $wpdb->insert( $tables['reports'], array( 'report_uuid' => $report_uuid, 'creation_idempotency_uuid' => $idempotency_uuid, 'place_id' => (int) $place->id, 'message_id' => (int) $message->id, 'message_uuid' => $message->message_uuid, 'message_visibility_at_report' => $message->visibility, 'reporting_user_id' => get_current_user_id(), 'reporting_character_id' => (int) $character->id, 'category' => $category, 'participant_note' => '' !== $note ? $note : null, 'status' => 'open', 'open_guard' => 1, 'version' => 1, 'created_at' => $now, 'updated_at' => $now ) );
		if ( 1 !== $inserted ) {
			$existing = $wpdb->get_row( $wpdb->prepare( "SELECT report_uuid FROM `{$tables['reports']}` WHERE reporting_character_id = %d AND message_id = %d AND status = 'open'", $character->id, $message->id ) );
			return $existing ? array( 'state' => 'existing', 'report_uuid' => $existing->report_uuid ) : false;
		}
		return array( 'state' => 'created', 'report_uuid' => $report_uuid );
	}

	public static function rest_routes(): void {
		register_rest_route( 'roleplace/v1', '/report', array( 'methods' => 'POST', 'permission_callback' => static fn(): bool => is_user_logged_in(), 'callback' => static function ( WP_REST_Request $request ): WP_REST_Response { $result = self::create( (string) $request->get_param( 'token' ), sanitize_key( (string) $request->get_param( 'category' ) ), sanitize_textarea_field( (string) $request->get_param( 'note' ) ), sanitize_text_field( (string) $request->get_param( 'idempotency_uuid' ) ) ); return new WP_REST_Response( $result ?: array( 'state' => 'rejected' ), $result ? 200 : 400 ); } ) );
	}

	public static function handle_fallback(): void {
		$nonce_ok = isset( $_POST['_roleplace_report_nonce'] ) && is_string( $_POST['_roleplace_report_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_roleplace_report_nonce'] ) ), 'roleplace_create_report' );
		$result = $nonce_ok ? self::create( sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) ), sanitize_key( wp_unslash( $_POST['category'] ?? '' ) ), sanitize_textarea_field( wp_unslash( $_POST['note'] ?? '' ) ), sanitize_text_field( wp_unslash( $_POST['idempotency_uuid'] ?? '' ) ) ) : false;
		$status = $result ? __( 'Your report was recorded for Host review.', 'roleplace' ) : __( 'The report could not be recorded. The message may no longer be reportable, or the form may have expired.', 'roleplace' );
		nocache_headers();
		wp_die( '<p>' . esc_html( $status ) . '</p><p><a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html__( 'Return to Place', 'roleplace' ) . '</a></p>', esc_html__( 'RolePlace report', 'roleplace' ), array( 'response' => $result ? 200 : 400 ) );
	}

	private static function verify_token( string $token ): array|false {
		$parts = explode( '.', $token, 2 );
		if ( 2 !== count( $parts ) ) return false;
		$expected = self::encode( hash_hmac( 'sha256', $parts[0], self::key(), true ) );
		if ( ! hash_equals( $expected, $parts[1] ) ) return false;
		$json = base64_decode( strtr( $parts[0], '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $parts[0] ) % 4 ) % 4 ), true );
		$claims = is_string( $json ) ? json_decode( $json, true ) : null;
		return is_array( $claims ) && 1 === (int) ( $claims['v'] ?? 0 ) && 'roleplace_report_message' === ( $claims['action'] ?? '' ) && (int) ( $claims['exp'] ?? 0 ) >= time() && (int) ( $claims['iat'] ?? 0 ) <= time() && self::valid_uuid( (string) ( $claims['message'] ?? '' ) ) && self::valid_uuid( (string) ( $claims['place'] ?? '' ) ) && self::valid_uuid( (string) ( $claims['character'] ?? '' ) ) ? $claims : false;
	}

	private static function encode( ?string $value ): string { return rtrim( strtr( base64_encode( (string) $value ), '+/', '-_' ), '=' ); }
	private static function key(): string { return hash_hmac( 'sha256', 'roleplace-report-token', wp_salt( 'auth' ), true ); }
	private static function valid_uuid( string $value ): bool { return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value ); }
}
