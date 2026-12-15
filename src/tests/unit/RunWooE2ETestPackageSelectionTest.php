<?php

use QIT_CLI\App;
use QIT_CLI\Cache;
use QIT_CLI\Commands\RunE2ECommand;
use QIT_CLI\Commands\RunWooE2ETestCommand;
use QIT_CLI\Config;
use QIT_CLI\Environment\Docker;
use QIT_CLI\Environment\Environments\E2E\E2EEnvInfo;
use QIT_CLI\ManagerSync;
use QIT_CLI\QITInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use function QIT_CLI\get_manager_url;

/**
 * Exposes the package choice without reflection, which behaves differently across
 * the PHP versions this suite runs on: `setAccessible()` is required before 8.1
 * and deprecated from 8.5.
 */
class ExposedRunWooE2ETestCommand extends RunWooE2ETestCommand {
	public function resolve_test_package_for_test( QITInput $input, OutputInterface $output ): string {
		return (string) $this->resolve_test_package( $input, $output )->get_package();
	}

	public function write_json_result_for_test( OutputInterface $output, ?int $test_run_id, string $installed ): void {
		$env_info                      = new E2EEnvInfo();
		$env_info->woocommerce_version = $installed;

		$this->write_json_result( $output, $test_run_id, 0, $env_info );
	}

	/**
	 * What a run reports once its environment has installed a WooCommerce version.
	 *
	 * @param mixed $result
	 *
	 * @return mixed
	 */
	public function report_for_test( QITInput $input, OutputInterface $output, string $installed, $result = [], string $env_id = 'qitenv1' ) {
		$this->select_test_package( $input, $output );

		$env_info                      = new E2EEnvInfo();
		$env_info->env_id              = $env_id;
		$env_info->woocommerce_version = $installed;

		return $this->with_test_package_selection( $result, $env_info );
	}

	/** @return mixed */
	public function report_again( string $installed ) {
		$env_info                      = new E2EEnvInfo();
		$env_info->env_id              = 'qitenv1';
		$env_info->woocommerce_version = $installed;

		return $this->with_test_package_selection( [], $env_info );
	}
}

/**
 * `run:woo-e2e` picks its package from the versions the Manager has published.
 *
 * It used to hardcode `latest` for every run, so a run on one WooCommerce
 * version executed the same specs as a run on any other. The Manager says which
 * package versions exist; matching a WooCommerce version against them happens
 * here, because a local run chooses its package before the Manager is told the
 * run exists, and may name any version.
 */
class RunWooE2ETestPackageSelectionTest extends \QIT_CLI_Tests\QITTestCase {
	private const FALLBACK = 'woocommerce/core-e2e-tests:latest';

	/** @var Docker&\PHPUnit\Framework\MockObject\MockObject Where the installed WooCommerce version is read back. */
	private $docker;

	public function setUp(): void {
		parent::setUp();

		// No environment is up: reading the version from WordPress fails unless a test says otherwise.
		$this->docker = $this->createMock( Docker::class );
		$this->docker->method( 'run_inside_docker' )->willThrowException( new \RuntimeException( 'No environment.' ) );
		App::singleton( Docker::class, $this->docker );
	}

	/**
	 * @param array<int, string>|null $versions Published package versions; null removes the key.
	 */
	private function given_published( ?array $versions ): void {
		$this->set_sync_key(
			'test_package_versions',
			$versions === null
				? null
				: [ 'e2e' => [ 'package' => 'woocommerce/core-e2e-tests', 'versions' => $versions ] ]
		);
	}

	/**
	 * @param mixed $value Null removes the key.
	 */
	private function set_sync_key( string $key, $value ): void {
		$cache        = App::make( Cache::class );
		$manager_sync = App::make( ManagerSync::class );
		$sync_data    = $cache->get( $manager_sync->bootstrap_cache_key );

		$this->assertIsArray( $sync_data );

		if ( is_null( $value ) ) {
			unset( $sync_data[ $key ] );
		} else {
			$sync_data[ $key ] = $value;
		}

		$cache->set( $manager_sync->bootstrap_cache_key, $sync_data, 60 );
	}

	private function resolve_for( ?string $woocommerce_version ): string {
		$env_options = $woocommerce_version === null
			? [ '--environment' => 'default' ]
			: [ '--environment' => 'default', '--woocommerce_version' => $woocommerce_version ];

		return $this->resolve( $env_options, [] );
	}

	/**
	 * @param array<string, mixed> $env_options        As get_environment_options() reports them.
	 * @param array<string, mixed> $environment_config The selected environment block.
	 */
	private function resolve( array $env_options, array $environment_config, ?OutputInterface $output = null ): string {
		$input = $this->createMock( QITInput::class );
		$input->method( 'get_environment_options' )->willReturn( $env_options );
		$input->method( 'get_environment_config' )->willReturn( $environment_config );

		return App::make( ExposedRunWooE2ETestCommand::class )
			->resolve_test_package_for_test( $input, $output ?? new NullOutput() );
	}

	public function test_a_patch_release_takes_the_version_covering_it(): void {
		$this->given_published( [ '11.0', '11.1' ] );

		$this->assertSame( 'woocommerce/core-e2e-tests:11.0', $this->resolve_for( '11.0.1' ) );
		$this->assertSame( 'woocommerce/core-e2e-tests:11.1', $this->resolve_for( '11.1.4' ) );
	}

	public function test_a_prerelease_keeps_the_version_it_belongs_to(): void {
		$this->given_published( [ '11.1', '11.2' ] );

		$this->assertSame( 'woocommerce/core-e2e-tests:11.2', $this->resolve_for( '11.2.0-beta.1' ) );
	}

	public function test_a_version_with_no_package_of_its_own_takes_the_default(): void {
		$this->given_published( [ '10.9', '11.0' ] );

		// Nothing is published for 11.1, and the 11.0 specs were not written for
		// it. Taking them would read as a match; the default at least says so.
		$this->assertSame( self::FALLBACK, $this->resolve_for( '11.1.0' ) );

		// The same above everything published, which is where the next line's RC
		// lands every cycle until its package exists.
		$this->assertSame( self::FALLBACK, $this->resolve_for( '11.3.0' ) );

		// And in a gap between two published versions.
		$this->given_published( [ '10.9', '11.1' ] );
		$this->assertSame( self::FALLBACK, $this->resolve_for( '11.0.1' ) );
	}

	public function test_never_takes_a_version_above_the_requested_one(): void {
		$this->given_published( [ '10.9', '11.0', '11.1' ] );

		$this->assertSame( 'woocommerce/core-e2e-tests:10.9', $this->resolve_for( '10.9.4' ) );
	}

	public function test_compares_versions_numerically_not_as_strings(): void {
		$this->given_published( [ '9.9', '11.0', '11.10' ] );

		$this->assertSame( 'woocommerce/core-e2e-tests:11.10', $this->resolve_for( '11.10.1' ) );
		$this->assertSame( 'woocommerce/core-e2e-tests:11.0', $this->resolve_for( '11.0.5' ) );
	}

	public function test_takes_a_historical_version_the_manager_never_offers(): void {
		// The Manager's own version list holds a handful of recent releases, but a
		// local run may name any version, and a package published for it must win.
		$this->given_published( [ '10.0', '11.0' ] );

		$this->assertSame( 'woocommerce/core-e2e-tests:10.0', $this->resolve_for( '10.0.0' ) );
	}

	public function test_resolves_a_channel_to_the_version_it_stands_for(): void {
		$this->given_published( [ '9.6', '10.6' ] );

		// The fixture's sync data resolves stable to 9.6.0, and rc to 10.6.1
		// through rc_unsynced.
		$this->assertSame( 'woocommerce/core-e2e-tests:9.6', $this->resolve_for( 'stable' ) );
		$this->assertSame( 'woocommerce/core-e2e-tests:10.6', $this->resolve_for( 'rc' ) );
	}

	public function test_rc_follows_the_release_the_environment_installs(): void {
		// `VersionResolver::resolve_woo('rc')` builds its download URL from
		// rc_unsynced, so that is the release installed. The fixture has the two
		// keys disagreeing — rc is 9.7.0-beta.1, rc_unsynced is 10.6.1 — and
		// reading rc put a 10.6 environment on the 9.7 specs.
		$this->given_published( [ '9.7', '10.6' ] );

		$this->assertSame( 'woocommerce/core-e2e-tests:10.6', $this->resolve_for( 'rc' ) );
	}

	public function test_a_run_that_names_no_version_takes_the_stable_channel(): void {
		$this->given_published( [ '9.6', '9.7' ] );

		// stable is 9.6.0 in the fixture, so an unpinned run must not take 9.7.
		$this->assertSame( 'woocommerce/core-e2e-tests:9.6', $this->resolve_for( null ) );
		$this->assertSame( 'woocommerce/core-e2e-tests:9.6', $this->resolve_for( '' ) );
		$this->assertSame( 'woocommerce/core-e2e-tests:9.6', $this->resolve_for( '  ' ) );
	}

	public function test_uses_a_version_pinned_by_the_selected_environment(): void {
		$this->given_published( [ '10.0', '11.1' ] );

		// `get_environment_options()` passes the block on as `--environment` and lets
		// `env:up` resolve it, so the version is only in the block itself.
		$only_environment = [ '--environment' => 'default' ];

		$this->assertSame(
			'woocommerce/core-e2e-tests:10.0',
			$this->resolve( $only_environment, [ 'woocommerce_version' => '10.0.0' ] )
		);

		// The short form is the same pin.
		$this->assertSame(
			'woocommerce/core-e2e-tests:10.0',
			$this->resolve( $only_environment, [ 'woo' => '10.0.0' ] )
		);

		// So is pinning it as a plugin entry.
		$this->assertSame(
			'woocommerce/core-e2e-tests:10.0',
			$this->resolve( $only_environment, [
				'plugins' => [
					[ 'slug' => 'some-other-plugin', 'version' => '3.0.0' ],
					[ 'slug' => 'woocommerce', 'version' => '10.0.0' ],
				],
			] )
		);
	}

	public function test_uses_a_version_pinned_as_a_plugin_option(): void {
		$this->given_published( [ '10.9', '11.0' ] );

		// `--plugin woocommerce:10.9.0` installs 10.9.0 as surely as `--woo` does.
		// Reading only `--woocommerce_version` here put the run on the 11.0 specs
		// against a 10.9 environment.
		$this->assertSame(
			'woocommerce/core-e2e-tests:10.9',
			$this->resolve( [ '--environment' => 'default', '--plugin' => [ 'woocommerce:10.9.0' ] ], [] )
		);

		// Alongside other plugins, and unbothered by their versions.
		$this->assertSame(
			'woocommerce/core-e2e-tests:10.9',
			$this->resolve(
				[ '--environment' => 'default', '--plugin' => [ 'some-plugin:11.0.0', 'woocommerce:10.9.4' ] ],
				[]
			)
		);
	}

	public function test_an_environment_that_asks_for_woocommerce_outranks_a_plugin_option(): void {
		$this->given_published( [ '10.9', '11.0' ] );

		// `EnvironmentConfigResolver` keys requests by the raw value, so the block's
		// `woocommerce` and the CLI's `woocommerce:10.9.0` are two requests, and
		// `ExtensionResolver` keeps the first it meets for the slug — the block's.
		// The environment installs stable, so the specs have to be stable's.
		$this->assertSame(
			self::FALLBACK,
			$this->resolve(
				[ '--environment' => 'default', '--plugin' => [ 'woocommerce:10.9.0' ] ],
				[ 'plugins' => [ 'woocommerce' ] ]
			)
		);

		// The same when the block spells it out as an entry without a version.
		$this->assertSame(
			self::FALLBACK,
			$this->resolve(
				[ '--environment' => 'default', '--plugin' => [ 'woocommerce:10.9.0' ] ],
				[ 'plugins' => [ [ 'slug' => 'woocommerce' ] ] ]
			)
		);

		// And when it names its own version, that is the one installed.
		$this->assertSame(
			'woocommerce/core-e2e-tests:11.0',
			$this->resolve(
				[ '--environment' => 'default', '--plugin' => [ 'woocommerce:10.9.0' ] ],
				[ 'plugins' => [ [ 'slug' => 'woocommerce', 'version' => '11.0.1' ] ] ]
			)
		);
	}

	public function test_a_plugin_option_still_counts_when_the_environment_asks_for_others(): void {
		$this->given_published( [ '10.9', '11.0' ] );

		// Only a WooCommerce request in the block displaces the flag.
		$this->assertSame(
			'woocommerce/core-e2e-tests:10.9',
			$this->resolve(
				[ '--environment' => 'default', '--plugin' => [ 'woocommerce:10.9.0' ] ],
				[ 'plugins' => [ 'some-other-plugin', [ 'slug' => 'another' ] ] ]
			)
		);
	}

	public function test_ignores_a_plugin_option_that_names_no_readable_version(): void {
		$this->given_published( [ '10.9', '11.0' ] );

		// The fixture's stable is 9.6.0, below everything published, so anything
		// this cannot read falls back rather than silently taking a version.
		foreach ( [ 'woocommerce', 'woocommerce@/tmp/woo.zip', 'woocommerce:', 'other:10.9.0' ] as $value ) {
			$this->assertSame(
				self::FALLBACK,
				$this->resolve( [ '--environment' => 'default', '--plugin' => [ $value ] ], [] ),
				sprintf( '--plugin %s should not pin a version', $value )
			);
		}
	}

	public function test_a_plugin_option_outranks_a_version_flag(): void {
		$this->given_published( [ '10.9', '11.0' ] );

		// `resolveWooCommerceVersion()` drops requests whose slug is literally
		// `woocommerce`, and the slug of the raw `woocommerce:10.9.0` is the whole
		// string, so it survives and the flag's entry is appended behind it. 10.9
		// is what gets installed, however backwards that reads.
		$this->assertSame(
			'woocommerce/core-e2e-tests:10.9',
			$this->resolve(
				[ '--woocommerce_version' => '11.0.1', '--plugin' => [ 'woocommerce:10.9.0' ] ],
				[]
			)
		);

		// Same for a version the environment block declares.
		$this->assertSame(
			'woocommerce/core-e2e-tests:10.9',
			$this->resolve(
				[ '--environment' => 'default', '--plugin' => [ 'woocommerce:10.9.0' ] ],
				[ 'woocommerce_version' => '11.0.1' ]
			)
		);
	}

	public function test_a_version_clears_the_environments_own_request(): void {
		$this->given_published( [ '10.9', '11.0' ] );

		// With a scalar set, `resolveWooCommerceVersion()` removes the block's
		// WooCommerce entries and installs the version instead.
		$this->assertSame(
			'woocommerce/core-e2e-tests:11.0',
			$this->resolve(
				[ '--woocommerce_version' => '11.0.1' ],
				[ 'plugins' => [ 'woocommerce' ] ]
			)
		);

		$this->assertSame(
			'woocommerce/core-e2e-tests:11.0',
			$this->resolve(
				[ '--woocommerce_version' => '11.0.1' ],
				[ 'plugins' => [ [ 'slug' => 'woocommerce', 'version' => '10.9.4' ] ] ]
			)
		);
	}

	public function test_a_supplied_woocommerce_plugin_leaves_its_version_unknown(): void {
		// As above: 9.6 is published so that reading these as stable is visible.
		$this->given_published( [ '9.6', '10.9', '11.0' ] );

		// The ZIP behind `@` decides the version, and nothing here can read it, so
		// this must not settle for stable.
		$this->assertSame(
			self::FALLBACK,
			$this->resolve(
				[ '--environment' => 'default', '--plugin' => [ 'woocommerce@https://example.test/woo.zip' ] ],
				[]
			)
		);

		// Nor when the environment declares it as a non-wporg source.
		$this->assertSame(
			self::FALLBACK,
			$this->resolve(
				[ '--environment' => 'default' ],
				[ 'plugins' => [ [ 'slug' => 'woocommerce', 'from' => 'url', 'url' => 'https://example.test/woo.zip' ] ] ]
			)
		);
	}

	public function test_a_flag_outranks_a_version_pinned_by_the_environment(): void {
		$this->given_published( [ '10.0', '11.0' ] );

		$this->assertSame(
			'woocommerce/core-e2e-tests:11.0',
			$this->resolve(
				[ '--environment' => 'default', '--woocommerce_version' => '11.0.1' ],
				[ 'woocommerce_version' => '10.0.0' ]
			)
		);
	}

	public function test_falls_back_when_nothing_published_is_low_enough(): void {
		$this->given_published( [ '11.0', '11.1' ] );

		$this->assertSame( self::FALLBACK, $this->resolve_for( '10.9.4' ) );
	}

	public function test_falls_back_when_the_manager_publishes_no_versions(): void {
		$this->given_published( null );

		$this->assertSame( self::FALLBACK, $this->resolve_for( '11.0.1' ) );
	}

	public function test_falls_back_when_nothing_is_published_for_e2e(): void {
		$this->set_sync_key( 'test_package_versions', [] );

		$this->assertSame( self::FALLBACK, $this->resolve_for( '11.0.1' ) );
	}

	public function test_ignores_anything_that_is_not_exactly_two_segments(): void {
		$this->given_published( [ 'latest', '11.0.1', '11.0.0-beta.1' ] );

		$this->assertSame( self::FALLBACK, $this->resolve_for( '11.0.1' ) );
	}

	/**
	 * @param array<string, mixed> $sut     As get_sut() reports it; null for none.
	 * @param array<string, mixed> $options As get_environment_options() reports them.
	 */
	private function resolve_with_sut( ?array $sut, array $options = [], string $zip = '' ): string {
		$input = $this->createMock( QITInput::class );
		$input->method( 'get_environment_options' )->willReturn( $options + [ '--environment' => 'default' ] );
		$input->method( 'get_environment_config' )->willReturn( [] );
		$input->method( 'get_sut' )->willReturn( $sut );
		$input->method( 'getOption' )->willReturnMap( [
			[ 'zip', $zip ],
			[ 'source', '' ],
		] );

		return App::make( ExposedRunWooE2ETestCommand::class )
			->resolve_test_package_for_test( $input, new NullOutput() );
	}

	public function test_a_supplied_woocommerce_leaves_its_version_unknown(): void {
		$this->given_published( [ '9.6', '10.9', '11.0' ] );

		// The environment installs the ZIP, and no pin here changes what is in it.
		// Assuming stable put a build of one version on another version's specs.
		$this->assertSame(
			self::FALLBACK,
			$this->resolve_with_sut( [ 'slug' => 'woocommerce' ], [ '--woocommerce_version' => '11.0.1' ], '/tmp/woo.zip' )
		);
	}

	public function test_a_supplied_woocommerce_says_why_it_cannot_tell(): void {
		$this->given_published( [ '11.0' ] );

		$output = new BufferedOutput();
		$input  = $this->createMock( QITInput::class );
		$input->method( 'get_environment_options' )->willReturn( [ '--environment' => 'default' ] );
		$input->method( 'get_environment_config' )->willReturn( [] );
		$input->method( 'get_sut' )->willReturn( [ 'slug' => 'woocommerce' ] );
		$input->method( 'getOption' )->willReturnMap( [
			[ 'zip', '' ],
			[ 'source', './woocommerce' ],
		] );

		App::make( ExposedRunWooE2ETestCommand::class )->resolve_test_package_for_test( $input, $output );
		$written = $output->fetch();

		$this->assertStringContainsString( 'WooCommerce is the extension under test', $written );
		$this->assertStringContainsString( self::FALLBACK, $written );
	}

	/** Writes a Blueprint that installs WooCommerce from wp.org at a version. */
	private function blueprint_pinning( string $woocommerce_version ): string {
		$dir = sys_get_temp_dir() . '/qit-selection-' . uniqid();
		mkdir( $dir );
		$path = $dir . '/blueprint.json';

		file_put_contents( $path, (string) json_encode( [
			'steps' => [
				[
					'step'       => 'installPlugin',
					'pluginData' => [
						'resource' => 'wordpress.org/plugins',
						'slug'     => 'woocommerce',
						'version'  => $woocommerce_version,
					],
				],
			],
		] ) );

		return $path;
	}

	public function test_uses_a_version_a_blueprint_installs(): void {
		$this->given_published( [ '9.6', '10.9', '11.0' ] );

		// `apply_blueprint()` merges the Blueprint as the base, so with nothing
		// overriding it, its WooCommerce is what the environment installs.
		$this->assertSame(
			'woocommerce/core-e2e-tests:10.9',
			$this->resolve_with_blueprint( $this->blueprint_pinning( '10.9.4' ), [] )
		);
	}

	public function test_a_flag_outranks_a_blueprint(): void {
		$this->given_published( [ '9.6', '10.9', '11.0' ] );

		// The Blueprint is the base of that merge, so a scalar from anywhere else
		// wins.
		$this->assertSame(
			'woocommerce/core-e2e-tests:11.0',
			$this->resolve_with_blueprint(
				$this->blueprint_pinning( '10.9.4' ),
				[ '--woocommerce_version' => '11.0.1' ]
			)
		);
	}

	public function test_an_unreadable_blueprint_changes_nothing(): void {
		$this->given_published( [ '9.6', '10.9', '11.0' ] );

		// RunE2ECommand reports on it properly a moment later; this must not throw.
		$this->assertSame(
			'woocommerce/core-e2e-tests:9.6',
			$this->resolve_with_blueprint( '/tmp/qit-no-such-blueprint.json', [] )
		);
	}

	/**
	 * @param array<string, mixed> $options As get_environment_options() reports them.
	 */
	private function resolve_with_blueprint( string $blueprint, array $options ): string {
		$input = $this->createMock( QITInput::class );
		$input->method( 'get_environment_options' )->willReturn( $options + [ '--environment' => 'default' ] );
		$input->method( 'get_environment_config' )->willReturn( [] );
		$input->method( 'get_sut' )->willReturn( null );
		$input->method( 'hasOption' )->willReturn( true );
		$input->method( 'getOption' )->willReturnMap( [
			[ 'zip', '' ],
			[ 'source', '' ],
			[ 'blueprint', $blueprint ],
		] );

		return App::make( ExposedRunWooE2ETestCommand::class )
			->resolve_test_package_for_test( $input, new NullOutput() );
	}

	public function test_a_bare_plugin_option_replaces_the_environments_entry(): void {
		$this->given_published( [ '9.6', '10.9', '11.0' ] );

		// `ConfigMerger::merge_by_slug()` indexes by the raw value, so a bare
		// `woocommerce` from the CLI lands on the same key as the block's entry and
		// replaces it. The environment installs stable, not 10.9.4.
		$this->assertSame(
			'woocommerce/core-e2e-tests:9.6',
			$this->resolve(
				[ '--environment' => 'default', '--plugin' => [ 'woocommerce' ] ],
				[ 'plugins' => [ [ 'slug' => 'woocommerce', 'version' => '10.9.4' ] ] ]
			)
		);

		// A pin is a different key, so it joins the list instead of replacing.
		$this->assertSame(
			'woocommerce/core-e2e-tests:10.9',
			$this->resolve(
				[ '--environment' => 'default', '--plugin' => [ 'woocommerce:11.0.1' ] ],
				[ 'plugins' => [ [ 'slug' => 'woocommerce', 'version' => '10.9.4' ] ] ]
			)
		);
	}

	public function test_a_raw_artifact_that_reads_as_woocommerce_is_unknown(): void {
		$this->given_published( [ '9.6', '10.9', '11.0' ] );

		// `ExtensionInputParser` infers the slug from the filename, so each of
		// these installs WooCommerce from an artifact whose version is inside it.
		foreach ( [
			'https://example.test/woocommerce.zip',
			'https://example.test/woocommerce.10.9.0.zip',
			'/tmp/woocommerce.zip',
		] as $value ) {
			$this->assertSame(
				self::FALLBACK,
				$this->resolve(
					[ '--woocommerce_version' => '11.0.1', '--plugin' => [ $value ] ],
					[]
				),
				$value
			);
		}

		// An artifact for something else says nothing about WooCommerce. Nor does
		// `woocommerce-v11.0.1.zip`: the parser strips `.0.1` first, and its second
		// pattern then finds no dot left to match, so it infers `woocommerce-v11`.
		// Mirrored quirk and all — the point is to agree with it, not to improve it.
		foreach ( [ 'https://example.test/some-plugin.zip', '/tmp/woocommerce-v11.0.1.zip' ] as $value ) {
			$this->assertSame(
				'woocommerce/core-e2e-tests:11.0',
				$this->resolve(
					[ '--woocommerce_version' => '11.0.1', '--plugin' => [ $value ] ],
					[]
				),
				$value
			);
		}
	}

	public function test_an_artifact_that_is_not_the_sut_says_so(): void {
		$this->given_published( [ '11.0' ] );

		$output = new BufferedOutput();
		$this->resolve(
			[ '--environment' => 'default', '--plugin' => [ 'woocommerce@https://example.test/woo.zip' ] ],
			[],
			$output
		);
		$written = $output->fetch();

		$this->assertStringContainsString( 'WooCommerce is supplied as an artifact', $written );
		$this->assertStringNotContainsString( 'extension under test', $written );
	}

	public function test_a_supplied_woocommerce_sut_named_by_id_leaves_its_version_unknown(): void {
		// 9.6 is what the fixture's stable resolves to, so falling through to
		// stable would answer 9.6 rather than the fallback.
		$this->given_published( [ '9.6', '10.9', '11.0' ] );
		$this->set_sync_key( 'extensions', [ [ 'id' => 123456, 'slug' => 'woocommerce', 'type' => 'plugin' ] ] );

		// `RunE2ECommand` turns the id into a slug later, so matching on the slug
		// alone missed `run:activation <woo id> --zip`, which is the form the CI
		// runner uses.
		$this->assertSame(
			self::FALLBACK,
			$this->resolve_with_sut( [ 'slug' => '123456' ], [], '/tmp/woo.zip' )
		);
	}

	public function test_an_id_for_another_extension_is_left_alone(): void {
		$this->given_published( [ '10.9', '11.0' ] );
		$this->set_sync_key( 'extensions', [
			[ 'id' => 123456, 'slug' => 'woocommerce', 'type' => 'plugin' ],
			[ 'id' => 10001, 'slug' => 'wccom-plugin-1', 'type' => 'plugin' ],
		] );

		// The common case: a partner extension supplied as a ZIP, with WooCommerce
		// coming from the flag. Treating every id-and-artifact run as unknowable
		// would put all of these on the default.
		$this->assertSame(
			'woocommerce/core-e2e-tests:11.0',
			$this->resolve_with_sut( [ 'slug' => '10001' ], [ '--woocommerce_version' => '11.0.1' ], '/tmp/plugin.zip' )
		);
	}

	public function test_an_unresolvable_id_changes_nothing(): void {
		$this->given_published( [ '10.9', '11.0' ] );
		$this->set_sync_key( 'extensions', [] );

		$this->assertSame(
			'woocommerce/core-e2e-tests:11.0',
			$this->resolve_with_sut( [ 'slug' => '999999' ], [ '--woocommerce_version' => '11.0.1' ], '/tmp/plugin.zip' )
		);
	}

	public function test_a_version_alongside_the_woocommerce_sut_is_not_installed(): void {
		$this->given_published( [ '9.6', '10.9', '11.0' ] );

		// `add_sut_to_env_up_options()` appends the slug, or `slug@source`, and
		// nothing else — a version configured beside the SUT never reaches the
		// environment, so reading it here would pin specs to a version nobody
		// installs. Supplied, the ZIP decides and cannot be read.
		$this->assertSame(
			self::FALLBACK,
			$this->resolve_with_sut( [ 'slug' => 'woocommerce', 'version' => '10.9.4' ], [], '/tmp/woo.zip' )
		);

		// Not supplied, WooCommerce comes from wp.org at stable.
		$this->assertSame(
			'woocommerce/core-e2e-tests:9.6',
			$this->resolve_with_sut( [ 'slug' => 'woocommerce', 'version' => '10.9.4' ] )
		);
	}

	public function test_the_woocommerce_sut_replaces_the_environments_entry(): void {
		$this->given_published( [ '9.6', '10.9', '11.0' ] );

		// `RunE2ECommand` appends a bare `woocommerce` to `--plugin`, which lands
		// on the same key as the block's entry and replaces it. The environment
		// installs stable, not 10.9.4.
		$input = $this->createMock( QITInput::class );
		$input->method( 'get_environment_options' )->willReturn( [ '--environment' => 'default' ] );
		$input->method( 'get_environment_config' )->willReturn(
			[ 'plugins' => [ [ 'slug' => 'woocommerce', 'version' => '10.9.4' ] ] ]
		);
		$input->method( 'get_sut' )->willReturn( [ 'slug' => 'woocommerce' ] );
		$input->method( 'getOption' )->willReturnMap( [ [ 'zip', '' ], [ 'source', '' ], [ 'blueprint', '' ] ] );

		$this->assertSame(
			'woocommerce/core-e2e-tests:9.6',
			App::make( ExposedRunWooE2ETestCommand::class )
				->resolve_test_package_for_test( $input, new NullOutput() )
		);
	}

	public function test_a_woocommerce_sut_named_by_slug_still_takes_the_flag(): void {
		$this->given_published( [ '10.9', '11.0' ] );

		// Nothing was supplied, so WooCommerce comes from wp.org and the flag is
		// what decides which version that is.
		$this->assertSame(
			'woocommerce/core-e2e-tests:11.0',
			$this->resolve_with_sut( [ 'slug' => 'woocommerce' ], [ '--woocommerce_version' => '11.0.1' ] )
		);
	}

	public function test_says_nothing_when_the_caller_asked_for_json(): void {
		$this->given_published( [ '11.0' ] );

		// stdout is a payload in JSON mode, and a notice beside it is a parse error.
		foreach ( [ '11.0.1', '9.0.0' ] as $woocommerce_version ) {
			$output = new BufferedOutput();
			$this->resolve(
				[ '--woocommerce_version' => $woocommerce_version, '--json' => true ],
				[],
				$output
			);

			$this->assertSame( '', $output->fetch(), sprintf( 'WooCommerce %s', $woocommerce_version ) );
		}
	}

	public function test_says_which_package_it_chose(): void {
		$this->given_published( [ '11.0' ] );

		$output = new BufferedOutput();
		$this->resolve( [ '--woocommerce_version' => '11.0.1' ], [], $output );

		$this->assertStringContainsString(
			'Using test package woocommerce/core-e2e-tests:11.0',
			$output->fetch()
		);
	}

	public function test_says_so_when_no_package_covers_the_version(): void {
		$this->given_published( [ '11.0' ] );

		$output = new BufferedOutput();
		$this->resolve( [ '--woocommerce_version' => '9.0.0' ], [], $output );
		$written = $output->fetch();

		$this->assertStringContainsString( 'No test package covers WooCommerce 9.0.0', $written );
		$this->assertStringContainsString( self::FALLBACK, $written );
	}

	public function test_says_so_when_the_manager_publishes_no_versions(): void {
		$this->given_published( null );

		$output = new BufferedOutput();
		$this->resolve( [ '--woocommerce_version' => '11.0.1' ], [], $output );
		$written = $output->fetch();

		$this->assertStringContainsString( 'does not publish test package versions', $written );
		$this->assertStringContainsString( self::FALLBACK, $written );
	}

	/**
	 * @param array<string, mixed>|null $advertised   What sync data holds for this package; null when the Manager publishes none.
	 * @param string|null               $asked        The --woo value, if any.
	 * @param string                    $installed    What the environment installed.
	 * @param array<int, string|null>   $expected     Tag, coverage, reason, requested, resolved, installed.
	 *
	 * @dataProvider reported_selections
	 */
	public function test_reports_how_the_package_covers_the_version( ?array $advertised, ?string $asked, string $installed, array $expected ): void {
		$this->set_sync_key( 'test_package_versions', $advertised === null ? null : [ 'e2e' => array_merge( [ 'package' => 'woocommerce/core-e2e-tests' ], $advertised ) ] );
		$this->set_sync_key( 'versions', [ 'woocommerce' => [ 'stable' => '11.1.2', 'rc' => '11.2.0-rc.1' ] ] );

		$output  = new BufferedOutput();
		$options = [ '--json' => true ] + ( $asked === null ? [] : [ '--woocommerce_version' => $asked ] );
		$report  = App::make( ExposedRunWooE2ETestCommand::class )->report_for_test( $this->input_for( $options ), $output, $installed );

		[ $tag, $coverage, $reason, $requested, $resolved, $reported ] = $expected;
		$this->assertSame( [
			'test_package_selection' => [
				'id'                            => "woocommerce/core-e2e-tests:$tag",
				'name'                          => 'woocommerce/core-e2e-tests',
				'tag'                           => $tag,
				'coverage'                      => $coverage,
				'reason'                        => $reason,
				'requested_woocommerce_version' => $requested,
				'resolved_woocommerce_version'  => $resolved,
				'installed_woocommerce_version' => $reported,
				'other_packages'                => [],
			],
		], $report );
		$this->assertSame( '', $output->fetch() );
	}

	/** @return array<string, array<int, mixed>> */
	public function reported_selections(): array {
		$published = [ 'versions' => [ '10.9', '11.1' ] ];
		$nightly   = [ 'versions' => [ '10.9', '11.1' ], 'nightly' => 'nightly' ];

		return [
			'a patch release of a published line'  => [ $published, '10.9.4', '10.9.4', [ '10.9', 'match', null, '10.9.4', '10.9.4', '10.9.4' ] ],
			'the stable channel'                   => [ $published, 'stable', '11.1.2', [ '11.1', 'match', null, 'stable', '11.1.2', '11.1.2' ] ],
			'no version asked for'                 => [ $published, null, '11.1.2', [ '11.1', 'match', null, null, '11.1.2', '11.1.2' ] ],
			'a gap between published versions'     => [ $published, '11.0.1', '11.0.1', [ 'latest', 'fallback', 'no_package_for_version', '11.0.1', '11.0.1', '11.0.1' ] ],
			'nightly'                              => [ $nightly, 'nightly', 'nightly', [ 'nightly', 'nightly', 'unreleased_version', 'nightly', null, null ] ],
			'nightly, with no nightly package'     => [ $published, 'nightly', 'nightly', [ 'latest', 'fallback', 'no_package_for_version', 'nightly', null, null ] ],
			'a release candidate, on nightly'      => [ $nightly, 'rc', 'rc', [ 'nightly', 'nightly', 'unreleased_version', 'rc', '11.2.0-rc.1', null ] ],
			'a release candidate, version unread'  => [ [ 'versions' => [ '11.2' ] ], 'rc', 'rc', [ '11.2', 'unknown', 'installed_version_unknown', 'rc', '11.2.0-rc.1', null ] ],
			'a Manager that publishes no versions' => [ null, '11.1.0', '11.1.0', [ 'latest', 'unknown', 'no_published_versions', '11.1.0', '11.1.0', '11.1.0' ] ],
			'a package without a version list'     => [ [], '11.1.0', '11.1.0', [ 'latest', 'unknown', 'no_published_versions', '11.1.0', '11.1.0', '11.1.0' ] ],
			'a name that is no version'            => [ $published, 'newest', '11.1.2', [ 'latest', 'unknown', 'version_not_resolved', 'newest', null, '11.1.2' ] ],
			'stable moved on since the sync'       => [ $published, 'stable', '11.2.0', [ '11.1', 'fallback', 'installed_version_differs', 'stable', '11.1.2', '11.2.0' ] ],
			'a WooCommerce of unknown version'     => [ $published, 'stable', 'undefined', [ '11.1', 'unknown', 'installed_version_unknown', 'stable', '11.1.2', null ] ],
			'stable, version unread'               => [ $published, 'stable', 'stable', [ '11.1', 'unknown', 'installed_version_unknown', 'stable', '11.1.2', null ] ],
		];
	}

	/**
	 * The environment records "stable" or "rc" by name, so the version WordPress has decides.
	 *
	 * @dataProvider versions_read_back
	 */
	public function test_reads_the_installed_version_back_when_it_was_recorded_by_name( string $read, string $tag, string $coverage, ?string $reason, ?string $installed ): void {
		$this->given_published( [ '11.1', '11.2' ] );
		$this->set_sync_key( 'versions', [ 'woocommerce' => [ 'stable' => '11.1.2', 'rc' => '11.2.0-rc.1' ] ] );
		$docker = $this->createMock( Docker::class );
		$docker->expects( $this->once() )->method( 'run_inside_docker' )
			->with( $this->anything(), [ 'wp', 'plugin', 'get', 'woocommerce', '--field=version' ] )
			->willReturn( $read );
		App::singleton( Docker::class, $docker );

		$asked   = $tag === '11.2' ? 'rc' : 'stable';
		$command = App::make( ExposedRunWooE2ETestCommand::class );
		$report  = $command->report_for_test( $this->input_for( [ '--woocommerce_version' => $asked ] ), new NullOutput(), $asked );
		// Read once: the environment is gone by the time the result is written.
		$again = $command->report_again( $asked );

		$this->assertSame( "woocommerce/core-e2e-tests:$tag", $report['test_package_selection']['id'] );
		$this->assertSame( [ $coverage, $reason, $installed ], [ $report['test_package_selection']['coverage'], $report['test_package_selection']['reason'], $report['test_package_selection']['installed_woocommerce_version'] ] );
		$this->assertSame( $report, $again );
	}

	/** @return array<string, array<int, string|null>> */
	public function versions_read_back(): array {
		return [
			// Seen in a review: the Manager's stable was 11.1.2, wordpress.org already served 11.2.0.
			'stable moved on since the sync' => [ "11.2.0\n", '11.1', 'fallback', 'installed_version_differs', '11.2.0' ],
			'stable as the Manager knows it' => [ "11.1.2\n", '11.1', 'match', null, '11.1.2' ],
			'a release candidate'            => [ '11.2.0-rc.1', '11.2', 'match', null, '11.2.0-rc.1' ],
			'an answer that is no version'   => [ 'Error: The plugin could not be found.', '11.1', 'unknown', 'installed_version_unknown', null ],
		];
	}

	public function test_reads_the_version_again_for_another_environment(): void {
		$this->given_published( [ '11.1', '11.2' ] );
		$this->set_sync_key( 'versions', [ 'woocommerce' => [ 'stable' => '11.1.2' ] ] );
		$docker = $this->createMock( Docker::class );
		$docker->expects( $this->exactly( 2 ) )->method( 'run_inside_docker' )->willReturnOnConsecutiveCalls( '11.1.2', '11.2.0' );
		App::singleton( Docker::class, $docker );

		$command = App::make( ExposedRunWooE2ETestCommand::class );
		$first   = $command->report_for_test( $this->input_for( [ '--woocommerce_version' => 'stable' ] ), new NullOutput(), 'stable', [], 'qitenvfirst' );
		$second  = $command->report_for_test( $this->input_for( [ '--woocommerce_version' => 'stable' ] ), new NullOutput(), 'stable', [], 'qitenvsecond' );

		$this->assertSame( [ 'match', '11.1.2' ], [ $first['test_package_selection']['coverage'], $first['test_package_selection']['installed_woocommerce_version'] ] );
		$this->assertSame( [ 'fallback', '11.2.0' ], [ $second['test_package_selection']['coverage'], $second['test_package_selection']['installed_woocommerce_version'] ] );
	}

	public function test_does_not_ask_wordpress_when_the_version_is_known(): void {
		$this->given_published( [ '11.1' ] );
		$docker = $this->createMock( Docker::class );
		$docker->expects( $this->never() )->method( 'run_inside_docker' );
		App::singleton( Docker::class, $docker );

		$matched = App::make( ExposedRunWooE2ETestCommand::class )->report_for_test( $this->input_for( [ '--woocommerce_version' => '11.1.0' ] ), new NullOutput(), '11.1.0' );
		// Nothing is claimed for a fallback, so its installed version does not matter.
		$fallback = App::make( ExposedRunWooE2ETestCommand::class )->report_for_test( $this->input_for( [ '--woocommerce_version' => '10.0.0' ] ), new NullOutput(), 'stable' );

		$this->assertSame( 'match', $matched['test_package_selection']['coverage'] );
		$this->assertSame( 'fallback', $fallback['test_package_selection']['coverage'] );
	}

	public function test_reports_unknown_coverage_for_a_woocommerce_artifact(): void {
		$this->given_published( [ '11.1' ] );

		$report = App::make( ExposedRunWooE2ETestCommand::class )->report_for_test(
			$this->input_for( [ '--woocommerce_version' => '11.1.0' ], [], [ 'slug' => 'woocommerce' ], '/builds/woocommerce.zip' ),
			new NullOutput(),
			'11.1.0'
		);

		// The installed version is known afterwards, but `latest` was not chosen for it.
		$this->assertSame( self::FALLBACK, $report['test_package_selection']['id'] );
		$this->assertSame( 'unknown', $report['test_package_selection']['coverage'] );
		$this->assertSame( 'woocommerce_supplied_as_artifact', $report['test_package_selection']['reason'] );
		$this->assertNull( $report['test_package_selection']['requested_woocommerce_version'] );
		$this->assertNull( $report['test_package_selection']['resolved_woocommerce_version'] );
		$this->assertSame( '11.1.0', $report['test_package_selection']['installed_woocommerce_version'] );
	}

	public function test_reports_a_named_package_without_claiming_a_match(): void {
		$this->given_published( [ '11.1' ] );
		$input = $this->input_for( [ '--woocommerce_version' => '11.1.0' ], [ 'woocommerce/core-e2e-tests:11.1' ] );
		$input->expects( $this->never() )->method( 'setOption' );

		$report = App::make( ExposedRunWooE2ETestCommand::class )->report_for_test( $input, new NullOutput(), '11.1.0' );

		$this->assertSame( 'woocommerce/core-e2e-tests:11.1', $report['test_package_selection']['id'] );
		$this->assertSame( 'named', $report['test_package_selection']['coverage'] );
		$this->assertSame( 'named_by_caller', $report['test_package_selection']['reason'] );
		$this->assertSame( '11.1.0', $report['test_package_selection']['requested_woocommerce_version'] );
		$this->assertSame( '11.1.0', $report['test_package_selection']['resolved_woocommerce_version'] );
		$this->assertSame( [], $report['test_package_selection']['other_packages'] );
	}

	public function test_a_named_package_without_a_version_resolves_to_stable(): void {
		$this->set_sync_key( 'versions', [ 'woocommerce' => [ 'stable' => '11.1.2' ] ] );

		$report = App::make( ExposedRunWooE2ETestCommand::class )->report_for_test( $this->input_for( [], [ 'a/b:1' ] ), new NullOutput(), '11.1.2' );

		$this->assertNull( $report['test_package_selection']['requested_woocommerce_version'] );
		$this->assertSame( '11.1.2', $report['test_package_selection']['resolved_woocommerce_version'] );
	}

	public function test_reports_the_packages_a_profile_adds(): void {
		$this->given_published( [ '11.1' ] );

		$report = App::make( ExposedRunWooE2ETestCommand::class )->report_for_test(
			$this->input_for( [ '--woocommerce_version' => '11.1.0' ], [], null, '', [ 'acme/own:1.0', 'woocommerce/core-e2e-tests:11.1' ] ),
			new NullOutput(),
			'11.1.0'
		);

		$this->assertSame( 'woocommerce/core-e2e-tests:11.1', $report['test_package_selection']['id'] );
		$this->assertSame( [ 'acme/own:1.0' ], $report['test_package_selection']['other_packages'] );
	}

	public function test_names_no_single_package_when_the_caller_named_several(): void {
		$report = App::make( ExposedRunWooE2ETestCommand::class )->report_for_test(
			$this->input_for( [], [ 'a/b:1', 'c/d:2' ] ),
			new NullOutput(),
			'11.1.0'
		);

		$this->assertNull( $report['test_package_selection']['id'] );
		$this->assertNull( $report['test_package_selection']['name'] );
		$this->assertSame( [ 'a/b:1', 'c/d:2' ], $report['test_package_selection']['other_packages'] );
		$this->assertSame( 'named', $report['test_package_selection']['coverage'] );
	}

	public function test_hands_the_chosen_package_to_the_run(): void {
		$this->given_published( [ '11.1' ] );
		$input = $this->input_for( [ '--woocommerce_version' => '11.1.0' ] );
		$input->expects( $this->once() )->method( 'setOption' )->with( 'test-package', [ 'woocommerce/core-e2e-tests:11.1' ] );

		$report = App::make( ExposedRunWooE2ETestCommand::class )->report_for_test( $input, new NullOutput(), '11.1.0', [ 'test_run_id' => 7 ] );

		$this->assertSame( 7, $report['test_run_id'] );
	}

	public function test_leaves_a_result_that_is_not_an_object_alone(): void {
		$this->given_published( [ '11.1' ] );

		$this->assertNull( App::make( ExposedRunWooE2ETestCommand::class )->report_for_test( $this->input_for( [] ), new NullOutput(), '11.1.0', null ) );
	}

	public function test_json_output_holds_the_managers_record_and_the_selection(): void {
		App::setVar( 'mock_' . get_manager_url() . '/wp-json/cd/v1/get-single', json_encode( [ 'test_run_id' => 7, 'status' => 'success', 'ctrf_json' => '{"results":{}}' ] ) );

		$result = $this->json_result_for( 7 );

		$this->assertSame( 7, $result['test_run_id'] );
		$this->assertSame( [ 'results' => [] ], $result['ctrf_json'] );
		$this->assertSame( 'match', $result['test_package_selection']['coverage'] );
	}

	public function test_json_output_keeps_the_selection_when_the_record_is_unavailable(): void {
		App::setVar( 'mock_' . get_manager_url() . '/wp-json/cd/v1/get-single', 'exception: unavailable' );

		$result = $this->json_result_for( 7 );

		$this->assertSame( 7, $result['test_run_id'] );
		$this->assertSame( 'Could not fetch full test report from Manager', $result['error'] );
		$this->assertSame( 'match', $result['test_package_selection']['coverage'] );
	}

	public function test_json_output_keeps_the_selection_without_a_run_id(): void {
		$result = $this->json_result_for( null );

		$this->assertSame( 'success', $result['status'] );
		$this->assertSame( 'match', $result['test_package_selection']['coverage'] );
	}

	public function test_last_run_holds_the_selection(): void {
		$this->given_published( [ '11.1' ] );
		$env_info                      = new E2EEnvInfo();
		$env_info->woocommerce_version = '11.1.0';
		$env_info->env_id              = 'qitenvtest';
		$env_info->site_url            = 'http://qit.test';
		$command                       = App::make( ExposedRunWooE2ETestCommand::class );
		$command->report_for_test( $this->input_for( [ '--woocommerce_version' => '11.1.0' ] ), new NullOutput(), '11.1.0' );

		$save = new ReflectionMethod( RunE2ECommand::class, 'save_run_info' );
		if ( PHP_VERSION_ID < 80100 ) {
			$save->setAccessible( true );
		}
		$save->invoke( $command, $env_info, [], 0, sys_get_temp_dir(), null );
		$last_run = json_decode( file_get_contents( Config::get_qit_dir() . '/last-run.json' ), true );

		$this->assertSame( 'passed', $last_run['status'] );
		$this->assertSame( 'woocommerce/core-e2e-tests:11.1', $last_run['test_package_selection']['id'] );
		$this->assertSame( 'match', $last_run['test_package_selection']['coverage'] );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function json_result_for( ?int $test_run_id ): array {
		$this->given_published( [ '11.1' ] );
		$command = App::make( ExposedRunWooE2ETestCommand::class );
		$command->report_for_test( $this->input_for( [ '--woocommerce_version' => '11.1.0' ] ), new NullOutput(), '11.1.0' );

		$output = new BufferedOutput();
		$command->write_json_result_for_test( $output, $test_run_id, '11.1.0' );
		$result = json_decode( $output->fetch(), true );
		$this->assertIsArray( $result );

		return $result;
	}

	public function test_run_e2e_reports_no_selection(): void {
		$command = new class() extends RunE2ECommand {
			public function __construct() {}

			/** @return mixed */
			public function report() {
				return $this->with_test_package_selection( [ 'status' => 'success' ], new E2EEnvInfo() );
			}
		};

		$this->assertSame( [ 'status' => 'success' ], $command->report() );
	}

	/**
	 * @param array<string, mixed>      $env_options
	 * @param array<int, string>        $named Packages given with --test-package.
	 * @param array<string, string>|null $sut
	 * @param array<int, string>|null   $all   Every package the run uses, when a qit.json profile adds some.
	 *
	 * @return QITInput&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function input_for( array $env_options, array $named = [], ?array $sut = null, string $zip = '', ?array $all = null ) {
		$input = $this->createMock( QITInput::class );
		$input->method( 'get_environment_options' )->willReturn( $env_options );
		$input->method( 'get_environment_config' )->willReturn( [] );
		$input->method( 'get_sut' )->willReturn( $sut );
		$input->method( 'get_test_packages' )->willReturn( $all ?? $named );
		$input->method( 'getOption' )->willReturnMap( [ [ 'test-package', $named ], [ 'zip', $zip ], [ 'source', '' ], [ 'blueprint', '' ] ] );

		return $input;
	}
}
