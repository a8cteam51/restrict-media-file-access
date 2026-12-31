<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\RestrictMediaFileAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Main attachments removal class.
 *
 * @since   1.0.0
 * @version 1.0.0
 */
class AttachmentsRemoval {

	/**
	 * Attachments tracking instance.
	 *
	 * @var AttachmentsTracking
	 */
	public AttachmentsTracking $attachments_tracking;

	/**
	 * Initialize the attachments removal.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @return void
	 */
	public function initialize(): void {
		$this->attachments_tracking = new AttachmentsTracking();

		// Handle attachment deletion
		add_action( 'delete_attachment', array( $this, 'handle_attachment_deletion' ), 10, 1 );

		// WordPress reads the metadata between these two hooks
		add_filter( 'pre_delete_attachment', array( $this, 'start_using_real_folder' ), PHP_INT_MAX );
		add_action( 'delete_attachment', array( $this, 'stop_using_real_folder' ), 0 );
	}

	/**
	 * Let WordPress see the real folder of a protected file while it reads what to delete.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param mixed $delete Whether to go forward with the deletion, null by default.
	 *
	 * @return mixed The unchanged value.
	 */
	public function start_using_real_folder( $delete ) {
		if ( null === $delete ) {
			add_filter( 'wp_get_attachment_metadata', array( $this, 'use_real_folder' ), 11, 2 );
		}

		return $delete;
	}

	/**
	 * Hide the real folder of protected files again.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @return void
	 */
	public function stop_using_real_folder(): void {
		remove_filter( 'wp_get_attachment_metadata', array( $this, 'use_real_folder' ), 11 );
	}

	/**
	 * Put the real folder of a protected file in the metadata, because WordPress deletes pre-edit versions from there.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param array<mixed>|false $data          Array of metadata, or false if not found.
	 * @param int                $attachment_id Attachment post ID.
	 *
	 * @return array<mixed>|false The metadata with the real file path.
	 */
	public function use_real_folder( $data, int $attachment_id ) {
		if ( is_array( $data ) && rmfa_is_media_restricted( $attachment_id ) ) {
			$data['file'] = _wp_relative_upload_path( (string) get_attached_file( $attachment_id ) );
		}

		return $data;
	}

	/**
	 * Handle cleanup of protected files when an attachment is deleted.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @param int $attachment_id The ID of the attachment being deleted.
	 *
	 * @return void
	 */
	public function handle_attachment_deletion( int $attachment_id ): void {
		// Get posts that use this attachment before deletion
		$affected_posts = rmfa_get_posts_with_media_url( $attachment_id );

		// Remove this attachment from all posts that use it
		if ( ! empty( $affected_posts ) ) {
			foreach ( $affected_posts as $post_id ) {
				$this->attachments_tracking->remove_attachment_from_post( $attachment_id, $post_id );
			}
		}

		// Check if this was a protected file
		$is_restricted = rmfa_is_media_restricted( $attachment_id );
		if ( $is_restricted ) {
			$this->delete_protected_files( $attachment_id );
		}

		// Clear any cached data
		$this->delete_cache( $attachment_id );
	}

	/**
	 * Delete protected files.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @param int $attachment_id The ID of the attachment being deleted.
	 *
	 * @return void
	 */
	private function delete_protected_files( int $attachment_id ): void {
		// Get file path and metadata
		$file_path = get_attached_file( $attachment_id );

		// If the file path is false, the file doesn't exist, so we can't delete it.
		if ( false === $file_path ) {
			return;
		}

		$metadata = wp_get_attachment_metadata( $attachment_id, true );

		// If the metadata is false, only the main file is known.
		if ( false === $metadata ) {
			Filesystem::delete( $file_path );
			return;
		}

		// Older versions let the image editor overwrite the size names in the metadata.
		$original_sizes_paths = array_filter( (array) get_post_meta( $attachment_id, '_original_sizes_paths', true ), 'is_string' );

		$file_manager = new AttachmentsFileManager();
		$directory    = dirname( $file_path );
		$names        = array_diff(
			array_merge(
				$file_manager->get_companion_file_names( $attachment_id, $metadata ),
				array_map( 'wp_basename', $original_sizes_paths )
			),
			array( '' )
		);

		$companion_paths = array_map( static fn( string $name ): string => $directory . '/' . $name, $names );
		$misplaced_paths = $file_manager->find_misplaced_size_files( $attachment_id, $file_path, $names );
		$protected_paths = array_filter(
			array_unique( array_merge( array( $file_path ), $companion_paths, $misplaced_paths ) ),
			static fn( string $path ): bool => Filesystem::exists( $path )
		);

		// A public file with the name of a protected file belongs to something else.
		$missing_names = array_diff( $names, array_map( 'wp_basename', $protected_paths ) );
		$public_paths  = $file_manager->find_files_left_in_public_folder( $attachment_id, $missing_names );

		foreach ( array_merge( $protected_paths, $public_paths ) as $path ) {
			Filesystem::delete( $path );
		}

		if ( ! empty( $metadata['sizes'] ) ) {
			$this->delete_empty_directory( $directory );
		}
	}

	/**
	 * Delete a folder of the protected directory if it is empty.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param string $directory The directory path.
	 *
	 * @return void
	 */
	private function delete_empty_directory( string $directory ): void {
		$protected_dir = wp_upload_dir()['basedir'] . '/' . RESTRICT_MEDIA_FILE_ACCESS_PROTECTED_DIR;

		if ( str_starts_with( $directory, $protected_dir . '/' ) && Filesystem::exists( $directory ) && $this->is_directory_empty( $directory ) ) {
			Filesystem::delete_recursive( $directory );
		}
	}

	/**
	 * Delete cache.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @param int $attachment_id The ID of the attachment being deleted.
	 *
	 * @return void
	 */
	private function delete_cache( int $attachment_id ): void {
		$file_hash = rmfa_get_media_protected_file_hash( $attachment_id );
		if ( null !== $file_hash ) {
			rmfa_delete_cache( 'rmfa_attachment_id_' . $file_hash );
		}
		rmfa_delete_cache( 'rmfa_media_post_ids_' . $attachment_id );
	}

	/**
	 * Check if a directory is empty.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @param string $dir Directory path to check.
	 *
	 * @return bool True if directory is empty or doesn't exist, false otherwise.
	 */
	private function is_directory_empty( string $dir ): bool {
		if ( ! Filesystem::exists( $dir ) ) {
			return true;
		}

		$files = Filesystem::dirlist( $dir, array( 'include_hidden' => false ) );

		return false === $files || 0 === count( $files );
	}
}
