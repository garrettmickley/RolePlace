<?php

class RolePlace_Block_Discovery_Test extends WP_UnitTestCase {
	public function test_finds_required_blocks_recursively(): void {
		$content = '<!-- wp:group --><div class="wp-block-group"><!-- wp:roleplace/conversation /--><!-- wp:columns --><div class="wp-block-columns"><!-- wp:roleplace/interaction /--></div><!-- /wp:columns --></div><!-- /wp:group -->';
		$this->assertSame( array( 'conversation' => true, 'interaction' => true ), RolePlace_Plugin::find_required_blocks( $content ) );
	}

	public function test_does_not_expand_synced_pattern_reference(): void {
		$content = '<!-- wp:block {"ref":123} /-->';
		$this->assertSame( array( 'conversation' => false, 'interaction' => false ), RolePlace_Plugin::find_required_blocks( $content ) );
	}
}
