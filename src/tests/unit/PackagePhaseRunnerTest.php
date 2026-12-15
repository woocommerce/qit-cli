<?php

namespace QIT_CLI_Tests;

use QIT_CLI\App;
use QIT_CLI\Environment\Docker;
use QIT_CLI\Environment\Environments\E2E\E2EEnvInfo;
use QIT_CLI\Environment\EnvironmentVars;
use QIT_CLI\Environment\PackageOrchestrator;
use QIT_CLI\Environment\PackagePhaseRunner;
use QIT_CLI\PreCommand\Configuration\Parser\TestPackageManifestParser;
use QIT_CLI\PreCommand\Objects\TestPackageManifest;
use QIT_CLI\RunOutcome;
use Symfony\Component\Console\Output\BufferedOutput;

class PackagePhaseRunnerTest extends QITTestCase {
	/**
	 * Runs real commands on this machine.
	 *
	 * @testWith ["setup", "exit 7", false, "test_setup_failed"]
	 *           ["globalSetup", "exit 7", false, "test_setup_failed"]
	 *           ["setup", "exit 7", true, null]
	 *           ["run", "exit 7", false, "tests_not_completed"]
	 *           ["teardown", "exit 7", false, "tests_not_completed"]
	 *           ["setup", "true", false, null]
	 */
	public function test_a_failed_setup_is_noted_for_the_outcome( string $phase, string $command, bool $continue_on_error, ?string $error_code ): void {
		$outcome = App::make( RunOutcome::class );
		$outcome->begin();
		$outcome->enter( RunOutcome::STAGE_TESTS );

		$manifest = new TestPackageManifest( [
			'package' => 'acme/tests',
			'test'    => [
				'phases' => [
					$phase => [
						[
							'command'           => $command,
							'runs_on'           => 'host',
							'continue_on_error' => $continue_on_error,
						],
					],
				],
			],
		] );

		$runner = new PackagePhaseRunner(
			$this->createMock( Docker::class ),
			new BufferedOutput(),
			$this->createMock( EnvironmentVars::class ),
			new TestPackageManifestParser()
		);

		$env_info                = new E2EEnvInfo();
		$env_info->temporary_env = sys_get_temp_dir() . '/qit-phase-runner-' . uniqid();
		mkdir( $env_info->temporary_env );

		$thrown = null;
		try {
			$runner->run_phase( $env_info, $phase, 'acme/tests', sys_get_temp_dir(), null, $this->createMock( PackageOrchestrator::class ), [], $manifest );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'Exit code: 7', $e->getMessage() );
			$thrown = $e;
		} finally {
			array_map( 'unlink', glob( $env_info->temporary_env . '/*' ) ?: [] );
			rmdir( $env_info->temporary_env );
		}

		// A command that failed is thrown, unless it may fail.
		$this->assertSame( $error_code === null, $thrown === null );
		if ( $thrown !== null ) {
			$outcome->fail( $thrown );
			$this->assertSame( $error_code, $outcome->to_array()['error_code'] );
		}
	}

	public function tearDown(): void {
		App::make( RunOutcome::class )->stop();
		parent::tearDown();
	}
}
