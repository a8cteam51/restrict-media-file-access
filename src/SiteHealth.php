<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\RestrictMediaFileAccess;

use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Site Health test that reports whether restricted files can be downloaded directly.
 *
 * @since   1.5.1.1
 * @version 1.5.1.1
 */
class SiteHealth {

	/**
	 * REST API namespace.
	 */
	private const REST_NAMESPACE = 'restrict-media-file-access/v1';

	/**
	 * REST API route that runs the test.
	 */
	private const REST_ROUTE = '/site-health/protected-directory';

	/**
	 * Test file extensions. Servers often have separate rules per extension, so one alone could give a false pass.
	 */
	private const TEST_EXTENSIONS = array( 'jpg', 'pdf', 'mp4' );

	/**
	 * Initialize the Site Health integration.
	 *
	 * @since   1.5.1.1
	 * @version 1.5.1.1
	 *
	 * @return void
	 */
	public function initialize(): void {
		add_filter( 'site_status_tests', array( $this, 'add_test' ) );
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
	}

	/**
	 * Add the test to Site Health.
	 *
	 * @since   1.5.1.1
	 * @version 1.5.1.1
	 *
	 * @param array<string, array<string, mixed>> $tests The Site Health tests.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function add_test( array $tests ): array {
		$tests['async']['rmfa_protected_directory'] = array(
			'label'             => __( 'Restricted media files', 'restrict-media-file-access' ),
			'test'              => rest_url( self::REST_NAMESPACE . self::REST_ROUTE ),
			'has_rest'          => true,
			'async_direct_test' => array( $this, 'run_test' ),
		);

		return $tests;
	}

	/**
	 * Register the REST route that Site Health calls.
	 *
	 * @since   1.5.1.1
	 * @version 1.5.1.1
	 *
	 * @return void
	 */
	public function register_route(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'run_test' ),
				'permission_callback' => static fn(): bool => current_user_can( 'view_site_health_checks' ),
			)
		);
	}

	/**
	 * Run the test.
	 *
	 * @since   1.5.1.1
	 * @version 1.5.1.1
	 *
	 * @return array<string, mixed> The Site Health test result.
	 */
	public function run_test(): array {
		( new ProtectedDirectory() )->guard();

		$results = array();
		foreach ( self::TEST_EXTENSIONS as $extension ) {
			$results[] = $this->is_extension_exposed( $extension );
		}

		$status      = 'good';
		$label       = __( 'Restricted media files cannot be downloaded directly', 'restrict-media-file-access' );
		$description = __( 'The web server refuses direct requests for restricted files, so they are only served after an access check.', 'restrict-media-file-access' );

		if ( in_array( true, $results, true ) ) {
			$status      = 'critical';
			$label       = __( 'Restricted media files can be downloaded directly', 'restrict-media-file-access' );
			$description = __( 'The web server serves the .protected folder inside uploads, so anyone who knows the address of a restricted file can download it without an access check. Add a server rule that refuses requests for this folder.', 'restrict-media-file-access' );
		} elseif ( in_array( null, $results, true ) ) {
			$status      = 'recommended';
			$label       = __( 'Could not check whether restricted media files can be downloaded directly', 'restrict-media-file-access' );
			$description = __( 'The site could not request a test file from its own uploads folder. Check that your web server refuses requests for the .protected folder inside uploads.', 'restrict-media-file-access' );
		}

		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Security', 'restrict-media-file-access' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => 'good' === $status ? '' : sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( 'https://github.com/a8cteam51/restrict-media-file-access#web-server-configuration' ),
				esc_html__( 'Read about the web server configuration', 'restrict-media-file-access' )
			),
			'test'        => 'rmfa_protected_directory',
		);
	}

	/**
	 * Request a harmless test file from the protected directory.
	 *
	 * @since   1.5.1.1
	 * @version 1.5.1.1
	 *
	 * @param string $extension The extension of the test file.
	 *
	 * @return bool|null Whether the file was served, or null when that could not be determined.
	 */
	private function is_extension_exposed( string $extension ): ?bool {
		$upload_dir = wp_get_upload_dir();
		$contents   = wp_generate_password( 32, false );

		$control_file   = '/rmfa-test-' . wp_generate_password( 12, false ) . '.' . $extension;
		$protected_file = '/' . RESTRICT_MEDIA_FILE_ACCESS_PROTECTED_DIR . $control_file;

		try {
			if ( ! $this->write( $upload_dir['basedir'] . $control_file, $contents ) || ! $this->write( $upload_dir['basedir'] . $protected_file, $contents ) ) {
				return null;
			}

			$is_served = $this->is_served( $upload_dir['baseurl'] . $protected_file, $contents );

			// A refusal only means something if the same request works outside the protected directory.
			if ( false === $is_served && true !== $this->is_served( $upload_dir['baseurl'] . $control_file, $contents ) ) {
				return null;
			}

			return $is_served;
		} finally {
			wp_delete_file( $upload_dir['basedir'] . $control_file );
			wp_delete_file( $upload_dir['basedir'] . $protected_file );
		}
	}

	/**
	 * Write a test file.
	 *
	 * @since   1.5.1.1
	 * @version 1.5.1.1
	 *
	 * @param string $path     The file path.
	 * @param string $contents The file contents.
	 *
	 * @return bool Whether the file was written.
	 */
	private function write( string $path, string $contents ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return wp_is_writable( dirname( $path ) ) && false !== file_put_contents( $path, $contents );
	}

	/**
	 * Check whether a URL returns the expected contents to an anonymous visitor.
	 *
	 * @since   1.5.1.1
	 * @version 1.5.1.1
	 *
	 * @param string $url      The URL to request.
	 * @param string $contents The contents to look for.
	 *
	 * @return bool|null Whether the contents were returned, or null when the request failed or was redirected.
	 */
	private function is_served( string $url, string $contents ): ?bool {
		$headers = array( 'Cache-Control' => 'no-cache' );

		// Uploads can live on another host, which must not receive the site's credentials.
		if ( isset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] ) && $this->get_origin( $url ) === $this->get_origin( site_url() ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			$headers['Authorization'] = 'Basic ' . base64_encode( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) . ':' . wp_unslash( $_SERVER['PHP_AUTH_PW'] ) );
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 10,
				'headers'     => $headers,
				// Another address could follow other rules, and WordPress would send it the same credentials.
				'redirection' => 0,
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false, $url ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return null;
		}

		if ( str_contains( wp_remote_retrieve_body( $response ), $contents ) ) {
			return true;
		}

		return 3 === intdiv( (int) wp_remote_retrieve_response_code( $response ), 100 ) ? null : false;
	}

	/**
	 * Get the scheme, host and port of a URL.
	 *
	 * @since   1.5.1.1
	 * @version 1.5.1.1
	 *
	 * @param string $url The URL.
	 *
	 * @return array<string, mixed>
	 */
	private function get_origin( string $url ): array {
		return array_intersect_key( (array) wp_parse_url( $url ), array_flip( array( 'scheme', 'host', 'port' ) ) );
	}
}
