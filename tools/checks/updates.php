<?php
/** Offline GitHub release and WordPress upgrader fixtures. */
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'ROLEPLACE_DIR', __DIR__ . '/' );
define( 'WP_CONTENT_DIR', dirname( __DIR__, 2 ) );
define( 'ROLEPLACE_FILE', WP_CONTENT_DIR . '/roleplace-alpha.php' );
define( 'ROLEPLACE_VERSION', '0.2.0-beta.1' );
const REPO = 'https://github.com/garrettmickley/RolePlace';
require WP_CONTENT_DIR . '/includes/class-roleplace-updates.php';

function check( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}
class WP_Error {
	public function __construct( public $code, public $message ) {}
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function __( $text ) { return $text; }
function esc_html__( $text ) { return $text; }
function esc_url( $url ) { return $url; }
function add_filter( $hook, $callback, $priority, $count ) { $GLOBALS['hooks'][ $hook ] = $callback; }
function plugin_basename( $file ) { return $GLOBALS['basename']; }
function wp_safe_remote_get( $url, $args ) {
	check( 'https://api.github.com/repos/garrettmickley/RolePlace/releases' === $url, 'Wrong release feed' );
	++$GLOBALS['requests'];
	return $GLOBALS['response'];
}
function wp_remote_retrieve_response_code( $response ) { return $response[0]; }
function wp_remote_retrieve_body( $response ) { return $response[1]; }
function get_site_transient( $key ) { return $GLOBALS['updates']; }
function download_url( $url ) { return $GLOBALS['download']; }
function wp_delete_file( $path ) { unlink( $path ); }
function get_plugin_data( $file ) { return $GLOBALS['headers']; }
function is_php_version_compatible( $version ) { return '8.1' === $version; }
function is_wp_version_compatible( $version ) { return '6.8' === $version; }
function trailingslashit( $path ) { return rtrim( $path, '/' ) . '/'; }
function untrailingslashit( $path ) { return rtrim( $path, '/' ); }

function release( string $version ): array {
	return array(
		'draft'      => false,
		'prerelease' => str_contains( $version, '-beta.' ),
		'tag_name'   => 'v' . $version,
		'assets'     => array(
			array(
				'name'                 => 'roleplace.zip',
				'state'                => 'uploaded',
				'browser_download_url' => REPO . '/releases/download/v' . $version . '/roleplace.zip',
				'digest'               => 'sha256:' . hash( 'sha256', 'fixture' ),
			),
		),
	);
}

RolePlace_Updates::register();
$check    = $hooks['update_plugins_github.com'];
$basename = 'custom/roleplace-alpha.php';
$data     = array( 'UpdateURI' => REPO, 'Version' => ROLEPLACE_VERSION );
$requests = 0;
check( 'other' === $check( 'other', $data, 'other/plugin.php' ), 'Hijacked another GitHub plugin' );
check( ! $check( false, array( 'UpdateURI' => 'other' ), $basename ) && ! $requests, 'Unexpected request' );

foreach ( array( new WP_Error( 'timeout', '' ), array( 403, '{}' ), array( 200, 'bad' ), array( 200, '[]' ) ) as $response ) {
	$result = $check( false, $data, $basename );
	check( ROLEPLACE_VERSION === $result['version'] && '' === $result['package'], 'Failed check offered a package' );
}

$valid   = release( '0.2.0-beta.10' );
$invalid = release( '9.0.0' );
$bad    = array(
	array( 'draft' => true ),
	array( 'prerelease' => true ),
	array( 'tag_name' => 'v9.0.0/other' ),
	array( 'assets' => null ),
	array( 'assets' => array( array( 'name' => 'source.zip' ) ) ),
	array( 'assets' => array( array( 'state' => 'new' ) ) ),
	array( 'assets' => array( array( 'browser_download_url' => 'https://example.invalid/roleplace.zip' ) ) ),
	array( 'assets' => array( array( 'digest' => 'sha256:invalid' ) ) ),
);
foreach ( $bad as $change ) {
	$response = array( 200, json_encode( array( array_replace_recursive( $invalid, $change ) ) ) );
	check( '' === $check( false, $data, $basename )['package'], 'Accepted invalid release' );
}
$response = array( 200, json_encode( array( $valid, release( '0.2.0-beta.2' ), release( '0.1.0' ) ) ) );
$offer    = $check( false, $data, $basename );
check( '0.2.0-beta.10' === $offer['version'] && $valid['assets'][0]['browser_download_url'] === $offer['package'], 'Wrong beta' );
$data['Version'] = '0.2.0-beta.10';
check( '' === $check( false, $data, $basename )['package'], 'Offered the same or an older version' );
$data['Version'] = '0.1.0';
check( '' === $check( false, $data, $basename )['package'], 'Stable install received a beta' );
$response = array( 200, json_encode( array( release( '0.2.0' ), $valid ) ) );
check( '0.2.0' === $check( false, $data, $basename )['version'], 'Stable update missing' );
$data['Version'] = ROLEPLACE_VERSION;
check( '0.2.0' === $check( false, $data, $basename )['version'], 'Beta did not graduate to stable' );

$offer['new_version'] = $offer['version'];
$updates = (object) array( 'response' => array( $basename => (object) $offer ) );
$details = $hooks['plugins_api']( false, 'plugin_information', (object) array( 'slug' => 'roleplace' ) );
check( $details->version === $offer['version'] && str_contains( $details->sections['changelog'], $offer['url'] ), 'Wrong details' );
$extra  = array( 'plugin' => $basename );
$verify = $hooks['upgrader_pre_download'];
check( false === $verify( false, 'other', null, array() ), 'Intercepted another download' );
check( is_wp_error( $verify( false, 'other', null, $extra ) ), 'Accepted substituted URL' );
$download = tempnam( sys_get_temp_dir(), 'roleplace-' );
try {
	file_put_contents( $download, 'fixture' );
	check( $download === $verify( false, $offer['package'], null, $extra ), 'Rejected matching digest' );
	file_put_contents( $download, 'changed' );
	check( is_wp_error( $verify( false, $offer['package'], null, $extra ) ) && ! file_exists( $download ), 'Accepted or retained bad ZIP' );
} finally {
	if ( file_exists( $download ) ) {
		unlink( $download );
	}
}

$wp_filesystem = new class {
	public $target;
	public function wp_content_dir() { return WP_CONTENT_DIR . '/'; }
	public function move( $from, $to ) {
		$this->target = $to;
		return true;
	}
};
$headers = array( 'UpdateURI' => REPO, 'Version' => $offer['version'], 'RequiresWP' => '6.8', 'RequiresPHP' => '8.1' );
$source  = $hooks['upgrader_source_selection'];
check( '/work/custom/' === $source( WP_CONTENT_DIR . '/', '/work/', null, $extra ) && '/work/custom' === $wp_filesystem->target, 'Changed plugin directory' );
foreach ( array( 'UpdateURI', 'Version', 'RequiresWP', 'RequiresPHP' ) as $key ) {
	$old = $headers[ $key ];
	$headers[ $key ] = 'wrong';
	check( is_wp_error( $source( WP_CONTENT_DIR . '/', '/work/', null, $extra ) ), 'Accepted invalid ' . $key );
	$headers[ $key ] = $old;
}
echo "RolePlace release and update checks passed.\n";
