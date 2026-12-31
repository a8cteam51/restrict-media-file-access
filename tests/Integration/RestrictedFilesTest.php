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

	private int $edits = 0;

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
	public function test_image_edited_while_restricted_keeps_all_its_files( array $edits, bool $is_new_image ): void {
		$attachment_id = $this->create_real_image();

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
		$size_name = $is_new_image ? $name : 'photo-450x300.jpg';
		$this->assertSame( "<img src=\"$url/$name\"><img src=\"$url/$size_name\">", get_post( $post_id )->post_content );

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
			'rotated'              => array( array( $rotate ), true ),
			'scaled'               => array( array( $scale ), false ),
			'rotated twice'        => array( array( $rotate, $rotate ), true ),
			'rotated and restored' => array( array( $rotate, $restore ), false ),
			'scaled and rotated'   => array( array( $scale, $rotate ), true ),
		);
	}

	/**
	 * @dataProvider provide_edited_sizes
	 */
	public function test_sized_links_show_the_edited_image( array $edits, array $expected ): void {
		add_filter( 'image_edit_thumbnails_separately', '__return_true' );
		add_image_size( 'full-width', 1000, 9999 );
		$attachment_id = $this->create_real_image();
		$post_id       = self::factory()->post->create();
		rmfa_set_file_as_protected( $attachment_id );

		$names = array();
		foreach ( $edits as $number => $edit ) {
			$this->use_image_editor( $attachment_id, $edit );
			$names[ '{' . ( $number + 1 ) . '}' ] = pathinfo( get_attached_file( $attachment_id ), PATHINFO_FILENAME );
		}
		remove_image_size( 'full-width' );

		$content  = '';
		$restored = '';
		foreach ( $expected as $size_suffix => $file ) {
			$file = strtr( $file, $names ) . '.jpg';
			$this->assertSame( $file, $this->resolve( $attachment_id, $size_suffix ), $size_suffix );

			$content  .= '<img src="' . home_url( '/protected-files/' ) . rmfa_get_media_protected_file_hash( $attachment_id ) . $size_suffix . '">';
			$restored .= '<img src="' . wp_upload_dir()['url'] . '/' . $file . '">';
		}
		wp_update_post( array( 'ID' => $post_id, 'post_content' => $content ) );

		rmfa_set_file_as_unprotected( $attachment_id );
		clean_post_cache( $post_id );
		$this->assertSame( $restored, get_post( $post_id )->post_content );
	}

	public function provide_edited_sizes(): array {
		// The editor shows an image of 1200 x 800 at half its size.
		$crop      = static fn( int $width, int $height, string $target = 'all' ): array => array( 'do' => 'save', 'target' => $target, 'history' => "[{\"c\":{\"x\":0,\"y\":0,\"w\":" . $width / 2 . ',"h":' . $height / 2 . '}}]' );
		$scale     = static fn( int $width, int $height ): array => array( 'do' => 'scale', 'fwidth' => $width, 'fheight' => $height );
		$restore   = array( 'do' => 'restore' );
		$originals = array( '' => '{1}', '-1024x683' => 'photo-1024x683', '-1000x667' => 'photo-1000x667', '-450x300' => 'photo-450x300', '-300x200' => 'photo-300x200', '-150x150' => 'photo-150x150' );
		$no_sizes  = array_fill_keys( array_keys( $originals ), '{1}' );

		return array(
			'cropped'                                 => array( array( $crop( 1000, 800 ) ), array( '-150x150' => '{1}-150x150', '-300x240' => '{1}-300x240' ) + $no_sizes ),
			'cropped to a tiny image'                 => array( array( $crop( 120, 100 ) ), $no_sizes ),
			'cropped twice'                           => array( array( $crop( 1000, 800 ), $crop( 120, 100 ) ), array_fill_keys( array_keys( $originals ), '{2}' ) ),
			'cropped except the thumbnail'            => array( array( $crop( 1000, 800, 'nothumb' ) ), array( '-150x150' => 'photo-150x150' ) + $no_sizes ),
			'only the thumbnail cropped'              => array( array( $crop( 800, 800, 'thumbnail' ) ), array( '' => 'photo', '-300x200' => 'photo-300x200', '-450x300' => 'photo-450x300' ) ),
			'scaled'                                  => array( array( $scale( 600, 400 ) ), $originals ),
			'scaled to a tiny image'                  => array( array( $scale( 120, 80 ) ), $originals ),
			'cropped and scaled'                      => array( array( $crop( 1000, 800 ), $scale( 120, 96 ) ), array( '' => '{2}', '-300x240' => '{1}-300x240', '-1024x683' => '{2}', '-450x300' => '{2}' ) ),
			'cropped and restored'                    => array( array( $crop( 1000, 800 ), $restore ), array( '' => 'photo' ) + $originals ),
			'cropped, restored and scaled'            => array( array( $crop( 1000, 800 ), $restore, $scale( 600, 400 ) ), array( '' => '{3}' ) + $originals ),
			'cropped again except the thumbnail'      => array( array( $crop( 1000, 800 ), $restore, $crop( 1200, 600, 'nothumb' ) ), array( '-150x150' => 'photo-150x150', '-1024x683' => '{3}', '-450x300' => '{3}' ) ),
			'only the thumbnail cropped, then scaled' => array( array( $crop( 800, 800, 'thumbnail' ), $scale( 600, 400 ) ), array( '' => '{2}', '-450x300' => 'photo-450x300', '-300x200' => 'photo-300x200' ) ),
		);
	}

	/**
	 * @dataProvider provide_edited_images_with_few_sizes
	 */
	public function test_sized_links_of_an_edited_image_with_few_sizes_show_the_edited_image( int $width, int $height, array $sizes, array $edit, string $size_suffix, string $expected ): void {
		$attachment_id = $this->create_real_image( $width, $height );
		$metadata      = wp_get_attachment_metadata( $attachment_id );
		wp_update_attachment_metadata( $attachment_id, array( 'sizes' => array_intersect_key( $metadata['sizes'], array_flip( $sizes ) ) ) + $metadata );
		$post_id = self::factory()->post->create( array( 'post_content' => '<img src="' . wp_upload_dir()['url'] . "/photo$size_suffix.jpg\">" ) );
		rmfa_set_file_as_protected( $attachment_id );

		$this->use_image_editor( $attachment_id, $edit );
		$expected = strtr( $expected, array( '{1}' => pathinfo( get_attached_file( $attachment_id ), PATHINFO_FILENAME ) ) ) . '.jpg';
		$this->assertSame( $expected, $this->resolve( $attachment_id, $size_suffix ) );

		$this->assertTrue( rmfa_set_file_as_unprotected( $attachment_id ) );
		clean_post_cache( $post_id );
		$this->assertSame( '<img src="' . wp_upload_dir()['url'] . "/$expected\">", get_post( $post_id )->post_content );
	}

	public function provide_edited_images_with_few_sizes(): array {
		$crop = array( 'do' => 'save', 'target' => 'all', 'history' => '[{"c":{"x":0,"y":0,"w":100,"h":100}}]' );

		return array(
			'only a retired size, cropped'                 => array( 1200, 800, array( 'retired' ), array( 'history' => '[{"c":{"x":0,"y":0,"w":500,"h":400}}]' ) + $crop, '-450x300', '{1}' ),
			'only a retired size, cropped to a tiny image' => array( 1200, 800, array( 'retired' ), array( 'history' => '[{"c":{"x":0,"y":0,"w":60,"h":50}}]' ) + $crop, '-450x300', '{1}' ),
			'only a thumbnail, cropped'                    => array( 200, 200, array( 'thumbnail' ), $crop, '-150x150', '{1}' ),
			'only a thumbnail, scaled'                     => array( 200, 200, array( 'thumbnail' ), array( 'do' => 'scale', 'fwidth' => 180, 'fheight' => 180 ), '-150x150', 'photo-150x150' ),
		);
	}

	public function test_links_to_an_image_edited_before_the_restriction_are_exact_after_a_round_trip(): void {
		$attachment_id = $this->create_real_image();
		$this->use_image_editor( $attachment_id, array( 'do' => 'save', 'target' => 'all', 'history' => '[{"c":{"x":0,"y":0,"w":500,"h":400}}]' ) );

		$url     = wp_upload_dir()['url'];
		$content = '';
		foreach ( $this->list_files( '/2026/01' ) as $name ) {
			$content .= "<img src=\"$url/$name\">";
		}
		$post_id = self::factory()->post->create( array( 'post_content' => $content ) );

		rmfa_set_file_as_protected( $attachment_id );
		clean_post_cache( $post_id );
		$this->assertStringNotContainsString( $url, get_post( $post_id )->post_content );

		rmfa_set_file_as_unprotected( $attachment_id );
		clean_post_cache( $post_id );
		$this->assertSame( $content, get_post( $post_id )->post_content );
	}

	public function test_links_to_the_versions_of_an_image_are_exact_when_it_is_edited_again_while_restricted(): void {
		$attachment_id = $this->create_real_image();
		$rotate        = array( 'do' => 'save', 'target' => 'all', 'history' => '[{"r":90}]' );
		$this->use_image_editor( $attachment_id, $rotate );
		$url     = wp_upload_dir()['url'];
		$content = "<img src=\"$url/photo.jpg\"><img src=\"$url/photo-300x200.jpg\">";
		$post_id = self::factory()->post->create( array( 'post_content' => $content ) );

		rmfa_set_file_as_protected( $attachment_id );
		$this->use_image_editor( $attachment_id, $rotate );
		rmfa_set_file_as_unprotected( $attachment_id );
		clean_post_cache( $post_id );

		$this->assertSame( $content, get_post( $post_id )->post_content );
	}

	public function test_links_show_the_restored_image_when_wordpress_restores_the_sizes_of_an_edit(): void {
		$attachment_id = $this->create_real_image();
		$url           = wp_upload_dir()['url'];
		$content       = "<img src=\"$url/photo.jpg\"><img src=\"$url/photo-300x200.jpg\">";
		$post_id       = self::factory()->post->create( array( 'post_content' => $content ) );
		$scale         = array( 'do' => 'scale', 'fwidth' => 600, 'fheight' => 400 );
		$rotate        = array( 'do' => 'save', 'target' => 'all', 'history' => '[{"r":90}]' );
		$restore       = array( 'do' => 'restore' );

		rmfa_set_file_as_protected( $attachment_id );
		foreach ( array( $scale, $restore, $rotate, $rotate, $restore ) as $edit ) {
			$this->use_image_editor( $attachment_id, $edit );
		}
		$this->assertSame( 'photo-300x200.jpg', $this->resolve( $attachment_id, '-300x200' ) );

		rmfa_set_file_as_unprotected( $attachment_id );
		clean_post_cache( $post_id );
		$this->assertSame( "<img src=\"$url/photo.jpg\"><img src=\"$url/photo.jpg\">", get_post( $post_id )->post_content );
	}

	public function test_links_to_an_image_whose_name_ends_with_dimensions_are_exact_after_a_round_trip(): void {
		$files         = array( 'photo-300x200-1024x683.jpg', 'photo-300x200-300x200.jpg', 'photo-300x200.jpg' );
		$sizes         = array( 'large' => array( 'file' => $files[0], 'width' => 1024, 'height' => 683 ), 'medium' => array( 'file' => $files[1], 'width' => 300, 'height' => 200 ) );
		$attachment_id = $this->create_attachment( $files[2], array( 'sizes' => $sizes ), array(), $files );
		$content       = '';
		foreach ( $files as $name ) {
			$content .= '<img src="' . wp_upload_dir()['url'] . "/$name\">";
		}
		$post_id = self::factory()->post->create( array( 'post_content' => $content ) );

		rmfa_set_file_as_protected( $attachment_id );
		rmfa_set_file_as_unprotected( $attachment_id );
		clean_post_cache( $post_id );

		$this->assertSame( $content, get_post( $post_id )->post_content );
	}

	public function test_links_are_exact_when_the_site_changed_to_https_while_the_image_was_restricted(): void {
		$attachment_id = $this->create_real_image();
		$url           = wp_upload_dir()['url'];
		$content       = "<img src=\"$url/photo.jpg\"><img src=\"$url/photo-300x200.jpg\"><img src=\"$url/photo-450x300.jpg\">";
		$post_id       = self::factory()->post->create( array( 'post_content' => $content ) );

		rmfa_set_file_as_protected( $attachment_id );
		add_filter( 'option_home', static fn( string $home_url ): string => str_replace( 'http:', 'https:', $home_url ) );
		rmfa_set_file_as_unprotected( $attachment_id );
		clean_post_cache( $post_id );

		$this->assertSame( $content, get_post( $post_id )->post_content );
	}

	public function test_links_to_an_edited_image_are_right_when_the_site_is_in_a_subdirectory(): void {
		$add_directory = static fn( string $url ): string => $url . '/blog';
		add_filter( 'option_home', $add_directory );
		add_filter( 'option_siteurl', $add_directory );
		add_filter( 'upload_dir', static fn( array $uploads ): array => array_merge( $uploads, array( 'baseurl' => home_url( '/files' ), 'url' => home_url( '/files/2026/01' ) ) ) );
		$attachment_id = $this->create_real_image();
		$url           = home_url( '/files/2026/01' );
		$post_id       = self::factory()->post->create( array( 'post_content' => "<img src=\"$url/photo.jpg\"><img src=\"$url/photo-1024x683.jpg\"><img src=\"$url/photo-150x150.jpg\">" ) );

		rmfa_set_file_as_protected( $attachment_id );
		$this->use_image_editor( $attachment_id, array( 'do' => 'save', 'target' => 'all', 'history' => '[{"c":{"x":0,"y":0,"w":500,"h":400}}]' ) );
		rmfa_set_file_as_unprotected( $attachment_id );
		clean_post_cache( $post_id );

		$name = pathinfo( get_attached_file( $attachment_id ), PATHINFO_FILENAME );
		$this->assertSame( "<img src=\"$url/$name.jpg\"><img src=\"$url/$name.jpg\"><img src=\"$url/$name-150x150.jpg\">", get_post( $post_id )->post_content );
	}

	/**
	 * @dataProvider provide_folders
	 */
	public function test_images_with_the_same_name_in_other_folders_keep_their_files( string $folder ): void {
		$photo                     = $this->provide_attachments()['edited'];
		[ $file, $sizes, $backup ] = $photo;
		$other                     = $this->create_attachment( $file, $sizes, $backup, $photo[3], $folder );
		$attachment_id             = $this->create_attachment( ...$photo );
		rmfa_set_file_as_protected( $other );
		rmfa_set_file_as_protected( $attachment_id );

		unlink( $this->uploads . '/.protected/2026/01/photo-150x150.jpg' );
		rmfa_set_file_as_unprotected( $attachment_id );
		$this->assertSame( $photo[3], $this->list_files( '/.protected' . $folder ), 'un-restricted' );

		rmfa_set_file_as_protected( $attachment_id );
		wp_delete_attachment( $attachment_id, true );
		$this->assertSame( $photo[3], $this->list_files( '/.protected' . $folder ), 'deleted' );
		$this->assertSame( array(), $this->list_files( '/.protected/2026/01' ) );
	}

	/**
	 * @dataProvider provide_folders
	 */
	public function test_sizes_that_older_versions_stored_in_another_folder_belong_to_the_image( string $folder ): void {
		$photo         = $this->provide_attachments()['edited'];
		$sizes         = array_values( preg_grep( '/\d+x\d+/', $photo[3] ) );
		$other_files   = array_map( static fn( string $name ): string => "my-$name", $photo[3] );
		$attachment_id = $this->create_attachment( ...$photo );
		$other         = $this->create_attachment( 'my-photo-e1700000000000.jpg', array( 'sizes' => array_map( static fn( array $size ): array => array( 'file' => 'my-' . $size['file'] ) + $size, $photo[1]['sizes'] ) ), array_map( static fn( array $size ): array => array( 'file' => 'my-' . $size['file'] ) + $size, $photo[2] ), $other_files, $folder );
		$move_sizes    = function () use ( $sizes, $folder ): void {
			foreach ( $sizes as $name ) {
				rename( $this->uploads . '/.protected/2026/01/' . $name, $this->uploads . "/.protected$folder/$name" );
			}
		};
		rmfa_set_file_as_protected( $other );

		rmfa_set_file_as_protected( $attachment_id );
		$move_sizes();
		file_put_contents( $this->uploads . '/.protected/2026/01/' . $sizes[0], 'made again' );
		rmfa_set_file_as_unprotected( $attachment_id );
		$this->assertSame( $photo[3], $this->list_files( '/2026/01' ) );
		$this->assertStringEqualsFile( $this->uploads . '/2026/01/' . $sizes[0], 'made again' );
		unlink( $this->uploads . "/.protected$folder/$sizes[0]" );
		$this->assertSame( $other_files, $this->list_files( '/.protected' . $folder ) );

		rmfa_set_file_as_protected( $attachment_id );
		$move_sizes();
		file_put_contents( $this->uploads . '/.protected/2026/01/' . $sizes[0], 'made again' );
		wp_delete_attachment( $attachment_id, true );
		$this->assertSame( $other_files, $this->list_files( '/.protected' . $folder ) );
		$this->assertSame( array(), $this->list_files( '/.protected/2026/01' ) );
	}

	/**
	 * @dataProvider provide_folders
	 */
	public function test_pdf_previews_that_older_versions_stored_in_another_folder_belong_to_the_pdf( string $folder ): void {
		$files         = array( 'doc-pdf-232x300.jpg', 'doc-pdf.jpg', 'doc.pdf' );
		$sizes         = array( 'full' => array( 'file' => $files[1], 'width' => 1088, 'height' => 1408 ), 'medium' => array( 'file' => $files[0], 'width' => 232, 'height' => 300 ) );
		$attachment_id = $this->create_attachment( 'doc.pdf', array( 'sizes' => $sizes ), array(), $files );
		$move_previews = function () use ( $files, $folder ): void {
			rename( $this->uploads . '/.protected/2026/01/' . $files[0], $this->uploads . "/.protected$folder/$files[0]" );
			rename( $this->uploads . '/.protected/2026/01/' . $files[1], $this->uploads . "/.protected$folder/$files[1]" );
		};

		rmfa_set_file_as_protected( $attachment_id );
		$move_previews();
		rmfa_set_file_as_unprotected( $attachment_id );
		$this->assertSame( $files, $this->list_files( '/2026/01' ) );

		rmfa_set_file_as_protected( $attachment_id );
		$move_previews();
		wp_delete_attachment( $attachment_id, true );
		$this->assertSame( array(), $this->list_files( '/.protected' . $folder ) );
	}

	public function test_sizes_in_a_year_folder_never_belong_to_an_image_of_another_year(): void {
		$photo         = $this->provide_attachments()['plain'];
		$attachment_id = $this->create_attachment( ...$photo );
		$other         = $this->create_attachment( ...array( ...$photo, '/2025/01' ) );
		foreach ( array( $attachment_id => '2026', $other => '2025' ) as $id => $year ) {
			rmfa_set_file_as_protected( $id );
			rename( $this->uploads . "/.protected/$year/01/photo-300x200.jpg", $this->uploads . "/.protected/$year/photo-300x200.jpg" );
		}

		rmfa_set_file_as_unprotected( $attachment_id );

		$this->assertSame( $photo[3], $this->list_files( '/2026/01' ) );
		$this->assertSame( array( 'photo-300x200.jpg' ), $this->list_files( '/.protected/2025' ) );
	}

	/**
	 * @dataProvider provide_folders
	 */
	public function test_size_that_an_older_version_stored_in_another_folder_can_belong_to_an_image_of_another_month( string $folder ): void {
		$photo         = $this->provide_attachments()['plain'];
		$other         = $this->create_attachment( ...array( ...$photo, '/2026/02' ) );
		$attachment_id = $this->create_attachment( ...$photo );
		rmfa_set_file_as_protected( $other );
		rmfa_set_file_as_protected( $attachment_id );
		rename( $this->uploads . '/.protected/2026/02/photo-300x200.jpg', $this->uploads . "/.protected$folder/photo-300x200.jpg" );

		unlink( $this->uploads . '/.protected/2026/01/photo-300x200.jpg' );
		rmfa_set_file_as_unprotected( $attachment_id );
		$this->assertSame( array( 'photo.jpg' ), $this->list_files( '/2026/01' ) );

		rmfa_set_file_as_protected( $attachment_id );
		wp_delete_attachment( $attachment_id, true );
		$this->assertSame( array( 'photo-300x200.jpg' ), $this->list_files( '/.protected' . $folder ) );

		rmfa_set_file_as_unprotected( $other );
		$this->assertSame( $photo[3], $this->list_files( '/2026/02' ) );
	}

	public function provide_folders(): array {
		return array(
			'uploads folder' => array( '' ),
			'year folder'    => array( '/2026' ),
		);
	}

	/**
	 * @dataProvider provide_restores
	 */
	public function test_originals_that_older_versions_left_public_are_found_when_the_image_is_restored( bool $is_restored_by_older_version ): void {
		$attachment_id = $this->create_real_image();
		$this->use_image_editor( $attachment_id, array( 'do' => 'save', 'target' => 'all', 'history' => '[{"r":90}]' ) );
		$url       = wp_upload_dir()['url'];
		$originals = array( 'photo-1024x683.jpg', 'photo-150x150.jpg', 'photo-300x200.jpg', 'photo-768x512.jpg', 'photo.jpg' );
		$post_id   = self::factory()->post->create( array( 'post_content' => '<img src="' . wp_get_attachment_url( $attachment_id ) . '"><img src="' . wp_get_attachment_image_url( $attachment_id, 'medium' ) . '">' ) );
		$this->create_attachment( 'photo-edited.jpg', array( 'parent_image' => array( 'attachment_id' => $attachment_id, 'file' => '2026/01/photo.jpg' ) ), array(), array( 'photo-edited.jpg' ) );
		$this->restrict_like_an_older_version( $attachment_id, $originals );
		$post = get_post( $post_id );
		wp_update_post( array( 'ID' => $post_id, 'post_content' => $post->post_content . "<img src=\"$url/photo.jpg\"><img src=\"$url/photo-300x200.jpg\">" ) );

		if ( $is_restored_by_older_version ) {
			$this->restore_like_an_older_version( $attachment_id );
		} else {
			$this->use_image_editor( $attachment_id, array( 'do' => 'restore' ) );
			clean_post_cache( $post_id );
			$protected_url = wp_get_attachment_url( $attachment_id );
			$this->assertSame( array( 'photo-edited.jpg' ), $this->list_files( '/2026/01' ) );
			$this->assertSame( array( 'photo.jpg', 'photo-300x200.jpg' ), array( $this->resolve( $attachment_id, '' ), $this->resolve( $attachment_id, '-300x200' ) ) );
			$this->assertSame( "<img src=\"$protected_url\"><img src=\"$protected_url-200x300\"><img src=\"$protected_url?version=full-orig\"><img src=\"$protected_url-300x200?version=medium-orig\">", get_post( $post_id )->post_content );
		}

		$this->assertTrue( rmfa_set_file_as_unprotected( $attachment_id ) );
		clean_post_cache( $post_id );
		$this->assertSame( $this->uploads . '/2026/01/photo.jpg', get_attached_file( $attachment_id ) );
		$this->assertSame( array(), array_diff( $originals, $this->list_files( '/2026/01' ) ) );
		$this->assertSame( "<img src=\"$url/photo.jpg\"><img src=\"$url/photo.jpg\"><img src=\"$url/photo.jpg\"><img src=\"$url/photo-300x200.jpg\">", get_post( $post_id )->post_content );
	}

	/**
	 * @dataProvider provide_restores_in_folders
	 */
	public function test_restoring_an_image_never_takes_the_public_files_of_another_image( bool $is_restored_by_older_version, string $folder, array $other_image ): void {
		$photo         = $this->provide_attachments()['edited'];
		$attachment_id = $this->create_attachment( ...array( ...$photo, $folder ) );
		rmfa_set_file_as_protected( $attachment_id );
		foreach ( array( 'photo.jpg', 'photo-300x200.jpg' ) as $name ) {
			unlink( $this->uploads . "/.protected$folder/$name" );
		}
		$other = $this->create_attachment( ...array( ...$other_image, $folder ) );
		if ( array() === $other_image[1] ) {
			delete_post_meta( $other, '_wp_attachment_metadata' );
		}
		rename( $this->uploads . "/.protected$folder/photo-500x500.jpg", $this->uploads . "$folder/photo-500x500.jpg" );
		$files    = $this->list_files( $folder );
		$urls_map = get_post_meta( $attachment_id, '_restricted_file_urls_map', true );

		if ( $is_restored_by_older_version ) {
			$this->restore_like_an_older_version( $attachment_id );
		} else {
			$this->use_image_editor( $attachment_id, array( 'do' => 'restore' ) );
		}
		$this->assertSame( $files, $this->list_files( $folder ) );
		$this->assertSame( $urls_map, get_post_meta( $attachment_id, '_restricted_file_urls_map', true ) );

		rmfa_set_file_as_unprotected( $attachment_id );
		$this->assertNotSame( get_attached_file( $other ), get_attached_file( $attachment_id ) );
	}

	public function provide_restores(): array {
		return array(
			'restored after the update'    => array( false ),
			'restored by an older version' => array( true ),
		);
	}

	public function provide_restores_in_folders(): array {
		$with_sizes       = $this->provide_attachments()['plain'];
		$without_metadata = array( 'photo.jpg', array(), array(), array( 'photo.jpg' ) );

		return array(
			'restored after the update'                   => array( false, '/2026/01', $with_sizes ),
			'restored by an older version'                => array( true, '/2026/01', $with_sizes ),
			'restored after the update, no subfolders'    => array( false, '', $without_metadata ),
			'restored by an older version, no subfolders' => array( true, '', $without_metadata ),
		);
	}

	public function test_restoring_an_image_never_takes_the_original_that_another_restricted_image_left_public(): void {
		$attachment_id = $this->create_attachment( ...$this->provide_attachments()['edited'] );
		rmfa_set_file_as_protected( $attachment_id );
		unlink( $this->uploads . '/.protected/2026/01/photo.jpg' );
		$other = $this->create_attachment( 'photo-e1800000000000.jpg', array(), array( 'full-orig' => array( 'file' => 'photo.jpg', 'width' => 1200, 'height' => 800 ) ), array( 'photo-e1800000000000.jpg', 'photo.jpg' ) );
		$this->restrict_like_an_older_version( $other, array( 'photo.jpg' ) );

		$this->use_image_editor( $attachment_id, array( 'do' => 'restore' ) );

		$this->assertSame( array( 'photo.jpg' ), $this->list_files( '/2026/01' ) );
	}

	public function test_original_in_the_uploads_folder_is_found_when_a_monthly_folder_misses_a_file_of_that_name(): void {
		$photo = $this->provide_attachments()['edited'];
		$other = $this->create_attachment( ...array( ...$this->provide_attachments()['plain'], '/2025/11' ) );
		unlink( get_attached_file( $other ) );
		$attachment_id = $this->create_attachment( ...array( ...$photo, '' ) );
		rmfa_set_file_as_protected( $attachment_id );
		rename( $this->uploads . '/.protected/photo.jpg', $this->uploads . '/photo.jpg' );

		$this->use_image_editor( $attachment_id, array( 'do' => 'restore' ) );

		$this->assertFileExists( $this->uploads . '/.protected/photo.jpg' );
	}

	public function test_query_args_of_an_older_version_are_kept_when_the_image_is_restored(): void {
		$attachment_id = $this->create_real_image();
		$this->use_image_editor( $attachment_id, array( 'do' => 'save', 'target' => 'all', 'history' => '[{"r":90}]' ) );
		$public_url = wp_get_attachment_url( $attachment_id );
		$this->restrict_like_an_older_version( $attachment_id, array( 'photo.jpg', 'photo-300x200.jpg' ) );
		$protected_url = wp_get_attachment_url( $attachment_id );
		update_post_meta( $attachment_id, '_restricted_file_urls_map', array( "$public_url?v=3" => "$protected_url?v=3" ) );
		$post_id = self::factory()->post->create( array( 'post_content' => "<img src=\"$protected_url?v=3\">" ) );

		$this->use_image_editor( $attachment_id, array( 'do' => 'restore' ) );
		rmfa_set_file_as_unprotected( $attachment_id );
		clean_post_cache( $post_id );

		$this->assertSame( '<img src="' . wp_upload_dir()['url'] . '/photo.jpg?v=3">', get_post( $post_id )->post_content );
	}

	public function test_embeds_in_posts_stay_when_an_author_restores_an_image(): void {
		$attachment_id = $this->create_real_image();
		$this->use_image_editor( $attachment_id, array( 'do' => 'save', 'target' => 'all', 'history' => '[{"r":90}]' ) );
		$this->restrict_like_an_older_version( $attachment_id, array( 'photo.jpg', 'photo-300x200.jpg' ) );
		$protected_url = wp_get_attachment_url( $attachment_id );
		$embed         = '<iframe src="https://example.org/video"></iframe>';
		$content       = "<img src=\"$protected_url\"><img src=\"" . wp_upload_dir()['url'] . "/photo-300x200.jpg\">$embed";
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$post_id = self::factory()->post->create( array( 'post_content' => $content ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->use_image_editor( $attachment_id, array( 'do' => 'restore' ) );
		clean_post_cache( $post_id );

		$this->assertSame( "<img src=\"$protected_url\"><img src=\"$protected_url-300x200?version=medium-orig\">$embed", get_post( $post_id )->post_content );
	}

	public function test_deleting_an_image_removes_the_originals_that_an_older_version_left_public(): void {
		$attachment_id = $this->create_real_image();
		$this->use_image_editor( $attachment_id, array( 'do' => 'save', 'target' => 'all', 'history' => '[{"r":90}]' ) );
		$this->create_attachment( 'photo-edited.jpg', array( 'parent_image' => array( 'attachment_id' => $attachment_id, 'file' => '2026/01/photo.jpg' ) ), array(), array( 'photo-edited.jpg' ) );
		$this->restrict_like_an_older_version( $attachment_id, array( 'photo-300x200.jpg', 'photo.jpg' ) );

		wp_delete_attachment( $attachment_id, true );

		$this->assertSame( array( 'photo-edited.jpg' ), $this->list_files( '/2026/01' ) );
		$this->assertSame( array(), $this->list_files( '/.protected/2026/01' ) );
	}

	/**
	 * @dataProvider provide_protected_folders
	 */
	public function test_public_file_that_two_restricted_images_name_is_deleted_with_the_last_one( string $protected_folder ): void {
		[ , $sizes ] = $this->provide_attachments()['plain'];
		$first       = $this->create_attachment( ...$this->provide_attachments()['plain'] );
		$this->restrict_like_an_older_version( $first, array( 'photo-300x200.jpg' ) );
		$second = $this->create_attachment( 'photo-1.jpg', $sizes, array(), array( 'photo-1.jpg' ) );
		$this->restrict_like_an_older_version( $second, array( 'photo-300x200.jpg' ) );
		rename( get_attached_file( $second ), $this->uploads . "/.protected$protected_folder/photo-1.jpg" );
		update_attached_file( $second, $this->uploads . "/.protected$protected_folder/photo-1.jpg" );
		update_post_meta( $second, '_original_file_path', $this->uploads . '//2026/01/photo-1.jpg' );

		wp_delete_attachment( $first, true );
		$this->assertSame( array( 'photo-300x200.jpg' ), $this->list_files( '/2026/01' ) );

		wp_delete_attachment( $second, true );
		$this->assertSame( array(), $this->list_files( '/2026/01' ) );
	}

	public function provide_protected_folders(): array {
		return array(
			'month folder'                   => array( '/2026/01' ),
			'no subfolder (oldest versions)' => array( '' ),
		);
	}

	public function test_misplaced_size_is_found_when_another_image_has_its_own_file_of_that_name(): void {
		$photo = $this->provide_attachments()['plain'];
		rmfa_set_file_as_protected( $this->create_attachment( ...array( ...$photo, '/2025/11' ) ) );
		$attachment_id = $this->create_attachment( ...$photo );
		rmfa_set_file_as_protected( $attachment_id );
		rename( $this->uploads . '/.protected/2026/01/photo-300x200.jpg', $this->uploads . '/.protected/photo-300x200.jpg' );

		rmfa_set_file_as_unprotected( $attachment_id );

		$this->assertSame( $photo[3], $this->list_files( '/2026/01' ) );
		$this->assertSame( $photo[3], $this->list_files( '/.protected/2025/11' ) );
	}

	/**
	 * @dataProvider provide_protected_folders
	 */
	public function test_deleting_an_image_keeps_public_files_with_the_names_of_its_protected_files( string $size_folder ): void {
		$photo         = $this->provide_attachments()['plain'];
		$attachment_id = $this->create_attachment( $photo[0], $photo[1], array( 'full-orig' => array( 'file' => 'photo.jpg', 'width' => 1200, 'height' => 800 ) ), $photo[3] );
		rmfa_set_file_as_protected( $attachment_id );
		// Older versions replaced the size names in the metadata when a restricted image was edited.
		wp_update_attachment_metadata( $attachment_id, wp_get_attachment_metadata( $attachment_id ) );
		rename( $this->uploads . '/.protected/2026/01/photo-300x200.jpg', $this->uploads . "/.protected$size_folder/photo-300x200.jpg" );
		$public_files = array( 'photo-300x200.jpg', 'photo.jpg' );
		foreach ( $public_files as $name ) {
			file_put_contents( $this->uploads . '/2026/01/' . $name, 'not in the media library' );
		}

		wp_delete_attachment( $attachment_id, true );

		$this->assertSame( $public_files, $this->list_files( '/2026/01' ) );
		$this->assertSame( array(), array_merge( $this->list_files( '/.protected' ), $this->list_files( '/.protected/2026/01' ) ) );
	}

	/**
	 * @dataProvider provide_actions
	 */
	public function test_copy_of_a_site_leaves_the_files_of_the_original_site_alone( callable $action ): void {
		$attachment_id = $this->create_real_image();
		$this->use_image_editor( $attachment_id, array( 'do' => 'save', 'target' => 'all', 'history' => '[{"r":90}]' ) );
		$originals = array( 'photo-300x200.jpg', 'photo.jpg' );
		$this->restrict_like_an_older_version( $attachment_id, $originals );
		mkdir( $this->uploads . '/copy' );
		rename( $this->uploads . '/.protected', $this->uploads . '/copy/.protected' );
		add_filter( 'upload_dir', fn( array $uploads ): array => array_merge( $uploads, array( 'basedir' => $this->uploads . '/copy' ) ), 20 );

		$action->call( $this, $attachment_id );

		$this->assertSame( $originals, $this->list_files( '/2026/01' ) );
	}

	public function provide_actions(): array {
		return array(
			'delete'  => array( function ( int $attachment_id ): void { wp_delete_attachment( $attachment_id, true ); } ),
			'restore' => array( function ( int $attachment_id ): void { $this->use_image_editor( $attachment_id, array( 'do' => 'restore' ) ); } ),
		);
	}

	/**
	 * @dataProvider provide_extra_slashes
	 */
	public function test_public_files_of_another_image_are_found_when_a_path_has_an_extra_slash( string $uploads_format, string $stored_slash ): void {
		$attachment_id = $this->create_real_image();
		$this->use_image_editor( $attachment_id, array( 'do' => 'save', 'target' => 'all', 'history' => '[{"r":90}]' ) );
		$this->restrict_like_an_older_version( $attachment_id, array( 'photo-300x200.jpg', 'photo.jpg' ) );
		$this->create_attachment( 'photo-1.jpg', array( 'sizes' => array( 'medium' => array( 'file' => 'photo-300x200.jpg', 'width' => 300, 'height' => 200 ) ) ), array(), array( 'photo-1.jpg' ) );
		add_filter( 'upload_dir', fn( array $uploads ): array => array_merge( $uploads, array( 'basedir' => sprintf( $uploads_format, dirname( $this->uploads ), basename( $this->uploads ) ) ) ), 20 );
		update_post_meta( $attachment_id, '_original_file_path', $this->uploads . $stored_slash . '/2026/01/' . basename( get_attached_file( $attachment_id ) ) );

		wp_delete_attachment( $attachment_id, true );

		$this->assertSame( array( 'photo-1.jpg', 'photo-300x200.jpg' ), $this->list_files( '/2026/01' ) );
	}

	/**
	 * @dataProvider provide_uploads_formats
	 */
	public function test_protected_files_of_another_image_are_found_when_the_uploads_folder_has_an_extra_slash( string $uploads_format ): void {
		$photo         = $this->provide_attachments()['plain'];
		$attachment_id = $this->create_attachment( ...$photo );
		rmfa_set_file_as_protected( $attachment_id );
		rmfa_set_file_as_protected( $this->create_attachment( ...array( ...$photo, '' ) ) );
		$files = $this->list_files( '/.protected' );
		add_filter( 'upload_dir', fn( array $uploads ): array => array_merge( $uploads, array( 'basedir' => sprintf( $uploads_format, dirname( $this->uploads ), basename( $this->uploads ) ) ) ), 20 );

		wp_delete_attachment( $attachment_id, true );

		$this->assertContains( 'photo-300x200.jpg', $files );
		$this->assertSame( $files, $this->list_files( '/.protected' ) );
	}

	public function provide_uploads_formats(): array {
		return array(
			'after the uploads folder'  => array( '%s/%s/' ),
			'before the uploads folder' => array( '%s//%s' ),
		);
	}

	public function provide_extra_slashes(): array {
		return array(
			'in the stored path'        => array( '%s/%s', '/' ),
			'after the uploads folder'  => array( '%s/%s/', '' ),
			'in both'                   => array( '%s/%s/', '/' ),
			'before the uploads folder' => array( '%s//%s', '' ),
		);
	}

	public function test_public_files_are_kept_when_the_search_for_other_images_fails(): void {
		$attachment_id = $this->create_real_image();
		$this->use_image_editor( $attachment_id, array( 'do' => 'save', 'target' => 'all', 'history' => '[{"r":90}]' ) );
		$this->restrict_like_an_older_version( $attachment_id, array( 'photo.jpg' ) );
		add_filter( 'query', static fn( string $query ): string => str_contains( $query, 'main_file' ) ? 'SELECT * FROM missing_table' : $query );
		$suppress_errors = $GLOBALS['wpdb']->suppress_errors();

		wp_delete_attachment( $attachment_id, true );

		$GLOBALS['wpdb']->suppress_errors( $suppress_errors );
		$this->assertSame( array( 'photo.jpg' ), $this->list_files( '/2026/01' ) );
	}

	public function test_deleting_an_image_never_deletes_the_public_files_of_another_image(): void {
		$attachment_id = $this->create_attachment( ...$this->provide_attachments()['edited'] );
		rmfa_set_file_as_protected( $attachment_id );
		$photo = $this->provide_attachments()['plain'];
		$this->create_attachment( ...$photo );

		wp_delete_attachment( $attachment_id, true );

		$this->assertSame( $photo[3], $this->list_files( '/2026/01' ) );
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

	/**
	 * @dataProvider provide_older_url_maps
	 */
	public function test_links_restricted_by_an_older_version_keep_their_query_args( string $args, bool $is_edited, bool $has_hash_names ): void {
		$attachment_id = $this->create_attachment( ...$this->provide_attachments()['plain'] );
		$url           = wp_upload_dir()['url'];
		$post_id       = self::factory()->post->create( array( 'post_content' => "<img src=\"$url/photo.jpg\">" ) );
		rmfa_set_file_as_protected( $attachment_id );

		// What 1.5.1 left behind when a site adds query args to attachment URLs.
		$protected_url = home_url( '/protected-files/' ) . rmfa_get_media_protected_file_hash( $attachment_id ) . $args;
		$public_url    = "$url/photo.jpg$args";
		update_post_meta( $attachment_id, '_restricted_file_urls_map', array( str_replace( basename( $public_url ), 'photo-300x200.jpg', $public_url ) => "$protected_url-300x200", $public_url => $protected_url ) );
		wp_update_post( array( 'ID' => $post_id, 'post_content' => "<img src=\"$protected_url\"><img src=\"$protected_url-300x200$args\">" ) );

		$name      = 'photo';
		$size_name = 'photo-300x200';
		if ( $is_edited ) {
			$name      = 'photo-e1700000000000';
			$size_name = "$name-300x200";
			foreach ( array( $name, $size_name ) as $file ) {
				file_put_contents( $this->uploads . "/.protected/2026/01/$file.jpg", $file );
			}
			update_attached_file( $attachment_id, $this->uploads . "/.protected/2026/01/$name.jpg" );
			wp_update_attachment_metadata( $attachment_id, array( 'file' => ".protected/2026/01/$name.jpg", 'sizes' => array( 'medium' => array( 'file' => "$size_name.jpg", 'width' => 300, 'height' => 200 ) ) ) );
			update_post_meta( $attachment_id, '_wp_attachment_backup_sizes', array( 'full-orig' => array( 'file' => 'photo.jpg' ), 'medium-orig' => array( 'file' => 'photo-300x200.jpg', 'width' => 300, 'height' => 200 ) ) );
		}
		if ( $has_hash_names ) {
			$size_name = $name;
			wp_update_attachment_metadata( $attachment_id, wp_get_attachment_metadata( $attachment_id ) );
		}

		rmfa_set_file_as_unprotected( $attachment_id );
		clean_post_cache( $post_id );
		$this->assertSame( "<img src=\"$url/$name.jpg$args\"><img src=\"$url/$size_name.jpg$args\">", get_post( $post_id )->post_content );
	}

	public function provide_older_url_maps(): array {
		return array(
			'args'                         => array( '?v=3', false, false ),
			'args, edited'                 => array( '?v=3', true, false ),
			'args, hash names'             => array( '?v=3', false, true ),
			'args, edited, hash names'     => array( '?v=3', true, true ),
			'args with a slash'            => array( '?v=2026/01x', false, false ),
			'args with a slash, edited'    => array( '?v=2026/01x', true, false ),
			'no args'                      => array( '', false, false ),
			'no args, edited'              => array( '', true, false ),
			'no args, edited, hash names'  => array( '', true, true ),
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

	private function create_attachment( string $file, array $metadata, array $backup_sizes, array $files, string $folder = '/2026/01' ): int {
		wp_mkdir_p( $this->uploads . $folder );
		foreach ( $files as $name ) {
			file_put_contents( $this->uploads . "$folder/$name", $name );
		}

		$attachment_id = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		update_attached_file( $attachment_id, $this->uploads . "$folder/$file" );
		wp_update_attachment_metadata( $attachment_id, array_merge( array( 'file' => ltrim( "$folder/$file", '/' ), 'width' => 1200, 'height' => 800 ), $metadata ) );
		if ( array() !== $backup_sizes ) {
			update_post_meta( $attachment_id, '_wp_attachment_backup_sizes', $backup_sizes );
		}

		return $attachment_id;
	}

	private function create_real_image( int $width = 1200, int $height = 800 ): int {
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$attachment_id = $this->create_attachment( 'photo.jpg', array(), array(), array( 'photo-450x300.jpg' ) );
		imagejpeg( imagecreatetruecolor( $width, $height ), $this->uploads . '/2026/01/photo.jpg' );
		$metadata                     = wp_generate_attachment_metadata( $attachment_id, $this->uploads . '/2026/01/photo.jpg' );
		$metadata['sizes']['retired'] = array( 'file' => 'photo-450x300.jpg', 'width' => 450, 'height' => 300 );
		wp_update_attachment_metadata( $attachment_id, $metadata );

		return $attachment_id;
	}

	private function restrict_like_an_older_version( int $attachment_id, array $originals ): void {
		rmfa_set_file_as_protected( $attachment_id );
		foreach ( $originals as $name ) {
			rename( $this->uploads . '/.protected/2026/01/' . $name, $this->uploads . '/2026/01/' . $name );
		}
		$urls_map = get_post_meta( $attachment_id, '_restricted_file_urls_map', true );
		update_post_meta( $attachment_id, '_restricted_file_urls_map', array_filter( $urls_map, static fn( string $url ): bool => ! str_contains( $url, '?version=' ) ) );
	}

	private function restore_like_an_older_version( int $attachment_id ): void {
		require_once ABSPATH . 'wp-admin/includes/image-edit.php';

		remove_all_filters( 'wp_update_attachment_metadata', 10 );
		wp_restore_image( $attachment_id );
	}

	private function use_image_editor( int $attachment_id, array $edit ): void {
		require_once ABSPATH . 'wp-admin/includes/image-edit.php';

		// Without a seed, two edits in the same second can get the same name.
		srand( array( 24, 25, 29, 32, 33 )[ $this->edits++ ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_srand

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

		return array_values( array_diff( array_map( 'basename', $files ), array( 'index.php' ) ) );
	}
}
