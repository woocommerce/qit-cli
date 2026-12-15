<?php

namespace QIT_CLI_Tests;

use PHPUnit\Framework\TestCase;
use QIT_CLI\Exceptions\InvalidTestPackageException;
use QIT_CLI\Exceptions\NetworkErrorException;
use QIT_CLI\RunOutcome;

class RunOutcomeTest extends TestCase {
	public function test_adds_nothing_when_no_run_is_recorded(): void {
		$outcome = new RunOutcome();
		$outcome->fail( new \RuntimeException( 'Unrelated command failed.' ) );

		$this->assertSame( [ 'error' => 'x' ], $outcome->add_to( [ 'error' => 'x' ] ) );
	}

	public function test_a_passing_run_has_no_stage_and_no_rerun_advice(): void {
		$outcome = $this->recording( RunOutcome::STAGE_SUBMISSION );
		$outcome->request_test_run();
		$outcome->accept( 42 );
		$outcome->set_versions( '6.9', '11.1.2', '8.3' );
		$outcome->set_report_available( true );

		$this->assertSame( [
			'test_run_id' => 42,
			'outcome'     => [
				'stage'               => null,
				'error_code'          => null,
				'http_status'         => null,
				'rerun_safety'        => null,
				'report_available'    => true,
				'wordpress_version'   => '6.9',
				'woocommerce_version' => '11.1.2',
				'php_version'         => '8.3',
			],
		], $outcome->add_to( [] ) );
	}

	/**
	 * @dataProvider submissions
	 */
	public function test_only_a_clear_answer_makes_a_lost_submission_safe_to_rerun( \Throwable $error, string $code, ?int $status, string $rerun_safety ): void {
		$outcome = $this->recording( RunOutcome::STAGE_SUBMISSION );
		$outcome->request_test_run();
		$outcome->fail( $error );

		$this->assert_outcome( $outcome, 'submission', $code, $status, $rerun_safety );
	}

	/** @return array<string, array<int, mixed>> */
	public function submissions(): array {
		return [
			'turned down'               => [ $this->response( 400 ), 'submission_rejected', 400, 'safe' ],
			'not allowed'               => [ $this->response( 403 ), 'submission_rejected', 403, 'safe' ],
			'too many requests'         => [ $this->response( 429 ), 'submission_rejected', 429, 'safe' ],
			'request timed out'         => [ $this->response( 408 ), 'submission_unconfirmed', 408, 'unconfirmed' ],
			'client closed the request' => [ $this->response( 499 ), 'submission_unconfirmed', 499, 'unconfirmed' ],
			'server error'              => [ $this->response( 500 ), 'submission_unconfirmed', 500, 'unconfirmed' ],
			'gateway timeout'           => [ $this->response( 504 ), 'submission_unconfirmed', 504, 'unconfirmed' ],
			'unexpected success'        => [ $this->response( 202 ), 'submission_unconfirmed', null, 'unconfirmed' ],
			'answer never came'         => [ $this->response( 0, 28 ), 'submission_unconfirmed', null, 'unconfirmed' ],
			'connection dropped'        => [ $this->response( 0, 56 ), 'submission_unconfirmed', null, 'unconfirmed' ],
			'host not found'            => [ $this->response( 0, 6 ), 'submission_not_sent', null, 'safe' ],
			'connection refused'        => [ $this->response( 0, 7 ), 'submission_not_sent', null, 'safe' ],
			'unreadable answer'         => [ new \UnexpectedValueException( 'Bad answer' ), 'submission_unconfirmed', null, 'unconfirmed' ],
			'invalid JSON'              => [ new \JsonException( 'Syntax error' ), 'submission_unconfirmed', null, 'unconfirmed' ],
			'invalid argument'          => [ new \InvalidArgumentException( 'x' ), 'submission_unconfirmed', null, 'unconfirmed' ],
		];
	}

	public function test_a_failure_before_the_request_is_safe_to_rerun(): void {
		$outcome = $this->recording( RunOutcome::STAGE_SUBMISSION );
		$outcome->fail( $this->response( 504 ) );

		$this->assert_outcome( $outcome, 'submission', 'submission_not_sent', 504, 'safe' );
	}

	public function test_an_invalid_option_is_a_configuration_failure(): void {
		$outcome = $this->recording( RunOutcome::STAGE_SUBMISSION );
		$outcome->fail( new \InvalidArgumentException( 'No such option' ) );

		$this->assert_outcome( $outcome, 'configuration', 'invalid_configuration', null, 'safe' );
	}

	public function test_an_invalid_test_package_is_a_configuration_failure_however_it_is_wrapped(): void {
		$outcome = $this->recording( RunOutcome::STAGE_ENVIRONMENT );

		$outcome->fail( new \RuntimeException( 'Failed to prepare test package', 0, new \RuntimeException( 'Invalid', 0, new InvalidTestPackageException( 'Invalid JSON' ) ) ) );

		$this->assertSame( [ 'configuration', 'invalid_configuration', 'safe' ], [ $outcome->to_array()['stage'], $outcome->to_array()['error_code'], $outcome->to_array()['rerun_safety'] ] );
	}

	public function test_a_failed_download_of_a_package_is_not_blamed_on_the_package(): void {
		$outcome = $this->recording( RunOutcome::STAGE_ENVIRONMENT );
		$outcome->note_network_failure( 'HTTP 503', 503, true );

		$outcome->fail( new InvalidTestPackageException( 'Failed to prepare test package: HTTP 503' ) );

		$this->assertSame( 'download_failed', $outcome->to_array()['error_code'] );
	}

	public function test_a_failed_download_is_recognised_in_a_wrapped_message(): void {
		$outcome = $this->recording( RunOutcome::STAGE_ENVIRONMENT );
		$outcome->note_network_failure( 'Download failed: HTTP 504 for a', 504, true );
		$outcome->fail( new \RuntimeException( "Failed to prepare test package 'a': Download failed: HTTP 504 for a" ) );

		$this->assert_outcome( $outcome, 'download', 'download_failed', 504, 'safe' );
	}

	public function test_a_download_the_run_recovered_from_is_not_blamed(): void {
		$outcome = $this->recording( RunOutcome::STAGE_ENVIRONMENT );
		$outcome->note_network_failure( 'Download failed: HTTP 504 for a', 504, true );
		$outcome->note_network_failure( '', 500, true );
		$outcome->fail( new \RuntimeException( 'Docker is not running.' ) );

		$this->assert_outcome( $outcome, 'environment', 'environment_failed', null, 'safe' );
	}

	public function test_a_failed_request_while_starting_the_environment_keeps_its_status(): void {
		$outcome = $this->recording( RunOutcome::STAGE_ENVIRONMENT );
		$outcome->note_network_failure( 'Service unavailable', 503 );
		$outcome->fail( new \RuntimeException( 'Could not resolve: Service unavailable' ) );

		$this->assert_outcome( $outcome, 'environment', 'environment_failed', 503, 'safe' );
	}

	/**
	 * @dataProvider stages_with_a_run
	 */
	public function test_a_run_that_exists_is_never_safe_to_rerun( string $stage, string $code ): void {
		$outcome = $this->recording( $stage );
		$outcome->request_test_run();
		$outcome->accept( '42' );
		$outcome->fail( new \RuntimeException( 'x' ) );

		$this->assert_outcome( $outcome, $stage, $code, null, 'unsafe' );
		$this->assertSame( 42, $outcome->add_to( [] )['test_run_id'] );
	}

	/** @return array<int, array<int, string>> */
	public function stages_with_a_run(): array {
		return [
			[ 'submission', 'submission_not_sent' ], // After the answer, before the tests.
			[ 'tests', 'tests_not_completed' ],
			[ 'result', 'result_not_saved' ],
		];
	}

	/**
	 * @dataProvider setup_failures
	 */
	public function test_a_failed_setup_is_told_apart_from_failed_tests( callable $run, string $expected ): void {
		$outcome = $this->recording( 'tests' );
		$run( $outcome, new \RuntimeException( 'Host command failed: exit 7' ) );

		$this->assertSame( [ 'tests', $expected ], [ $outcome->to_array()['stage'], $outcome->to_array()['error_code'] ] );
	}

	/** @return array<string, array{callable, string}> */
	public function setup_failures(): array {
		$setup_failed = static function ( RunOutcome $outcome, \Throwable $setup ): void {
			$outcome->note_setup_failure( $setup );
			$outcome->note_package_failure( $setup );
		};

		return [
			'only a setup failed'                     => [
				static function ( RunOutcome $outcome, \Throwable $setup ) use ( $setup_failed ): void {
					$setup_failed( $outcome, $setup );
					$outcome->tests_failed();
				},
				'test_setup_failed',
			],
			'a setup and the tests of another failed' => [
				static function ( RunOutcome $outcome, \Throwable $setup ) use ( $setup_failed ): void {
					$setup_failed( $outcome, $setup );
					$outcome->note_package_failure( new \RuntimeException( '3 tests failed' ) );
					$outcome->tests_failed();
				},
				'tests_failed',
			],
			'only tests failed'                       => [
				static function ( RunOutcome $outcome ): void {
					$outcome->note_package_failure( new \RuntimeException( '3 tests failed' ) );
					$outcome->tests_failed();
				},
				'tests_failed',
			],
			'a globalSetup error is thrown'           => [
				static function ( RunOutcome $outcome, \Throwable $setup ): void {
					$outcome->note_setup_failure( $setup );
					$outcome->fail( new \RuntimeException( 'Could not run the tests', 0, $setup ) );
				},
				'test_setup_failed',
			],
			'the site was not restored after a setup' => [
				static function ( RunOutcome $outcome, \Throwable $setup ) use ( $setup_failed ): void {
					$setup_failed( $outcome, $setup );
					$outcome->fail();
				},
				'tests_not_completed',
			],
			'another error after a setup'             => [
				static function ( RunOutcome $outcome, \Throwable $setup ) use ( $setup_failed ): void {
					$setup_failed( $outcome, $setup );
					$outcome->fail( new \RuntimeException( 'Manifest not loaded' ) );
				},
				'tests_not_completed',
			],
			'QIT gave its own code'                   => [
				static function ( RunOutcome $outcome, \Throwable $setup ) use ( $setup_failed ): void {
					$setup_failed( $outcome, $setup );
					$outcome->tests_failed( 'run_cancelled' );
				},
				'run_cancelled',
			],
		];
	}

	public function test_a_failed_setup_is_forgotten_by_the_next_run(): void {
		$outcome = $this->recording( 'tests' );
		$outcome->note_setup_failure( new \RuntimeException( 'x' ) );
		$outcome->begin();
		$outcome->enter( 'tests' );
		$outcome->tests_failed();

		$this->assertSame( 'tests_failed', $outcome->to_array()['error_code'] );
	}

	public function test_a_more_specific_code_is_kept(): void {
		$outcome = $this->recording( RunOutcome::STAGE_RESULT );
		$outcome->accept( 42 );
		$outcome->fail( null, 'result_timed_out' );

		$this->assert_outcome( $outcome, 'result', 'result_timed_out', null, 'unsafe' );
	}

	public function test_a_stopped_recording_reports_nothing(): void {
		$outcome = $this->recording( RunOutcome::STAGE_TESTS );
		$outcome->tests_failed();
		$outcome->stop();

		$this->assertFalse( $outcome->has_failed() );
		$this->assertSame( [], $outcome->add_to( [] ) );
	}

	public function test_the_first_failure_counts(): void {
		$outcome = $this->recording( RunOutcome::STAGE_TESTS );
		$outcome->tests_failed();
		$outcome->enter( RunOutcome::STAGE_RESULT );
		$outcome->fail( new \RuntimeException( 'x' ) );

		$this->assertSame( 'tests_failed', $outcome->to_array()['error_code'] );
	}

	public function test_a_new_recording_forgets_the_last_one(): void {
		$outcome = $this->recording( RunOutcome::STAGE_TESTS );
		$outcome->accept( 42 );
		$outcome->set_detail( 'x', [ 'y' => 1 ] );
		$outcome->set_report_available( true );
		$outcome->set_versions( '6.9', '11.1.2', '8.3' );
		$outcome->tests_failed();
		$outcome->begin();

		$fresh = new RunOutcome();
		$fresh->begin();
		$this->assertSame( $fresh->add_to( [] ), $outcome->add_to( [] ) );
	}

	public function test_channels_are_not_reported_as_versions(): void {
		$outcome = $this->recording( RunOutcome::STAGE_TESTS );
		$outcome->set_versions( 'rc', 'undefined', '' );

		$this->assertNull( $outcome->to_array()['wordpress_version'] );
		$this->assertNull( $outcome->to_array()['woocommerce_version'] );
		$this->assertNull( $outcome->to_array()['php_version'] );
	}

	public function test_takes_missing_versions_from_the_record(): void {
		$outcome = $this->recording( RunOutcome::STAGE_TESTS );
		$outcome->set_versions( 'stable', '11.1.2', '8.3' );
		$outcome->add_to( [ 'wordpress_version' => '7.2', 'woocommerce_version' => '11.0.0', 'php_version' => null ] );

		// Also for what is saved after the record was read.
		$saved = $outcome->add_to( [] )['outcome'];
		$this->assertSame( [ '7.2', '11.1.2', '8.3' ], [ $saved['wordpress_version'], $saved['woocommerce_version'], $saved['php_version'] ] );
	}

	public function test_keeps_what_the_result_already_says(): void {
		$outcome = $this->recording( RunOutcome::STAGE_TESTS );
		$outcome->accept( 42 );
		$outcome->set_detail( 'selection', [ 'from' => 'detail' ] );

		$result = $outcome->add_to( [ 'test_run_id' => 7, 'selection' => [ 'from' => 'result' ] ] );

		$this->assertSame( 7, $result['test_run_id'] );
		$this->assertSame( [ 'from' => 'result' ], $result['selection'] );
		$this->assertNull( $outcome->add_to( null ) );
	}

	private function recording( string $stage ): RunOutcome {
		$outcome = new RunOutcome();
		$outcome->begin();
		$outcome->enter( $stage );

		return $outcome;
	}

	private function response( int $status, int $curl_error = 0 ): NetworkErrorException {
		return NetworkErrorException::from_response( 'Request failed', $status, $curl_error );
	}

	private function assert_outcome( RunOutcome $outcome, string $stage, string $code, ?int $status, string $rerun_safety ): void {
		$result = $outcome->to_array();
		$this->assertSame( [ $stage, $code, $status, $rerun_safety ], [ $result['stage'], $result['error_code'], $result['http_status'], $result['rerun_safety'] ] );
	}
}
