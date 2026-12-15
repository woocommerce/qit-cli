<?php

namespace QIT_CLI_Tests;

use QIT_CLI\App;
use QIT_CLI\Commands\RunWooE2ETestCommand;
use QIT_CLI\Environment\Docker;
use QIT_CLI\Environment\Environments\E2E\E2EEnvInfo;
use QIT_CLI\PreCommand\Objects\TestPackageManifest;
use QIT_CLI\RunOutcome;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Runs local test packages with real commands on this machine, then reads their merged report as run:e2e does.
 * Only Docker is faked, and the merge, which needs ctrf-cli from npm, is done here the same way.
 */
class RunTestPackagesOutcomeTest extends QITTestCase {
	/** @var string */
	private $dir;

	/** @var E2EEnvInfo */
	private $env_info;

	public function setUp(): void {
		parent::setUp();

		$this->dir = sys_get_temp_dir() . '/qit-run-test-packages-' . uniqid();
		mkdir( $this->dir );

		$this->env_info                = new E2EEnvInfo();
		$this->env_info->env_id        = basename( $this->dir );
		$this->env_info->temporary_env = $this->dir;

		App::singleton( Docker::class, $this->createMock( Docker::class ) );
	}

	public function tearDown(): void {
		foreach ( glob( sys_get_temp_dir() . '/qit-e2e-artifacts-' . $this->env_info->env_id . '-*' ) ?: [] as $artifacts ) {
			$this->remove( $artifacts );
		}
		$this->remove( $this->dir );
		App::offsetUnset( Docker::class );
		App::make( RunOutcome::class )->stop();

		parent::tearDown();
	}

	/**
	 * The first package fails to set up. What the second does decides the code.
	 *
	 * @testWith ["passes", "test_setup_failed"]
	 *           ["fails its tests", "tests_failed"]
	 *           ["reports failed tests but exits with 0", "tests_failed"]
	 *           ["has no directory", "tests_failed"]
	 *           ["fails its teardown, which may fail", "tests_failed"]
	 *           ["fails its globalTeardown", "tests_failed"]
	 *           ["fails without a report", "tests_failed"]
	 */
	public function test_a_failed_setup_and_another_package( string $second, string $error_code ): void {
		$second_package = $this->package(
			'second',
			'true',
			$second === 'fails its tests' ? 'exit 1' : 'true',
			! in_array( $second, [ 'fails its tests', 'reports failed tests but exits with 0' ], true ),
			[
				'teardown'       => $second === 'fails its teardown, which may fail' ? [ [ 'command' => 'exit 3', 'runs_on' => 'host', 'continue_on_error' => true ] ] : [],
				'globalTeardown' => $second === 'fails its globalTeardown' ? [ [ 'command' => 'exit 4', 'runs_on' => 'host' ] ] : [],
			] + ( $second === 'fails without a report' ? [ 'run' => [ [ 'command' => 'exit 1', 'runs_on' => 'host' ] ] ] : [] )
		);
		$packages       = [
			'acme/setup-fails' => $this->package( 'setup-fails', 'exit 7', 'true', true ),
			'acme/second'      => $second_package,
		];
		if ( $second === 'has no directory' ) {
			$packages['acme/second']['path'] = $this->dir . '/missing';
		}

		$this->assertSame( Command::FAILURE, $this->run_packages( $packages ) );

		$outcome = App::make( RunOutcome::class );
		$outcome->tests_failed();
		$this->assertSame( [ 'tests', $error_code ], [ $outcome->to_array()['stage'], $outcome->to_array()['error_code'] ] );
	}

	/**
	 * As LocalTestRunNotifier, the summary decides what failed. Failed setup commands are taken out.
	 *
	 * @testWith [1, ["setup"], false]
	 *           [2, ["globalSetup", "setup"], false]
	 *           [2, ["setup"], true]
	 *           [1, ["teardown"], true]
	 *           [1, [], true]
	 *           [0, [], false]
	 */
	public function test_failures_in_a_report_besides_setup( int $failed, array $failed_phases, bool $expected ): void {
		$tests = [ [ 'name' => 'checkout works', 'status' => 'failed', 'duration' => 1 ] ];
		foreach ( $failed_phases as $phase ) {
			$tests[] = [ 'name' => 'npm ci', 'status' => 'failed', 'duration' => 1, 'extra' => [ 'isLifecycle' => true, 'phase' => $phase ] ];
		}
		$report = [ 'results' => [ 'summary' => [ 'failed' => $failed ], 'tests' => $tests ] ];

		$this->assertSame( $expected, PackagesRunWooE2ETestCommand::report_has_failures_besides_setup( $report ) );
	}

	public function test_a_failed_test_reported_during_setup_is_not_a_failed_setup_command(): void {
		$report = [
			'results' => [
				'summary' => [ 'failed' => 1 ],
				'tests'   => [ [ 'name' => 'logs in', 'status' => 'failed', 'duration' => 1, 'extra' => [ 'phase' => 'setup' ] ] ],
			],
		];

		$this->assertTrue( PackagesRunWooE2ETestCommand::report_has_failures_besides_setup( $report ) );
	}

	/**
	 * @testWith ["{\"results\": \"broken\"}"]
	 *           ["\"broken\""]
	 *           ["{\"results\": {\"tests\": \"broken\"}}"]
	 */
	public function test_a_broken_report_has_no_failures( string $ctrf ): void {
		$this->assertFalse( PackagesRunWooE2ETestCommand::report_has_failures_besides_setup( json_decode( $ctrf, true ) ) );
	}

	/**
	 * @param array<string, array<string, mixed>> $packages
	 */
	private function run_packages( array $packages ): int {
		$outcome = App::make( RunOutcome::class );
		$outcome->begin();
		$outcome->enter( RunOutcome::STAGE_TESTS );

		foreach ( $packages as $id => $package ) {
			$this->env_info->test_packages_metadata[ $id ] = [
				'path'     => $package['path'],
				'manifest' => $package['manifest'],
			];
		}

		$command = App::make( PackagesRunWooE2ETestCommand::class );
		$output  = new BufferedOutput();

		[ $exit_code, $orchestrator, $artifacts_dir ] = $command->run_packages( $this->env_info, $packages, new SymfonyStyle( new ArrayInput( [] ), $output ) );

		// What run:e2e does next.
		$orchestrator->save_orchestrator_ctrf( $artifacts_dir );
		$this->merge_ctrf( $artifacts_dir );
		$command->read_merged_ctrf( $artifacts_dir, $orchestrator );

		return $exit_code;
	}

	/** Merge the reports as ctrf-cli 0.0.1 does: add up the summaries and append the tests. */
	private function merge_ctrf( string $artifacts_dir ): void {
		$merged = null;
		foreach ( glob( $artifacts_dir . '/ctrf/*.json' ) ?: [] as $file ) {
			$report = json_decode( file_get_contents( $file ), true );
			if ( $merged === null ) {
				$merged = $report;
				continue;
			}
			foreach ( [ 'tests', 'passed', 'failed', 'skipped', 'pending', 'other' ] as $count ) {
				$merged['results']['summary'][ $count ] += $report['results']['summary'][ $count ];
			}
			array_push( $merged['results']['tests'], ...$report['results']['tests'] );
		}
		$this->assertNotNull( $merged, 'Nothing was reported.' );

		mkdir( $artifacts_dir . '/final/ctrf', 0755, true );
		file_put_contents( $artifacts_dir . '/final/ctrf/ctrf-report.json', json_encode( $merged ) );
	}

	/**
	 * A local package whose run writes a CTRF report, as a test run does. Results from before are cleaned up first.
	 *
	 * @param array<string, array<int, array<string, mixed>>> $phases Other phases, or a run that replaces the one that reports.
	 *
	 * @return array<string, mixed>
	 */
	private function package( string $name, string $setup, string $run, bool $passes, array $phases = [] ): array {
		$path = $this->dir . '/' . $name;
		mkdir( $path );
		file_put_contents( $path . '/report.json', json_encode( [
			'reportFormat' => 'CTRF',
			'specVersion'  => '0.0.0',
			'results'      => [
				'tool'    => [ 'name' => 'playwright' ],
				'summary' => [
					'tests'   => 1,
					'passed'  => $passes ? 1 : 0,
					'failed'  => $passes ? 0 : 1,
					'skipped' => 0,
					'pending' => 0,
					'other'   => 0,
					'start'   => 1,
					'stop'    => 2,
				],
				'tests'   => [
					[
						'name'     => 'checkout works',
						'status'   => $passes ? 'passed' : 'failed',
						'duration' => 1,
					],
				],
			],
		] ) );

		return [
			'path'     => $path,
			'metadata' => [
				'version' => 'local',
				'remote'  => false,
			],
			'manifest' => new TestPackageManifest( [
				'package' => 'acme/' . $name,
				'test'    => [
					'phases'  => array_merge(
						[
							'setup' => [ [ 'command' => $setup, 'runs_on' => 'host' ] ],
							'run'   => [ [ 'command' => 'cp report.json ctrf.json && ' . $run, 'runs_on' => 'host' ] ],
						],
						$phases
					),
					'results' => [ 'ctrf-json' => './ctrf.json' ],
				],
			] ),
		];
	}

	private function remove( string $path ): void {
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			foreach ( scandir( $path ) ?: [] as $entry ) {
				if ( $entry !== '.' && $entry !== '..' ) {
					$this->remove( $path . '/' . $entry );
				}
			}
			rmdir( $path );
		} elseif ( file_exists( $path ) || is_link( $path ) ) {
			unlink( $path );
		}
	}
}

class PackagesRunWooE2ETestCommand extends RunWooE2ETestCommand {
	/**
	 * @param array<string, array<string, mixed>> $test_packages
	 *
	 * @return array{int, mixed, string}
	 */
	public function run_packages( E2EEnvInfo $env_info, array $test_packages, SymfonyStyle $io ): array {
		return $this->runTestPackages( $env_info, $test_packages, $io );
	}

	public function read_merged_ctrf( string $artifacts_dir, \QIT_CLI\Environment\PackageOrchestrator $orchestrator ): void {
		parent::read_merged_ctrf( $artifacts_dir, $orchestrator );
	}

	/** @param mixed $ctrf */
	public static function report_has_failures_besides_setup( $ctrf ): bool {
		return self::has_failures_besides_setup( $ctrf );
	}
}
