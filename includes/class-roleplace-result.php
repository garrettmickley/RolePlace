<?php

defined( 'ABSPATH' ) || exit;

/** Immutable-by-convention request-scoped view model. */
final class RolePlace_Result {
	public string $state;
	public array $messages;
	public array $errors;
	public string $notice;
	public ?object $character;
	public string $action;
	public string $dialogue;
	public string $character_name;
	public string $submission_uuid;
	public string $suspension_reason;
	public string $suspension_expires_at;

	public function __construct( string $state = 'inert', array $args = array() ) {
		$this->state           = $state;
		$this->messages        = $args['messages'] ?? array();
		$this->errors          = $args['errors'] ?? array();
		$this->notice          = (string) ( $args['notice'] ?? '' );
		$this->character       = isset( $args['character'] ) && is_object( $args['character'] ) ? $args['character'] : null;
		$this->action          = (string) ( $args['action'] ?? '' );
		$this->dialogue        = (string) ( $args['dialogue'] ?? '' );
		$this->character_name  = (string) ( $args['character_name'] ?? '' );
		$this->submission_uuid = (string) ( $args['submission_uuid'] ?? wp_generate_uuid4() );
		$this->suspension_reason = (string) ( $args['suspension_reason'] ?? '' );
		$this->suspension_expires_at = (string) ( $args['suspension_expires_at'] ?? '' );
	}
}
