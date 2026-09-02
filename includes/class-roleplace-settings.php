<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Settings {
	public const PAGE_OPTION = 'roleplace_place_page_id';
	public const PLACE_LABEL_OPTION = 'roleplace_place_label';
	public const PARTICIPANT_LABEL_OPTION = 'roleplace_participant_label';
	public const HOST_LABEL_OPTION = 'roleplace_host_label';
	public const AGE_POLICY_ACKNOWLEDGEMENT_OPTION = 'roleplace_age_policy_acknowledgement_required';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_init', array( self::class, 'settings' ) );
		add_action( 'admin_notices', array( self::class, 'notices' ) );
		add_action( 'before_delete_post', array( self::class, 'page_deleted' ) );
		add_action( 'trashed_post', array( self::class, 'page_deleted' ) );
	}

	public static function page_id(): int {
		return absint( get_option( self::PAGE_OPTION, 0 ) );
	}

	public static function requires_age_policy_acknowledgement(): bool {
		return 1 === (int) get_option( self::AGE_POLICY_ACKNOWLEDGEMENT_OPTION, 0 );
	}

	public static function menu(): void {
		add_menu_page( __( 'Role.Place', 'roleplace' ), __( 'Role.Place', 'roleplace' ), 'roleplace_manage_settings', 'roleplace', array( self::class, 'render' ), 'dashicons-format-chat', 58 );
		add_submenu_page( 'roleplace', __( 'Role.Place Settings', 'roleplace' ), __( 'Settings', 'roleplace' ), 'roleplace_manage_settings', 'roleplace', array( self::class, 'render' ) );
	}

	public static function settings(): void {
		register_setting(
			'roleplace',
			self::PAGE_OPTION,
			array(
				'type'              => 'integer',
				'sanitize_callback' => array( self::class, 'sanitize_page' ),
				'default'           => 0,
			)
		);
		register_setting(
			'roleplace',
			self::AGE_POLICY_ACKNOWLEDGEMENT_OPTION,
			array(
				'type'              => 'boolean',
				'sanitize_callback' => static fn( mixed $value ): int => empty( $value ) ? 0 : 1,
				'default'           => 0,
			)
		);
		foreach (
			array(
				self::PLACE_LABEL_OPTION       => 'Place',
				self::PARTICIPANT_LABEL_OPTION => 'Character',
				self::HOST_LABEL_OPTION        => 'Host',
			) as $option => $default
		) {
			register_setting(
				'roleplace',
				$option,
				array(
					'type'              => 'string',
					'sanitize_callback' => static function ( mixed $value ) use ( $default ): string {
						$value = sanitize_text_field( is_scalar( $value ) ? (string) $value : '' );
						return '' !== $value ? $value : $default;
					},
					'default'           => $default,
				)
			);
		}
	}

	public static function sanitize_page( mixed $value ): int {
		$page_id = absint( $value );
		if ( 0 === $page_id ) {
			return 0;
		}
		$page = get_post( $page_id );
		if ( ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status ) {
			add_settings_error( self::PAGE_OPTION, 'invalid_place_page', __( 'The RolePlace Place must be a published WordPress page.', 'roleplace' ) );
			return self::page_id();
		}
		return $page_id;
	}

	public static function render(): void {
		if ( ! current_user_can( 'roleplace_manage_settings' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'RolePlace settings', 'roleplace' ); ?></h1>
			<form action="options.php" method="post">
				<?php settings_fields( 'roleplace' ); ?>
				<table class="form-table" role="presentation"><tbody><tr>
					<th scope="row"><label for="roleplace-place-page"><?php esc_html_e( 'Place page', 'roleplace' ); ?></label></th>
					<td>
						<?php
						wp_dropdown_pages(
							array(
								'name'              => self::PAGE_OPTION,
								'id'                => 'roleplace-place-page',
								'show_option_none'  => __( '— Select a published page —', 'roleplace' ),
								'option_none_value' => '0',
								'selected'          => self::page_id(),
								'post_status'       => 'publish',
							)
						);
						?>
						<p class="description"><?php esc_html_e( 'The stored page content must contain both the RolePlace Conversation and RolePlace Interaction blocks. Exclude this page from page caches, reverse proxies, CDNs, and third-party prefetch or prerender tools.', 'roleplace' ); ?></p>
					</td>
				</tr>
				<?php
				foreach (
					array(
						self::PLACE_LABEL_OPTION       => __( 'Place term', 'roleplace' ),
						self::PARTICIPANT_LABEL_OPTION => __( 'Participant term', 'roleplace' ),
						self::HOST_LABEL_OPTION        => __( 'Host term', 'roleplace' ),
					) as $option => $label
				) :
					?>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $option ); ?>"><?php echo esc_html( $label ); ?></label></th>
						<td><input class="regular-text" id="<?php echo esc_attr( $option ); ?>" name="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) get_option( $option, 'roleplace_place_label' === $option ? 'Place' : ( 'roleplace_participant_label' === $option ? 'Character' : 'Host' ) ) ); ?>" type="text"></td>
					</tr>
				<?php endforeach; ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Registration acknowledgement', 'roleplace' ); ?></th>
					<td>
						<label for="<?php echo esc_attr( self::AGE_POLICY_ACKNOWLEDGEMENT_OPTION ); ?>">
							<input id="<?php echo esc_attr( self::AGE_POLICY_ACKNOWLEDGEMENT_OPTION ); ?>" name="<?php echo esc_attr( self::AGE_POLICY_ACKNOWLEDGEMENT_OPTION ); ?>" value="1" type="checkbox" <?php checked( self::requires_age_policy_acknowledgement() ); ?>>
							<?php esc_html_e( 'Require an 18+ and site-policy acknowledgement on the native WordPress registration form', 'roleplace' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'Off by default. When enabled, registration is rejected unless the checkbox is selected. The acknowledgement links to the WordPress Privacy Policy when one is configured.', 'roleplace' ); ?></p>
					</td>
				</tr>
				</tbody></table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	public static function notices(): void {
		if ( ! current_user_can( 'roleplace_manage_settings' ) ) {
			return;
		}
		if ( ! RolePlace_Installer::is_ready() ) {
			$error = get_option( RolePlace_Installer::ERROR_OPTION, __( 'The RolePlace database schema is not ready.', 'roleplace' ) );
			printf( '<div class="notice notice-error"><p><strong>RolePlace:</strong> %s</p></div>', esc_html( $error ) );
			return;
		}
		$page_id = self::page_id();
		$page    = $page_id ? get_post( $page_id ) : null;
		if ( ! $page || 'publish' !== $page->post_status ) {
			printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html__( 'RolePlace needs a published Place page. Configure it under Role.Place → Settings.', 'roleplace' ) );
			return;
		}
		$found = RolePlace_Plugin::find_required_blocks( $page->post_content );
		if ( ! $found['conversation'] || ! $found['interaction'] ) {
			printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html__( 'The assigned RolePlace page must directly contain both the Conversation and Interaction blocks. Nested Core layout blocks are supported.', 'roleplace' ) );
		}
	}

	public static function page_deleted( int $post_id ): void {
		if ( self::page_id() === $post_id ) {
			delete_option( self::PAGE_OPTION );
		}
	}
}
