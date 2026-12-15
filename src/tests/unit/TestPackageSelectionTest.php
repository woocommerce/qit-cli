<?php

namespace QIT_CLI_Tests;

use QIT_CLI\TestPackageSelection;

class TestPackageSelectionTest extends QITTestCase {
	/**
	 * A channel name says nothing about which version was installed.
	 *
	 * @testWith ["stable"]
	 *           ["rc"]
	 *           [""]
	 */
	public function test_a_match_needs_a_version_number( string $installed ): void {
		$selection = new TestPackageSelection( 'woocommerce/core-e2e-tests:11.1', TestPackageSelection::COVERAGE_MATCH, null, 'stable', '11.1.2' );

		$report = $selection->to_array( $installed );

		$this->assertSame( [ 'unknown', 'installed_version_unknown', null ], [ $report['coverage'], $report['reason'], $report['installed_woocommerce_version'] ] );
	}

	public function test_adds_packages_without_dropping_earlier_ones(): void {
		$selection = ( new TestPackageSelection( 'a/chosen:1', TestPackageSelection::COVERAGE_MATCH, null, null, '11.1.2' ) )
			->with_packages( [ 'a/chosen:1', 'b/profile:1' ] )
			->with_packages( [ 'a/chosen:1', '/work/my-plugin' ] );

		$this->assertSame( [ 'b/profile:1', '/work/my-plugin' ], $selection->to_array( '11.1.2' )['other_packages'] );
	}

	public function test_lists_a_local_directory_once_whatever_its_path(): void {
		$root = sys_get_temp_dir() . '/qit-selection-' . uniqid();
		mkdir( $root . '/tests', 0777, true );
		mkdir( $root . '/other' );
		$cwd = getcwd();
		chdir( $root );

		try {
			$named   = new TestPackageSelection( './tests', TestPackageSelection::COVERAGE_NAMED, 'named_by_caller', null, null );
			$profile = new TestPackageSelection( 'woocommerce/core-e2e-tests:11.1', TestPackageSelection::COVERAGE_MATCH, null, '11.1.0', '11.1.0' );

			// What env:up hands back: the same directories, by absolute path.
			$used = [ realpath( 'tests' ), realpath( 'other' ), 'woocommerce/core-e2e-tests:11.1' ];
			$this->assertSame( [ realpath( 'other' ), 'woocommerce/core-e2e-tests:11.1' ], $named->with_packages( $used )->to_array( '' )['other_packages'] );
			$this->assertSame( [ './other', realpath( 'tests' ) ], $profile->with_packages( [ './other' ] )->with_packages( $used )->to_array( '11.1.0' )['other_packages'] );
		} finally {
			chdir( $cwd );
			rmdir( $root . '/tests' );
			rmdir( $root . '/other' );
			rmdir( $root );
		}
	}
}
