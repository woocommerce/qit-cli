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
}
