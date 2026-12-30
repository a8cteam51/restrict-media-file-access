<?php

namespace Tests\Integration;

use A8C\SpecialProjects\RestrictMediaFileAccess\ProtectedDirectory;
use A8C\SpecialProjects\RestrictMediaFileAccess\SiteHealth;
use lucatume\WPBrowser\TestCase\WPTestCase;
use WP_Error;
use WP_REST_Request;

class ProtectedDirectoryTest extends WPTestCase {

	private string $uploads;

	private string $directory;

	public function setUp(): void {
		parent::setUp();

		$this->uploads   = get_temp_dir() . 'rmfa-uploads-' . wp_generate_password( 12, false );
		$this->directory = $this->uploads . '/.protected';
		mkdir( $this->uploads );

		add_filter(
			'upload_dir',
			fn( array $uploads ): array => array_merge(
				$uploads,
				array(
					'basedir' => $this->uploads,
					'path'    => $this->uploads . $uploads['subdir'],
				)
			)
		);

		delete_option( '_rmfa_protected_dir_guarded' );
		delete_transient( '_rmfa_protected_dir_guard_retry' );
	}

	public function tearDown(): void {
		$this->remove_uploads();
		unset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] );
		parent::tearDown();
	}

	public function test_guard_files_are_added_without_activation(): void {
		( new ProtectedDirectory() )->maybe_guard();

		$htaccess = (string) file_get_contents( $this->directory . '/.htaccess' );

		$this->assertStringContainsString( 'Require all denied', $htaccess );
		$this->assertStringContainsString( 'Deny from all', $htaccess );
		$this->assertStringContainsString( '- [F]', $htaccess );
		$this->assertFileExists( $this->directory . '/index.php' );
		$this->assertSame( '1', get_option( '_rmfa_protected_dir_guarded' ) );
	}

	public function test_plugin_registers_the_init_check_and_the_site_health_test(): void {
		$init_callbacks = array_keys( $GLOBALS['wp_filter']['init']->callbacks[10] );

		$this->assertNotEmpty( preg_grep( '/maybe_guard$/', $init_callbacks ) );
		$this->assertArrayHasKey( 'rmfa_protected_directory', apply_filters( 'site_status_tests', array() )['async'] );
	}

	public function test_guard_waits_before_it_tries_again_after_a_failure(): void {
		file_put_contents( $this->directory, 'a file where the folder should be' );
		( new ProtectedDirectory() )->maybe_guard();
		$this->assertFalse( get_option( '_rmfa_protected_dir_guarded' ) );

		unlink( $this->directory );
		( new ProtectedDirectory() )->maybe_guard();
		$this->assertFileDoesNotExist( $this->directory );

		delete_transient( '_rmfa_protected_dir_guard_retry' );
		( new ProtectedDirectory() )->maybe_guard();
		$this->assertFileExists( $this->directory . '/.htaccess' );
	}

	public function test_guard_keeps_an_existing_htaccess(): void {
		wp_mkdir_p( $this->directory );
		file_put_contents( $this->directory . '/.htaccess', "# custom\nRequire all denied\n" );

		$this->assertTrue( ( new ProtectedDirectory() )->guard() );
		$this->assertStringEqualsFile( $this->directory . '/.htaccess', "# custom\nRequire all denied\n" );
	}

	public function test_restricting_a_file_restores_missing_guard_files(): void {
		update_option( '_rmfa_protected_dir_guarded', '1' );
		$attachment_id = $this->create_attachment();

		$this->assertTrue( rmfa_set_file_as_protected( $attachment_id ) );
		$this->assertFileExists( $this->directory . '/.htaccess' );

		wp_delete_attachment( $attachment_id, true );
	}

	public function test_feed_guid_hides_the_path_of_restricted_files_only(): void {
		global $wp_query;

		$restricted = $this->create_attachment();
		$public     = $this->create_attachment();
		$post       = self::factory()->post->create();
		update_post_meta( $restricted, '_restricted_file', '1' );

		$stored_guid = get_post( $restricted )->guid;
		$this->assertStringContainsString( '/uploads/', $stored_guid );
		$this->assertSame( $stored_guid, get_the_guid( $restricted ) );

		$wp_query->is_feed = true;

		$this->assertSame( home_url( '/?attachment_id=' . $restricted ), get_the_guid( $restricted ) );
		$this->assertSame( get_post( $public )->guid, get_the_guid( $public ) );
		$this->assertSame( get_post( $post )->guid, get_the_guid( $post ) );

		$wp_query->is_feed = false;
		wp_delete_attachment( $restricted, true );
		wp_delete_attachment( $public, true );
	}

	/**
	 * @dataProvider provide_site_health_cases
	 */
	public function test_site_health_result( string $protected_response, string $control_response, string $expected_status ): void {
		$respond = static function ( $response, array $args, string $url ) use ( $protected_response, $control_response ) {
			$mode = str_contains( $url, '/.protected/' ) ? $protected_response : $control_response;

			if ( 'error' === $mode ) {
				return new WP_Error( 'http_request_failed' );
			}

			$path = str_replace( wp_get_upload_dir()['baseurl'], wp_get_upload_dir()['basedir'], $url );

			return array(
				'headers'  => array(),
				'body'     => 'served' === $mode ? (string) file_get_contents( $path ) : 'Not found: ' . $url,
				'response' => array( 'code' => array( 'served' => 200, 'redirect' => 302 )[ $mode ] ?? 403 ),
				'cookies'  => array(),
			);
		};
		add_filter( 'pre_http_request', $respond, 10, 3 );

		$result = ( new SiteHealth() )->run_test();

		remove_filter( 'pre_http_request', $respond );

		$this->assertSame( $expected_status, $result['status'] );
		$this->assertSame( array(), glob( $this->directory . '/rmfa-test-*' ) );
		$this->assertSame( array(), glob( $this->uploads . '/rmfa-test-*' ) );
	}

	public static function provide_site_health_cases(): array {
		return array(
			'protected folder refused'            => array( 'refused', 'served', 'good' ),
			'protected folder served'             => array( 'served', 'served', 'critical' ),
			'nothing in uploads can be requested' => array( 'refused', 'refused', 'recommended' ),
			'all requests fail'                   => array( 'error', 'error', 'recommended' ),
			'only the protected request fails'    => array( 'error', 'served', 'recommended' ),
			'protected request is redirected'      => array( 'redirect', 'served', 'recommended' ),
			'control request is redirected'        => array( 'refused', 'redirect', 'recommended' ),
		);
	}

	public function test_site_health_warns_when_only_one_file_type_is_served(): void {
		$this->mock_requests( static fn( string $url ): bool => ! str_contains( $url, '/.protected/' ) || str_ends_with( $url, '.pdf' ) );

		$this->assertSame( 'critical', ( new SiteHealth() )->run_test()['status'] );
	}

	public function test_site_health_sends_credentials_to_the_own_site_only(): void {
		$_SERVER['PHP_AUTH_USER'] = 'staging';
		$_SERVER['PHP_AUTH_PW']   = 'not-a-real-password';

		$requests = $this->mock_requests( static fn( string $url ): bool => ! str_contains( $url, '/.protected/' ) );
		( new SiteHealth() )->run_test();
		$this->assertNotEmpty( $requests->headers );
		$this->assertCount( count( $requests->headers ), array_column( $requests->headers, 'Authorization' ) );
		$this->assertSame( array( 0 ), array_unique( $requests->redirections ) );

		add_filter( 'upload_dir', static fn( array $uploads ): array => array_merge( $uploads, array( 'baseurl' => 'https://cdn.example.com/uploads' ) ) );
		$requests->headers = array();
		( new SiteHealth() )->run_test();
		$this->assertNotEmpty( $requests->headers );
		$this->assertSame( array(), array_column( $requests->headers, 'Authorization' ) );
		$this->assertSame( array( 0 ), array_unique( $requests->redirections ) );
	}

	public function test_site_health_route_is_limited_to_site_health_users(): void {
		$this->mock_requests( static fn(): bool => false );
		$request = new WP_REST_Request( 'GET', '/restrict-media-file-access/v1/site-health/protected-directory' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
	}

	/**
	 * Answer HTTP requests from the uploads folder.
	 *
	 * @param callable $is_served Whether the server returns the file for a URL.
	 *
	 * @return object The headers and redirect limits of every request made, in its "headers" and "redirections" properties.
	 */
	private function mock_requests( callable $is_served ): object {
		$requests = (object) array( 'headers' => array(), 'redirections' => array() );

		add_filter(
			'pre_http_request',
			static function ( $response, array $args, string $url ) use ( $is_served, $requests ) {
				$requests->headers[]      = $args['headers'];
				$requests->redirections[] = $args['redirection'];

				$path = str_replace( wp_get_upload_dir()['baseurl'], wp_get_upload_dir()['basedir'], $url );

				return array(
					'headers'  => array(),
					'body'     => $is_served( $url ) ? (string) file_get_contents( $path ) : 'Not found: ' . $url,
					'response' => array( 'code' => $is_served( $url ) ? 200 : 403 ),
					'cookies'  => array(),
				);
			},
			10,
			3
		);

		return $requests;
	}

	private function remove_uploads(): void {
		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $this->uploads, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}

		rmdir( $this->uploads );
	}

	private function create_attachment(): int {
		$upload = wp_upload_bits( 'guard-test.jpg', null, 'not a real image' );

		return self::factory()->attachment->create_object(
			array(
				'file'           => $upload['file'],
				'guid'           => $upload['url'],
				'post_mime_type' => 'image/jpeg',
				'meta_input'     => array(
					'_wp_attachment_metadata' => array( 'file' => _wp_relative_upload_path( $upload['file'] ) ),
				),
			)
		);
	}
}
