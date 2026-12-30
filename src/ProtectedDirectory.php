<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\RestrictMediaFileAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the web server from serving the protected directory directly.
 *
 * @since   1.5.1.1
 * @version 1.5.1.1
 */
class ProtectedDirectory {

	/**
	 * Option set once the guard files are in place on this site.
	 */
	private const GUARDED_OPTION = '_rmfa_protected_dir_guarded';

	/**
	 * Transient that spaces out retries when the guard files cannot be written.
	 */
	private const RETRY_TRANSIENT = '_rmfa_protected_dir_guard_retry';

	/**
	 * Files that make the directory private, keyed by file name.
	 */
	private const GUARD_FILES = array(
		'.htaccess' => <<<'HTACCESS'
			# Restricted files are served by WordPress after an access check.
			<IfModule mod_authz_core.c>
				Require all denied
			</IfModule>
			<IfModule !mod_authz_core.c>
				Order deny,allow
				Deny from all
			</IfModule>
			# Still applies when another rule grants access by file extension.
			<IfModule mod_rewrite.c>
				RewriteEngine On
				RewriteRule ^ - [F]
			</IfModule>

			HTACCESS,
		'index.php' => "<?php\n// Silence is golden.\n",
	);

	/**
	 * Initialize the protected directory service.
	 *
	 * @since   1.5.1.1
	 * @version 1.5.1.1
	 *
	 * @return void
	 */
	public function initialize(): void {
		// Activation hooks do not run on plugin updates.
		add_action( 'init', array( $this, 'maybe_guard' ) );
	}

	/**
	 * Add the guard files once per site.
	 *
	 * @since   1.5.1.1
	 * @version 1.5.1.1
	 *
	 * @return void
	 */
	public function maybe_guard(): void {
		if ( '1' === get_option( self::GUARDED_OPTION ) || false !== get_transient( self::RETRY_TRANSIENT ) ) {
			return;
		}

		if ( $this->guard() ) {
			update_option( self::GUARDED_OPTION, '1', true );
			return;
		}

		set_transient( self::RETRY_TRANSIENT, '1', HOUR_IN_SECONDS );
	}

	/**
	 * Create the protected directory and any missing guard file.
	 *
	 * @since   1.5.1.1
	 * @version 1.5.1.1
	 *
	 * @return bool True when the directory and all guard files are in place.
	 */
	public function guard(): bool {
		$directory = wp_get_upload_dir()['basedir'] . '/' . RESTRICT_MEDIA_FILE_ACCESS_PROTECTED_DIR;

		if ( ! wp_mkdir_p( $directory ) ) {
			rmfa_log_error( 'rmfa_protected_directory_not_created' );
			return false;
		}

		foreach ( self::GUARD_FILES as $name => $contents ) {
			$path = $directory . '/' . $name;

			// Not the Filesystem helper: this runs on init, where an FTP-based WP_Filesystem would be fatal.
			if ( is_file( $path ) && filesize( $path ) > 0 ) {
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( ! wp_is_writable( $directory ) || false === file_put_contents( $path, $contents ) ) {
				rmfa_log_error( 'rmfa_protected_directory_guard_not_written:' . $name );
				return false;
			}
		}

		return true;
	}
}
