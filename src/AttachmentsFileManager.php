<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\RestrictMediaFileAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Main attachments file manager class.
 *
 * @since   1.0.0
 * @version 1.0.0
 */
class AttachmentsFileManager {

	/**
	 * Metadata keys that name one more file next to the main file.
	 */
	private const COMPANION_KEYS = array( 'original_image', 'source_image', 'animated_video', 'animated_video_poster' );

	/**
	 * How WordPress names the sizes of an image and the previews of a PDF.
	 */
	private const SIZE_NAME_PATTERN = '/-(\d+x\d+|pdf(-\d+)?)\.[^.]+$/';

	/**
	 * Set file as protected.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @param int                $attachment_id The attachment ID.
	 * @param array<string,bool> $options The options: update_post (bool).
	 *
	 * @return bool True if the file was protected, false if it was already protected.
	 */
	public function set_file_as_protected( int $attachment_id, array $options = array() ): bool {
		if ( '1' !== get_post_meta( $attachment_id, '_restricted_file', true ) ) {
			// Move file to protected directory
			if ( false === $this->move_to_protected_directory( $attachment_id, $options ) ) {
				rmfa_log_error( 'rmfa_set_file_as_protected_move_to_protected_directory_failed:' . $attachment_id );
				return false;
			}

			// Set the file as restricted
			update_post_meta( $attachment_id, '_restricted_file', '1' );

			// Clear the cache for the media post IDs
			rmfa_delete_cache( 'rmfa_media_post_ids_' . $attachment_id );

			return true;
		}

		// File is already protected.
		return false;
	}

	/**
	 * Set file as unprotected.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @param int                $attachment_id The attachment ID.
	 * @param array<string,bool> $options The options: update_post (bool).
	 *
	 * @return bool True if the file was unprotected, false if it was already unprotected.
	 */
	public function set_file_as_unprotected( int $attachment_id, array $options = array() ): bool {
		if ( '1' === get_post_meta( $attachment_id, '_restricted_file', true ) ) {
			// Move file back to regular uploads directory
			if ( false === $this->move_back_to_uploads_directory( $attachment_id, $options ) ) {
				rmfa_log_error( 'rmfa_set_file_as_unprotected_move_back_to_uploads_directory_failed:' . $attachment_id );
				return false;
			}

			// Delete the restricted file meta
			delete_post_meta( $attachment_id, '_restricted_file' );

			// Clear the cache for the media post IDs
			rmfa_delete_cache( 'rmfa_media_post_ids_' . $attachment_id );

			return true;
		}

		// File is already unprotected.
		return false;
	}

	/**
	 * Move file to protected directory.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @param int                $attachment_id Attachment ID.
	 * @param array<string,bool> $options The options: update_post (bool).
	 *
	 * @return bool True if the file was moved to the protected directory, false otherwise.
	 */
	private function move_to_protected_directory( int $attachment_id, array $options = array() ): bool {
		$file_path = get_attached_file( $attachment_id );
		if ( false === $file_path ) {
			return false;
		}

		$was_restricted = ! empty( rmfa_get_media_protected_file_hash( $attachment_id ) );
		$this->ensure_file_hash( $attachment_id );
		$upload_dir    = wp_upload_dir();
		$protected_dir = $upload_dir['basedir'] . '/' . RESTRICT_MEDIA_FILE_ACCESS_PROTECTED_DIR;

		// Get the relative path from uploads directory, maintaining original structure
		$relative_path = str_replace( $upload_dir['basedir'] . '/', '', $file_path );
		$relative_dir  = dirname( $relative_path );

		// If the relative directory is '.', it means flat structure
		$new_protected_dir = '.' === $relative_dir ?
			$protected_dir :
			$protected_dir . '/' . $relative_dir;

		// Get all sizes of the attachment
		$metadata = wp_get_attachment_metadata( $attachment_id, true );

		if ( false === $metadata ) {
			rmfa_log_error( 'rmfa_move_to_protected_directory_metadata_not_found:' . $attachment_id );
			return false;
		}

		$old_media_url = wp_get_attachment_url( $attachment_id );

		if ( false === $old_media_url ) {
			rmfa_log_error( 'rmfa_move_to_protected_directory_old_media_url_not_found:' . $attachment_id );
			return false;
		}

		$old_media_metadata = $metadata;

		( new ProtectedDirectory() )->guard();

		$this->store_original_paths( $attachment_id, $file_path, $metadata );

		$new_protected_dir = $this->move_files_to_protected_directory( $attachment_id, $file_path, $new_protected_dir, $metadata, $was_restricted );

		if ( '' === $new_protected_dir ) {
			$this->cleanup_original_paths( $attachment_id );
			rmfa_log_error( 'rmfa_move_to_protected_directory_move_failed:' . $attachment_id );
			return false;
		}

		// Saving the metadata would start the automatic restriction again.
		delete_post_meta( $attachment_id, '_rmfa_pending_auto_restrict' );
		delete_post_meta( $attachment_id, '_rmfa_has_own_public_files' );

		$this->update_metadata_for_protected_file( $attachment_id, $metadata, str_replace( $protected_dir . '/', '', $new_protected_dir . '/' . basename( $file_path ) ) );

		$new_media_url = wp_get_attachment_url( $attachment_id );

		if ( false === $new_media_url ) {
			rmfa_log_error( 'rmfa_move_to_protected_directory_new_media_url_not_found:' . $attachment_id );
			return false;
		}

		$new_media_metadata = wp_get_attachment_metadata( $attachment_id, true );

		if ( false === $new_media_metadata ) {
			rmfa_log_error( 'rmfa_move_to_protected_directory_new_media_metadata_not_found:' . $attachment_id );
			return false;
		}

		$this->replace_file_urls( $attachment_id, $old_media_url, $old_media_metadata, $new_media_url, $new_media_metadata, 'protected', $options );

		return true;
	}

	/**
	 * Move file back to regular uploads directory.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @param int                $attachment_id Attachment ID.
	 * @param array<string,bool> $options The options: update_post (bool).
	 *
	 * @return bool True if the file was moved back to the uploads directory, false otherwise.
	 */
	private function move_back_to_uploads_directory( int $attachment_id, array $options = array() ): bool {
		$file_path = get_attached_file( $attachment_id );
		if ( false === $file_path ) {
			return false;
		}

		$upload_dir = wp_upload_dir();

		if ( strpos( $file_path, $upload_dir['basedir'] . '/' . RESTRICT_MEDIA_FILE_ACCESS_PROTECTED_DIR . '/' ) === 0 ) {
			// Get original file path
			$original_file_path = get_post_meta( $attachment_id, '_original_file_path', true );

			if ( empty( $original_file_path ) ) {
				rmfa_log_error( 'rmfa_move_back_to_uploads_directory_original_file_path_not_found:' . $attachment_id );
				return false;
			}

			// Editing a protected image renames it, but never moves it to another folder.
			$original_file_path = dirname( $original_file_path ) . '/' . basename( $file_path );

			// Get all sizes of the attachment
			$metadata = wp_get_attachment_metadata( $attachment_id, true );

			if ( false === $metadata ) {
				rmfa_log_error( 'rmfa_move_back_to_uploads_directory_metadata_not_found:' . $attachment_id );
				return false;
			}

			$old_media_url = wp_get_attachment_url( $attachment_id );

			if ( false === $old_media_url ) {
				rmfa_log_error( 'rmfa_move_back_to_uploads_directory_old_media_url_not_found:' . $attachment_id );
				return false;
			}

			$old_media_metadata = $metadata;

			$new_dir = $this->move_files_back_to_original_location( $attachment_id, $file_path, dirname( $original_file_path ), $metadata );

			if ( '' === $new_dir ) {
				rmfa_log_error( 'rmfa_move_back_to_uploads_directory_move_failed:' . $attachment_id );
				return false;
			}

			$original_file_path = $new_dir . '/' . basename( $file_path );
			$this->update_metadata_for_unprotected_file( $attachment_id, $metadata, $original_file_path );
			$this->cleanup_original_paths( $attachment_id );
			update_post_meta( $attachment_id, '_rmfa_has_own_public_files', '1' );

			$new_media_url = wp_get_attachment_url( $attachment_id );

			if ( false === $new_media_url ) {
				rmfa_log_error( 'rmfa_move_back_to_uploads_directory_new_media_url_not_found:' . $attachment_id );
				return false;
			}

			$new_media_metadata = wp_get_attachment_metadata( $attachment_id, true );

			if ( false === $new_media_metadata ) {
				rmfa_log_error( 'rmfa_move_back_to_uploads_directory_new_media_metadata_not_found:' . $attachment_id );
				return false;
			}

			$this->replace_file_urls( $attachment_id, $old_media_url, $old_media_metadata, $new_media_url, $new_media_metadata, 'unprotected', $options );

			return true;
		}

		return false;
	}

	/**
	 * Replace file URLs in post content using tracking system.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @param int                 $attachment_id      The attachment ID.
	 * @param string              $old_media_url      The old media URL.
	 * @param array<string,mixed> $old_media_metadata The old media metadata.
	 * @param string              $new_media_url      The new media URL.
	 * @param array<string,mixed> $new_media_metadata The new media metadata.
	 * @param string              $type               The type of file (protected or unprotected).
	 * @param array<string,bool>  $options The options: update_post (bool).
	 *
	 * @return void
	 */
	public function replace_file_urls( int $attachment_id, string $old_media_url, array $old_media_metadata, string $new_media_url, array $new_media_metadata, string $type, array $options = array() ): void {
		$urls_map    = array();
		$update_post = isset( $options['update_post'] ) ? $options['update_post'] : true;

		if ( $old_media_url === $new_media_url ) {
			return;
		}

		$urls_map = $this->build_urls_map( $attachment_id, $old_media_url, $new_media_url, $old_media_metadata, $new_media_metadata, $type );

		// Longer URLs first, because the full size URL is part of the size URLs.
		uksort( $urls_map, static fn( string $first, string $second ): int => strlen( $second ) <=> strlen( $first ) );

		update_post_meta( $attachment_id, '_restricted_file_urls_map', $urls_map );

		$this->update_urls_in_posts( $attachment_id, $urls_map, $update_post );
	}

	/**
	 * Build URLs map.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @param int          $attachment_id      The attachment ID.
	 * @param string       $old_media_url      The old media URL.
	 * @param string       $new_media_url      The new media URL.
	 * @param array<mixed> $old_media_metadata The old media metadata.
	 * @param array<mixed> $new_media_metadata The new media metadata.
	 * @param string       $type               The type of file (protected or unprotected).
	 *
	 * @return array<string,string> The URLs map.
	 */
	private function build_urls_map( int $attachment_id, string $old_media_url, string $new_media_url, array $old_media_metadata, array $new_media_metadata, string $type ): array {
		$urls_map = array();

		if ( 'protected' === $type ) {
			// A site can add query args, but the new URLs continue after the hash.
			$old_media_url = explode( '?', $old_media_url )[0];
			$new_media_url = explode( '?', $new_media_url )[0];

			foreach ( $this->get_companion_link_suffixes( $attachment_id, $old_media_metadata ) as $name => $suffix ) {
				$urls_map[ str_replace( basename( $old_media_url ), $name, $old_media_url ) ] = $new_media_url . $suffix;
			}

			if ( ! empty( $old_media_metadata['sizes'] ) ) {
				foreach ( $old_media_metadata['sizes'] as $size_info ) {
					$old_size_url              = str_replace( basename( $old_media_url ), $size_info['file'], $old_media_url );
					$new_size_url              = $new_media_url . '-' . $size_info['width'] . 'x' . $size_info['height'];
					$urls_map[ $old_size_url ] = $new_size_url;
				}
			}

			// Replace the full size URL
			$urls_map[ $old_media_url ] = $new_media_url;
			return $urls_map;
		}

		// Use the meta hash as the source of truth.
		$hash = rmfa_get_media_protected_file_hash( $attachment_id ) ?? basename( (string) wp_parse_url( $old_media_url, PHP_URL_PATH ) );

		$protected_url  = home_url( '/' . RESTRICT_MEDIA_FILE_ACCESS_PROTECTED_PATH . '/' . $hash );
		$full_size_url  = explode( '?', $new_media_url )[0];
		$directory      = dirname( (string) get_attached_file( $attachment_id ) );
		$outdated_sizes = $this->get_outdated_sizes( $attachment_id, $new_media_metadata );
		$urls_map       = array( $protected_url => $full_size_url );

		foreach ( (array) ( $new_media_metadata['sizes'] ?? array() ) as $size => $size_info ) {
			$protected_size_url = $protected_url . '-' . $size_info['width'] . 'x' . $size_info['height'];

			if ( ! isset( $outdated_sizes[ $size ] ) && Filesystem::exists( $directory . '/' . $size_info['file'] ) ) {
				$urls_map[ $protected_size_url ] = dirname( $full_size_url ) . '/' . $size_info['file'];
			}

			$urls_map[ $protected_size_url ] ??= $full_size_url;
		}

		// The protected URL ends with dimensions if the name of the image does.
		$protected_url              = dirname( $protected_url ) . '/' . basename( explode( '?', $old_media_url )[0] );
		$urls_map[ $protected_url ] = $full_size_url;

		return $this->restore_exact_urls( $attachment_id, $urls_map, $protected_url );
	}

	/**
	 * Use the exact links from before the restriction, unless the image was edited in the meantime.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int                  $attachment_id The attachment ID.
	 * @param array<string,string> $urls_map      The public URLs, keyed by protected URL.
	 * @param string               $protected_url The protected URL of the full size file.
	 *
	 * @return array<string,string> The URLs map.
	 */
	private function restore_exact_urls( int $attachment_id, array $urls_map, string $protected_url ): array {
		$directory       = dirname( (string) get_attached_file( $attachment_id ) );
		$full_size_url   = $urls_map[ $protected_url ];
		$restricted_urls = $this->get_restricted_urls_map( $attachment_id );
		$site_args       = $this->get_stored_query_args( $restricted_urls );
		$old_full_size   = array_filter( $restricted_urls, static fn( string $url ): bool => str_ends_with( $url, '/' . basename( $protected_url ) . $site_args ) );
		$is_edited       = basename( explode( '?', (string) array_key_first( $old_full_size ) )[0] ) !== basename( $full_size_url );

		foreach ( $restricted_urls as $public_url => $restricted_url ) {
			$public_url = explode( '?', $public_url )[0];
			$plain_url  = str_replace( $site_args, '', $restricted_url );
			$new_url    = $urls_map[ $plain_url ] ?? $full_size_url;
			$is_exact   = ! $is_edited || str_contains( $plain_url, '?version=' );

			if ( basename( $new_url ) === basename( $public_url ) || ( $is_exact && $new_url === $full_size_url ) ) {
				// WordPress can lose track of a file while the image is restricted. That file stays protected.
				$new_url = Filesystem::exists( $directory . '/' . basename( $public_url ) ) ? dirname( $full_size_url ) . '/' . basename( $public_url ) : $full_size_url;
			}

			$urls_map[ $plain_url ] = $new_url;

			if ( $plain_url . $site_args !== $restricted_url ) {
				$urls_map[ $restricted_url ] = $new_url;
			}
		}

		return $urls_map;
	}

	/**
	 * Get the query args a site adds to attachment URLs, which older versions stored in the URLs map.
	 *
	 * They follow the hash in every protected URL of that map, even before the dimensions of a size. The full size URL is the last one.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param array<string,string> $restricted_urls The protected URLs, keyed by public URL.
	 *
	 * @return string The query args, including the question mark. Empty if there are none.
	 */
	private function get_stored_query_args( array $restricted_urls ): string {
		$public_url = (string) array_key_last( $restricted_urls );

		return str_contains( $public_url, '?' ) ? (string) strstr( $restricted_urls[ $public_url ], '?' ) : '';
	}

	/**
	 * Get the URLs that were replaced when the attachment was restricted.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int $attachment_id The attachment ID.
	 *
	 * @return array<string,string> The protected URLs, keyed by public URL. Empty if the attachment is not restricted.
	 */
	private function get_restricted_urls_map( int $attachment_id ): array {
		$urls_map = get_post_meta( $attachment_id, '_restricted_file_urls_map', true );

		return array_filter(
			is_array( $urls_map ) ? $urls_map : array(),
			static fn( $url ): bool => is_string( $url ) && str_contains( $url, '/' . RESTRICT_MEDIA_FILE_ACCESS_PROTECTED_PATH . '/' )
		);
	}

	/**
	 * Get what follows the hash in protected links to the originals and pre-edit versions of an image.
	 *
	 * The version argument does not change the file that is served. It allows restoring the exact link later.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int          $attachment_id The attachment ID.
	 * @param array<mixed> $metadata      The unfiltered attachment metadata.
	 *
	 * @return array<string,string> The link suffixes, keyed by file name.
	 */
	private function get_companion_link_suffixes( int $attachment_id, array $metadata ): array {
		$suffixes = array();

		foreach ( (array) get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true ) as $size => $size_info ) {
			if ( is_string( $size_info['file'] ?? null ) ) {
				$dimensions = str_starts_with( (string) $size, 'full-' ) ? '' : '-' . ( $size_info['width'] ?? 0 ) . 'x' . ( $size_info['height'] ?? 0 );

				$suffixes[ $size_info['file'] ] = $dimensions . '?version=' . rawurlencode( (string) $size );
			}
		}

		foreach ( array( 'original_image', 'source_image' ) as $key ) {
			if ( is_string( $metadata[ $key ] ?? null ) ) {
				$suffixes[ $metadata[ $key ] ] = '?version=' . $key;
			}
		}

		unset( $suffixes[''] );

		return $suffixes;
	}

	/**
	 * Get the sizes that still show the image from before an edit.
	 *
	 * WordPress keeps a size in the metadata when the edited image is too small for it.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int          $attachment_id The attachment ID.
	 * @param array<mixed> $metadata      The unfiltered attachment metadata.
	 *
	 * @return array<mixed> The outdated entries of the sizes in the metadata.
	 */
	public function get_outdated_sizes( int $attachment_id, array $metadata ): array {
		$sizes = array_filter( (array) ( $metadata['sizes'] ?? array() ), static fn( $size_info ): bool => is_string( $size_info['file'] ?? null ) );
		$edits = array_map( fn( array $size_info ): string => $this->get_edit_suffix( $size_info['file'] ), $sizes );

		if ( array() === $sizes ) {
			return array();
		}

		$current_edit = $this->get_current_edit( $attachment_id, $metadata, $edits );

		// A thumbnail that could have been made again was edited or kept on its own.
		return array_filter(
			$sizes,
			fn( $size ): bool => $edits[ $size ] !== $current_edit && ! ( 'thumbnail' === $size && $this->can_make_sizes( $metadata, array( 'thumbnail' ) ) ),
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Get the edit that made the sizes which show the current image.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int                  $attachment_id The attachment ID.
	 * @param array<mixed>         $metadata      The unfiltered attachment metadata.
	 * @param array<string,string> $edits         The edit suffixes of the sizes, keyed by size.
	 *
	 * @return string The edit suffix.
	 */
	private function get_current_edit( int $attachment_id, array $metadata, array $edits ): string {
		$last_edit = $this->get_edit_suffix( basename( (string) get_attached_file( $attachment_id ) ) );

		// WordPress only makes and restores registered sizes.
		$edits = array_intersect_key( $edits, array_flip( get_intermediate_image_sizes() ) );

		if ( '' === $last_edit || in_array( $last_edit, $edits, true ) ) {
			return $last_edit;
		}

		// The last edit made no sizes. Scaling never does, and a crop can be too small for them, but only a crop makes backups of the sizes.
		$main_edits   = array_diff_key( $edits, array( 'thumbnail' => '' ) );
		$sizes_edit   = max( array( '', ...array_values( $main_edits ) ) );
		$size_files   = array_column( array_intersect_key( $metadata['sizes'], array_intersect( $edits, array( $sizes_edit ) ) ), 'file' );
		$backup_files = array_column( (array) get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true ), 'file' );
		$main_sizes   = array_diff( get_intermediate_image_sizes(), array( 'thumbnail' ) );
		$is_too_small = ! $this->can_make_sizes( $metadata, $main_sizes ) && ( array() === $size_files || array() !== array_intersect( $size_files, $backup_files ) );

		return $is_too_small ? $last_edit : $sizes_edit;
	}

	/**
	 * Check if WordPress can make any of the given sizes from the current image.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param array<mixed>  $metadata The attachment metadata.
	 * @param array<string> $sizes    The names of the sizes.
	 *
	 * @return bool True if the image is large enough for one of the sizes, false otherwise.
	 */
	private function can_make_sizes( array $metadata, array $sizes ): bool {
		foreach ( array_intersect_key( wp_get_registered_image_subsizes(), array_flip( $sizes ) ) as $size ) {
			if ( false !== image_resize_dimensions( (int) ( $metadata['width'] ?? 0 ), (int) ( $metadata['height'] ?? 0 ), $size['width'], $size['height'], $size['crop'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get the suffix WordPress gives the files of an edited image.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param string $file_name The file name.
	 *
	 * @return string The suffix, or an empty string if the file is not from an edit.
	 */
	private function get_edit_suffix( string $file_name ): string {
		return 1 === preg_match( '/.*(-e\d{13})[-.]/', $file_name, $matches ) ? $matches[1] : '';
	}

	/**
	 * Update URLs in posts.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @param int                  $attachment_id The attachment ID.
	 * @param array<string,string> $urls_map The URLs map.
	 * @param bool                 $update_post Whether to update the post.
	 */
	private function update_urls_in_posts( int $attachment_id, array $urls_map, bool $update_post ): void {
		$affected_posts = rmfa_get_posts_with_media_url( $attachment_id );
		if ( ! empty( $affected_posts ) ) {
			$this->update_tracked_posts_content( $affected_posts, $urls_map, $update_post );
		}
	}

	/**
	 * Update content in tracked posts.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @param array<int>           $post_ids Array of post IDs to update.
	 * @param array<string,string> $urls_map Array of URL mappings.
	 * @param bool                 $update_post Whether to trigger post update actions.
	 *
	 * @return void
	 */
	private function update_tracked_posts_content( array $post_ids, array $urls_map, bool $update_post ): void {
		global $wpdb;

		foreach ( $post_ids as $post_id ) {
			// Get the post content
			$post_content = get_post_field( 'post_content', $post_id );

			if ( empty( $post_content ) ) {
				continue;
			}

			$updated_content = $post_content;
			$content_changed = false;

			// Replace all URLs in the content
			foreach ( $urls_map as $search_url => $replace_url ) {
				if ( strpos( $updated_content, $search_url ) !== false ) {
					$updated_content = str_replace( $search_url, $replace_url, $updated_content );
					$content_changed = true;
				}
			}

			// Only update if content actually changed
			if ( $content_changed ) {
				// Update the post content directly
				$wpdb->update(
					$wpdb->posts,
					array( 'post_content' => $updated_content ),
					array( 'ID' => $post_id ),
					array( '%s' ),
					array( '%d' )
				);

				// Clear post cache
				clean_post_cache( $post_id );

				// Trigger post update if requested
				if ( $update_post ) {
					wp_update_post(
						array(
							'ID'    => $post_id,
							'title' => get_the_title( $post_id ),
						)
					);
				}
			}
		}
	}

	/**
	 * Get salt for file hashing.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @return string
	 */
	private function get_hash_salt(): string {
		// Try to use WordPress auth salt first
		if ( defined( 'AUTH_SALT' ) ) {
			return AUTH_SALT;
		}

		// Fallback to plugin-specific salt
		$salt = get_option( 'rmfa_hash_salt' );
		if ( empty( $salt ) ) {
			$salt = wp_generate_password( 64, true, true );
			update_option( 'rmfa_hash_salt', $salt );
		}

		return $salt;
	}

	/**
	 * Ensure file has a hash.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @param int $attachment_id The attachment ID.
	 */
	private function ensure_file_hash( int $attachment_id ): void {
		$file_hash = rmfa_get_media_protected_file_hash( $attachment_id );
		if ( empty( $file_hash ) ) {
			$salt      = $this->get_hash_salt();
			$file_path = get_attached_file( $attachment_id );

			// If the file path is not found, log an error and return.
			if ( false === $file_path ) {
				rmfa_log_error( 'rmfa_ensure_file_hash_file_path_not_found:' . $attachment_id );
				return;
			}

			$file_title = basename( $file_path );
			$random_str = wp_generate_password( 8, false );
			$file_hash  = hash( 'sha256', $salt . $file_title . $random_str );
			update_post_meta( $attachment_id, '_protected_file_hash', $file_hash );
		}
	}

	/**
	 * Store original file paths.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @param int          $attachment_id The attachment ID.
	 * @param string       $file_path     The file path.
	 * @param array<mixed> $metadata      The attachment metadata.
	 */
	private function store_original_paths( int $attachment_id, string $file_path, array $metadata ): void {
		update_post_meta( $attachment_id, '_original_file_path', $file_path );
		if ( ! empty( $metadata['sizes'] ) ) {
			$original_sizes_paths = array();
			$file_dir             = dirname( $file_path );
			foreach ( $metadata['sizes'] as $size => $size_info ) {
				$original_sizes_paths[ $size ] = $file_dir . '/' . $size_info['file'];
			}
			update_post_meta( $attachment_id, '_original_sizes_paths', $original_sizes_paths );
		}
	}

	/**
	 * Get the names of all files stored next to an attachment's main file: sizes, originals and pre-edit versions.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int          $attachment_id The attachment ID.
	 * @param array<mixed> $metadata      The unfiltered attachment metadata.
	 *
	 * @return array<string> The file names.
	 */
	public function get_companion_file_names( int $attachment_id, array $metadata ): array {
		$names = array_intersect_key( $metadata, array_flip( self::COMPANION_KEYS ) );

		// Not the whole metadata: its parent_image entry names a file of another attachment.
		$groups = array(
			$metadata['sizes'] ?? array(),
			$metadata['sources'] ?? array(),
			get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true ),
		);
		array_walk_recursive(
			$groups,
			static function ( $value, $key ) use ( &$names ): void {
				if ( 'file' === $key ) {
					$names[] = $value;
				}
			}
		);

		return array_unique( array_diff( array_map( 'wp_basename', array_filter( $names, 'is_string' ) ), array( '', '.', '..' ) ) );
	}

	/**
	 * Find a directory where no other file has the name of one of an attachment's files.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int                  $attachment_id The attachment ID.
	 * @param string               $directory     The directory to move the files to.
	 * @param array<string>        $names         The names of all files of the attachment, including missing ones.
	 * @param array<string,string> $sources       The current file paths by file name.
	 * @param array<string>        $copied_names  The names of the files that also stay where they are.
	 *
	 * @return string The directory, or a folder in it for this attachment only.
	 */
	private function find_free_directory( int $attachment_id, string $directory, array $names, array $sources, array $copied_names ): string {
		$free_directory = $directory;
		$current_paths  = $sources + array_fill_keys( $names, '' );
		$number         = 1;

		while ( $this->has_taken_name( $free_directory, $current_paths, $copied_names ) ) {
			$free_directory = $directory . '/attachment-' . $attachment_id . ( 1 === $number ? '' : '-' . $number );
			$current_paths  = $sources;
			++$number;
		}

		return $free_directory;
	}

	/**
	 * Check if a directory already has another file with the name of one of an attachment's files.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param string               $directory    The directory.
	 * @param array<string,string> $sources      The current file paths by file name.
	 * @param array<string>        $copied_names The names of the files that also stay where they are.
	 *
	 * @return bool True if a name is taken.
	 */
	private function has_taken_name( string $directory, array $sources, array $copied_names ): bool {
		foreach ( $sources as $name => $source ) {
			$target = $directory . '/' . $name;

			if ( Filesystem::exists( $target ) && ( $target !== $source || in_array( (string) $name, $copied_names, true ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get the names of all files that move with an attachment.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int          $attachment_id The attachment ID.
	 * @param string       $file_path     The path of the main file.
	 * @param array<mixed> $metadata      The attachment metadata.
	 *
	 * @return array<string> The file names, with the main file first.
	 */
	private function get_movable_file_names( int $attachment_id, string $file_path, array $metadata ): array {
		$names    = array( basename( $file_path ), ...array_values( $this->get_companion_file_names( $attachment_id, $metadata ) ) );
		$original = $this->get_unlisted_original_name( $file_path, $metadata );

		if ( '' !== $original && ! $this->is_listed_by_another_attachment( $attachment_id, dirname( $file_path ), $original ) ) {
			$names[] = $original;
		}

		return array_unique( $names );
	}

	/**
	 * Check if a file with the name of a scaled image's original is another upload.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int    $attachment_id The attachment ID.
	 * @param string $folder        The path of the folder.
	 * @param string $original      The name of the original.
	 *
	 * @return bool True if another attachment lists a file of that name, unless it has a different one in its own folder.
	 */
	private function is_listed_by_another_attachment( int $attachment_id, string $folder, string $original ): bool {
		$file_size = Filesystem::size( $folder . '/' . $original );

		foreach ( $this->find_other_owners( $attachment_id, $folder, $original ) as $other_id => $has_own_file ) {
			$own_file         = dirname( (string) get_attached_file( $other_id ) ) . '/' . $original;
			$is_another_image = $has_own_file && ! in_array( $file_size, array( 0, Filesystem::size( $own_file ) ), true );

			if ( ! $is_another_image && ! $this->is_unlisted_original( $other_id, $original ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check if a file can only belong to an attachment because it has the name of a scaled image's original.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int    $attachment_id The attachment ID.
	 * @param string $name          The file name.
	 *
	 * @return bool True if the metadata does not list the original.
	 */
	private function is_unlisted_original( int $attachment_id, string $name ): bool {
		return $this->get_unlisted_original_name( (string) get_attached_file( $attachment_id ), (array) wp_get_attachment_metadata( $attachment_id, true ) ) === $name;
	}

	/**
	 * Get the name the original of a scaled image has if the metadata does not list it.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param string       $file_path The path of the main file.
	 * @param array<mixed> $metadata  The attachment metadata.
	 *
	 * @return string The file name. Empty if the image is not scaled or the metadata lists the original.
	 */
	private function get_unlisted_original_name( string $file_path, array $metadata ): string {
		$name     = wp_basename( $file_path );
		$original = (string) preg_replace( '/-scaled(-e\d{13})?(\.[^.]+)$/', '$2', $name );

		return empty( $metadata['original_image'] ) && $original !== $name ? $original : '';
	}

	/**
	 * Move or copy all files of an attachment, or none of them.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int                  $attachment_id The attachment ID.
	 * @param array<string,string> $sources       The current file paths by file name.
	 * @param array<string>        $copied_names  The names of the files that also stay where they are.
	 * @param string               $new_dir       The directory to move the files to.
	 *
	 * @return bool False if a file could not be moved. All files are where they were then.
	 */
	private function move_files( int $attachment_id, array $sources, array $copied_names, string $new_dir ): bool {
		$sources     = array_filter( $sources, static fn( string $source ): bool => dirname( $source ) !== $new_dir );
		$directories = array_unique( array( $new_dir, ...array_values( array_map( 'dirname', $sources ) ) ) );
		$moved_files = array();

		if ( array() === $sources ) {
			return true;
		}

		wp_mkdir_p( $new_dir );

		// The main file comes last, so that a move that was interrupted can be repeated.
		foreach ( array_reverse( $sources, true ) as $name => $source ) {
			$target  = $new_dir . '/' . $name;
			$is_copy = in_array( (string) $name, $copied_names, true );

			if ( $is_copy ? Filesystem::copy( $source, $target ) : Filesystem::move( $source, $target ) ) {
				$moved_files[ $target ] = $is_copy ? '' : $source;
				continue;
			}

			rmfa_log_error( 'rmfa_move_files_failed:' . $attachment_id . ':' . $name );

			foreach ( $moved_files as $moved_file => $old_path ) {
				'' === $old_path ? Filesystem::delete( $moved_file ) : Filesystem::move( $moved_file, $old_path );
			}

			$this->delete_empty_attachment_directories( $directories );

			return false;
		}

		$this->delete_empty_attachment_directories( $directories );

		return true;
	}

	/**
	 * Delete the folders for one attachment that are empty.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param array<string> $directories The directories.
	 *
	 * @return void
	 */
	private function delete_empty_attachment_directories( array $directories ): void {
		foreach ( (array) preg_grep( '#/attachment-\d+(-\d+)?$#', $directories ) as $directory ) {
			if ( array() === Filesystem::dirlist( (string) $directory ) ) {
				Filesystem::delete( (string) $directory );
			}
		}
	}

	/**
	 * Move files to protected directory.
	 *
	 * @since   1.0.0
	 * @version 1.5.2
	 *
	 * @param int          $attachment_id  The attachment ID.
	 * @param string       $file_path      The file path.
	 * @param string       $protected_dir  The directory for the files.
	 * @param array<mixed> $metadata       The attachment metadata.
	 * @param bool         $was_restricted Whether the attachment has been restricted before.
	 *
	 * @return string The directory of the files, which is a folder for this attachment only if a name is taken. Empty if a file could not be moved.
	 */
	private function move_files_to_protected_directory( int $attachment_id, string $file_path, string $protected_dir, array $metadata, bool $was_restricted ): string {
		$stored_sizes = $this->get_stored_file_sizes( $attachment_id, $metadata );
		$sources      = array();
		$copied_names = array();
		$names        = $this->get_movable_file_names( $attachment_id, $file_path, $metadata );

		foreach ( $names as $name ) {
			$public_path    = dirname( $file_path ) . '/' . $name;
			$protected_path = $protected_dir . '/' . $name;
			$other_ids      = $was_restricted && Filesystem::exists( $protected_path ) ? $this->find_other_owner_ids( $attachment_id, $protected_dir, $name ) : array();

			if ( $was_restricted && $this->is_own_protected_file( $attachment_id, $public_path, $protected_path, $stored_sizes[ $name ] ?? 0, $other_ids ) ) {
				$sources[ $name ] = $protected_path;

				if ( array() !== $other_ids ) {
					$copied_names[] = $name;
				}
			} elseif ( Filesystem::exists( $public_path ) ) {
				$sources[ $name ] = $public_path;
			}
		}

		$new_dir = $this->find_free_directory( $attachment_id, $protected_dir, $names, $sources, $copied_names );

		if ( ! $this->move_files( $attachment_id, $sources, $copied_names, $new_dir ) ) {
			return '';
		}

		if ( isset( $sources[ basename( $file_path ) ] ) ) {
			update_attached_file( $attachment_id, $new_dir . '/' . basename( $file_path ) );
		}

		return $new_dir;
	}

	/**
	 * Update metadata for protected file.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @param int          $attachment_id The attachment ID.
	 * @param array<mixed> $metadata      The attachment metadata.
	 * @param string       $relative_path The relative path.
	 */
	private function update_metadata_for_protected_file( int $attachment_id, array $metadata, string $relative_path ): void {
		if ( ! empty( $metadata ) ) {
			if ( ! empty( $metadata['file'] ) ) {
				$metadata['file'] = RESTRICT_MEDIA_FILE_ACCESS_PROTECTED_DIR . '/' . $relative_path;
			}
			wp_update_attachment_metadata( $attachment_id, $metadata );
		}
	}

	/**
	 * Move files back to original location.
	 *
	 * @since   1.0.0
	 * @version 1.5.2
	 *
	 * @param int          $attachment_id The attachment ID.
	 * @param string       $file_path     The current file path.
	 * @param string       $public_dir    The original directory.
	 * @param array<mixed> $metadata      The attachment metadata.
	 *
	 * @return string The directory of the files, which is a folder for this attachment only if a name is taken. Empty if a file could not be moved.
	 */
	private function move_files_back_to_original_location( int $attachment_id, string $file_path, string $public_dir, array $metadata ): string {
		$stored_sizes = $this->get_stored_file_sizes( $attachment_id, $metadata );
		$sources      = array();
		$copied_names = array();
		$misplaced    = array();
		$names        = $this->get_movable_file_names( $attachment_id, $file_path, $metadata );

		foreach ( $this->find_misplaced_size_files( $attachment_id, $file_path, $this->get_companion_file_names( $attachment_id, $metadata ) ) as $size_file ) {
			$misplaced += array( basename( $size_file ) => $size_file );
		}

		foreach ( $names as $name ) {
			$source = $this->find_file_to_publish( $attachment_id, $public_dir . '/' . $name, dirname( $file_path ) . '/' . $name, $misplaced[ $name ] ?? '', $stored_sizes[ $name ] ?? 0 );

			if ( '' === $source['path'] ) {
				continue;
			}

			$sources[ $name ] = $source['path'];

			if ( $source['is_shared'] ) {
				$copied_names[] = $name;
			}
		}

		if ( ! isset( $sources[ basename( $file_path ) ] ) && Filesystem::exists( $file_path ) ) {
			return '';
		}

		$names = array_filter( $names, fn( string $name ): bool => isset( $sources[ $name ] ) || ! $this->is_public_file_of_same_image( $attachment_id, $public_dir . '/' . $name, $stored_sizes[ $name ] ?? 0 ) );

		$new_dir = $this->find_free_directory( $attachment_id, $public_dir, $names, $sources, $copied_names );

		if ( ! $this->move_files( $attachment_id, $sources, $copied_names, $new_dir ) ) {
			return '';
		}

		if ( isset( $sources[ basename( $file_path ) ] ) ) {
			update_attached_file( $attachment_id, $new_dir . '/' . basename( $file_path ) );
		}

		// A translation of the attachment can follow it to the new path.
		foreach ( $copied_names as $name ) {
			if ( ! $this->is_file_of_another_attachment( $attachment_id, dirname( $sources[ $name ] ), $name ) ) {
				Filesystem::delete( $sources[ $name ] );
			}
		}

		return $new_dir;
	}

	/**
	 * Check if a file that stayed in the public folder belongs to an attachment, although a translation of it can have it too.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int    $attachment_id The attachment ID.
	 * @param string $public_path   The path of the file.
	 * @param int    $stored_size   The stored size of the attachment's file, or 0.
	 *
	 * @return bool True if the file has the stored size, or if only attachments with the same main file have it.
	 */
	private function is_public_file_of_same_image( int $attachment_id, string $public_path, int $stored_size ): bool {
		if ( ! Filesystem::exists( $public_path ) || 0 !== $stored_size ) {
			return Filesystem::size( $public_path ) === $stored_size;
		}

		$get_main_name = static fn( int $image_id ): string => (string) preg_replace( '/-e\d{13}(\.[^.]+)$/', '$1', wp_basename( (string) get_attached_file( $image_id ) ) );
		$other_ids     = $this->find_other_owner_ids( $attachment_id, dirname( $public_path ), basename( $public_path ) );

		return array() === array_diff( array_map( $get_main_name, $other_ids ), array( $get_main_name( $attachment_id ) ) );
	}

	/**
	 * Find the file to use for an attachment that will no longer be restricted.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int    $attachment_id  The attachment ID.
	 * @param string $public_path    The path of the file in the public folder.
	 * @param string $protected_path The path of the file in the protected directory.
	 * @param string $misplaced_path The path of the file in another folder of the protected directory, or empty.
	 * @param int    $stored_size    The stored size of the file, or 0.
	 *
	 * @return array{path: string, is_shared: bool} The file path, which is empty if there is no file, and whether other attachments use the file too.
	 */
	private function find_file_to_publish( int $attachment_id, string $public_path, string $protected_path, string $misplaced_path, int $stored_size ): array {
		$is_companion = get_attached_file( $attachment_id ) !== $protected_path;
		$is_original  = $is_companion && 1 !== preg_match( self::SIZE_NAME_PATTERN, $protected_path );
		$is_unlisted  = $this->is_unlisted_original( $attachment_id, basename( $public_path ) );
		$other_owners = Filesystem::exists( $protected_path ) ? $this->find_other_owners( $attachment_id, dirname( $protected_path ), basename( $protected_path ) ) : array();
		$other_ids    = array_keys( $other_owners, false, true );
		$is_missing   = ! Filesystem::exists( $protected_path ) || array() !== $other_ids;

		if ( '' !== $misplaced_path && $is_missing && $this->find_path_by_size( array( $protected_path, $misplaced_path ), $stored_size ) !== $protected_path ) {
			$protected_path = $misplaced_path;
			$other_owners   = array();
			$other_ids      = array();
		}

		if ( $this->is_own_public_file( $attachment_id, $public_path, $protected_path, $stored_size, $other_ids ) ) {
			return array(
				'path'      => $public_path,
				'is_shared' => array() !== $this->find_public_file_owner_ids( $attachment_id, $public_path, dirname( $protected_path ) ),
			);
		}

		if ( $this->is_known_file_of_another_attachment( $this->find_possible_owner_ids( $attachment_id, $other_owners, dirname( $public_path ), 0 !== $stored_size || $is_original ), $protected_path, $stored_size, $is_companion ) ) {
			rmfa_log_error( 'rmfa_protected_file_of_another_attachment:' . $attachment_id . ':' . basename( $protected_path ) );
			$protected_path = '';
		}

		return array(
			'path'      => '' !== $protected_path && Filesystem::exists( $protected_path ) ? $protected_path : '',
			'is_shared' => array() !== array_filter( $other_ids, fn( int $other_id ): bool => $is_unlisted || ! $this->is_unlisted_original( $other_id, basename( $public_path ) ) ),
		);
	}

	/**
	 * Find the attachments that a protected file can belong to instead of the one that wants to take it.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int             $attachment_id The attachment that wants to take the file.
	 * @param array<int,bool> $other_owners  Whether each attachment with a file of that name has its own file in another folder.
	 * @param string          $public_dir    The public folder of the attachment that wants to take the file.
	 * @param bool            $is_comparable Whether to include newer attachments that have their own file, which can also be a copy of this one.
	 *
	 * @return array<int> The attachment IDs.
	 */
	private function find_possible_owner_ids( int $attachment_id, array $other_owners, string $public_dir, bool $is_comparable ): array {
		$upload_folder = $this->get_upload_folder( $public_dir );
		$owner_ids     = array();

		foreach ( $other_owners as $other_id => $has_own_file ) {
			$is_possible = $has_own_file ? $is_comparable || $other_id < $attachment_id : $this->can_have_protected_files( $other_id );

			if ( $is_possible && $this->get_upload_folder( dirname( (string) get_attached_file( $other_id ) ) ) === $upload_folder ) {
				$owner_ids[] = $other_id;
			}
		}

		return $owner_ids;
	}

	/**
	 * Check if an attachment can have files of its own in the protected directory.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int $attachment_id The attachment ID.
	 *
	 * @return bool True if its files were moved there, or if an older version made it public, which could leave files behind.
	 */
	private function can_have_protected_files( int $attachment_id ): bool {
		if ( rmfa_is_media_restricted( $attachment_id ) ) {
			return str_contains( (string) get_attached_file( $attachment_id ), '/' . RESTRICT_MEDIA_FILE_ACCESS_PROTECTED_DIR . '/' );
		}

		return '' !== get_post_meta( $attachment_id, '_protected_file_hash', true ) && '1' !== get_post_meta( $attachment_id, '_rmfa_has_own_public_files', true );
	}

	/**
	 * Get the folder a file was uploaded to.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param string $folder The folder the file is in now.
	 *
	 * @return string The path without the protected directory and the folder for one attachment.
	 */
	private function get_upload_folder( string $folder ): string {
		return (string) preg_replace( '#/attachment-\d+(-\d+)?$#', '', str_replace( '/' . RESTRICT_MEDIA_FILE_ACCESS_PROTECTED_DIR, '', wp_normalize_path( $folder ) ) );
	}

	/**
	 * Protect the files of a restored image, because older versions left the originals of edited images in the public folder.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int          $attachment_id The attachment ID.
	 * @param array<mixed> $metadata      The metadata of the restored image.
	 *
	 * @return void
	 */
	public function protect_restored_files( int $attachment_id, array $metadata ): void {
		$file_path = (string) get_attached_file( $attachment_id );

		if ( ! rmfa_is_media_restricted( $attachment_id ) || Filesystem::exists( $file_path ) ) {
			return;
		}

		if ( array() === $this->find_files_left_in_public_folder( $attachment_id, array( basename( $file_path ) ) ) ) {
			return;
		}

		$restricted_urls = $this->get_restricted_urls_map( $attachment_id );
		$public_url      = dirname( explode( '?', (string) array_key_last( $restricted_urls ) )[0] );
		$protected_url   = home_url( '/' . RESTRICT_MEDIA_FILE_ACCESS_PROTECTED_PATH . '/' . rmfa_get_media_protected_file_hash( $attachment_id ) );
		$link_suffixes   = $this->get_companion_link_suffixes( $attachment_id, $metadata );
		$urls_map        = array();

		foreach ( $this->find_files_left_in_public_folder( $attachment_id, $this->get_companion_file_names( $attachment_id, $metadata ) ) as $public_path ) {
			$name = basename( $public_path );

			if ( Filesystem::move( $public_path, dirname( $file_path ) . '/' . $name ) ) {
				$urls_map[ $public_url . '/' . $name ] = $protected_url . ( $link_suffixes[ $name ] ?? '' );
			}
		}

		if ( array() !== $restricted_urls ) {
			update_post_meta( $attachment_id, '_restricted_file_urls_map', $urls_map + $restricted_urls );

			// Saving a post removes embeds if the user may not write them.
			$this->update_urls_in_posts( $attachment_id, $urls_map, current_user_can( 'unfiltered_html' ) );
		}
	}

	/**
	 * Find files of a restricted attachment that older versions left in the public folder.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int           $attachment_id The attachment ID.
	 * @param array<string> $names         The names of the attachment's files.
	 *
	 * @return array<string> The file paths.
	 */
	public function find_files_left_in_public_folder( int $attachment_id, array $names ): array {
		$public_dir  = wp_normalize_path( dirname( (string) get_post_meta( $attachment_id, '_original_file_path', true ) ) . '/' );
		$uploads_dir = wp_normalize_path( wp_upload_dir()['basedir'] . '/' );

		// On a copied site, the stored path can lead to the uploads folder of the other site.
		if ( ! str_starts_with( $public_dir, $uploads_dir ) || str_contains( $public_dir, '/' . RESTRICT_MEDIA_FILE_ACCESS_PROTECTED_DIR . '/' ) ) {
			return array();
		}

		$file_paths = array_map( static fn( string $name ): string => $public_dir . $name, array_unique( $names ) );

		return array_filter( $file_paths, fn( string $file_path ): bool => $this->is_left_in_public_folder( $attachment_id, $file_path ) );
	}

	/**
	 * Check if a file of a restricted attachment is still in the public folder.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int    $attachment_id The attachment ID.
	 * @param string $file_path     The path of the file in the public folder.
	 *
	 * @return bool True if the file exists and does not belong to another attachment.
	 */
	private function is_left_in_public_folder( int $attachment_id, string $file_path ): bool {
		return Filesystem::exists( $file_path ) && ! $this->is_file_of_another_attachment( $attachment_id, dirname( $file_path ), basename( $file_path ) );
	}

	/**
	 * Get the file sizes WordPress stored when it created the files of an image.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int          $attachment_id The attachment ID.
	 * @param array<mixed> $metadata      The unfiltered attachment metadata.
	 *
	 * @return array<string,int> The sizes in bytes by file name.
	 */
	private function get_stored_file_sizes( int $attachment_id, array $metadata ): array {
		$backup_sizes = (array) get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
		$main_files   = array_filter( $backup_sizes, static fn( $size_name ): bool => str_starts_with( (string) $size_name, 'full-' ), ARRAY_FILTER_USE_KEY );
		$stored_sizes = array();

		foreach ( array( array_diff_key( $backup_sizes, $main_files ), (array) ( $metadata['sizes'] ?? array() ), $main_files, array( $metadata ) ) as $index => $files ) {
			// Without sizes to compare with, the value of a main file can come from the protected file of another image.
			if ( $index > 1 && array() === $stored_sizes ) {
				break;
			}

			foreach ( $files as $file_info ) {
				if ( is_array( $file_info ) && is_string( $file_info['file'] ?? null ) && ! empty( $file_info['filesize'] ) ) {
					$stored_sizes[ wp_basename( $file_info['file'] ) ] = (int) $file_info['filesize'];
				}
			}
		}

		return $stored_sizes;
	}

	/**
	 * Check if the file in the public folder is the one of a restricted attachment.
	 *
	 * Older versions left a file public if its name was taken in the protected directory, and used the file they found there.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int        $attachment_id  The attachment ID.
	 * @param string     $public_path    The path of the file in the public folder.
	 * @param string     $protected_path The path of the file with the same name in the protected directory.
	 * @param int        $stored_size    The stored size of the attachment's file, or 0.
	 * @param array<int> $other_ids      The other attachments the protected file can belong to.
	 *
	 * @return bool True if the public file is the one to use for the attachment.
	 */
	private function is_own_public_file( int $attachment_id, string $public_path, string $protected_path, int $stored_size, array $other_ids ): bool {
		if ( ! Filesystem::exists( $public_path ) ) {
			return false;
		}

		$path_of_stored_size = $this->find_path_by_size( array( $public_path, $protected_path ), $stored_size );

		if ( $path_of_stored_size === $public_path && Filesystem::exists( $protected_path ) ) {
			return true;
		}

		// If thumbnails were regenerated while two images shared a file, the stored size can be the one of the other image.
		if ( $path_of_stored_size === $protected_path && array() === $other_ids ) {
			return false;
		}

		if ( array() !== $this->find_public_file_owner_ids( $attachment_id, $public_path, dirname( $protected_path ) ) ) {
			return false;
		}

		if ( ! Filesystem::exists( $protected_path ) ) {
			return true;
		}

		if ( str_starts_with( basename( dirname( $protected_path ) ), 'attachment-' ) ) {
			return false;
		}

		$public_main_path = dirname( $public_path ) . '/' . basename( (string) get_attached_file( $attachment_id ) );

		return ( ! Filesystem::exists( $public_main_path ) || array() === $this->find_public_file_owner_ids( $attachment_id, $public_main_path, dirname( $protected_path ) ) )
			&& ! $this->is_public_file_of_newer_attachment( $attachment_id, $public_path, $other_ids );
	}

	/**
	 * Check if a file in the protected directory is the one of an attachment that is not restricted now.
	 *
	 * Older versions left a file protected if its name was taken in the public folder, and used the file they found there.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int        $attachment_id  The attachment ID.
	 * @param string     $public_path    The path of the file in the public folder.
	 * @param string     $protected_path The path of the file with the same name in the protected directory.
	 * @param int        $stored_size    The stored size of the attachment's file, or 0.
	 * @param array<int> $other_ids      The other attachments the protected file can belong to.
	 *
	 * @return bool True if the protected file is the one to use for the attachment.
	 */
	private function is_own_protected_file( int $attachment_id, string $public_path, string $protected_path, int $stored_size, array $other_ids ): bool {
		if ( ! Filesystem::exists( $protected_path ) ) {
			return false;
		}

		if ( ! Filesystem::exists( $public_path ) ) {
			return array() === $other_ids || $this->is_protected_file_of_older_attachment( $attachment_id, $protected_path, $stored_size, $other_ids );
		}

		// Only older versions could give an attachment the public file of another one.
		if ( '1' === get_post_meta( $attachment_id, '_rmfa_has_own_public_files', true ) ) {
			return false;
		}

		if ( $this->find_path_by_size( array( $public_path, $protected_path ), $stored_size ) === $public_path && ! $this->is_stored_size_of_another_attachment( $attachment_id, $public_path ) ) {
			return false;
		}

		return array() !== $this->find_public_file_owner_ids( $attachment_id, $public_path, dirname( $protected_path ) )
			|| $this->is_public_file_of_newer_attachment( $attachment_id, $public_path, $other_ids );
	}

	/**
	 * Check if a public file also has the size WordPress stored for another attachment.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int    $attachment_id The attachment ID.
	 * @param string $public_path   The path of the file.
	 *
	 * @return bool True if the size does not show which attachment the file belongs to.
	 */
	private function is_stored_size_of_another_attachment( int $attachment_id, string $public_path ): bool {
		foreach ( $this->find_other_owner_ids( $attachment_id, dirname( $public_path ), basename( $public_path ) ) as $other_id ) {
			if ( $this->has_stored_file_size( $other_id, $public_path ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check if a protected file is the one of an attachment that has no public file, and not of a newer attachment that uses it.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int                  $attachment_id  The attachment ID.
	 * @param string               $protected_path The path of the file in the protected directory.
	 * @param int                  $stored_size    The stored size of the attachment's file, or 0.
	 * @param non-empty-array<int> $other_ids      The other attachments the protected file can belong to.
	 *
	 * @return bool True if the protected file is the one to use for the attachment.
	 */
	private function is_protected_file_of_older_attachment( int $attachment_id, string $protected_path, int $stored_size, array $other_ids ): bool {
		if ( min( $other_ids ) < $attachment_id ) {
			return false;
		}

		if ( Filesystem::size( $protected_path ) === $stored_size ) {
			return true;
		}

		$is_companion = basename( (string) get_attached_file( $attachment_id ) ) !== basename( $protected_path );

		// With its own public files, the attachment did not leave a protected file behind.
		return '1' !== get_post_meta( $attachment_id, '_rmfa_has_own_public_files', true )
			&& ! $this->is_known_file_of_another_attachment( $other_ids, $protected_path, $stored_size, $is_companion )
			&& ! $this->is_main_file_of_another_attachment( $attachment_id, $protected_path, $other_ids );
	}

	/**
	 * Check if a file has the size WordPress stored for the main file of another attachment, the only one it stores for documents.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int        $attachment_id  The attachment ID.
	 * @param string     $protected_path The path of the file.
	 * @param array<int> $other_ids      The other attachments the file can belong to.
	 *
	 * @return bool True if the file has the size of another attachment, and not the one of this attachment.
	 */
	private function is_main_file_of_another_attachment( int $attachment_id, string $protected_path, array $other_ids ): bool {
		$get_size  = static fn( int $file_id ): int => (int) ( ( (array) wp_get_attachment_metadata( $file_id, true ) )['filesize'] ?? 0 );
		$file_size = Filesystem::size( $protected_path );

		return ! in_array( $get_size( $attachment_id ), array( 0, $file_size ), true ) && in_array( $file_size, array_map( $get_size, $other_ids ), true );
	}

	/**
	 * Find the one file that has a size.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param array<string> $file_paths The file paths.
	 * @param int           $size       The size in bytes, or 0 if it is not known.
	 *
	 * @return string The file path. Empty if no file or more than one has the size.
	 */
	private function find_path_by_size( array $file_paths, int $size ): string {
		$matching_paths = array_filter( $file_paths, static fn( string $file_path ): bool => 0 !== $size && Filesystem::size( $file_path ) === $size );

		return 1 === count( $matching_paths ) ? (string) reset( $matching_paths ) : '';
	}

	/**
	 * Check if a protected file is known to belong to another attachment.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param array<int> $other_ids      The other attachments that have, or had, a file with that name.
	 * @param string     $protected_path The path of the file.
	 * @param int        $stored_size    The stored size of the file to look for, or 0.
	 * @param bool       $is_companion   Whether the file to look for is not the main file.
	 *
	 * @return bool True if the file is not the one to look for.
	 */
	private function is_known_file_of_another_attachment( array $other_ids, string $protected_path, int $stored_size, bool $is_companion ): bool {
		if ( Filesystem::size( $protected_path ) === $stored_size ) {
			return false;
		}

		foreach ( $other_ids as $other_id ) {
			$is_moved_main_file = get_attached_file( $other_id ) === $protected_path && ! Filesystem::exists( (string) get_post_meta( $other_id, '_original_file_path', true ) );

			if ( ( $is_moved_main_file && $is_companion ) || $this->has_stored_file_size( $other_id, $protected_path ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check if a public file belongs to a newer attachment that shares the protected file of that name.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int        $attachment_id The attachment ID.
	 * @param string     $public_path   The path of the file in the public folder.
	 * @param array<int> $other_ids     The other attachments the protected file can belong to.
	 *
	 * @return bool True if a newer attachment from the same folder shares the protected file.
	 */
	private function is_public_file_of_newer_attachment( int $attachment_id, string $public_path, array $other_ids ): bool {
		$public_dir = wp_normalize_path( dirname( $public_path ) );

		// A newer attachment could only get the name while the file of the older one was protected.
		foreach ( $other_ids as $other_id ) {
			if ( $other_id > $attachment_id && wp_normalize_path( dirname( (string) get_post_meta( $other_id, '_original_file_path', true ) ) ) === $public_dir ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Find size files of an attachment that older versions stored in another folder of the protected directory.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int           $attachment_id The attachment ID.
	 * @param string        $file_path     The path of the protected main file.
	 * @param array<string> $names         The names of the attachment's files.
	 *
	 * @return array<string> The file paths.
	 */
	public function find_misplaced_size_files( int $attachment_id, string $file_path, array $names ): array {
		$protected_dir = wp_upload_dir()['basedir'] . '/' . RESTRICT_MEDIA_FILE_ACCESS_PROTECTED_DIR;
		$year          = substr( dirname( str_replace( $protected_dir . '/', '', $file_path ) ), 0, 4 );
		$folders       = array_diff( array( $protected_dir, $protected_dir . '/' . $year ), array( dirname( $file_path ), $protected_dir . '/.' ) );
		$size_files    = array();

		foreach ( (array) preg_grep( self::SIZE_NAME_PATTERN, array_unique( $names ) ) as $name ) {
			foreach ( $folders as $folder ) {
				if ( Filesystem::exists( $folder . '/' . $name ) && ! $this->is_file_of_another_attachment( $attachment_id, $folder, (string) $name ) ) {
					$size_files[] = $folder . '/' . $name;
				}
			}
		}

		return $size_files;
	}

	/**
	 * Check if a file can belong to another attachment.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int    $attachment_id The attachment ID.
	 * @param string $folder        The path of the folder.
	 * @param string $name          The file name.
	 *
	 * @return bool True if another attachment has a file of that name in the folder, or nowhere else.
	 */
	private function is_file_of_another_attachment( int $attachment_id, string $folder, string $name ): bool {
		return array() !== $this->find_other_owner_ids( $attachment_id, $folder, $name );
	}

	/**
	 * Find the other attachments a file in the public folder can belong to.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int    $attachment_id The attachment ID.
	 * @param string $public_path   The path of the file.
	 * @param string $protected_dir The directory of the attachment's protected files.
	 *
	 * @return array<int> The attachment IDs.
	 */
	private function find_public_file_owner_ids( int $attachment_id, string $public_path, string $protected_dir ): array {
		$owner_ids = $this->find_other_owner_ids( $attachment_id, dirname( $public_path ), basename( $public_path ) );

		if ( str_starts_with( basename( $protected_dir ), 'attachment-' ) ) {
			return $owner_ids;
		}

		$public_main_path = dirname( $public_path ) . '/' . basename( (string) get_attached_file( $attachment_id ) );

		// Older versions could not move the file of an older attachment back if a newer one had its name, and used the file of the newer one.
		return array_filter(
			$owner_ids,
			fn( int $owner_id ): bool => $owner_id > $attachment_id
				|| ( '1' === get_post_meta( $owner_id, '_rmfa_has_own_public_files', true ) && ! $this->is_unlisted_original( $owner_id, basename( $public_path ) ) )
				|| $this->has_stored_file_size( $owner_id, $public_path )
				|| $this->has_stored_file_size( $owner_id, $public_main_path )
		);
	}

	/**
	 * Check if a file has the size WordPress stored for the file of an attachment with that name.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int    $attachment_id The attachment ID.
	 * @param string $file_path     The path of the file.
	 *
	 * @return bool True if a size is stored and the file has it.
	 */
	private function has_stored_file_size( int $attachment_id, string $file_path ): bool {
		$stored_sizes = $this->get_stored_file_sizes( $attachment_id, (array) wp_get_attachment_metadata( $attachment_id, true ) );
		$stored_size  = $stored_sizes[ basename( $file_path ) ] ?? 0;

		return 0 !== $stored_size && Filesystem::size( $file_path ) === $stored_size;
	}

	/**
	 * Find the other attachments a file can belong to.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int    $attachment_id The attachment ID.
	 * @param string $folder        The path of the folder.
	 * @param string $name          The file name.
	 *
	 * @return array<int> The attachment IDs. If the search fails, an ID no attachment has.
	 */
	private function find_other_owner_ids( int $attachment_id, string $folder, string $name ): array {
		return array_keys( $this->find_other_owners( $attachment_id, $folder, $name ), false, true );
	}

	/**
	 * Find the other attachments that have, or had, a file with a name in a folder.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int    $attachment_id The attachment ID.
	 * @param string $folder        The path of the folder.
	 * @param string $name          The file name.
	 *
	 * @return array<int,bool> Whether the attachment now has its own file in another folder, by attachment ID. If the search fails, an ID no attachment has.
	 */
	private function find_other_owners( int $attachment_id, string $folder, string $name ): array {
		global $wpdb;

		$folder          = wp_normalize_path( $folder );
		$relative_folder = str_replace( array( wp_normalize_path( wp_upload_dir()['basedir'] . '/' ), RESTRICT_MEDIA_FILE_ACCESS_PROTECTED_DIR . '/' ), '', $folder . '/' );
		$like_name       = $wpdb->esc_like( $name );
		$like_scaled     = (string) preg_replace( '/(\.[^.]+)$/', '-scaled%$1', $like_name );

		$other_attachment_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT main_file.post_id FROM {$wpdb->postmeta} main_file
			 LEFT JOIN {$wpdb->postmeta} other_files
			   ON other_files.post_id = main_file.post_id
			   AND other_files.meta_key IN ( '_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_original_sizes_paths' )
			 WHERE main_file.meta_key IN ( '_wp_attached_file', '_original_file_path' )
			   AND main_file.post_id <> %d
			   AND main_file.meta_value LIKE %s
			   AND ( main_file.meta_value = %s OR main_file.meta_value LIKE %s OR main_file.meta_value LIKE %s OR main_file.meta_value LIKE %s OR other_files.meta_value LIKE %s OR other_files.meta_value LIKE %s )",
				$attachment_id,
				'%' . $wpdb->esc_like( $relative_folder ) . '%',
				$name,
				$like_scaled,
				'%/' . $like_name,
				'%/' . $like_scaled,
				'%"' . $like_name . '"%',
				'%/' . $like_name . '"%'
			)
		);

		if ( '' !== $wpdb->last_error ) {
			return array( PHP_INT_MAX => false );
		}

		$owners              = array();
		$is_protected_folder = str_contains( $folder . '/', '/' . RESTRICT_MEDIA_FILE_ACCESS_PROTECTED_DIR . '/' );

		foreach ( array_map( 'intval', $other_attachment_ids ) as $other_attachment_id ) {
			$other_file     = (string) get_attached_file( $other_attachment_id );
			$other_metadata = (array) wp_get_attachment_metadata( $other_attachment_id, true );
			$other_folder   = wp_normalize_path( dirname( $other_file ) );
			$public_folders = array(
				str_replace( '/' . RESTRICT_MEDIA_FILE_ACCESS_PROTECTED_DIR, '', $other_folder ),
				wp_normalize_path( dirname( (string) get_post_meta( $other_attachment_id, '_original_file_path', true ) ) ),
			);

			// Older versions only stored files in other folders of the protected directory.
			if ( ! $is_protected_folder && ! in_array( $folder, $public_folders, true ) ) {
				continue;
			}

			// The query also finds other mentions of the name, for example in the parent image of a crop.
			$other_names = array_merge(
				array( $other_file, $this->get_unlisted_original_name( $other_file, $other_metadata ) ),
				$this->get_companion_file_names( $other_attachment_id, $other_metadata ),
				array_filter( (array) get_post_meta( $other_attachment_id, '_original_sizes_paths', true ), 'is_string' )
			);

			if ( in_array( $name, array_map( 'wp_basename', $other_names ), true ) ) {
				$owners[ $other_attachment_id ] = $other_folder !== $folder && Filesystem::exists( $other_folder . '/' . $name );
			}
		}

		return $owners;
	}

	/**
	 * Update metadata for unprotected file.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @param int          $attachment_id      The attachment ID.
	 * @param array<mixed> $metadata           The attachment metadata.
	 * @param string       $original_file_path The original file path.
	 */
	private function update_metadata_for_unprotected_file( int $attachment_id, array $metadata, string $original_file_path ): void {
		if ( ! empty( $metadata ) ) {
			$upload_dir       = wp_upload_dir();
			$metadata['file'] = str_replace( $upload_dir['basedir'] . '/', '', $original_file_path );
			wp_update_attachment_metadata( $attachment_id, $metadata );
		}
	}

	/**
	 * Cleanup original paths.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @param int $attachment_id The attachment ID.
	 */
	private function cleanup_original_paths( int $attachment_id ): void {
		delete_post_meta( $attachment_id, '_original_file_path' );
		delete_post_meta( $attachment_id, '_original_sizes_paths' );
	}
}
