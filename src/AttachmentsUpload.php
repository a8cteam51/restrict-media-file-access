<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\RestrictMediaFileAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Main attachments upload class.
 *
 * @since   1.0.0
 * @version 1.0.0
 */
class AttachmentsUpload {

	/**
	 * Initialize the attachments admin.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @return void
	 */
	public function initialize(): void {
		// Check for unique filename in protected directory
		add_filter( 'wp_unique_filename', array( $this, 'check_protected_filename' ), 99, 5 );
	}

	/**
	 * Check if filename exists in protected directory and make it unique if needed.
	 *
	 * @since   1.0.0
	 * @version 1.5.2
	 *
	 * @param string        $filename                 The proposed filename.
	 * @param string        $ext                      The file extension.
	 * @param string        $dir                      The directory path.
	 * @param callable|null $unique_filename_callback The callback that generated the filename.
	 * @param array<string> $alt_filenames            The names in the formats the file could be converted to, keyed by extension.
	 *
	 * @return string Modified filename if needed
	 *
	 * @SuppressWarnings("PHPMD.UnusedFormalParameter")
	 */
	public function check_protected_filename( string $filename, string $ext, string $dir, $unique_filename_callback = null, array $alt_filenames = array() ): string {
		$protected_path  = $this->get_protected_path( $dir );
		$protected_files = $this->list_files( $protected_path );

		// WordPress or a filter can change the extension in the filename only.
		$ext  = pathinfo( $filename, PATHINFO_EXTENSION );
		$ext  = '' === $ext ? '' : '.' . $ext;
		$name = wp_basename( $filename, $ext );

		$extensions = array_map( static fn( $extension ): string => preg_quote( (string) $extension, '~' ), array( $ext, ...array_keys( $alt_filenames ) ) );
		$ending     = '(?:-(?:\d+x\d+|scaled|rotated))?(?:' . implode( '|', $extensions ) . ')$~i';

		if ( empty( preg_grep( '~^' . preg_quote( $name, '~' ) . $ending, $protected_files ) ) && ! file_exists( $protected_path . '/' . $filename ) ) {
			return $filename;
		}

		$number = 1;

		// If the filename already ends in -n, start from that number, unless it is too long to count with
		if ( 1 === preg_match( '/-(\d{1,15})$/', $name, $matches ) ) {
			$number = intval( $matches[1] ) + 1;
			$name   = (string) preg_replace( '/-\d{1,15}$/', '', $name );
		}

		$files        = array_merge( $protected_files, $this->list_files( $dir ) );
		$used_numbers = array_flip( (array) preg_filter( '~^' . preg_quote( $name, '~' ) . '-(\d+)' . $ending, '$1', $files ) );

		do {
			$new_name = $name . '-' . $number . $ext;
			$is_taken = isset( $used_numbers[ $number ] ) || file_exists( $dir . '/' . $new_name ) || file_exists( $protected_path . '/' . $new_name );
			++$number;
		} while ( $is_taken );

		return $new_name;
	}

	/**
	 * List the files in a directory.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param string $dir The directory path.
	 *
	 * @return array<string> The file names.
	 */
	private function list_files( string $dir ): array {
		return is_readable( $dir ) ? array_filter( (array) scandir( $dir ), 'is_string' ) : array();
	}

	/**
	 * Get the protected directory that matches an upload directory.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param string $dir The directory path.
	 *
	 * @return string The path of the protected directory.
	 */
	private function get_protected_path( string $dir ): string {
		$basedir = wp_upload_dir()['basedir'];

		return $basedir . '/' . RESTRICT_MEDIA_FILE_ACCESS_PROTECTED_DIR . str_replace( $basedir, '', $dir );
	}
}
