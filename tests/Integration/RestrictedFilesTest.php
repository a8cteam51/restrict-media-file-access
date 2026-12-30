<?php

namespace Tests\Integration;

use A8C\SpecialProjects\RestrictMediaFileAccess\AttachmentsProtector;
use FilesystemIterator;
use lucatume\WPBrowser\TestCase\WPTestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;

class RestrictedFilesTest extends WPTestCase {

	private string $uploads;

	public function setUp(): void {
		parent::setUp();

		$this->uploads = get_temp_dir() . 'rmfa-files-' . wp_generate_password( 12, false );
		mkdir( $this->uploads );

		add_filter(
			'upload_dir',
			fn( array $uploads ): array => array_merge(
				$uploads,
				array(
					'basedir' => $this->uploads,
					'path'    => $this->uploads . '/2026/01',
					'subdir'  => '/2026/01',
					'url'     => $uploads['baseurl'] . '/2026/01',
				)
			)
		);
	}

	public function tearDown(): void {
		$files = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $this->uploads, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $files as $file ) {
			$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
		}
		rmdir( $this->uploads );

		parent::tearDown();
	}

	/**
	 * @dataProvider provide_attachments
	 */
	public function test_every_file_follows_the_restriction( string $file, array $metadata, array $backup_sizes, array $expected ): void {
		$attachment_id = $this->create_attachment( $file, $metadata, $backup_sizes, $expected );

		$this->assertTrue( rmfa_set_file_as_protected( $attachment_id ) );
		$this->assertSame( array(), $this->list_files( '/2026/01' ) );
		$this->assertSame( $expected, $this->list_files( '/.protected/2026/01' ) );

		$this->assertTrue( rmfa_set_file_as_unprotected( $attachment_id ) );
		$this->assertSame( $expected, $this->list_files( '/2026/01' ) );
		$this->assertSame( array(), $this->list_files( '/.protected/2026/01' ) );
		$this->assertSame( $file, basename( get_attached_file( $attachment_id ) ) );

		rmfa_set_file_as_protected( $attachment_id );
		wp_delete_attachment( $attachment_id, true );
		$this->assertSame( array(), $this->list_files( '/2026/01' ) );
		$this->assertSame( array(), $this->list_files( '/.protected/2026/01' ) );
	}

	/**
	 * @dataProvider provide_attachments
	 */
	public function test_sized_links_resolve_to_the_file_of_that_size( string $file, array $metadata, array $backup_sizes, array $expected ): void {
		$attachment_id = $this->create_attachment( $file, $metadata, $backup_sizes, $expected );
		rmfa_set_file_as_protected( $attachment_id );

		$this->assertSame( $file, $this->resolve( $attachment_id, '' ) );
		$this->assertSame( $file, $this->resolve( $attachment_id, '-9x9' ) );
		foreach ( $metadata['sizes'] as $size ) {
			$this->assertSame( $size['file'], $this->resolve( $attachment_id, "-{$size['width']}x{$size['height']}" ) );
		}
	}

	public function provide_attachments(): array {
		$size = static fn( string $file, int $width, int $height ): array => compact( 'file', 'width', 'height' );

		return array(
			'plain'   => array(
				'photo.jpg',
				array( 'sizes' => array( 'medium' => $size( 'photo-300x200.jpg', 300, 200 ) ) ),
				array(),
				array( 'photo-300x200.jpg', 'photo.jpg' ),
			),
			'scaled'  => array(
				'photo-scaled.jpg',
				array(
					'original_image' => 'photo.jpg',
					'sizes'          => array( 'medium' => $size( 'photo-300x200.jpg', 300, 200 ) ),
				),
				array(),
				array( 'photo-300x200.jpg', 'photo-scaled.jpg', 'photo.jpg' ),
			),
			'rotated' => array(
				'photo-rotated.jpg',
				array(
					'original_image' => 'photo.jpg',
					'sizes'          => array( 'medium' => $size( 'photo-200x300.jpg', 200, 300 ) ),
				),
				array(),
				array( 'photo-200x300.jpg', 'photo-rotated.jpg', 'photo.jpg' ),
			),
			'edited'  => array(
				'photo-e1700000000000.jpg',
				array(
					'sizes' => array(
						'thumbnail' => $size( 'photo-150x150.jpg', 150, 150 ),
						'medium'    => $size( 'photo-e1700000000000-300x225.jpg', 300, 225 ),
					),
				),
				array(
					'full-orig'          => $size( 'photo.jpg', 1200, 800 ),
					'medium-orig'        => $size( 'photo-300x200.jpg', 300, 200 ),
					'full-original-orig' => $size( 'photo-500x500.jpg', 500, 500 ),
				),
				array( 'photo-150x150.jpg', 'photo-300x200.jpg', 'photo-500x500.jpg', 'photo-e1700000000000-300x225.jpg', 'photo-e1700000000000.jpg', 'photo.jpg' ),
			),
			'reset'   => array(
				'photo.jpg',
				array( 'sizes' => array( 'medium' => $size( 'photo-300x200.jpg', 300, 200 ) ) ),
				array(
					'full-orig'          => $size( 'photo.jpg', 1200, 800 ),
					'medium-orig'        => $size( 'photo-300x200.jpg', 300, 200 ),
					'full-1700000000000' => $size( 'photo-e1700000000000.jpg', 800, 600 ),
					'post hero-orig'     => $size( 'photo-900x600.jpg', 900, 600 ),
				),
				array( 'photo-300x200.jpg', 'photo-900x600.jpg', 'photo-e1700000000000.jpg', 'photo.jpg' ),
			),
			'webp'    => array(
				'photo-scaled.webp',
				array(
					'original_image' => 'photo.png',
					'source_image'   => 'photo.heic',
					'sizes'          => array( 'medium' => $size( 'photo-300x200.webp', 300, 200 ) ),
				),
				array(),
				array( 'photo-300x200.webp', 'photo-scaled.webp', 'photo.heic', 'photo.png' ),
			),
			'gif'     => array(
				'photo.gif',
				array(
					'animated_video'        => 'photo.mp4',
					'animated_video_poster' => 'photo-poster.jpg',
					'sources'               => array( 'image/webp' => array( 'file' => 'photo.webp' ) ),
					'sizes'                 => array( 'medium' => $size( 'photo-300x200.gif', 300, 200 ) ),
				),
				array(),
				array( 'photo-300x200.gif', 'photo-poster.jpg', 'photo.gif', 'photo.mp4', 'photo.webp' ),
			),
		);
	}

	/**
	 * @dataProvider provide_image_edits
	 */
	public function test_image_edited_while_restricted_keeps_all_its_files( array $edits ): void {
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$attachment_id = $this->create_attachment( 'photo.jpg', array(), array(), array( 'photo-450x300.jpg' ) );
		imagejpeg( imagecreatetruecolor( 1200, 800 ), $this->uploads . '/2026/01/photo.jpg' );
		$metadata                     = wp_generate_attachment_metadata( $attachment_id, $this->uploads . '/2026/01/photo.jpg' );
		$metadata['sizes']['retired'] = array( 'file' => 'photo-450x300.jpg', 'width' => 450, 'height' => 300 );
		wp_update_attachment_metadata( $attachment_id, $metadata );

		$files   = $this->list_files( '/2026/01' );
		$url     = wp_upload_dir()['url'];
		$post_id = self::factory()->post->create( array( 'post_content' => "<img src=\"$url/photo.jpg\"><img src=\"$url/photo-450x300.jpg\">" ) );
		$this->assertContains( 'photo-300x200.jpg', $files );
		rmfa_set_file_as_protected( $attachment_id );

		foreach ( $edits as $edit ) {
			$this->use_image_editor( $attachment_id, $edit );
		}
		$name    = basename( get_attached_file( $attachment_id ) );
		$on_disk = $this->list_files( '/.protected/2026/01' );
		$hash    = rmfa_get_media_protected_file_hash( $attachment_id );
		$this->assertStringStartsWith( $hash, wp_get_attachment_metadata( $attachment_id )['sizes']['medium']['file'] );
		$this->assertStringNotContainsString( $hash, wp_json_encode( get_post_meta( $attachment_id, '_wp_attachment_metadata' ) ) );
		$this->assertStringNotContainsString( $hash, wp_json_encode( get_post_meta( $attachment_id, '_wp_attachment_backup_sizes' ) ) );

		rmfa_set_file_as_unprotected( $attachment_id );
		clean_post_cache( $post_id );
		$this->assertSame( $on_disk, $this->list_files( '/2026/01' ) );
		$this->assertSame( array(), array_diff( $files, $on_disk ) );
		$this->assertSame( array(), $this->list_files( '/.protected/2026/01' ) );
		$this->assertSame( $this->uploads . '/2026/01/' . $name, get_attached_file( $attachment_id ) );
		$this->assertSame( "<img src=\"$url/$name\"><img src=\"$url/photo-450x300.jpg\">", get_post( $post_id )->post_content );

		rmfa_set_file_as_protected( $attachment_id );
		$this->assertSame( array(), $this->list_files( '/2026/01' ) );
		wp_delete_attachment( $attachment_id, true );
		$this->assertSame( array(), $this->list_files( '/.protected/2026/01' ) );
	}

	public function provide_image_edits(): array {
		$rotate  = array( 'do' => 'save', 'target' => 'all', 'history' => '[{"r":90}]' );
		$scale   = array( 'do' => 'scale', 'fwidth' => 600, 'fheight' => 400 );
		$restore = array( 'do' => 'restore' );

		return array(
			'rotated'              => array( array( $rotate ) ),
			'scaled'               => array( array( $scale ) ),
			'rotated twice'        => array( array( $rotate, $rotate ) ),
			'rotated and restored' => array( array( $rotate, $restore ) ),
			'scaled and rotated'   => array( array( $scale, $rotate ) ),
		);
	}

	public function test_deleting_an_image_that_an_older_version_edited_removes_its_sizes(): void {
		$attachment_id = $this->create_attachment( ...$this->provide_attachments()['plain'] );
		rmfa_set_file_as_protected( $attachment_id );
		wp_update_attachment_metadata( $attachment_id, wp_get_attachment_metadata( $attachment_id ) );

		wp_delete_attachment( $attachment_id, true );

		$this->assertSame( array(), $this->list_files( '/.protected/2026/01' ) );
	}

	public function test_original_that_is_only_found_by_its_name_is_moved_but_never_deleted(): void {
		$files         = array( 'photo-scaled.jpg', 'photo.jpg' );
		$attachment_id = $this->create_attachment( 'photo-scaled.jpg', array(), array(), $files );

		rmfa_set_file_as_protected( $attachment_id );
		$this->assertSame( array(), $this->list_files( '/2026/01' ) );

		rmfa_set_file_as_unprotected( $attachment_id );
		$this->assertSame( $files, $this->list_files( '/2026/01' ) );

		rmfa_set_file_as_protected( $attachment_id );
		wp_delete_attachment( $attachment_id, true );
		$this->assertSame( array( 'photo.jpg' ), $this->list_files( '/.protected/2026/01' ) );
	}

	public function test_parent_image_of_a_crop_is_left_alone(): void {
		$parent = $this->create_attachment( 'parent.jpg', array(), array(), array( 'parent.jpg' ) );
		$crop   = $this->create_attachment(
			'crop.jpg',
			array( 'parent_image' => array( 'attachment_id' => $parent, 'file' => '2026/01/parent.jpg' ) ),
			array(),
			array( 'crop.jpg' )
		);

		rmfa_set_file_as_protected( $crop );

		$this->assertSame( array( 'parent.jpg' ), $this->list_files( '/2026/01' ) );
	}

	/**
	 * @dataProvider provide_links
	 */
	public function test_links_are_replaced_on_restrict_and_when_old_content_is_saved_again( string $attachment, array $links ): void {
		$attachment_id = $this->create_attachment( ...$this->provide_attachments()[ $attachment ] );
		$url           = wp_upload_dir()['url'];
		$content       = '';
		$expected      = '';
		foreach ( $links as $name => $size_suffix ) {
			$content  .= "<a href=\"$url/$name\">$name</a>";
			$expected .= "<a href=\"PROTECTED$size_suffix\">$name</a>";
		}
		$post_id = self::factory()->post->create( array( 'post_content' => $content ) );

		rmfa_set_file_as_protected( $attachment_id );
		clean_post_cache( $post_id );
		$expected = str_replace( 'PROTECTED', wp_get_attachment_url( $attachment_id ), $expected );
		$this->assertSame( $expected, get_post( $post_id )->post_content );

		wp_update_post( array( 'ID' => $post_id, 'post_content' => $content ) );
		$this->assertSame( $expected, get_post( $post_id )->post_content );

		rmfa_set_file_as_unprotected( $attachment_id );
		clean_post_cache( $post_id );
		$this->assertSame( str_replace( home_url(), '', $content ), str_replace( home_url(), '', get_post( $post_id )->post_content ) );

		wp_update_post( array( 'ID' => $post_id, 'post_content' => $expected ) );
		$this->assertSame( str_replace( home_url(), '', $content ), str_replace( home_url(), '', get_post( $post_id )->post_content ) );
	}

	public function provide_links(): array {
		return array(
			'scaled' => array( 'scaled', array( 'photo-scaled.jpg' => '', 'photo.jpg' => '?version=original_image', 'photo-300x200.jpg' => '-300x200' ) ),
			'args'   => array( 'scaled', array( 'photo-scaled.jpg' => '', 'photo-scaled.jpg?w=300' => '?w=300', 'photo-300x200.jpg' => '-300x200', 'photo-300x200.jpg#top' => '-300x200#top', 'photo.jpg' => '?version=original_image', 'photo.jpg?w=300' => '?version=original_image?w=300' ) ),
			'edited' => array( 'edited', array( 'photo.jpg' => '?version=full-orig', 'photo-300x200.jpg' => '-300x200?version=medium-orig', 'photo-500x500.jpg' => '?version=full-original-orig', 'photo-150x150.jpg' => '-150x150' ) ),
			'webp'   => array( 'webp', array( 'photo.png' => '?version=original_image', 'photo.heic' => '?version=source_image' ) ),
			'reset'  => array( 'reset', array( 'photo.jpg' => '', 'photo-300x200.jpg' => '-300x200', 'photo-e1700000000000.jpg' => '?version=full-1700000000000', 'photo-900x600.jpg' => '-900x600?version=post%20hero-orig' ) ),
		);
	}

	/**
	 * @dataProvider provide_site_filters
	 */
	public function test_links_are_exact_after_a_round_trip_on_sites_that_change_urls( string $hook, callable $filter ): void {
		$attachment_id = $this->create_attachment( ...$this->provide_attachments()['scaled'] );
		$url           = wp_upload_dir()['url'];
		$content       = "<img src=\"$url/photo-scaled.jpg\"><img src=\"$url/photo-300x200.jpg\"><img src=\"$url/photo.jpg\">";
		$post_id       = self::factory()->post->create( array( 'post_content' => $content ) );
		add_filter( $hook, $filter );

		rmfa_set_file_as_protected( $attachment_id );
		clean_post_cache( $post_id );
		$protected_url = home_url( '/protected-files/' ) . rmfa_get_media_protected_file_hash( $attachment_id );
		$this->assertSame(
			"<img src=\"$protected_url\"><img src=\"$protected_url-300x200\"><img src=\"$protected_url?version=original_image\">",
			get_post( $post_id )->post_content
		);

		rmfa_set_file_as_unprotected( $attachment_id );
		clean_post_cache( $post_id );
		$this->assertSame( $content, get_post( $post_id )->post_content );
	}

	public function provide_site_filters(): array {
		return array(
			'version argument on attachment links' => array( 'wp_get_attachment_url', static fn( string $url ): string => $url . '?v=2' ),
			'WordPress in its own directory'       => array( 'option_siteurl', static fn( string $url ): string => $url . '/wp' ),
		);
	}

	public function test_file_that_leaves_the_metadata_while_restricted_stays_protected(): void {
		$attachment_id = $this->create_attachment( ...$this->provide_attachments()['webp'] );
		$url           = wp_upload_dir()['url'];
		$post_id       = self::factory()->post->create( array( 'post_content' => "<a href=\"$url/photo.heic\">a</a><img src=\"$url/photo-300x200.webp\">" ) );
		rmfa_set_file_as_protected( $attachment_id );

		$metadata = wp_get_attachment_metadata( $attachment_id, true );
		unset( $metadata['source_image'], $metadata['sizes'] );
		wp_update_attachment_metadata( $attachment_id, $metadata );
		rmfa_set_file_as_unprotected( $attachment_id );
		clean_post_cache( $post_id );

		$this->assertSame( "<a href=\"$url/photo-scaled.webp\">a</a><img src=\"$url/photo-scaled.webp\">", get_post( $post_id )->post_content );
		$this->assertSame( array( 'photo-scaled.webp', 'photo.png' ), $this->list_files( '/2026/01' ) );

		rmfa_set_file_as_protected( $attachment_id );
		$this->assertSame( array(), $this->list_files( '/2026/01' ) );
	}

	public function test_url_lookup_ignores_images_with_a_longer_name(): void {
		$size   = static fn( string $file ): array => array( 'file' => $file, 'width' => 300, 'height' => 200 );
		$longer = $this->create_attachment( 'new-hero-e1.jpg', array(), array( 'medium-orig' => $size( 'new-hero-300x200.jpg' ) ), array( 'new-hero-e1.jpg' ) );
		$hero   = $this->create_attachment( 'hero.jpg', array( 'sizes' => array( 'medium' => $size( 'hero-300x200.jpg' ) ) ), array(), array( 'hero.jpg' ) );

		$this->assertSame( $hero, attachment_url_to_postid( wp_upload_dir()['url'] . '/hero-300x200.jpg' ) );
		$this->assertSame( $longer, attachment_url_to_postid( wp_upload_dir()['url'] . '/new-hero-300x200.jpg' ) );
	}

	/**
	 * @dataProvider provide_new_uploads
	 */
	public function test_new_uploads_get_a_free_name( array $restricted, array $public, string $upload, string $expected ): void {
		$directory = $this->uploads . '/2026/01';
		wp_mkdir_p( $directory );
		wp_mkdir_p( $this->uploads . '/.protected/2026/01' );
		array_map( fn( string $name ) => touch( $this->uploads . '/.protected/2026/01/' . $name ), $restricted );
		array_map( fn( string $name ) => touch( $directory . '/' . $name ), $public );

		$this->assertSame( $expected, wp_unique_filename( $directory, $upload ) );
	}

	public function provide_new_uploads(): array {
		return array(
			'free name'                          => array( array( 'photo.jpg' ), array(), 'other.jpg', 'other.jpg' ),
			'same name'                          => array( array( 'photo.jpg' ), array(), 'photo.jpg', 'photo-1.jpg' ),
			'converted original'                 => array( array( 'photo.heic' ), array(), 'photo.jpg', 'photo-1.jpg' ),
			'only the scaled file'               => array( array( 'photo-scaled.jpg' ), array(), 'photo.jpg', 'photo-1.jpg' ),
			'only a size'                        => array( array( 'logo-150x150.png' ), array(), 'logo.png', 'logo-1.png' ),
			'next name is public'                => array( array( 'logo.png', 'logo-150x150.png' ), array( 'logo-1.png' ), 'logo.png', 'logo-2.png' ),
			'sizes of the next name are public'  => array( array( 'logo.png' ), array( 'logo-1-150x150.png' ), 'logo.png', 'logo-2.png' ),
			'uppercase extension'                => array( array( 'scan.pdf', 'scan-1.pdf' ), array(), 'scan.PDF', 'scan-2.pdf' ),
			'number too long to count with'      => array( array( 'img-20241112093015123456.jpg' ), array( 'img-20241112093015123456-1.jpg' ), 'img-20241112093015123456.jpg', 'img-20241112093015123456-2.jpg' ),
			'no extension'                       => array( array( 'notes' ), array(), 'notes', 'notes-1' ),
		);
	}

	public function test_new_uploads_do_not_clash_after_format_conversion(): void {
		add_filter( 'image_editor_output_format', static fn(): array => array( 'image/png' => 'image/webp', 'image/jpeg' => 'image/webp' ) );
		wp_mkdir_p( $this->uploads . '/2026/01' );
		wp_mkdir_p( $this->uploads . '/.protected/2026/01' );
		touch( $this->uploads . '/.protected/2026/01/pic.webp' );
		touch( $this->uploads . '/2026/01/pic-1.webp' );

		$this->assertSame( 'pic-2.png', wp_unique_filename( $this->uploads . '/2026/01', 'pic.png' ) );
	}

	public function test_new_uploads_get_a_free_name_when_a_site_changes_the_extension(): void {
		add_filter( 'wp_unique_filename', static fn( string $filename ): string => str_replace( '.jpeg', '.webp', $filename ) );
		wp_mkdir_p( $this->uploads . '/.protected/2026/01' );
		touch( $this->uploads . '/.protected/2026/01/photo.webp' );

		$this->assertSame( 'photo-1.webp', wp_unique_filename( $this->uploads . '/2026/01', 'photo.jpeg' ) );
	}

	public function test_new_uploads_get_a_free_name_when_the_folder_cannot_be_listed(): void {
		$directory = $this->uploads . '/.protected/2026/01';
		wp_mkdir_p( $directory );
		touch( $directory . '/photo.jpg' );
		touch( $directory . '/photo-1.jpg' );
		chmod( $directory, 0333 );
		$name = wp_unique_filename( $this->uploads . '/2026/01', 'photo.jpg' );
		chmod( $directory, 0755 );

		$this->assertSame( 'photo-2.jpg', $name );
	}

	public function test_link_to_the_original_is_not_matched_to_a_crop_of_the_image(): void {
		$parent = $this->create_attachment( ...$this->provide_attachments()['scaled'] );
		$this->create_attachment( 'crop.jpg', array( 'parent_image' => array( 'attachment_id' => $parent, 'file' => 'photo.jpg' ) ), array(), array( 'crop.jpg' ) );
		rmfa_set_file_as_protected( $parent );

		$this->assertSame( $parent, attachment_url_to_postid( wp_upload_dir()['url'] . '/photo.jpg' ) );
	}

	public function test_attachment_with_an_absolute_path_is_found(): void {
		$attachment_id = $this->create_attachment( 'photo.jpg', array(), array(), array( 'photo.jpg' ) );
		update_post_meta( $attachment_id, '_wp_attached_file', $this->uploads . '/2026/01/photo.jpg' );

		$this->assertSame( $attachment_id, attachment_url_to_postid( wp_upload_dir()['url'] . '/photo.jpg' ) );
	}

	public function test_a_site_filter_that_sets_a_fixed_name_does_not_loop(): void {
		add_filter( 'sanitize_file_name', static fn(): string => 'report.pdf' );
		wp_mkdir_p( $this->uploads . '/2026/01' );
		wp_mkdir_p( $this->uploads . '/.protected/2026/01' );
		touch( $this->uploads . '/.protected/2026/01/report.pdf' );

		$this->assertSame( 'report-1.pdf', wp_unique_filename( $this->uploads . '/2026/01', 'anything.pdf' ) );
	}

	public function test_real_size_file_is_used_before_a_file_named_after_the_attached_file(): void {
		$attachment_id = $this->create_attachment( ...$this->provide_attachments()['scaled'] );
		rmfa_set_file_as_protected( $attachment_id );
		file_put_contents( $this->uploads . '/.protected/2026/01/photo-scaled-300x200.jpg', 'copy' );

		$this->assertSame( 'photo-300x200.jpg', $this->resolve( $attachment_id, '-300x200' ) );

		unlink( $this->uploads . '/.protected/2026/01/photo-300x200.jpg' );
		$this->assertSame( 'photo-scaled-300x200.jpg', $this->resolve( $attachment_id, '-300x200' ) );
	}

	public function test_unusual_metadata_does_not_stop_the_restriction(): void {
		$attachment_id = $this->create_attachment(
			'photo.jpg',
			array( 'sizes' => '', 'original_image' => '..', 'source_image' => array( 'photo.heic' ) ),
			array( 'text' => 'photo-old.jpg', 'no-file' => array( 'width' => 1 ) ),
			array( 'photo.jpg' )
		);

		$this->assertTrue( rmfa_set_file_as_protected( $attachment_id ) );
		$this->assertTrue( rmfa_is_media_restricted( $attachment_id ) );
		$this->assertSame( array( 'photo.jpg' ), $this->list_files( '/.protected/2026/01' ) );
		$this->assertSame( 'photo.jpg', $this->resolve( $attachment_id, '-300x200' ) );

		// WordPress itself fails to delete an attachment with a text entry.
		delete_post_meta( $attachment_id, '_wp_attachment_backup_sizes' );
	}

	private function create_attachment( string $file, array $metadata, array $backup_sizes, array $files ): int {
		wp_mkdir_p( $this->uploads . '/2026/01' );
		foreach ( $files as $name ) {
			file_put_contents( $this->uploads . '/2026/01/' . $name, $name );
		}

		$attachment_id = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		update_attached_file( $attachment_id, $this->uploads . '/2026/01/' . $file );
		wp_update_attachment_metadata( $attachment_id, array_merge( array( 'file' => '2026/01/' . $file, 'width' => 1200, 'height' => 800 ), $metadata ) );
		if ( array() !== $backup_sizes ) {
			update_post_meta( $attachment_id, '_wp_attachment_backup_sizes', $backup_sizes );
		}

		return $attachment_id;
	}

	private function use_image_editor( int $attachment_id, array $edit ): void {
		require_once ABSPATH . 'wp-admin/includes/image-edit.php';

		$_POST    = $edit;
		$_REQUEST = $edit;
		$handler  = static fn() => 'restore' === $edit['do'] ? wp_restore_image( $attachment_id ) : wp_save_image( $attachment_id );
		add_action( 'wp_ajax_image-editor', $handler, 1 );
		do_action( 'wp_ajax_image-editor' );
		remove_action( 'wp_ajax_image-editor', $handler, 1 );
		$_POST    = array();
		$_REQUEST = array();
	}

	private function resolve( int $attachment_id, string $size_suffix ): string {
		$method = new ReflectionMethod( AttachmentsProtector::class, 'resolve_file_info' );
		$hash   = get_post_meta( $attachment_id, '_protected_file_hash', true );

		return basename( $method->invoke( new AttachmentsProtector(), $hash . $size_suffix )['file_path'] );
	}

	private function list_files( string $directory ): array {
		$files = array_filter( glob( $this->uploads . $directory . '/*' ), 'is_file' );

		return array_values( array_map( 'basename', $files ) );
	}
}
