<?php

namespace QIT_CLI_Tests;

use QIT_CLI\App;
use QIT_CLI\Cache;
use QIT_CLI\Config;
use QIT_CLI\IO\Output;
use QIT_CLI\PreCommand\Configuration\Parser\TestPackageManifestParser;
use QIT_CLI\PreCommand\Download\TestPackageDownloader;
use QIT_CLI\PreCommand\Extensions\EntrypointDetector;
use QIT_CLI\PreCommand\Extensions\ExtensionCacheManager;
use QIT_CLI\PreCommand\Objects\Extension;
use QIT_CLI\RequestBuilder;
use QIT_CLI\RunOutcome;
use QIT_CLI\Validation\ArtifactValidator;
use QIT_CLI\Zipper;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Coverage for QIT-1292: a file download recovers from a transient HTTP 502, 503 or 504
 * instead of failing the whole test run.
 *
 * The first half drives the real cURL code against a local PHP server. The second half
 * goes through the two callers that failed or could fail in CI: the WooCommerce release
 * ZIP and the test package ZIP.
 */
class RequestBuilderDownloadRetryTest extends QITTestCase {
	private const WOO_URL = 'https://github.com/woocommerce/woocommerce/releases/download/11.4.0-beta.2/woocommerce.zip';

	private const PACKAGE = 'woocommerce/retry-fixture:1.0.0';

	private const PACKAGE_URL = 'https://example.com/retry-fixture.zip?signature=secret';

	/** @var string */
	private $work_dir;

	/** @var resource|null */
	private $server;

	/** @var string */
	private $server_url;

	/** @var array<int> The seconds download() waited before each retry. */
	private $delays = [];

	/** @var callable|null Called while download() waits before a retry. */
	private $during_wait;

	/** @var BufferedOutput */
	private $output;

	/** @var array<string,OutputInterface> */
	private $original_outputs = [];

	public function setUp(): void {
		parent::setUp();
		// Extensions can only be cached inside the QIT directory.
		$this->work_dir = Config::get_qit_dir() . 'download-retry-' . uniqid();
		mkdir( $this->work_dir );

		$this->output = new class extends BufferedOutput implements Output {
		};
		foreach ( [ Output::class, OutputInterface::class ] as $id ) {
			$this->original_outputs[ $id ] = App::make( $id );
			App::singleton( $id, $this->output );
		}
	}

	public function tearDown(): void {
		if ( $this->server ) {
			proc_terminate( $this->server );
			proc_close( $this->server );
			$this->server = null;
		}
		foreach ( $this->original_outputs as $id => $output ) {
			App::singleton( $id, $output );
		}
		App::setVar( 'mock_' . self::WOO_URL, null );
		App::setVar( 'mock_' . self::PACKAGE_URL, null );
		App::make( Cache::class )->delete( 'test_package_urls_' . md5( self::PACKAGE ) );
		exec( 'rm -rf ' . escapeshellarg( $this->work_dir ) );
		parent::tearDown();
	}

	/**
	 * @dataProvider transient_status_provider
	 */
	public function test_recovers_from_a_transient_gateway_error( int $status ): void {
		$this->serve( [
			[ 'status' => $status, 'body' => 'a much longer error page than the file itself' ],
			[ 'status' => 200, 'body' => 'zip bytes' ],
		] );

		$this->download();

		$this->assertSame( 'zip bytes', file_get_contents( $this->target() ) );
		$this->assertSame( 2, $this->request_count() );
		$this->assertCount( 1, $this->delays );
		$this->assert_between( 5, 10, $this->delays[0] );
	}

	/**
	 * @return array<string,array{int}>
	 */
	public function transient_status_provider(): array {
		return [
			'502' => [ 502 ],
			'503' => [ 503 ],
			'504' => [ 504 ],
		];
	}

	public function test_a_timeout_after_a_gateway_error_is_not_reported_as_that_error(): void {
		$builder = new class extends RequestBuilder {
			/** @var int */
			public static $attempts = 0;

			protected static function attempt_download( string $url, string $file_path ): array {
				if ( ++self::$attempts === 1 ) {
					return [ 'status' => 503, 'headers' => '', 'effective_url' => null ];
				}

				throw new \RuntimeException( 'Operation timed out after 60001 milliseconds' );
			}

			protected static function wait_before_download_retry( int $seconds ): void {
			}
		};
		$outcome = App::make( RunOutcome::class );
		$outcome->begin( false );

		try {
			$builder::download_file( 'https://example.com/example.zip', $this->target(), 'plugin example' );
			$this->fail( 'The download timed out.' );
		} catch ( \RuntimeException $e ) {
			$outcome->fail( $e );
		}

		$this->assertSame( 2, $builder::$attempts );
		$this->assertSame( [ 'download', 'download_failed', null ], [ $outcome->to_array()['stage'], $outcome->to_array()['error_code'], $outcome->to_array()['http_status'] ] );
	}

	public function test_a_persistent_gateway_error_stops_after_three_retries(): void {
		$this->serve( array_fill( 0, 10, [ 'status' => 504, 'body' => 'Gateway Time-out' ] ) );

		$message = $this->download_failure();

		$this->assertSame( 4, $this->request_count() );
		$this->assertCount( 3, $this->delays );
		$this->assert_between( 5, 10, $this->delays[0] );
		$this->assert_between( 10, 15, $this->delays[1] );
		$this->assert_between( 20, 25, $this->delays[2] );
		$this->assertStringContainsString( 'Download failed: HTTP 504 for plugin example from http://127.0.0.1', $message );
		$this->assertStringContainsString( 'after 4 attempts', $message );
		$this->assertStringContainsString( "Download of plugin example failed with HTTP 504. Waiting {$this->delays[2]} seconds and retrying (3/3)...", $this->output->fetch() );
		$this->assertStringNotContainsString( 'secret', $message );
		$this->assertFileNotExists( $this->target() );
	}

	/**
	 * @dataProvider permanent_status_provider
	 */
	public function test_other_errors_are_not_retried( int $status ): void {
		$this->serve( [
			[ 'status' => $status, 'body' => 'error' ],
			[ 'status' => 200, 'body' => 'zip bytes' ],
		] );

		$message = $this->download_failure();

		$this->assertSame( 1, $this->request_count() );
		$this->assertSame( [], $this->delays );
		$this->assertStringContainsString( "HTTP $status", $message );
		$this->assertStringNotContainsString( 'attempts', $message );
		$this->assertFileNotExists( $this->target() );
	}

	/**
	 * @return array<string,array{int}>
	 */
	public function permanent_status_provider(): array {
		return [
			'403' => [ 403 ],
			'404' => [ 404 ],
			'429' => [ 429 ],
			'500' => [ 500 ],
		];
	}

	/**
	 * @dataProvider retry_after_provider
	 */
	public function test_waits_as_long_as_the_server_asks( string $header, int $min, int $max ): void {
		$this->serve( [
			[ 'status' => 503, 'headers' => [ $header ], 'body' => 'busy' ],
			[ 'status' => 200, 'body' => 'zip bytes' ],
		] );

		$this->download();

		$this->assertCount( 1, $this->delays );
		$this->assert_between( $min, $max, $this->delays[0] );
		$this->assertSame( 'zip bytes', file_get_contents( $this->target() ) );
	}

	/**
	 * @return array<string,array{string,int,int}>
	 */
	public function retry_after_provider(): array {
		return [
			'seconds'                  => [ 'Retry-After: 40', 40, 45 ],
			'lower case, as in HTTP/2' => [ 'retry-after: 40', 40, 45 ],
			'the longest wait allowed' => [ 'Retry-After: 60', 60, 65 ],
			'a date in the past'       => [ 'Retry-After: Sun, 06 Nov 1994 08:49:37 GMT', 1, 6 ],
		];
	}

	public function test_the_retry_after_of_a_redirect_is_ignored(): void {
		$this->serve( [
			// It says nothing about the file the redirect points to.
			[ 'status' => 302, 'headers' => [ 'Location: /moved', 'Retry-After: 3600' ] ],
			[ 'status' => 503, 'body' => 'busy' ],
			[ 'status' => 200, 'body' => 'zip bytes' ],
		] );

		$this->download();

		$this->assertCount( 1, $this->delays );
		$this->assert_between( 5, 10, $this->delays[0] );
	}

	public function test_an_unnamed_download_is_reported_without_its_signature(): void {
		$this->serve( array_fill( 0, 10, [ 'status' => 504, 'body' => 'Gateway Time-out' ] ) );

		$message = $this->download_failure( '' );
		$notices = $this->output->fetch();

		$this->assertStringContainsString( "Download failed: HTTP 504 for {$this->server_url}/example.zip after 4 attempts", $message );
		$this->assertStringContainsString( "Download of {$this->server_url}/example.zip failed with HTTP 504", $notices );
		$this->assertStringNotContainsString( 'secret', $message . $notices );
	}

	public function test_a_retry_after_beyond_the_limit_fails_right_away(): void {
		$this->serve( [
			[ 'status' => 503, 'headers' => [ 'Retry-After: 61' ], 'body' => 'busy' ],
			[ 'status' => 200, 'body' => 'zip bytes' ],
		] );

		$message = $this->download_failure();

		$this->assertSame( 1, $this->request_count() );
		$this->assertSame( [], $this->delays );
		$this->assertStringContainsString( 'HTTP 503', $message );
	}

	public function test_a_gateway_error_that_is_cut_off_is_retried(): void {
		$this->serve( [
			[ 'status' => 503, 'headers' => [ 'Content-Length: 1000' ], 'body' => 'busy' ],
			[ 'status' => 200, 'body' => 'zip bytes' ],
		] );

		$this->download();

		$this->assertSame( 2, $this->request_count() );
		$this->assertSame( 'zip bytes', file_get_contents( $this->target() ) );
	}

	public function test_a_gateway_error_that_keeps_being_cut_off_is_reported_by_its_status(): void {
		$this->serve( array_fill( 0, 10, [ 'status' => 503, 'headers' => [ 'Content-Length: 1000' ], 'body' => 'busy' ] ) );

		$message = $this->download_failure();

		$this->assertSame( 4, $this->request_count() );
		$this->assertStringContainsString( 'HTTP 503', $message );
	}

	public function test_a_file_that_is_cut_off_fails_without_a_retry(): void {
		$this->serve( [
			[ 'status' => 200, 'headers' => [ 'Content-Length: 1000' ], 'body' => 'zip by' ],
			[ 'status' => 200, 'body' => 'zip bytes' ],
		] );

		$message = $this->download_failure();

		$this->assertSame( 1, $this->request_count() );
		$this->assertStringContainsString( 'Curl ', $message );
		$this->assertSame( [], $this->downloaded_files() );
	}

	public function test_a_failing_download_keeps_a_file_another_process_put_there(): void {
		$this->serve( array_fill( 0, 10, [ 'status' => 504, 'body' => 'Gateway Time-out' ] ) );
		$this->during_wait = function () {
			file_put_contents( $this->target(), 'from another process' );
		};

		$this->download_failure();

		$this->assertSame( 4, $this->request_count() );
		$this->assertSame( 'from another process', file_get_contents( $this->target() ) );
		$this->assertSame( [ 'download.zip' ], $this->downloaded_files() );
	}

	public function test_a_successful_download_replaces_the_file_and_leaves_nothing_else(): void {
		file_put_contents( $this->target(), 'an older and longer file' );
		$this->serve( [
			[ 'status' => 504, 'body' => 'Gateway Time-out' ],
			[ 'status' => 200, 'body' => 'zip bytes' ],
		] );

		$this->download();

		$this->assertSame( 'zip bytes', file_get_contents( $this->target() ) );
		$this->assertSame( [ 'download.zip' ], $this->downloaded_files() );
	}

	public function test_files_of_killed_downloads_are_deleted_after_a_day(): void {
		$abandoned = [
			$this->target() . '~0123456789abcdef.part',
			$this->target() . '~0123456789abcdef.zip',
			$this->target() . '~0123456789abcdef.zip~fedcba9876543210.part',
			$this->target() . '~0123456789abcdef.dir',
		];
		mkdir( $abandoned[3] );
		touch( $abandoned[3] . '/file' );
		$kept      = [
			// May still be running.
			$this->target() . '~aaaaaaaaaaaaaaaa.part',
			$this->target() . '~aaaaaaaaaaaaaaaa.dir',
			// Not ours.
			$this->target() . '~notes.part',
			$this->target() . '.0123456789abcdef.zip',
			$this->work_dir . '/other.zip~0123456789abcdef.part',
		];
		mkdir( $kept[1] );
		foreach ( array_merge( $abandoned, $kept ) as $file ) {
			touch( $file, time() - 2 * DAY_IN_SECONDS );
		}
		touch( $kept[0], time() - HOUR_IN_SECONDS );
		touch( $kept[1], time() - HOUR_IN_SECONDS );
		$this->serve( [ [ 'status' => 200, 'body' => 'zip bytes' ] ] );

		$this->download();

		foreach ( $abandoned as $file ) {
			$this->assertFileNotExists( $file );
		}
		foreach ( $kept as $file ) {
			$this->assertFileExists( $file );
		}
	}

	public function test_caching_an_extension_deletes_files_of_killed_downloads(): void {
		App::setVar( 'mock_' . self::WOO_URL, $this->createMinimalPluginZip( 'woocommerce', '11.4.0' ) );
		$extension = $this->woocommerce();
		// Cache names change daily, so an abandoned file belongs to a name that is no longer used.
		$abandoned = dirname( $this->cache_file( $extension ) ) . '/woocommerce-yesterday.zip~0123456789abcdef.zip';
		touch( $abandoned, time() - 2 * DAY_IN_SECONDS );

		App::make( ExtensionCacheManager::class )->ensure_cached( $extension, $this->work_dir );

		$this->assertFileNotExists( $abandoned );
		$this->assertFileExists( $extension->downloaded_source );
	}

	public function test_a_failing_download_keeps_a_cached_zip_replaced_since_it_was_checked(): void {
		App::setVar( 'mock_' . self::WOO_URL, [ 'status' => 404, 'body' => 'Not found' ] );
		$extension  = $this->woocommerce();
		$cache_file = $this->cache_file( $extension );
		file_put_contents( $cache_file, 'corrupt' );

		$zipper = $this->createMock( Zipper::class );
		$zipper->method( 'validate_zip' )->willReturnCallback( function () use ( $cache_file ) {
			file_put_contents( $cache_file, 'from another process' );
			throw new \RuntimeException( 'rejected' );
		} );
		$manager = new ExtensionCacheManager( App::make( Cache::class ), $zipper, $this->output, App::make( EntrypointDetector::class ), $this->createMock( ArtifactValidator::class ) );

		try {
			$manager->ensure_cached( $extension, $this->work_dir );
			$this->fail( 'Expected the download to fail.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'HTTP 404', $e->getMessage() );
		}

		$this->assertSame( 'from another process', file_get_contents( $cache_file ) );
	}

	/**
	 * @dataProvider rejected_extension_provider
	 */
	public function test_a_rejected_extension_keeps_the_zip_another_process_cached( string $rejected_by, string $message ): void {
		App::setVar( 'mock_' . self::WOO_URL, 'a bad download' );
		$extension  = $this->woocommerce();
		$cache_file = $this->cache_file( $extension );

		// Another process caches the same extension just before this one rejects its own copy.
		$reject = function () use ( $cache_file ) {
			file_put_contents( $cache_file, 'from another process' );
			throw new \RuntimeException( 'rejected' );
		};
		$zipper    = $this->createMock( Zipper::class );
		$validator = $this->createMock( ArtifactValidator::class );
		if ( $rejected_by === 'zip' ) {
			$zipper->method( 'validate_zip' )->willReturnCallback( $reject );
		} else {
			$validator->method( 'validate_extension' )->willReturnCallback( $reject );
		}

		$manager = new ExtensionCacheManager( App::make( Cache::class ), $zipper, $this->output, App::make( EntrypointDetector::class ), $validator );

		try {
			$manager->ensure_cached( $extension, $this->work_dir );
			$this->fail( 'Expected the download to be rejected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( $message, $e->getMessage() );
		}

		$this->assertSame( 'from another process', file_get_contents( $cache_file ) );
		$this->assertSame( [ basename( $cache_file ) ], array_values( array_diff( scandir( dirname( $cache_file ) ), [ '.', '..' ] ) ) );
		$this->assertNull( $extension->downloaded_source );
	}

	/**
	 * @return array<string,array{string,string}>
	 */
	public function rejected_extension_provider(): array {
		return [
			'corrupt ZIP'  => [ 'zip', "Invalid ZIP file downloaded for 'woocommerce'" ],
			'not a plugin' => [ 'artifact', 'Downloaded plugin artifact failed validation' ],
		];
	}

	public function test_a_woocommerce_release_zip_recovers(): void {
		$zip = $this->createMinimalPluginZip( 'woocommerce', '11.4.0' );
		App::setVar( 'mock_' . self::WOO_URL, [
			'responses' => [
				[ 'status' => 504, 'body' => 'Gateway Time-out' ],
				[ 'status' => 200, 'body' => $zip ],
			],
		] );
		$extension = $this->woocommerce();

		App::make( ExtensionCacheManager::class )->ensure_cached( $extension, $this->work_dir );

		$this->assertSame( $zip, file_get_contents( $extension->downloaded_source ) );
		$this->assertSame( 'woocommerce/woocommerce.php', $extension->entrypoint );
		$this->assertSame( [ 'responses' => [] ], App::getVar( 'mock_' . self::WOO_URL ) );
	}

	public function test_a_woocommerce_release_zip_that_keeps_failing_is_named(): void {
		App::setVar( 'mock_' . self::WOO_URL, [ 'status' => 504, 'body' => 'Gateway Time-out' ] );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Download failed: HTTP 504 for plugin woocommerce from ' . self::WOO_URL . ' after 4 attempts' );

		App::make( ExtensionCacheManager::class )->ensure_cached( $this->woocommerce(), $this->work_dir );
	}

	public function test_a_corrupt_archive_is_not_downloaded_again(): void {
		App::setVar( 'mock_' . self::WOO_URL, [
			'responses' => [
				[ 'status' => 504, 'body' => 'Gateway Time-out' ],
				[ 'status' => 200, 'body' => 'not a zip' ],
				[ 'status' => 200, 'body' => $this->createMinimalPluginZip( 'woocommerce', '11.4.0' ) ],
			],
		] );

		try {
			App::make( ExtensionCacheManager::class )->ensure_cached( $this->woocommerce(), $this->work_dir );
			$this->fail( 'Expected the corrupt archive to be rejected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( "Invalid ZIP file downloaded for 'woocommerce'", $e->getMessage() );
		}

		$this->assertCount( 1, App::getVar( 'mock_' . self::WOO_URL )['responses'] );
		$this->assertSame( [], glob( $this->work_dir . '/plugin/*' ) );
	}

	public function test_a_test_package_recovers(): void {
		$this->publish_package();
		App::setVar( 'mock_' . self::PACKAGE_URL, [
			'responses' => [
				[ 'status' => 504, 'body' => 'Gateway Time-out' ],
				[ 'status' => 200, 'body' => $this->package_zip() ],
			],
		] );

		$manifest = App::make( TestPackageDownloader::class )->download_single( self::PACKAGE, $this->work_dir );

		$this->assertSame( 'woocommerce/retry-fixture', $manifest->get_package_id() );
		$this->assertSame( [ 'responses' => [] ], App::getVar( 'mock_' . self::PACKAGE_URL ) );
	}

	public function test_a_test_package_that_keeps_failing_is_named_without_its_signature(): void {
		$this->publish_package();
		App::setVar( 'mock_' . self::PACKAGE_URL, [ 'status' => 504, 'body' => 'Gateway Time-out' ] );

		try {
			App::make( TestPackageDownloader::class )->download_single( self::PACKAGE, $this->work_dir );
			$this->fail( 'Expected the download to fail.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'HTTP 504 for ' . self::PACKAGE . ' from https://example.com/retry-fixture.zip after 4 attempts', $e->getMessage() );
			$this->assertStringNotContainsString( 'secret', $e->getMessage() );
		}
	}

	public function test_a_package_zip_failing_its_checksum_keeps_the_one_another_process_saved(): void {
		$good = $this->package_zip();
		App::setVar( 'mock_' . self::PACKAGE_URL, [
			'responses' => [
				[ 'status' => 504, 'body' => 'Gateway Time-out' ],
				[ 'status' => 200, 'body' => 'corrupt' ],
			],
		] );
		file_put_contents( $this->package_zip_path(), $good );

		try {
			$this->process_package( hash( 'sha256', $good ), false );
			$this->fail( 'Expected the checksum to be rejected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Checksum verification failed', $e->getMessage() );
		}

		$this->assertSame( $good, file_get_contents( $this->package_zip_path() ) );
		$this->assertSame( [ 'woocommerce-retry-fixture-1.0.0.zip' ], $this->package_files() );
	}

	public function test_a_verified_package_zip_is_saved_and_leaves_nothing_else(): void {
		$good = $this->package_zip();
		App::setVar( 'mock_' . self::PACKAGE_URL, $good );
		file_put_contents( $this->package_zip_path(), 'an older file' );
		$abandoned = $this->package_zip_path() . '~0123456789abcdef.zip';
		touch( $abandoned, time() - 2 * DAY_IN_SECONDS );

		$result = $this->process_package( hash( 'sha256', $good ), false );

		$this->assertSame( $this->package_zip_path(), $result['downloaded_to'] );
		$this->assertTrue( $result['checksum_verified'] );
		$this->assertSame( $good, file_get_contents( $this->package_zip_path() ) );
		$this->assertSame( [ 'woocommerce-retry-fixture-1.0.0.zip' ], $this->package_files() );
	}

	/**
	 * @dataProvider rejected_package_provider
	 */
	public function test_a_rejected_package_keeps_the_zip_another_process_saved( string $rejected_by, bool $cleanup_zip, string $message ): void {
		App::setVar( 'mock_' . self::PACKAGE_URL, 'a bad download' );
		file_put_contents( $this->package_zip_path(), 'from another process' );
		$reject    = new \RuntimeException( 'rejected' );
		$validated = '';
		$zipper    = $this->createMock( Zipper::class );
		$validator = $this->createMock( ArtifactValidator::class );
		$zipper->method( 'validate_zip' )->willReturnCallback( function ( string $path ) use ( &$validated, $rejected_by, $reject ) {
			$validated = $path;
			if ( $rejected_by === 'zip' ) {
				throw $reject;
			}
		} );
		if ( $rejected_by === 'artifact' ) {
			$validator->method( 'validate_test_package' )->willThrowException( $reject );
		}
		$downloader = new TestPackageDownloader( App::make( Cache::class ), $zipper, $this->output, new TestPackageManifestParser(), $validator );

		try {
			$this->process_package( null, true, $cleanup_zip, $downloader );
			$this->fail( 'Expected the download to be rejected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( $message, $e->getMessage() );
		}

		// In the same directory, and with a name that delete_abandoned_downloads() recognises.
		$this->assertRegExp( '/^' . preg_quote( $this->package_zip_path(), '/' ) . '~[0-9a-f]{16}\.zip$/', $validated );
		$this->assertSame( 'from another process', file_get_contents( $this->package_zip_path() ) );
		$this->assertSame( [ 'woocommerce-retry-fixture-1.0.0.zip' ], $this->package_files() );
	}

	/**
	 * @return array<string,array{string,bool,string}>
	 */
	public function rejected_package_provider(): array {
		return [
			'corrupt ZIP'                      => [ 'zip', true, 'Package processing failed: rejected' ],
			'corrupt ZIP, kept'                => [ 'zip', false, 'Package processing failed: rejected' ],
			'not a test package'               => [ 'artifact', true, 'Downloaded test package artifact failed validation' ],
			'not a test package, its ZIP kept' => [ 'artifact', false, 'Downloaded test package artifact failed validation' ],
		];
	}

	public function test_extracting_a_package_leaves_its_saved_zip_alone(): void {
		App::setVar( 'mock_' . self::PACKAGE_URL, $this->package_zip() );
		file_put_contents( $this->package_zip_path(), 'saved by the user' );
		touch( $this->package_zip_path(), time() - 2 * DAY_IN_SECONDS );

		$this->process_package( null, true );

		$this->assertSame( 'saved by the user', file_get_contents( $this->package_zip_path() ) );
	}

	/**
	 * @dataProvider extract_provider
	 */
	public function test_zips_saved_for_other_versions_are_kept( bool $extract ): void {
		$downloader = App::make( TestPackageDownloader::class );
		$saved      = [];
		// Valid versions that start like the one downloaded below and end like a temporary file.
		foreach ( [ '1.0.0.0123456789abcdef', '1.0.0.zip.0123456789abcdef', '1.0.0.zip-0123456789abcdef', '1.0.0.zip_0123456789abcdef' ] as $version ) {
			$package = "woocommerce/retry-fixture:$version";
			$this->assertTrue( $downloader->is_valid_package_identifier( $package ) );
			App::setVar( 'mock_' . self::PACKAGE_URL, $this->package_zip() );
			$saved[ $version ] = $downloader->process_package( $package, [ 'url' => self::PACKAGE_URL, 'checksum' => null ], $this->work_dir, true, false )['downloaded_to'];
			touch( $saved[ $version ], time() - 2 * DAY_IN_SECONDS );
		}

		$this->process_package( null, $extract );

		foreach ( $saved as $file ) {
			$this->assertFileExists( $file );
		}
		$this->assertFalse( $downloader->is_valid_package_identifier( 'woocommerce/retry-fixture:1.0.0.zip~0123456789abcdef' ) );
	}

	/**
	 * @dataProvider extract_provider
	 */
	public function test_a_package_zip_that_cannot_be_saved_is_reported( bool $extract ): void {
		App::setVar( 'mock_' . self::PACKAGE_URL, $this->package_zip() );
		mkdir( $this->package_zip_path() );
		touch( $this->package_zip_path() . '/in-the-way' );

		try {
			$this->process_package( null, $extract, false );
			$this->fail( 'Expected the ZIP not to be saved.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'Could not move the downloaded ZIP to: ' . $this->package_zip_path(), $e->getMessage() );
		}

		$this->assertSame( [], glob( $this->package_zip_path() . '?*' ) );
	}

	/**
	 * @return array<string,array{bool}>
	 */
	public function extract_provider(): array {
		return [
			'only downloading' => [ false ],
			'extracting'       => [ true ],
		];
	}

	public function test_extracting_a_package_keeps_its_zip_only_when_asked(): void {
		$good = $this->package_zip();
		App::setVar( 'mock_' . self::PACKAGE_URL, $good );

		$this->process_package( null, true, true );
		$this->assertSame( [ 'woocommerce-retry-fixture-1.0.0' ], $this->package_files() );

		$this->process_package( null, true, false );
		$this->assertSame( [ 'woocommerce-retry-fixture-1.0.0', 'woocommerce-retry-fixture-1.0.0.zip' ], $this->package_files() );
		$this->assertSame( $good, file_get_contents( $this->package_zip_path() ) );
	}

	public function test_a_package_failing_validation_keeps_the_one_another_process_prepared(): void {
		$this->publish_package();
		App::setVar( 'mock_' . self::PACKAGE_URL, [
			'responses' => [
				[ 'status' => 504, 'body' => 'Gateway Time-out' ],
				[ 'status' => 200, 'body' => $this->createMinimalPluginZip( 'not-a-test-package', '1.0.0' ) ],
			],
		] );
		$directory = $this->prepared_package( 'from another process' );

		try {
			App::make( TestPackageDownloader::class )->download_single( self::PACKAGE, $this->work_dir );
			$this->fail( 'Expected the package to be rejected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'No qit-test.json found', $e->getMessage() );
		}

		$this->assertSame( 'from another process', file_get_contents( "$directory/qit-test.json" ) );
		$this->assertSame( [ $directory ], glob( $this->work_dir . '/packages/*' ) );
	}

	public function test_a_valid_package_replaces_the_prepared_one(): void {
		$this->publish_package();
		App::setVar( 'mock_' . self::PACKAGE_URL, $this->package_zip() );
		$directory = $this->prepared_package( 'an older package' );
		touch( "$directory/removed-since.js" );
		$abandoned = $directory . '~0123456789abcdef.dir';
		mkdir( $abandoned );
		touch( $abandoned, time() - 2 * DAY_IN_SECONDS );

		App::make( TestPackageDownloader::class )->download_single( self::PACKAGE, $this->work_dir );

		$this->assertSame( [ '.', '..', 'qit-test.json' ], scandir( $directory ) );
		$this->assertStringContainsString( 'retry-fixture', file_get_contents( "$directory/qit-test.json" ) );
		$this->assertSame( [ $directory ], glob( $this->work_dir . '/packages/*' ) );
	}

	public function test_extracting_over_a_directory_the_user_chose_keeps_their_other_files(): void {
		App::setVar( 'mock_' . self::PACKAGE_URL, $this->package_zip() );
		$directory = $this->work_dir . '/woocommerce-retry-fixture-1.0.0';
		mkdir( $directory );
		file_put_contents( "$directory/qit-test.json", 'an older package' );
		touch( "$directory/notes.txt" );

		$this->process_package( null, true );

		$this->assertSame( [ '.', '..', 'notes.txt', 'qit-test.json' ], scandir( $directory ) );
		$this->assertStringContainsString( 'retry-fixture', file_get_contents( "$directory/qit-test.json" ) );
		$this->assertSame( [ basename( $directory ) ], $this->package_files() );
	}

	public function test_shell_scripts_are_executable_in_a_new_and_an_existing_directory(): void {
		App::setVar( 'mock_' . self::PACKAGE_URL, $this->package_zip( [ 'bin/setup.sh' => '#!/bin/sh' ] ) );
		$script = $this->work_dir . '/woocommerce-retry-fixture-1.0.0/bin/setup.sh';

		$this->process_package( null, true );
		clearstatcache();
		$this->assertSame( 0755, fileperms( $script ) & 0777 );

		chmod( $script, 0644 );
		$this->process_package( null, true );
		clearstatcache();
		$this->assertSame( 0755, fileperms( $script ) & 0777 );
	}

	public function test_a_rejected_package_leaves_nothing_in_a_directory_the_user_chose(): void {
		App::setVar( 'mock_' . self::PACKAGE_URL, $this->createMinimalPluginZip( 'not-a-test-package', '1.0.0' ) );

		try {
			$this->process_package( null, true );
			$this->fail( 'Expected the package to be rejected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'No qit-test.json found', $e->getMessage() );
		}

		$this->assertSame( [], $this->package_files() );
	}

	public function test_a_package_that_cannot_be_moved_keeps_the_prepared_one(): void {
		$this->publish_package();
		App::setVar( 'mock_' . self::PACKAGE_URL, $this->package_zip() );
		$directory = $this->prepared_package( 'from another process' );
		// Loses the extracted package in the last step before the move, so that the move fails.
		$downloader = new class( App::make( Cache::class ), App::make( Zipper::class ), $this->output, new TestPackageManifestParser(), App::make( ArtifactValidator::class ) ) extends TestPackageDownloader {
			protected function set_shell_script_permissions( string $package_dir ): void {
				unlink( "$package_dir/qit-test.json" );
				rmdir( $package_dir );
			}
		};

		try {
			$downloader->download_single( self::PACKAGE, $this->work_dir );
			$this->fail( 'Expected the package not to be moved.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( "Could not move the extracted package to: $directory", $e->getMessage() );
		}

		$this->assertSame( 'from another process', file_get_contents( "$directory/qit-test.json" ) );
		$this->assertSame( [ $directory ], glob( $this->work_dir . '/packages/*' ) );
	}

	public function test_a_leftover_that_cannot_be_deleted_does_not_stop_the_download(): void {
		if ( function_exists( 'posix_geteuid' ) && posix_geteuid() === 0 ) {
			$this->markTestSkipped( 'root can delete any directory.' );
		}
		App::setVar( 'mock_' . self::PACKAGE_URL, $this->package_zip() );
		$abandoned = $this->work_dir . '/woocommerce-retry-fixture-1.0.0~0123456789abcdef.dir';
		mkdir( $abandoned );
		touch( $abandoned, time() - 2 * DAY_IN_SECONDS );
		chmod( $abandoned, 0000 );

		try {
			$this->process_package( null, true );
			$this->assertFileExists( $this->work_dir . '/woocommerce-retry-fixture-1.0.0/qit-test.json' );
		} finally {
			// Symfony renames a directory to ".!" and a random ID before it deletes it.
			foreach ( array_merge( [ $abandoned ], glob( $this->work_dir . '/.!*' ) ) as $directory ) {
				if ( is_dir( $directory ) ) {
					chmod( $directory, 0755 );
				}
			}
		}
	}

	public function test_a_file_where_the_package_should_go_is_reported_and_kept(): void {
		App::setVar( 'mock_' . self::PACKAGE_URL, $this->package_zip() );
		$path = $this->work_dir . '/woocommerce-retry-fixture-1.0.0';
		file_put_contents( $path, 'saved by the user' );

		try {
			$this->process_package( null, true );
			$this->fail( 'Expected the package not to be moved.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( "Could not move the extracted package to: $path", $e->getMessage() );
		}

		$this->assertSame( 'saved by the user', file_get_contents( $path ) );
		$this->assertSame( [ basename( $path ) ], $this->package_files() );
	}

	public function test_a_package_that_does_not_extract_over_an_existing_directory_is_reported(): void {
		App::setVar( 'mock_' . self::PACKAGE_URL, $this->package_zip() );
		$directory = $this->work_dir . '/woocommerce-retry-fixture-1.0.0';
		mkdir( $directory );
		// extract_zip() does not report files it cannot write, such as in a read-only directory.
		$zipper = $this->createMock( Zipper::class );
		$zipper->method( 'extract_zip' )->willReturnCallback( function ( string $zip_file, string $to ) use ( $directory ) {
			if ( $to !== $directory ) {
				mkdir( $to );
				touch( "$to/qit-test.json" );
			}
		} );
		$downloader = new TestPackageDownloader( App::make( Cache::class ), $zipper, $this->output, new TestPackageManifestParser(), App::make( ArtifactValidator::class ) );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'No qit-test.json found' );

		$this->process_package( null, true, true, $downloader );
	}

	/**
	 * Put a package where the cached flow keeps it, as another QIT process would.
	 */
	private function prepared_package( string $manifest ): string {
		$directory = $this->work_dir . '/packages/' . md5( self::PACKAGE );
		mkdir( $directory, 0755, true );
		file_put_contents( "$directory/qit-test.json", $manifest );

		return $directory;
	}

	/**
	 * Download the package as "qit package:download --force" does.
	 *
	 * @return array<string,mixed>
	 */
	private function process_package( ?string $checksum, bool $extract, bool $cleanup_zip = true, ?TestPackageDownloader $downloader = null ): array {
		$url_info = [ 'url' => self::PACKAGE_URL, 'checksum' => $checksum ];

		return ( $downloader ?? App::make( TestPackageDownloader::class ) )
			->process_package( self::PACKAGE, $url_info, $this->work_dir, true, $extract, true, false, $cleanup_zip );
	}

	private function package_zip_path(): string {
		return $this->work_dir . '/woocommerce-retry-fixture-1.0.0.zip';
	}

	/**
	 * @return array<string> Everything in the output directory that belongs to the package.
	 */
	private function package_files(): array {
		return array_map( 'basename', glob( $this->work_dir . '/woocommerce-retry-fixture-*' ) );
	}

	private function woocommerce(): Extension {
		$extension          = new Extension( 'woocommerce', 'plugin', self::WOO_URL );
		$extension->from    = 'url';
		$extension->version = '11.4.0-beta.2';

		return $extension;
	}

	private function cache_file( Extension $extension ): string {
		$method = new \ReflectionMethod( ExtensionCacheManager::class, 'make_cache_path' );
		$method->setAccessible( true );

		return $method->invoke( App::make( ExtensionCacheManager::class ), $extension, $this->work_dir );
	}

	/**
	 * Seed the cache with the download URL the Manager would return for the package.
	 */
	private function publish_package(): void {
		App::make( Cache::class )->set( 'test_package_urls_' . md5( self::PACKAGE ), [
			'data'      => [
				'urls' => [
					self::PACKAGE => [
						'url'      => self::PACKAGE_URL,
						'checksum' => uniqid( 'retry-fixture-' ),
						'version'  => '1.0.0',
					],
				],
			],
			'cached_at' => time(),
		], 30 );
	}

	/**
	 * @param array<string,string> $files More files to add, by path.
	 */
	private function package_zip( array $files = [] ): string {
		$path = $this->work_dir . '/fixture.zip';
		$zip  = new \ZipArchive();
		$this->assertTrue( $zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );
		$zip->addFromString( 'qit-test.json', json_encode( [
			'package'   => 'woocommerce/retry-fixture',
			'test_type' => 'e2e',
			'test'      => [
				'phases'  => [ 'run' => [ 'npx playwright test' ] ],
				'results' => [
					'ctrf-json'  => './results/ctrf.json',
					'allure-dir' => './results/allure',
					'blob-dir'   => './blob-report',
				],
			],
		] ) );
		foreach ( $files as $name => $content ) {
			$zip->addFromString( $name, $content );
		}
		$zip->close();

		return file_get_contents( $path );
	}

	/**
	 * @return array<string> Every file the download left behind.
	 */
	private function downloaded_files(): array {
		return array_map( 'basename', glob( $this->target() . '*' ) );
	}

	private function target(): string {
		return $this->work_dir . '/download.zip';
	}

	/**
	 * Download from the local server with the real cURL code, recording the waits instead of sleeping.
	 */
	private function download( string $name = 'plugin example' ): void {
		$builder = new class extends RequestBuilder {
			/** @var array<int> */
			public static $delays = [];

			/** @var callable|null */
			public static $during_wait;

			protected static function attempt_download( string $url, string $file_path ): array {
				return parent::download_from_network( $url, $file_path );
			}

			protected static function wait_before_download_retry( int $seconds ): void {
				self::$delays[] = $seconds;
				if ( self::$during_wait ) {
					( self::$during_wait )();
				}
			}
		};

		$builder::$delays      = [];
		$builder::$during_wait = $this->during_wait;

		try {
			$builder::download_file( $this->server_url . '/example.zip?signature=secret', $this->target(), $name );
		} finally {
			$this->delays = $builder::$delays;
		}
	}

	private function download_failure( string $name = 'plugin example' ): string {
		try {
			$this->download( $name );
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}

		$this->fail( 'Expected the download to fail.' );
	}

	/**
	 * Start a local server that answers each request with the next of the given responses.
	 *
	 * @param array<array{status: int, headers?: array<string>, body?: string}> $responses
	 */
	private function serve( array $responses ): void {
		file_put_contents( $this->work_dir . '/responses.json', json_encode( $responses ) );
		file_put_contents( $this->work_dir . '/count', '0' );
		file_put_contents( $this->work_dir . '/router.php', <<<'PHP'
<?php
$count = (int) file_get_contents( __DIR__ . '/count' );
file_put_contents( __DIR__ . '/count', (string) ( $count + 1 ) );
$response = json_decode( file_get_contents( __DIR__ . '/responses.json' ), true )[ $count ];
foreach ( $response['headers'] ?? [] as $header ) {
	header( $header );
}
http_response_code( $response['status'] );
echo $response['body'] ?? '';
PHP
		);

		$socket = stream_socket_server( 'tcp://127.0.0.1:0' );
		$name   = stream_socket_get_name( $socket, false );
		fclose( $socket );

		$log          = [ 'file', $this->work_dir . '/server.log', 'a' ];
		$this->server = proc_open( [ PHP_BINARY, '-S', $name, $this->work_dir . '/router.php' ], [ 1 => $log, 2 => $log ], $pipes );

		$this->server_url = "http://$name";

		for ( $i = 0; $i < 100; $i++ ) {
			$connection = @stream_socket_client( "tcp://$name", $errno, $error, 1 );
			if ( $connection ) {
				fclose( $connection );

				return;
			}
			usleep( 50000 );
		}

		$this->fail( 'The local server did not start: ' . file_get_contents( $this->work_dir . '/server.log' ) );
	}

	private function request_count(): int {
		return (int) file_get_contents( $this->work_dir . '/count' );
	}

	private function assert_between( int $min, int $max, int $actual ): void {
		$this->assertGreaterThanOrEqual( $min, $actual );
		$this->assertLessThanOrEqual( $max, $actual );
	}
}
