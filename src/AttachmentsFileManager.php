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

		// Create protected directory with same structure
		if ( ! Filesystem::exists( $new_protected_dir ) ) {
			wp_mkdir_p( $new_protected_dir );
		}

		( new ProtectedDirectory() )->guard();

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

		$this->store_original_paths( $attachment_id, $file_path, $metadata );
		$this->move_files_to_protected_directory( $attachment_id, $file_path, $new_protected_dir, $metadata );
		$this->update_metadata_for_protected_file( $attachment_id, $metadata, $relative_path );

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

			$this->move_files_back_to_original_location( $attachment_id, $file_path, $original_file_path, $metadata );
			$this->update_metadata_for_unprotected_file( $attachment_id, $metadata, $original_file_path );
			$this->cleanup_original_paths( $attachment_id );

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
				$new_url = Filesystem::exists( $directory . '/' . basename( $public_url ) ) ? $public_url : $full_size_url;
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
	 * Move an attachment's companion files to another directory.
	 *
	 * @since   1.5.2
	 * @version 1.5.2
	 *
	 * @param int          $attachment_id The attachment ID.
	 * @param string       $file_path     The path of the main file before it was moved.
	 * @param string       $new_dir       The directory to move the files to.
	 * @param array<mixed> $metadata      The attachment metadata.
	 *
	 * @return void
	 */
	private function move_companion_files( int $attachment_id, string $file_path, string $new_dir, array $metadata ): void {
		$names = $this->get_companion_file_names( $attachment_id, $metadata );

		if ( empty( $metadata['original_image'] ) ) {
			$names[] = (string) preg_replace( '/-scaled(\.[^.]+)$/', '$1', basename( $file_path ) );
		}

		foreach ( array_diff( $names, array( basename( $file_path ) ) ) as $name ) {
			$source = dirname( $file_path ) . '/' . $name;

			if ( Filesystem::exists( $source ) && ! Filesystem::move( $source, $new_dir . '/' . $name ) ) {
				rmfa_log_error( 'rmfa_move_companion_files_failed:' . $attachment_id . ':' . $name );
			}
		}
	}

	/**
	 * Move files to protected directory.
	 *
	 * @since   1.0.0
	 * @version 1.5.2
	 *
	 * @param int          $attachment_id    The attachment ID.
	 * @param string       $file_path        The file path.
	 * @param string       $new_protected_dir The new protected directory.
	 * @param array<mixed> $metadata         The attachment metadata.
	 */
	private function move_files_to_protected_directory( int $attachment_id, string $file_path, string $new_protected_dir, array $metadata ): void {
		// Move the main file preserving directory structure
		$new_path = $new_protected_dir . '/' . basename( $file_path );
		if ( $file_path !== $new_path && Filesystem::exists( $file_path ) ) {
			Filesystem::move( $file_path, $new_path );
			update_attached_file( $attachment_id, $new_path );
		}

		$this->move_companion_files( $attachment_id, $file_path, $new_protected_dir, $metadata );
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
	 * @version 1.0.0
	 *
	 * @param int          $attachment_id      The attachment ID.
	 * @param string       $file_path          The current file path.
	 * @param string       $original_file_path The original file path.
	 * @param array<mixed> $metadata           The attachment metadata.
	 */
	private function move_files_back_to_original_location( int $attachment_id, string $file_path, string $original_file_path, array $metadata ): void {
		$misplaced_size_files = $this->find_misplaced_size_files( $attachment_id, $file_path, $this->get_companion_file_names( $attachment_id, $metadata ) );

		// Move the main file back to its original location
		if ( Filesystem::exists( $file_path ) ) {
			wp_mkdir_p( dirname( $original_file_path ) );
			Filesystem::move( $file_path, $original_file_path );
			update_attached_file( $attachment_id, $original_file_path );
		} elseif ( $this->is_left_in_public_folder( $attachment_id, $original_file_path ) ) {
			update_attached_file( $attachment_id, $original_file_path );
		}

		$this->move_companion_files( $attachment_id, $file_path, dirname( $original_file_path ), $metadata );

		foreach ( $misplaced_size_files as $size_file ) {
			wp_mkdir_p( dirname( $original_file_path ) );
			Filesystem::move( $size_file, dirname( $original_file_path ) . '/' . basename( $size_file ) );
		}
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

		foreach ( (array) preg_grep( '/-(\d+x\d+|pdf(-\d+)?)\.[^.]+$/', array_unique( $names ) ) as $name ) {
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
		global $wpdb;

		$folder          = wp_normalize_path( $folder );
		$relative_folder = str_replace( wp_normalize_path( wp_upload_dir()['basedir'] . '/' ), '', $folder . '/' );
		$like_name       = $wpdb->esc_like( $name );

		$other_attachment_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT main_file.post_id FROM {$wpdb->postmeta} main_file
			 LEFT JOIN {$wpdb->postmeta} other_files
			   ON other_files.post_id = main_file.post_id
			   AND other_files.meta_key IN ( '_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_original_sizes_paths' )
			 WHERE main_file.meta_key IN ( '_wp_attached_file', '_original_file_path' )
			   AND main_file.post_id <> %d
			   AND main_file.meta_value LIKE %s
			   AND ( main_file.meta_value = %s OR main_file.meta_value LIKE %s OR other_files.meta_value LIKE %s OR other_files.meta_value LIKE %s )",
				$attachment_id,
				'%' . $wpdb->esc_like( $relative_folder ) . '%',
				$name,
				'%/' . $like_name,
				'%"' . $like_name . '"%',
				'%/' . $like_name . '"%'
			)
		);

		if ( '' !== $wpdb->last_error ) {
			return true;
		}

		$is_protected_folder = str_contains( $folder . '/', '/' . RESTRICT_MEDIA_FILE_ACCESS_PROTECTED_DIR . '/' );

		foreach ( array_map( 'intval', $other_attachment_ids ) as $other_attachment_id ) {
			$other_file     = (string) get_attached_file( $other_attachment_id );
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
				array( $other_file ),
				$this->get_companion_file_names( $other_attachment_id, (array) wp_get_attachment_metadata( $other_attachment_id, true ) ),
				array_filter( (array) get_post_meta( $other_attachment_id, '_original_sizes_paths', true ), 'is_string' )
			);

			$has_own_file = $other_folder !== $folder && Filesystem::exists( $other_folder . '/' . $name );

			if ( ! $has_own_file && in_array( $name, array_map( 'wp_basename', $other_names ), true ) ) {
				return true;
			}
		}

		return false;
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
