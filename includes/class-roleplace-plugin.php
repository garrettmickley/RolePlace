<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Plugin {
	private static ?RolePlace_Coordinator $coordinator = null;

	public static function boot(): void {
		self::$coordinator = new RolePlace_Coordinator();
		RolePlace_Settings::register();
		add_action( 'admin_init', array( 'RolePlace_Installer', 'maybe_upgrade' ), 1 );
		RolePlace_Blocks::register_hooks( self::$coordinator );
		RolePlace_Archive::register();
		RolePlace_Reports::register();
		RolePlace_Suspensions::register();
		RolePlace_Character_Requests::register();
		RolePlace_Characters::register();
		RolePlace_Privacy::register();
		add_action( 'template_redirect', array( self::$coordinator, 'prepare' ), 1 );
		add_filter( 'wp_speculation_rules_href_exclude_paths', array( self::class, 'exclude_place_from_speculation' ), 10, 2 );
		add_action( 'deleted_user', array( self::class, 'deleted_user' ) );
	}

	public static function find_required_blocks( string $content ): array {
		$found = array( 'conversation' => false, 'interaction' => false );
		$walk  = static function ( array $blocks ) use ( &$walk, &$found ): void {
			foreach ( $blocks as $block ) {
				if ( 'roleplace/conversation' === ( $block['blockName'] ?? '' ) ) {
					$found['conversation'] = true;
				}
				if ( 'roleplace/interaction' === ( $block['blockName'] ?? '' ) ) {
					$found['interaction'] = true;
				}
				if ( ! empty( $block['innerBlocks'] ) ) {
					$walk( $block['innerBlocks'] );
				}
			}
		};
		$walk( parse_blocks( $content ) );
		return $found;
	}

	public static function exclude_place_from_speculation( array $paths, string $mode ): array {
		$page_id = RolePlace_Settings::page_id();
		if ( ! $page_id ) {
			return $paths;
		}
		$url  = get_permalink( $page_id );
		$path = $url ? wp_parse_url( $url, PHP_URL_PATH ) : null;
		if ( is_string( $path ) && '/' === substr( $path, 0, 1 ) ) {
			$paths[] = $path;
		}
		return array_values( array_unique( $paths ) );
	}

	public static function deleted_user( int $user_id ): void {
		global $wpdb;
		$tables       = RolePlace_Installer::tables();
		$character_id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$tables['characters']}` WHERE user_id = %d", $user_id ) );
		if ( null === $character_id ) {
			return;
		}
		$wpdb->delete( $tables['presence'], array( 'character_id' => (int) $character_id ), array( '%d' ) );
		$wpdb->delete( $tables['characters'], array( 'id' => (int) $character_id ), array( '%d' ) );
	}
}
