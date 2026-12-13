<?php

defined( 'ABSPATH' ) || exit;

final class RolePlace_Updates {
	private const REPOSITORY = 'https://github.com/garrettmickley/RolePlace';
	private const FEED       = 'https://api.github.com/repos/garrettmickley/RolePlace/releases';
	private const SLUG       = 'roleplace';
	private const ARCHIVE    = 'roleplace.zip';

	public static function register(): void {
		add_filter( 'update_plugins_github.com', array( self::class, 'check' ), 10, 3 );
		add_filter( 'plugins_api', array( self::class, 'details' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( self::class, 'download' ), 10, 4 );
		add_filter( 'upgrader_source_selection', array( self::class, 'source' ), 10, 4 );
	}

	// WordPress schedules checks and caches both updates and no_update entries.
	public static function check( $update, array $data, string $file ) {
		if ( plugin_basename( ROLEPLACE_FILE ) !== $file || self::REPOSITORY !== ( $data['UpdateURI'] ?? '' ) ) {
			return $update;
		}
		if ( file_exists( ROLEPLACE_DIR . '.git' ) || '.' === dirname( $file ) ) {
			return false;
		}

		$installed = $data['Version'];
		$current   = array(
			'slug'    => self::SLUG,
			'version' => $installed,
			'url'     => self::REPOSITORY . '/releases',
			'package' => '',
		);
		$response  = wp_safe_remote_get(
			self::FEED,
			array(
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => 1048576,
				'user-agent'          => 'RolePlace-Updater',
				'headers'             => array( 'Accept' => 'application/vnd.github+json' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return $current;
		}
		$releases = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $releases ) || ! array_is_list( $releases ) ) {
			return $current;
		}

		// GitHub's "latest" endpoint omits prereleases. Compare versions, not publication dates.
		foreach ( $releases as $release ) {
			$tag = $release['tag_name'] ?? null;
			if ( ! is_string( $tag ) || ! preg_match( '/^v(\d+\.\d+\.\d+(-beta\.\d+)?)$/D', $tag, $matches ) ) {
				continue;
			}
			$beta = isset( $matches[2] );
			if ( false !== ( $release['draft'] ?? null ) || $beta !== ( $release['prerelease'] ?? null )
				|| ( $beta && ! str_contains( $installed, '-beta.' ) )
				|| ! version_compare( $matches[1], $current['version'], '>' )
				|| ! is_array( $release['assets'] ?? null ) ) {
				continue;
			}
			$package = self::REPOSITORY . '/releases/download/' . $tag . '/' . self::ARCHIVE;
			foreach ( $release['assets'] as $asset ) {
				$digest = $asset['digest'] ?? null;
				if ( self::ARCHIVE !== ( $asset['name'] ?? null ) || 'uploaded' !== ( $asset['state'] ?? null )
					|| $package !== ( $asset['browser_download_url'] ?? null )
					|| ! is_string( $digest ) || ! preg_match( '/^sha256:[a-f0-9]{64}$/D', $digest ) ) {
					continue;
				}
				$current['version']          = $matches[1];
				$current['url']              = self::REPOSITORY . '/releases/tag/' . $tag;
				$current['package']          = $package;
				$current['roleplace_sha256'] = substr( $digest, 7 );
				break;
			}
		}
		return $current;
	}

	public static function details( $result, string $action, $args ) {
		if ( 'plugin_information' !== $action || self::SLUG !== ( $args->slug ?? '' ) ) {
			return $result;
		}
		$file    = plugin_basename( ROLEPLACE_FILE );
		$updates = get_site_transient( 'update_plugins' );
		$offer   = $updates->response[ $file ] ?? null;
		$url     = $offer->url ?? self::REPOSITORY . '/releases';
		return (object) array(
			'name'          => 'RolePlace',
			'slug'          => self::SLUG,
			'version'       => $offer->new_version ?? ROLEPLACE_VERSION,
			'homepage'      => self::REPOSITORY,
			'download_link' => $offer->package ?? '',
			'sections'      => array(
				'description' => esc_html__( 'A small, place-based, semi-synchronous roleplaying community.', 'roleplace' ),
				'changelog'   => '<a target="_blank" rel="noopener" href="' . esc_url( $url ) . '">' . esc_html__( 'Read release notes on GitHub', 'roleplace' ) . '</a>',
			),
		);
	}

	public static function download( $reply, $package, $upgrader, array $extra ) {
		$file = plugin_basename( ROLEPLACE_FILE );
		if ( $file !== ( $extra['plugin'] ?? null ) || is_wp_error( $reply ) ) {
			return $reply;
		}
		$updates = get_site_transient( 'update_plugins' );
		$offer   = $updates->response[ $file ] ?? null;
		if ( file_exists( ROLEPLACE_DIR . '.git' ) || empty( $offer->roleplace_sha256 ) || $package !== $offer->package ) {
			return new WP_Error( 'roleplace_package', __( 'RolePlace could not verify this update. Check for updates again.', 'roleplace' ) );
		}

		$path = false === $reply ? download_url( $package ) : $reply;
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		if ( ! is_string( $path ) || ! is_file( $path ) || $offer->roleplace_sha256 !== hash_file( 'sha256', $path ) ) {
			if ( false === $reply && is_string( $path ) ) {
				wp_delete_file( $path );
			}
			return new WP_Error( 'roleplace_checksum', __( 'The RolePlace download did not match the GitHub release checksum.', 'roleplace' ) );
		}
		return $path;
	}

	// Run before WordPress moves the existing plugin to its temporary backup.
	public static function source( $source, $remote_source, $upgrader, array $extra ) {
		global $wp_filesystem;

		$file = plugin_basename( ROLEPLACE_FILE );
		if ( $file !== ( $extra['plugin'] ?? null ) || is_wp_error( $source ) ) {
			return $source;
		}
		$updates = get_site_transient( 'update_plugins' );
		$version = $updates->response[ $file ]->new_version ?? '';
		$local   = str_replace( $wp_filesystem->wp_content_dir(), trailingslashit( WP_CONTENT_DIR ), $source );
		$entry   = $local . 'roleplace-alpha.php';
		$data    = is_readable( $entry ) ? get_plugin_data( $entry, false, false ) : array();
		if ( ! $version || ( $data['Version'] ?? '' ) !== $version || $data['UpdateURI'] !== self::REPOSITORY
			|| ! is_php_version_compatible( $data['RequiresPHP'] ) || ! is_wp_version_compatible( $data['RequiresWP'] ) ) {
			return new WP_Error( 'roleplace_incompatible', __( 'The RolePlace package is invalid or incompatible with this site.', 'roleplace' ) );
		}

		// Early installs may use a different directory. Keep the active plugin basename intact.
		$folder = dirname( $file );
		if ( basename( $source ) === $folder ) {
			return $source;
		}
		$target = trailingslashit( $remote_source ) . $folder;
		if ( '.' === $folder || ! $wp_filesystem->move( untrailingslashit( $source ), $target ) ) {
			return new WP_Error( 'roleplace_folder', __( 'Could not preserve the RolePlace plugin folder.', 'roleplace' ) );
		}
		return trailingslashit( $target );
	}
}
