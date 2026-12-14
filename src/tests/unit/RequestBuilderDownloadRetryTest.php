<?php

namespace QIT_CLI_Tests;

use QIT_CLI\App;
use QIT_CLI\Cache;
use QIT_CLI\Config;
use QIT_CLI\IO\Output;
use QIT_CLI\PreCommand\Download\TestPackageDownloader;
use QIT_CLI\PreCommand\Extensions\ExtensionCacheManager;
use QIT_CLI\PreCommand\Objects\Extension;
use QIT_CLI\RequestBuilder;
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

	public function test_waits_as_long_as_the_final_response_asks(): void {
		$this->serve( [
			// The redirect's own Retry-After says nothing about the file it points to.
			[ 'status' => 302, 'headers' => [ 'Location: /moved', 'Retry-After: 3600' ] ],
			[ 'status' => 503, 'headers' => [ 'Retry-After: 40' ], 'body' => 'busy' ],
			[ 'status' => 200, 'body' => 'zip bytes' ],
		] );

		$this->download();

		$this->assertCount( 1, $this->delays );
		$this->assert_between( 40, 45, $this->delays[0] );
		$this->assertSame( 'zip bytes', file_get_contents( $this->target() ) );
	}

	public function test_a_retry_after_beyond_the_limit_fails_right_away(): void {
		$this->serve( [
			[ 'status' => 503, 'headers' => [ 'Retry-After: 3600' ], 'body' => 'busy' ],
			[ 'status' => 200, 'body' => 'zip bytes' ],
		] );

		$message = $this->download_failure();

		$this->assertSame( 1, $this->request_count() );
		$this->assertSame( [], $this->delays );
		$this->assertStringContainsString( 'HTTP 503', $message );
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

	private function woocommerce(): Extension {
		$extension          = new Extension( 'woocommerce', 'plugin', self::WOO_URL );
		$extension->from    = 'url';
		$extension->version = '11.4.0-beta.2';

		return $extension;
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

	private function package_zip(): string {
		$path = $this->work_dir . '/fixture.zip';
		$zip  = new \ZipArchive();
		$this->assertTrue( $zip->open( $path, \ZipArchive::CREATE ) );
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
		$zip->close();

		return file_get_contents( $path );
	}

	private function target(): string {
		return $this->work_dir . '/download.zip';
	}

	/**
	 * Download from the local server with the real cURL code, recording the waits instead of sleeping.
	 */
	private function download(): void {
		$builder = new class extends RequestBuilder {
			/** @var array<int> */
			public static $delays = [];

			protected static function attempt_download( string $url, string $file_path ): array {
				return parent::download_from_network( $url, $file_path );
			}

			protected static function wait_before_download_retry( int $seconds ): void {
				self::$delays[] = $seconds;
			}
		};

		$builder::$delays = [];

		try {
			$builder::download_file( $this->server_url . '/example.zip?signature=secret', $this->target(), 'plugin example' );
		} finally {
			$this->delays = $builder::$delays;
		}
	}

	private function download_failure(): string {
		try {
			$this->download();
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
