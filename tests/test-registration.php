<?php

final class RolePlace_Registration_Test extends WP_UnitTestCase {
	protected function tearDown(): void {
		unset( $_POST[ RolePlace_Registration::ACKNOWLEDGEMENT_FIELD ] );
		delete_option( RolePlace_Settings::AGE_POLICY_ACKNOWLEDGEMENT_OPTION );
		parent::tearDown();
	}

	public function test_acknowledgement_is_disabled_by_default(): void {
		$this->assertFalse( RolePlace_Settings::requires_age_policy_acknowledgement() );

		ob_start();
		RolePlace_Registration::render_acknowledgement();

		$this->assertSame( '', ob_get_clean() );
	}

	public function test_enabled_acknowledgement_renders_required_checkbox(): void {
		update_option( RolePlace_Settings::AGE_POLICY_ACKNOWLEDGEMENT_OPTION, 1 );

		ob_start();
		RolePlace_Registration::render_acknowledgement();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'name="roleplace_age_policy_acknowledgement"', $output );
		$this->assertStringContainsString( 'required', $output );
		$this->assertStringContainsString( 'at least 18 years old', $output );
	}

	public function test_enabled_acknowledgement_is_validated_server_side(): void {
		update_option( RolePlace_Settings::AGE_POLICY_ACKNOWLEDGEMENT_OPTION, 1 );

		$errors = RolePlace_Registration::validate_acknowledgement( new WP_Error(), 'example', 'example@example.com' );

		$this->assertContains( 'roleplace_age_policy_required', $errors->get_error_codes() );

		$_POST[ RolePlace_Registration::ACKNOWLEDGEMENT_FIELD ] = '0';
		$errors = RolePlace_Registration::validate_acknowledgement( new WP_Error(), 'example', 'example@example.com' );

		$this->assertContains( 'roleplace_age_policy_required', $errors->get_error_codes() );

		$_POST[ RolePlace_Registration::ACKNOWLEDGEMENT_FIELD ] = '1';
		$errors = RolePlace_Registration::validate_acknowledgement( new WP_Error(), 'example', 'example@example.com' );

		$this->assertEmpty( $errors->get_error_codes() );
	}

	public function test_disabled_acknowledgement_does_not_block_registration(): void {
		$errors = RolePlace_Registration::validate_acknowledgement( new WP_Error(), 'example', 'example@example.com' );

		$this->assertEmpty( $errors->get_error_codes() );
	}
}
