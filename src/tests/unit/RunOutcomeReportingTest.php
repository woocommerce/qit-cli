<?php

namespace QIT_CLI_Tests;

use QIT_CLI\App;
use QIT_CLI\Cache;
use QIT_CLI\Commands\CreateRunCommands;
use QIT_CLI\Commands\RunWooE2ETestCommand;
use QIT_CLI\Config;
use QIT_CLI\Environment\Docker;
use QIT_CLI\Environment\EnvironmentRunner;
use QIT_CLI\Environment\Environments\E2E\E2EEnvInfo;
use QIT_CLI\Environment\Environments\E2E\E2EEnvironment;
use QIT_CLI\Environment\Environments\EnvInfo;
use QIT_CLI\Environment\PackageOrchestrator;
use QIT_CLI\Environment\ResultCollector;
use QIT_CLI\Exceptions\NetworkErrorException;
use QIT_CLI\IO\Output;
use QIT_CLI\ManagerSync;
use QIT_CLI\PreCommand\Download\TestPackageDownloader;
use QIT_CLI\RequestBuilder;
use QIT_CLI\RunOutcome;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;
use function QIT_CLI\get_manager_url;

/**
 * The failures a caller has to tell apart, run through the real command. Only the
 * environment and the tests themselves are replaced.
 */
class RunOutcomeReportingTest extends QITTestCase {
	private const STARTED  = '/wp-json/cd/v1/local-test-started';
	private const FINISHED = '/wp-json/cd/v1/local-test-finished';
	private const REPORT   = 'https://reports.example/?qit_results=42&signature=secret';

	/** @var string */
	private $artifacts_dir;

	/** @var array<string, mixed> */
	private $replaced = [];

	/** @var BufferedOutput */
	private $console;

	/** @var string|null The link the summary was given to show. */
	private $report_link;

	/** @var callable|null What happens while the tests run, before their result is returned. */
	private $tests_run;

	public function setUp(): void {
		parent::setUp();

		$cache = App::make( Cache::class );
		$key   = App::make( ManagerSync::class )->bootstrap_cache_key;
		$sync  = $cache->get( $key );

		$sync['test_package_versions'] = [ 'e2e' => [ 'package' => 'woocommerce/core-e2e-tests', 'versions' => [ '11.1' ] ] ];
		$sync['default_utilities']     = [];
		$cache->set( $key, $sync, 60 );

		$this->artifacts_dir = sys_get_temp_dir() . '/qit-outcome-' . uniqid();
		mkdir( $this->artifacts_dir );

		foreach ( [ EnvironmentRunner::class, E2EEnvironment::class, ResultCollector::class, Docker::class, Output::class ] as $class ) {
			$this->replaced[ $class ] = App::make( $class );
		}

		$this->console = new BufferedOutput();
		App::singleton( Output::class, $this->console );
		App::singleton( E2EEnvironment::class, $this->createMock( E2EEnvironment::class ) );
		App::singleton( ResultCollector::class, $this->createMock( ResultCollector::class ) );
		App::singleton( Docker::class, $this->createMock( Docker::class ) );

		$this->answer( self::STARTED, [ 'success' => true, 'test_run_id' => 42, 'allure_report_url' => '' ] );
		$this->answer( self::FINISHED, [ 'success' => true, 'report_url' => self::REPORT ] );
		$this->answer( '/wp-json/cd/v1/get-single', [ 'test_run_id' => 42, 'status' => 'failed' ] );
	}

	public function tearDown(): void {
		foreach ( $this->replaced as $class => $instance ) {
			App::singleton( $class, $instance );
		}
		App::offsetUnset( 'test_run_id' );
		exec( sprintf( 'rm -rf %s %s', escapeshellarg( $this->artifacts_dir ), escapeshellarg( sys_get_temp_dir() . '/qit-results-' . basename( $this->artifacts_dir ) ) ) );

		parent::tearDown();
	}

	public function test_a_failed_package_download(): void {
		$url = 'https://downloads.example/package.zip';
		App::setVar( 'mock_' . $url, [ 'status' => 404, 'body' => 'Not found' ] );

		[ $exit_code, $run ] = $this->run_command( function () use ( $url ): EnvInfo {
			try {
				RequestBuilder::download_file( $url, $this->artifacts_dir . '/package.zip', 'woocommerce/core-e2e-tests:11.1' );
			} catch ( \RuntimeException $e ) {
				throw new \RuntimeException( "Failed to prepare test package 'woocommerce/core-e2e-tests:11.1': " . $e->getMessage() );
			}
		} );

		$this->assertSame( Command::FAILURE, $exit_code );
		$this->assert_outcome( $run, 'download', 'download_failed', 404, 'safe' );
		$this->assertArrayNotHasKey( 'test_run_id', $run );
		$this->assertSame( 'woocommerce/core-e2e-tests:11.1', $run['test_package_selection']['id'] );
		$this->assertSame( 'installed_version_unknown', $run['test_package_selection']['reason'] );
	}

	/**
	 * Through the real env:up, which stops before Docker in this self-test mode.
	 *
	 * @dataProvider invalid_packages
	 */
	public function test_an_invalid_test_package( ?string $manifest ): void {
		$package = $this->artifacts_dir . '/my-package';
		mkdir( $package );
		if ( $manifest !== null ) {
			file_put_contents( $package . '/qit-test.json', $manifest );
		}

		putenv( 'QIT_SELF_TEST=env_up' );
		try {
			// Only the package: with no extensions, env:up downloads nothing before it reads the package.
			[ $exit_code, , $display ] = $this->run_command( static function () use ( $package ): EnvInfo {
				return ( new EnvironmentRunner() )->run_environment( [ '--test-package' => [ $package ] ] );
			} );
		} finally {
			putenv( 'QIT_SELF_TEST' );
		}

		$this->assertSame( Command::FAILURE, $exit_code, $display );
		$this->assert_outcome( App::make( RunOutcome::class )->add_to( [] ), 'configuration', 'invalid_configuration', null, 'safe' );
	}

	/**
	 * A package from QIT: one it does not have is the caller's mistake, an answer it cannot use is not.
	 * A reference without a version is turned down before QIT is asked, and env:up answers it as JSON.
	 *
	 * @testWith ["{\"urls\": {}}", "configuration", "invalid_configuration", "acme/missing:1.0.0"]
	 *           ["{\"unexpected\": true}", "download", "download_failed", "acme/missing:1.0.0"]
	 *           ["{\"urls\": \"oops\"}", "download", "download_failed", "acme/missing:1.0.0"]
	 *           ["{\"urls\": {\"acme/missing:1.0.0\": \"oops\"}}", "download", "download_failed", "acme/missing:1.0.0"]
	 *           ["{\"urls\": {\"acme/missing:1.0.0\": {\"checksum\": []}}}", "download", "download_failed", "acme/missing:1.0.0"]
	 *           ["{\"urls\": {\"acme/missing:1.0.0\": {\"url\": []}}}", "download", "download_failed", "acme/missing:1.0.0"]
	 *           ["{\"urls\": {}, \"artifact_groups\": \"oops\"}", "download", "download_failed", "acme/missing:1.0.0"]
	 *           ["{\"urls\": {}, \"artifact_groups\": {\"ref\": \"oops\"}}", "download", "download_failed", "acme/missing:1.0.0"]
	 *           ["{\"urls\": {}, \"artifact_groups\": {\"ref\": [42]}}", "download", "download_failed", "acme/missing:1.0.0"]
	 *           ["{\"urls\": {}}", "configuration", "invalid_configuration", "acme/missing"]
	 */
	public function test_a_test_package_from_qit_that_cannot_be_used( string $answer, string $stage, string $error_code, string $package ): void {
		App::setVar( 'mock_' . get_manager_url() . '/wp-json/cd/v2/cli/test-package-download-urls', $answer );

		putenv( 'QIT_SELF_TEST=env_up' );
		try {
			[ $exit_code, , $display ] = $this->run_command( static function () use ( $package ): EnvInfo {
				return ( new EnvironmentRunner() )->run_environment( [ '--test-package' => [ $package ] ] );
			} );
		} finally {
			putenv( 'QIT_SELF_TEST' );
		}

		$this->assertSame( Command::FAILURE, $exit_code, $display );
		$this->assert_outcome( App::make( RunOutcome::class )->add_to( [] ), $stage, $error_code, null, 'safe' );
	}

	/**
	 * A package QIT publishes, downloaded, whose own definition is broken.
	 *
	 * @testWith ["{\"package\": \"acme/broken\", \"test_type\": \"e2e\""]
	 *           [null]
	 *           ["{\"package\": \"acme/broken\", \"test_type\": \"e2e\", \"requires\": {\"secrets\": {\"API_KEY\": \"x\"}}, \"test\": {\"phases\": {\"run\": [\"true\"]}}}"]
	 */
	public function test_a_downloaded_test_package_that_is_not_valid( ?string $manifest ): void {
		$zip_path = $this->artifacts_dir . '/broken.zip';
		$zip      = new \ZipArchive();
		$zip->open( $zip_path, \ZipArchive::CREATE );
		$zip->addFromString( 'README.md', 'A test package.' );
		if ( $manifest !== null ) {
			$zip->addFromString( 'qit-test.json', $manifest );
		}
		$zip->close();

		$url = 'https://packages.qit.test/acme-broken-1.0.0.zip';
		$this->answer( '/wp-json/cd/v2/cli/test-package-download-urls', [
			'urls' => [
				'acme/broken:1.0.0' => [
					'url'      => $url,
					'checksum' => md5_file( $zip_path ),
					'version'  => '1.0.0',
				],
			],
		] );
		App::setVar( 'mock_' . $url, file_get_contents( $zip_path ) );

		putenv( 'QIT_SELF_TEST=env_up' );
		try {
			[ $exit_code, , $display ] = $this->run_command( static function (): EnvInfo {
				return ( new EnvironmentRunner() )->run_environment( [ '--test-package' => [ 'acme/broken:1.0.0' ] ] );
			} );
		} finally {
			putenv( 'QIT_SELF_TEST' );
		}

		$this->assertSame( Command::FAILURE, $exit_code, $display );
		$this->assert_outcome( App::make( RunOutcome::class )->add_to( [] ), 'configuration', 'invalid_configuration', null, 'safe' );
	}

	/** @return array<string, array<int, string|null>> */
	public function invalid_packages(): array {
		return [
			'malformed JSON'   => [ '{"package": "acme/broken", "test_type": "e2e"' ],
			'no package field' => [ '{"test_type": "e2e", "test": {"phases": {"run": ["true"]}}}' ],
			'malformed secrets' => [ '{"package": "acme/broken", "test_type": "e2e", "requires": {"secrets": {"API_KEY": "x"}}, "test": {"phases": {"run": ["true"]}}}' ],
		];
	}

	public function test_a_lost_answer_to_the_submission(): void {
		App::setVar( 'mock_' . get_manager_url() . self::STARTED, 'exception: Operation timed out' );

		[ $exit_code, $run ] = $this->run_command();

		$this->assertSame( Command::FAILURE, $exit_code );
		$this->assert_outcome( $run, 'submission', 'submission_unconfirmed', null, 'unconfirmed' );
		$this->assertArrayNotHasKey( 'test_run_id', $run );
		$this->assertSame( '11.1.2', $run['outcome']['woocommerce_version'] );
		$this->assertSame( 'match', $run['test_package_selection']['coverage'] );
	}

	public function test_a_lost_answer_for_a_run_that_already_exists(): void {
		App::setVar( 'mock_' . get_manager_url() . self::STARTED, 'exception: Operation timed out' );
		putenv( 'QIT_TEST_RUN_ID=99' );

		try {
			[ , $run ] = $this->run_command();
		} finally {
			putenv( 'QIT_TEST_RUN_ID' );
		}

		$this->assertSame( 99, $run['test_run_id'] );
		$this->assert_outcome( $run, 'submission', 'submission_unconfirmed', null, 'unsafe' );
	}

	public function test_a_run_that_already_exists_is_known_before_the_environment_starts(): void {
		putenv( 'QIT_TEST_RUN_ID=99' );

		try {
			[ , $run ] = $this->run_command( static function (): EnvInfo {
				throw new \RuntimeException( 'Docker is not running.' );
			} );
		} finally {
			putenv( 'QIT_TEST_RUN_ID' );
		}

		$this->assertSame( 99, $run['test_run_id'] );
		$this->assert_outcome( $run, 'environment', 'environment_failed', null, 'unsafe' );
	}

	/**
	 * @dataProvider incomplete_tests
	 */
	public function test_tests_that_did_not_complete( int $exit_code, bool $has_directory ): void {
		[ $actual_exit_code, $run ] = $this->run_command( null, $exit_code, [], $has_directory );

		$this->assertSame( $exit_code, $actual_exit_code );
		$this->assertSame( 'failed', $run['status'] );
		$this->assert_outcome( $run, 'tests', 'tests_not_completed', null, 'unsafe' );
	}

	/** @return array<string, array<int, mixed>> */
	public function incomplete_tests(): array {
		return [
			'the site could not be restored' => [ 3, true ],
			'there was nothing to run'       => [ Command::FAILURE, false ],
		];
	}

	public function test_a_package_qit_does_not_have(): void {
		App::setVar( 'mock_' . get_manager_url() . '/wp-json/cd/v2/cli/test-package-download-urls', NetworkErrorException::from_response( 'Package not found', 404, 0 ) );

		[ , $run ] = $this->run_command( static function (): EnvInfo {
			App::make( TestPackageDownloader::class )->fetch_download_urls( [ 'a/b:1' ] );
		} );

		$this->assert_outcome( $run, 'download', 'download_failed', 404, 'safe' );
	}

	public function test_an_older_run_is_gone_while_this_one_runs(): void {
		$file = Config::get_qit_dir() . '/last-run.json';
		file_put_contents( $file, '{"status":"passed"}' );

		$existed = null;
		$this->run_command( static function () use ( $file, &$existed ): EnvInfo {
			$existed = file_exists( $file );

			throw new \RuntimeException( 'Docker is not running.' );
		} );

		$this->assertFalse( $existed );
	}

	/**
	 * @dataProvider suts_sharing_a_slug
	 */
	public function test_the_product_it_was_given_is_the_one_it_reports( string $sut, bool $with_code, int $expected ): void {
		$this->add_a_newer_extension_with_the_same_slug();

		$started = $this->started_requests( function () use ( $sut, $with_code ): void {
			$this->run_command( null, Command::SUCCESS, [ 'sut' => $sut ] + ( $with_code ? [ '--zip' => $this->artifacts_dir ] : [] ) );
		} );

		$this->assertCount( 1, $started );
		$this->assertSame( $expected, $started[0]['post_body']['woo_id'] );
	}

	/** @return array<string, array{string, bool, int}> */
	public function suts_sharing_a_slug(): array {
		return [
			// The form the CI runner uses. The run was created for this product, so no other ID will do.
			'the older record, by ID' => [ '10001', true, 10001 ],
			'the newer record, by ID' => [ '20002', true, 20002 ],
			// A slug cannot say which record is meant, so it still means the first one listed.
			'by slug'                 => [ 'wccom-plugin-1', false, 20002 ],
		];
	}

	/**
	 * @dataProvider ids_sharing_a_slug
	 */
	public function test_an_id_whose_slug_is_shared_needs_its_code( string $sut ): void {
		$this->add_a_newer_extension_with_the_same_slug();

		$started = $this->started_requests( function () use ( $sut, &$exit_code, &$display ): void {
			[ $exit_code, , $display ] = $this->run_command( null, Command::SUCCESS, [ 'sut' => $sut ] );
		} );

		// The download is asked for by slug, so the code tested could be the other product's.
		$this->assertSame( Command::INVALID, $exit_code );
		$this->assertStringContainsString( 'shares the slug "wccom-plugin-1"', $display );
		$this->assertSame( [], $started );
	}

	/** @return array<string, array{string}> */
	public function ids_sharing_a_slug(): array {
		return [
			'the older record' => [ '10001' ],
			// Nothing says the Manager picks the same record for a slug as the CLI does.
			'the newer record' => [ '20002' ],
		];
	}

	public function test_an_id_with_a_slug_of_its_own_needs_no_code(): void {
		$started = $this->started_requests( function (): void {
			$this->run_command( null, Command::SUCCESS, [ 'sut' => '10001' ] );
		} );

		$this->assertSame( 10001, $started[0]['post_body']['woo_id'] );
	}

	/** The Manager lists the newest record first, and slugs are not unique. */
	private function add_a_newer_extension_with_the_same_slug(): void {
		$cache      = App::make( Cache::class );
		$key        = App::make( ManagerSync::class )->get_cache_key_for( 'extensions' );
		$sync       = $cache->get( $key );
		$extensions = $sync['extensions'];
		array_unshift( $extensions, [ 'id' => 20002, 'slug' => 'wccom-plugin-1', 'type' => 'plugin' ] );
		$sync['extensions'] = $extensions;
		$cache->set( $key, $sync, 60 );
	}

	/**
	 * @return array<int, array<string, mixed>> What the Manager was told had started while this ran.
	 */
	private function started_requests( callable $run ): array {
		App::setVar( 'mocked_requests', [] );

		try {
			$run();

			return array_values( array_filter( App::getVar( 'mocked_requests' ), static function ( array $request ): bool {
				return $request['url'] === get_manager_url() . self::STARTED;
			} ) );
		} finally {
			App::setVar( 'mocked_requests', null );
		}
	}

	public function test_a_rejected_submission(): void {
		App::setVar( 'mock_' . get_manager_url() . self::STARTED, NetworkErrorException::from_response( 'Not allowed', 403, 0 ) );

		try {
			$this->run_command();
			$this->fail( 'The command passes this exception on.' );
		} catch ( NetworkErrorException $e ) {
			$this->assertSame( 'Not allowed', $e->getMessage() );
		}

		$this->assert_outcome( $this->last_run(), 'submission', 'submission_rejected', 403, 'safe' );
	}

	public function test_a_lost_result_keeps_the_run_id(): void {
		App::setVar( 'mock_' . get_manager_url() . self::FINISHED, 'exception: Bad gateway' );

		[ $exit_code, $run, $display ] = $this->run_command();

		$this->assertSame( Command::FAILURE, $exit_code );
		$this->assertStringContainsString( 'Bad gateway', $display );
		$this->assert_outcome( $run, 'result', 'result_not_saved', null, 'unsafe' );
		$this->assertSame( 42, $run['test_run_id'] );
		$this->assertFalse( $run['outcome']['report_available'] );
	}

	public function test_failed_assertions_in_a_registered_run(): void {
		[ $exit_code, $run, $display ] = $this->run_command( null, Command::FAILURE, [ '--json' => true ] );

		$this->assertSame( Command::FAILURE, $exit_code );
		$this->assert_outcome( $run, 'tests', 'tests_failed', null, 'unsafe' );
		$this->assertTrue( $run['outcome']['report_available'] );

		// The filter for JSON mode takes out the other lines. It is not on this stream.
		$result = json_decode( strstr( $display, '{' ) ?: '', true );
		$this->assertIsArray( $result, $display );
		$this->assertSame( 42, $result['test_run_id'] );
		$this->assertSame( $run['outcome'], $result['outcome'] );
	}

	/**
	 * Stands in for runTestPackages, which needs Docker: PackagePhaseRunnerTest covers the note of the failed setup.
	 * A failed setup is caught and its package counted as failed. A failed globalSetup is thrown.
	 *
	 * @testWith ["setup", 1, "test_setup_failed"]
	 *           ["globalSetup", 1, "test_setup_failed"]
	 *           ["setup", 3, "tests_not_completed"]
	 */
	public function test_a_test_package_that_failed_to_set_up( string $phase, int $tests, string $error_code ): void {
		$this->tests_run = static function () use ( $phase ): void {
			$error = new \RuntimeException( 'Host command failed: exit 7' );
			App::make( RunOutcome::class )->note_setup_failure( $error );
			if ( $phase === 'globalSetup' ) {
				throw $error;
			}
			App::make( RunOutcome::class )->note_package_failure( $error );
		};

		[ $exit_code, $run ] = $this->run_command( null, $tests );

		$this->assertSame( $phase === 'globalSetup' ? Command::FAILURE : $tests, $exit_code );
		$this->assert_outcome( $run, 'tests', $error_code, null, 'unsafe' );
	}

	public function test_the_run_id_is_shown_while_the_report_link_is_hidden(): void {
		$ci = getenv( 'CI' );
		putenv( 'CI=1' );

		try {
			[ , , $display ] = $this->run_command( null, Command::FAILURE );
		} finally {
			putenv( $ci === false ? 'CI' : "CI=$ci" );
		}

		$shown = $display . $this->console->fetch();
		$this->assertStringContainsString( 'Test run created with ID: 42', $shown );
		$this->assertStringNotContainsString( 'signature=secret', $shown );
		$this->assertSame( '', $this->report_link );
	}

	public function test_an_early_failure_replaces_the_last_run(): void {
		file_put_contents( Config::get_qit_dir() . '/last-run.json', '{"status":"passed","test_run_id":7}' );

		[ , $run ] = $this->run_command( static function (): EnvInfo {
			throw new \RuntimeException( 'Docker is not running.' );
		} );

		$this->assertSame( 'failed', $run['status'] );
		$this->assertArrayNotHasKey( 'test_run_id', $run );
		$this->assert_outcome( $run, 'environment', 'environment_failed', null, 'safe' );
	}

	public function test_a_remote_test_that_was_accepted(): void {
		[ $exit_code, $result ] = $this->run_remote( [ 'test_run_id' => 42, 'status' => 'pending' ], [ '--async' => true ] );

		$this->assertSame( Command::SUCCESS, $exit_code );
		$this->assertSame( 42, $result['test_run_id'] );
		$this->assertNull( $result['outcome']['stage'] );
		$this->assertNull( $result['outcome']['rerun_safety'] );
	}

	/**
	 * @dataProvider remote_results
	 */
	public function test_a_remote_test_that_finished( string $status, int $expected_exit_code, ?string $stage, ?string $code, ?string $rerun_safety ): void {
		$this->answer( '/wp-json/cd/v1/get-single', [
			'test_run_id'              => 42,
			'status'                   => $status,
			'update_complete'          => true,
			'wordpress_version'        => '6.9',
			'woocommerce_version'      => '11.1.2',
			'test_results_manager_url' => self::REPORT,
		] );

		[ $exit_code, $result ] = $this->run_remote( [ 'test_run_id' => 42, 'status' => 'pending' ] );

		$this->assertSame( $expected_exit_code, $exit_code );
		$this->assertSame( $status, $result['status'] );
		$this->assertSame( [ $stage, $code, $rerun_safety ], [ $result['outcome']['stage'], $result['outcome']['error_code'], $result['outcome']['rerun_safety'] ] );
		$this->assertSame( '11.1.2', $result['outcome']['woocommerce_version'] );
		$this->assertTrue( $result['outcome']['report_available'] );
	}

	/** @return array<string, array<int, mixed>> */
	public function remote_results(): array {
		return [
			'passed'    => [ 'success', 0, null, null, null ],
			'warning'   => [ 'warning', 3, null, null, null ],
			'failed'    => [ 'failed', 1, 'tests', 'tests_failed', 'unsafe' ],
			'cancelled' => [ 'cancelled', 1, 'tests', 'run_cancelled', 'unsafe' ],
		];
	}

	public function test_a_rejected_remote_submission(): void {
		App::setVar( 'mock_' . get_manager_url() . '/wp-json/cd/v1/enqueue-security', NetworkErrorException::from_response( 'Not allowed', 403, 0 ) );

		[ $exit_code ] = $this->run_remote( null );

		$this->assertSame( Command::FAILURE, $exit_code );
		$this->assert_outcome( App::make( RunOutcome::class )->add_to( [] ), 'submission', 'submission_rejected', 403, 'safe' );
	}

	/**
	 * @testWith ["", 502]
	 *           ["{\"error\":\"Bad gateway\"}", 502]
	 *           ["Not allowed", 403]
	 */
	public function test_a_failed_remote_submission_prints_its_outcome( string $message, int $status ): void {
		App::setVar( 'mock_' . get_manager_url() . '/wp-json/cd/v1/enqueue-security', NetworkErrorException::from_response( $message, $status, 0 ) );

		[ $exit_code, $result ] = $this->run_remote( null );

		$this->assertSame( Command::FAILURE, $exit_code );
		$this->assertSame( $message, $result['error'] );
		$this->assertSame( App::make( RunOutcome::class )->to_array(), $result['outcome'] );
		$this->assertSame( $status === 403 ? 'safe' : 'unconfirmed', $result['outcome']['rerun_safety'] );
	}

	public function test_a_remote_submission_without_an_answer_is_not_the_last_local_run(): void {
		App::setVar( 'mock_' . get_manager_url() . '/wp-json/cd/v1/enqueue-activation', 'exception: Operation timed out' );
		file_put_contents( Config::get_qit_dir() . '/last-run.json', '{"status":"passed"}' );

		// The same command tests locally without an extension set.
		$exit_code = $this->make_application_tester()->run( [ 'command' => 'run:activation', 'sut' => 'woocommerce', '--extension_set' => 'test-set', '--json' => true ] );

		$this->assertSame( Command::FAILURE, $exit_code );
		$this->assert_outcome( App::make( RunOutcome::class )->add_to( [] ), 'submission', 'submission_unconfirmed', null, 'unconfirmed' );
		$this->assertSame( '{"status":"passed"}', file_get_contents( Config::get_qit_dir() . '/last-run.json' ) );
	}

	public function test_an_unknown_extension_is_a_configuration_failure(): void {
		$this->make_remote_tester()->run( [ 'command' => 'run:security', 'sut' => 'no-such-extension', '--json' => true ] );

		$this->assert_outcome( App::make( RunOutcome::class )->add_to( [] ), 'configuration', 'invalid_configuration', null, 'safe' );
	}

	public function test_an_invalid_config_file_is_reported_for_remote_tests(): void {
		$config = $this->artifacts_dir . '/qit.json';
		file_put_contents( $config, '{"not": valid' );
		$this->make_remote_tester()->run( [ 'command' => 'run:security', 'sut' => '123456', '--config' => $config, '--json' => true ] );

		$this->assert_outcome( App::make( RunOutcome::class )->add_to( [] ), 'configuration', 'invalid_configuration', null, 'safe' );
	}

	public function test_an_accepted_answer_without_a_run_id_is_not_reported_as_fine(): void {
		[ $exit_code, $result ] = $this->run_remote( [ 'message' => 'OK' ], [ '--async' => true ] );

		$this->assertSame( Command::SUCCESS, $exit_code );
		$this->assert_outcome( $result, 'submission', 'submission_unconfirmed', null, 'unconfirmed' );
	}

	public function test_adding_to_a_group_is_not_a_test_run(): void {
		$this->make_remote_tester()->run( [ 'command' => 'run:security', 'sut' => '123456', '--group' => true ] );

		$this->assertFalse( App::make( RunOutcome::class )->is_active() );
	}

	public function test_a_remote_answer_without_a_run_id_is_unconfirmed(): void {
		[ $exit_code ] = $this->run_remote( [ 'message' => 'OK' ] );

		$this->assertSame( Command::FAILURE, $exit_code );
		$this->assert_outcome( App::make( RunOutcome::class )->add_to( [] ), 'submission', 'submission_unconfirmed', null, 'unconfirmed' );
	}

	/**
	 * @param array<string, mixed>|null $response What QIT answers to the submission, or null to keep the answer that is set.
	 * @param array<string, mixed>      $options
	 *
	 * @return array{int, array<string, mixed>|null}
	 */
	private function run_remote( ?array $response, array $options = [] ): array {
		if ( $response !== null ) {
			$this->answer( '/wp-json/cd/v1/enqueue-security', $response );
		}

		$tester    = $this->make_remote_tester();
		$exit_code = $tester->run( [ 'command' => 'run:security', 'sut' => '123456', '--json' => true ] + $options );

		return [ $exit_code, json_decode( $tester->getDisplay(), true ) ];
	}

	/**
	 * @dataProvider json_processes
	 */
	public function test_a_failure_is_never_silent_in_json_mode( string $before, bool $throws ): void {
		$script = $this->artifacts_dir . '/run.php';
		file_put_contents( $script, sprintf( '<?php
require %1$s;
$container = new lucatume\DI52\Container();
QIT_CLI\App::setContainer( $container );
$outcome = new QIT_CLI\RunOutcome();
QIT_CLI\App::singleton( QIT_CLI\RunOutcome::class, $outcome );
$output = new Symfony\Component\Console\Output\ConsoleOutput();
QIT_CLI\App::singleton( QIT_CLI\IO\Output::class, $output );
require %2$s;
$outcome->begin();
$main = fopen( "php://stdout", "w" );
stream_filter_append( $main, "qit_json" );
$internal = fopen( "php://temp", "w+" );
stream_filter_append( $internal, "qit_json", STREAM_FILTER_WRITE, QIT_JSON_Filter::INTERNAL );
fwrite( $internal, "Starting containers" );
fwrite( $internal, %3$s );
$outcome->accept( 42 );
$outcome->enter( "tests" );
fwrite( $main, "Test run created with ID: 42\n" );
$error = new RuntimeException( "It broke." );
if ( %4$s ) { QIT_CLI\JsonOutput::handle_exception( $error ); }
$outcome->fail( $error );
fwrite( $main, "It broke." );
exit( 1 );
', var_export( dirname( __DIR__, 2 ) . '/vendor/autoload.php', true ), var_export( dirname( __DIR__, 2 ) . '/src/json-filter.php', true ), var_export( $before, true ), var_export( $throws, true ) ) );

		exec( escapeshellarg( PHP_BINARY ) . ' -d error_reporting=8191 ' . escapeshellarg( $script ), $lines, $exit_code );
		$result = json_decode( implode( "\n", $lines ), true );

		$this->assertSame( 1, $exit_code );
		$this->assertIsArray( $result, implode( "\n", $lines ) );
		$this->assertSame( $throws ? 'It broke.' : 'Command failed with non-JSON output', $result['error'] );
		$this->assertSame( 42, $result['test_run_id'] );
		$this->assertSame( 'unsafe', $result['outcome']['rerun_safety'] );
		if ( ! $throws ) {
			$this->assertSame( "Test run created with ID: 42\nIt broke.", $result['output'] );
		}
	}

	/** @return array<string, array<int, mixed>> */
	public function json_processes(): array {
		return [
			'after the environment started'  => [ '{"env_id":"abc"}', false ],
			'after the environment failed'   => [ '{"error":true,"message":"It broke."}', false ],
			'with an exception nobody caught' => [ '{"env_id":"abc"}', true ],
		];
	}

	/**
	 * @testWith [true, "Running tests..."]
	 *           [true, ""]
	 *           [false, "Running tests..."]
	 */
	public function test_ctrl_c_in_json_mode_prints_only_the_result( bool $json, string $before ): void {
		if ( ! function_exists( 'pcntl_signal' ) || ! function_exists( 'posix_kill' ) ) {
			$this->markTestSkipped( 'Needs the pcntl and posix extensions.' );
		}

		$script = $this->artifacts_dir . '/interrupt.php';
		file_put_contents( $script, sprintf( '<?php
require %1$s;
QIT_CLI\App::setContainer( new lucatume\DI52\Container() );
$outcome = new QIT_CLI\RunOutcome();
QIT_CLI\App::singleton( QIT_CLI\RunOutcome::class, $outcome );
QIT_CLI\App::setVar( "QIT_JSON_MODE", %3$s );
require %2$s;
if ( %3$s ) { stream_filter_append( STDOUT, "qit_json" ); }
// As EnvironmentRunner does with env:up, with or without --json.
$internal = fopen( "php://temp", "w+" );
stream_filter_append( $internal, "qit_json", STREAM_FILTER_WRITE, QIT_JSON_Filter::INTERNAL );
fwrite( $internal, json_encode( [ "env_id" => "qitenv1" ] ) );
$outcome->begin();
$outcome->accept( 42 );
$outcome->enter( "tests" );
fwrite( STDOUT, %4$s );
$command  = ( new ReflectionClass( QIT_CLI\Commands\RunE2ECommand::class ) )->newInstanceWithoutConstructor();
$register = new ReflectionMethod( QIT_CLI\Commands\RunE2ECommand::class, "handle_termination" );
$register->setAccessible( true );
$register->invoke( $command );
posix_kill( getmypid(), SIGINT );
pcntl_signal_dispatch();
fwrite( STDOUT, "The signal was not handled." );
', var_export( dirname( __DIR__, 2 ) . '/vendor/autoload.php', true ), var_export( dirname( __DIR__, 2 ) . '/src/json-filter.php', true ), var_export( $json, true ), var_export( $before, true ) ) );

		exec( escapeshellarg( PHP_BINARY ) . ' -d error_reporting=8191 ' . escapeshellarg( $script ), $lines );
		$stdout = implode( "\n", $lines );

		if ( ! $json ) {
			$this->assertStringContainsString( 'Test interrupted by user (Ctrl+C)', $stdout );
			$this->assertStringNotContainsString( '"outcome"', $stdout );

			return;
		}
		$result = json_decode( $stdout, true );
		$this->assertIsArray( $result, $stdout );
		$this->assertSame( 'interrupted', $result['outcome']['error_code'] );
		$this->assertSame( 42, $result['test_run_id'] );
	}

	public function test_a_command_without_a_result_of_its_own_stays_silent(): void {
		$script = $this->artifacts_dir . '/run.php';
		file_put_contents( $script, sprintf( '<?php
require %1$s;
QIT_CLI\App::setContainer( new lucatume\DI52\Container() );
QIT_CLI\App::singleton( QIT_CLI\RunOutcome::class, new QIT_CLI\RunOutcome() );
require %2$s;
$main = fopen( "php://stdout", "w" );
stream_filter_append( $main, "qit_json" );
$internal = fopen( "php://temp", "w+" );
stream_filter_append( $internal, "qit_json", STREAM_FILTER_WRITE, QIT_JSON_Filter::INTERNAL );
fwrite( $internal, "{\"env_id\":\"abc\"}" );
fwrite( $main, "Performance tests passed." );
', var_export( dirname( __DIR__, 2 ) . '/vendor/autoload.php', true ), var_export( dirname( __DIR__, 2 ) . '/src/json-filter.php', true ) ) );

		exec( escapeshellarg( PHP_BINARY ) . ' -d error_reporting=8191 ' . escapeshellarg( $script ), $lines, $exit_code );

		$this->assertSame( 0, $exit_code );
		$this->assertSame( [], $lines );
	}

	public function test_the_output_of_the_environment_is_not_the_result(): void {
		$filter = new \ReflectionClass( \QIT_JSON_Filter::class );
		$flags  = static function () use ( $filter ): array {
			$values = [];
			foreach ( [ 'has_json_output', 'has_internal_json' ] as $name ) {
				$property = $filter->getProperty( $name );
				if ( PHP_VERSION_ID < 80100 ) {
					$property->setAccessible( true );
				}
				$values[] = $property->getValue();
			}

			return $values;
		};

		$application = new Application();
		$application->add( new class( 'env:up' ) extends Command {
			protected function configure(): void {
				$this->addOption( 'json' );
			}

			protected function execute( InputInterface $input, OutputInterface $output ): int {
				$output->write( '{"env_id":"abc"}' );

				return 0;
			}
		} );
		$original = App::make( Application::class );
		App::singleton( Application::class, $application );
		$before = $flags()[0];

		try {
			( new EnvironmentRunner() )->run_environment( [] );
		} finally {
			App::singleton( Application::class, $original );
		}

		$this->assertSame( [ $before, true ], $flags() );
	}

	/**
	 * Mocked requests skip the code that reads the response, so this sends real ones.
	 *
	 * @dataProvider real_answers
	 */
	public function test_real_answers_to_a_submission( string $path, bool $verbose, string $code, ?int $status, string $rerun_safety ): void {
		$server = $this->artifacts_dir . '/server.php';
		// "307-403" redirects to "403" on another server; port 1 has none.
		file_put_contents( $server, '<?php [ $code, $next ] = array_pad( explode( "-", ltrim( $_SERVER["REQUEST_URI"], "/" ), 2 ), 2, null ); if ( $next !== null ) { header( "Location: " . ( $next === "nowhere" ? "http://127.0.0.1:1/" : "http://" . $_SERVER["HTTP_HOST"] . "/" . $next ) ); } http_response_code( (int) $code ); echo "{\"message\":\"Answer\"}";' );
		$socket = stream_socket_server( 'tcp://127.0.0.1:0' );
		$host   = stream_socket_get_name( $socket, false );
		fclose( $socket );

		$process = new Process( [ PHP_BINARY, '-S', $host, $server ] );
		if ( $path !== '' ) {
			$process->start();
			$deadline = microtime( true ) + 10;
			while ( ! @fsockopen( '127.0.0.1', (int) substr( strrchr( $host, ':' ), 1 ) ) ) {
				$this->assertLessThan( $deadline, microtime( true ), 'The server did not start.' );
				usleep( 50000 );
			}
		}

		$script = $this->artifacts_dir . '/request.php';
		file_put_contents( $script, sprintf( '<?php
define( "MINUTE_IN_SECONDS", 60 );
define( "HOUR_IN_SECONDS", 3600 );
define( "DAY_IN_SECONDS", 86400 );
require %1$s;
require_once %4$s;
use QIT_CLI\App;
App::setContainer( new lucatume\DI52\Container() );
App::setVar( "CLI_VERSION", "test" );
$output = new Symfony\Component\Console\Output\BufferedOutput( %2$d );
App::singleton( QIT_CLI\IO\Output::class, $output );
App::singleton( Symfony\Component\Console\Output\OutputInterface::class, $output );
$outcome = new QIT_CLI\RunOutcome();
App::singleton( QIT_CLI\RunOutcome::class, $outcome );
$outcome->begin();
$outcome->enter( "submission" );
$outcome->request_test_run();
try {
	( new QIT_CLI\RequestBuilder( %3$s ) )->with_method( "POST" )->without_auth()->with_expected_status_codes( [ 200 ] )->request();
} catch ( QIT_CLI\Exceptions\NetworkErrorException $e ) {
	$wrapped = clone $outcome;
	$wrapped->enter( "environment" );
	$wrapped->fail( new RuntimeException( "Could not start: " . $e->getMessage() ) );
	$outcome->fail( $e );
}
echo json_encode( [ $outcome->to_array(), $wrapped->to_array() ] );
', var_export( dirname( __DIR__, 2 ) . '/vendor/autoload.php', true ), $verbose ? OutputInterface::VERBOSITY_VERBOSE : OutputInterface::VERBOSITY_NORMAL, var_export( "http://$host/$path", true ), var_export( dirname( __DIR__, 2 ) . '/src/helpers.php', true ) ) );

		$request = new Process( [ PHP_BINARY, '-d', 'error_reporting=8191', $script ], null, [ 'QIT_HOME' => $this->artifacts_dir ] );
		$request->run();
		$process->stop( 0 );

		$outcomes = json_decode( $request->getOutput(), true );
		$this->assertIsArray( $outcomes, $request->getOutput() . $request->getErrorOutput() );
		$this->assert_outcome( [ 'outcome' => $outcomes[0] ], 'submission', $code, $status, $rerun_safety );
		$this->assert_outcome( [ 'outcome' => $outcomes[1] ], 'environment', 'environment_failed', $status, 'safe' );
	}

	/** @return array<string, array<int, mixed>> */
	public function real_answers(): array {
		return [
			'rejected'          => [ '403', false, 'submission_rejected', 403, 'safe' ],
			'rejected, verbose' => [ '403', true, 'submission_rejected', 403, 'safe' ],
			'gateway timeout'   => [ '504', false, 'submission_unconfirmed', 504, 'unconfirmed' ],
			'nobody listens'    => [ '', false, 'submission_not_sent', null, 'safe' ],
			// The server that redirected got the submission.
			'redirected to nobody'   => [ '307-nowhere', false, 'submission_unconfirmed', null, 'unconfirmed' ],
			'redirected, then turned down' => [ '307-403', false, 'submission_unconfirmed', 403, 'unconfirmed' ],
			'redirected, verbose'    => [ '308-nowhere', true, 'submission_unconfirmed', null, 'unconfirmed' ],
		];
	}

	/**
	 * @param callable|null        $environment Starts the environment. By default it works.
	 * @param int                  $tests       The exit code of the tests.
	 * @param array<string, mixed> $options
	 * @param bool                 $has_directory False if the tests stopped before there was anything to save.
	 *
	 * @return array{int, array<string, mixed>, string} Exit code, last-run.json and output.
	 */
	private function run_command( ?callable $environment = null, int $tests = Command::SUCCESS, array $options = [], bool $has_directory = true ): array {
		$runner = $this->createMock( EnvironmentRunner::class );
		$runner->method( 'run_environment' )->willReturnCallback( $environment ?? function (): EnvInfo {
			$env_info                      = new E2EEnvInfo();
			$env_info->env_id              = basename( $this->artifacts_dir );
			$env_info->site_url            = 'http://qit.test';
			$env_info->wordpress_version   = '6.9';
			$env_info->woocommerce_version = '11.1.2';
			$env_info->php_version         = '8.3';

			return $env_info;
		} );
		App::singleton( EnvironmentRunner::class, $runner );

		$orchestrator = $this->createMock( PackageOrchestrator::class );
		$orchestrator->method( 'summary' )->willReturnCallback( function ( array $summary ): void {
			$this->report_link = $summary['remote_url'];
		} );

		$command = App::make( OutcomeRunWooE2ETestCommand::class );

		$command->tests_result = [ $tests, $orchestrator, $has_directory ? $this->artifacts_dir : '' ];
		$command->tests_run    = $this->tests_run;
		$command->setApplication( $GLOBALS['qit_application'] );

		$tester    = new CommandTester( $command );
		$exit_code = $tester->execute( $options + [ 'sut' => 'wccom-plugin-1', '--woocommerce_version' => '11.1.2' ] );

		return [ $exit_code, $this->last_run(), $tester->getDisplay() ];
	}

	/** @return array<string, mixed> */
	private function last_run(): array {
		return json_decode( file_get_contents( Config::get_qit_dir() . '/last-run.json' ), true );
	}

	private function make_remote_tester(): ApplicationTester {
		return $this->make_application_tester( static function ( $application ): void {
			App::make( CreateRunCommands::class )->register_commands( $application );
		} );
	}

	/** @param array<string, mixed> $response */
	private function answer( string $path, array $response ): void {
		App::setVar( 'mock_' . get_manager_url() . $path, json_encode( $response ) );
	}

	/** @param array<string, mixed> $run */
	private function assert_outcome( array $run, string $stage, string $code, ?int $status, string $rerun_safety ): void {
		$outcome = $run['outcome'];
		$this->assertSame( [ $stage, $code, $status, $rerun_safety ], [ $outcome['stage'], $outcome['error_code'], $outcome['http_status'], $outcome['rerun_safety'] ] );
	}
}

class OutcomeRunWooE2ETestCommand extends RunWooE2ETestCommand {
	/** @var array{int, PackageOrchestrator, string} */
	public $tests_result;

	/** @var callable|null What happens while the tests run. */
	public $tests_run;

	protected function runTestPackages( E2EEnvInfo $env_info, array $test_packages, SymfonyStyle $io, array $passthrough_args = [], array $parsed_env_vars = [], array $passthrough_targets = [] ): array {
		if ( $this->tests_run !== null ) {
			( $this->tests_run )();
		}

		return $this->tests_result;
	}
}
