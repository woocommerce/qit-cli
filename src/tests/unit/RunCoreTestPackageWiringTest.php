<?php

namespace QIT_CLI_Tests;

use QIT_CLI\App;
use QIT_CLI\Cache;
use QIT_CLI\Commands\RunActivationTestCommand;
use QIT_CLI\Commands\RunE2ECommand;
use QIT_CLI\Commands\RunWooApiTestCommand;
use QIT_CLI\Commands\RunWooE2ETestCommand;
use QIT_CLI\Environment\Docker;
use QIT_CLI\Environment\EnvironmentRunner;
use QIT_CLI\Environment\Environments\E2E\E2EEnvInfo;
use QIT_CLI\Environment\Environments\EnvInfo;
use QIT_CLI\ManagerSync;
use QIT_CLI\RunOutcome;
use QIT_CLI\TestPackageSelection;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Runs the commands themselves up to the point where the environment starts, to check that
 * the package they choose is the one the environment gets and the one they report.
 */
class RunCoreTestPackageWiringTest extends QITTestCase {
	/** @return array<string, array<int, string>> */
	public function commands(): array {
		return [
			'activation' => [ RunActivationTestCommand::class, 'activation', 'woocommerce/activation' ],
			'woo-api'    => [ RunWooApiTestCommand::class, 'api', 'woocommerce/core-api-tests' ],
			'woo-e2e'    => [ RunWooE2ETestCommand::class, 'e2e', 'woocommerce/core-e2e-tests' ],
		];
	}

	/**
	 * @dataProvider commands
	 */
	public function test_runs_and_reports_the_package_it_chose( string $class, string $type, string $package ): void {
		$this->publish( $type, $package );

		[ $sent, $selection ] = $this->run_command( $class, [ '--woocommerce_version' => '11.1.2' ] );

		$this->assertSame( [ "$package:11.1" ], $sent );
		$this->assertSame( "$package:11.1", $selection['id'] );
		$this->assertSame( 'match', $selection['coverage'] );
	}

	/**
	 * @dataProvider commands
	 */
	public function test_runs_and_reports_the_package_the_caller_named( string $class, string $type, string $package ): void {
		$this->publish( $type, $package );

		[ $sent, $selection ] = $this->run_command( $class, [ '--woocommerce_version' => '11.1.2', '--test-package' => [ 'acme/own:1.0' ] ] );

		$this->assertSame( [ 'acme/own:1.0' ], $sent );
		$this->assertSame( 'acme/own:1.0', $selection['id'] );
		$this->assertSame( 'named', $selection['coverage'] );
	}

	public function test_reports_what_the_environment_used_and_installed(): void {
		$this->publish( 'e2e', 'woocommerce/core-e2e-tests' );
		$cache = App::make( Cache::class );
		$key   = App::make( ManagerSync::class )->bootstrap_cache_key;
		$sync  = $cache->get( $key );
		$sync['versions']['woocommerce']['stable'] = '11.1.2';
		$cache->set( $key, $sync, 60 );

		$env_info                          = new E2EEnvInfo();
		$env_info->env_id                  = 'qitenvtest';
		$env_info->woocommerce_version     = 'stable';
		$env_info->test_packages_for_setup = [
			'woocommerce/core-e2e-tests:11.1' => [ 'path' => '/cache/core', 'source' => 'registry', 'container_path' => '/qit/core', 'manifest' => [ 'package' => 'woocommerce/core-e2e-tests', 'test' => [ 'phases' => [ 'run' => [ 'npx playwright test' ] ] ] ] ],
			// env:up adds a qit-test.json in the working directory without being asked.
			'/work/my-plugin'                 => [ 'path' => '/work/my-plugin', 'source' => 'local', 'container_path' => '/qit/own', 'manifest' => [ 'package' => 'acme/own', 'test' => [ 'phases' => [ 'run' => [ 'npx playwright test' ] ] ] ] ],
		];
		$runner = new class( $env_info ) extends EnvironmentRunner {
			/** @var E2EEnvInfo */
			private $env_info;

			public function __construct( E2EEnvInfo $env_info ) {
				$this->env_info = $env_info;
			}

			public function run_environment( array $env_up_options ): EnvInfo {
				return $this->env_info;
			}
		};
		App::singleton( EnvironmentRunner::class, $runner );
		$docker = $this->createMock( Docker::class );
		$docker->expects( $this->once() )->method( 'run_inside_docker' )->willReturn( "11.2.0\n" );
		App::singleton( Docker::class, $docker );

		putenv( 'QIT_SELF_TEST=run_e2e' );
		try {
			$command = App::make( RunWooE2ETestCommand::class );
			$command->setApplication( $GLOBALS['qit_application'] );
			( new CommandTester( $command ) )->execute( [ 'sut' => 'wccom-plugin-1', '--woocommerce_version' => 'stable' ] );
		} finally {
			putenv( 'QIT_SELF_TEST' );
		}

		$report = new \ReflectionMethod( RunE2ECommand::class, 'with_run_details' );
		if ( PHP_VERSION_ID < 80100 ) {
			$report->setAccessible( true );
		}
		$selection = $report->invoke( $command, [], $env_info )['test_package_selection'];

		$this->assertSame( 'woocommerce/core-e2e-tests:11.1', $selection['id'] );
		$this->assertSame( [ '/work/my-plugin' ], $selection['other_packages'] );
		// Read while the environment was up, which installed a newer stable than the Manager knew.
		$this->assertSame( [ 'fallback', 'installed_version_differs', '11.2.0' ], [ $selection['coverage'], $selection['reason'], $selection['installed_woocommerce_version'] ] );
		// What a run that stops before its result reports, and the versions in its outcome.
		$early = App::make( RunOutcome::class )->add_to( [] );
		$this->assertSame( $selection, $early['test_package_selection'] );
		$this->assertSame( '11.2.0', $early['outcome']['woocommerce_version'] );
	}

	private function publish( string $type, string $package ): void {
		$cache = App::make( Cache::class );
		$key   = App::make( ManagerSync::class )->bootstrap_cache_key;
		$sync  = $cache->get( $key );

		$sync['test_package_versions'] = [ $type => [ 'package' => $package, 'versions' => [ '11.1' ] ] ];
		$cache->set( $key, $sync, 60 );
	}

	/**
	 * @param array<string, mixed> $options
	 *
	 * @return array{array<int, string>, array<string, mixed>} What env:up was asked for, and what the run reports.
	 */
	private function run_command( string $class, array $options ): array {
		$runner = new class() extends EnvironmentRunner {
			/** @var array<string, mixed> */
			public $options = [];

			public function run_environment( array $env_up_options ): EnvInfo {
				$this->options = $env_up_options;

				throw new \RuntimeException( 'Stopped before the environment starts.' );
			}
		};
		App::singleton( EnvironmentRunner::class, $runner );

		$command = App::make( $class );
		$command->setApplication( $GLOBALS['qit_application'] );
		( new CommandTester( $command ) )->execute( [ 'sut' => 'wccom-plugin-1' ] + $options );

		$property = new \ReflectionProperty( RunE2ECommand::class, 'test_package_selection' );
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}
		$selection = $property->getValue( $command );
		$this->assertInstanceOf( TestPackageSelection::class, $selection );

		return [ $runner->options['--test-package'] ?? [], $selection->to_array( '11.1.2' ) ];
	}
}
