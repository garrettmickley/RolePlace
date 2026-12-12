<?php
/** Exercise the real activation and admin upgrade paths with in-memory options. */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'ROLEPLACE_SCHEMA_VERSION', '2' );
require dirname( __DIR__, 2 ) . '/includes/class-roleplace-installer.php';
require dirname( __DIR__, 2 ) . '/includes/class-roleplace-migration.php';

function get_option( $name, $default = false ) {
	global $options;
	return $options[ $name ] ?? $default;
}

function update_option( $name, $value, $autoload = null ) {
	global $options, $changes;
	$changes[]        = $name;
	$options[ $name ] = $value;
}

function delete_option( $name ) {
	global $options, $changes;
	$changes[] = $name;
	unset( $options[ $name ] );
}

function wp_generate_uuid4() {
	return '00000000-0000-4000-8000-000000000001';
}

// Simulate a competing migration holding the lock. Never reach database work.
function add_option( $name, $value, $deprecated = '', $autoload = null ) {
	global $lock_attempts;
	if ( RolePlace_Migration::LOCK_OPTION !== $name ) {
		throw new RuntimeException( 'Unexpected option creation: ' . $name );
	}
	++$lock_attempts;
	return false;
}

$ready    = array(
	RolePlace_Installer::STATUS_OPTION => 'ready',
	RolePlace_Migration::STATUS_OPTION => 'complete',
	RolePlace_Migration::WRITES_OPTION => '1',
	'roleplace_schema_version'         => ROLEPLACE_SCHEMA_VERSION,
);
$stuck    = array( RolePlace_Installer::STATUS_OPTION => 'upgrading' ) + $ready;
$disabled = array( RolePlace_Migration::WRITES_OPTION => '0' );
$failed   = array(
	RolePlace_Installer::STATUS_OPTION => 'failed',
	RolePlace_Installer::ERROR_OPTION  => 'Previous installation error',
);

$checks        = array();
$changes       = array();
$lock_attempts = 0;
$options       = $ready;
for ( $cycle = 1; $cycle <= 2; ++$cycle ) {
	RolePlace_Installer::deactivate();
	RolePlace_Installer::activate();
	$checks[ "Reactivation $cycle leaves a ready installation untouched." ] =
		RolePlace_Installer::is_ready() && $ready === $options && ! $changes && ! $lock_attempts;
}

foreach ( array( 'activate', 'maybe_upgrade' ) as $entry ) {
	$options       = $stuck;
	$changes       = array();
	$lock_attempts = 0;
	RolePlace_Installer::$entry();
	$recovered = RolePlace_Installer::is_ready();
	RolePlace_Installer::maybe_upgrade();
	$checks[ "$entry repairs only the stale installer status, once." ] =
		$recovered && $ready === $options && array( RolePlace_Installer::STATUS_OPTION ) === $changes && ! $lock_attempts;
}

foreach ( array(
	'A ready site with writes disabled' => $disabled + $ready,
	'A stuck site with writes disabled' => $disabled + $stuck,
	'A recorded installation failure'   => $failed + $ready,
) as $case => $before ) {
	$options       = $before;
	$changes       = array();
	$lock_attempts = 0;
	RolePlace_Installer::activate();
	RolePlace_Installer::maybe_upgrade();
	$checks[ "$case keeps its original settings." ] = $options === $before && ! $lock_attempts;
}

$lock = array( RolePlace_Migration::LOCK_OPTION => array( 'owner' => 'another-process', 'expires' => time() + 300 ) );
foreach ( array(
	'Fresh installation' => array(),
	'Outdated schema'    => array( 'roleplace_schema_version' => '1' ) + $stuck,
	'Failed migration'   => array( RolePlace_Migration::STATUS_OPTION => 'failed' ) + $failed + $disabled + $ready,
	'Running migration'  => array( RolePlace_Migration::STATUS_OPTION => 'running' ) + $disabled + $stuck,
) as $case => $initial ) {
	$before        = $initial + $lock;
	$options       = $before;
	$changes       = array();
	$lock_attempts = 0;
	RolePlace_Installer::activate();
	RolePlace_Installer::maybe_upgrade();
	$checks[ "$case uses the migration path and respects an existing lock." ] =
		2 === $lock_attempts && $options === $before && ! RolePlace_Installer::is_ready();
}

foreach ( $checks as $description => $passed ) {
	echo ( $passed ? 'PASS ' : 'FAIL ' ) . $description . PHP_EOL;
}
exit( in_array( false, $checks, true ) ? 1 : 0 );
