<?php

namespace QIT_CLI;

use QIT_CLI\Exceptions\InvalidTestPackageException;
use QIT_CLI\Exceptions\NetworkErrorException;

/**
 * How far a test run got, and whether it is safe to start it again.
 *
 * The commands say which stage they are in. If the run fails, this works out the rest, so that
 * every way out of a command reports the same thing. Documented in docs/json-results.md.
 */
class RunOutcome {
	public const STAGE_CONFIGURATION = 'configuration';
	public const STAGE_DOWNLOAD      = 'download';
	public const STAGE_ENVIRONMENT   = 'environment';
	public const STAGE_SUBMISSION    = 'submission';
	public const STAGE_TESTS         = 'tests';
	public const STAGE_RESULT        = 'result';

	/** No test run exists, so another attempt cannot duplicate one. */
	public const RERUN_SAFE = 'safe';

	/** A test run exists. Another attempt creates a second one. */
	public const RERUN_UNSAFE = 'unsafe';

	/** The request reached for QIT, but its answer is not known. A test run may exist. */
	public const RERUN_UNCONFIRMED = 'unconfirmed';

	/** Errors from cURL that happen before a request is sent: no proxy, no host, no connection. */
	private const NOT_SENT_CURL_ERRORS = [ 5, 6, 7 ];

	/** Statuses below 500 that do not prove that the request was turned down. */
	private const UNCLEAR_CLIENT_ERRORS = [ 408, 499 ];

	/** @var bool */
	private $active = false;

	/** @var string */
	private $stage = self::STAGE_CONFIGURATION;

	/** @var int|null */
	private $test_run_id;

	/** @var bool Whether a request to create a test run went out and was not answered clearly. */
	private $unconfirmed = false;

	/** @var bool Whether the request to create a test run went out. */
	private $requested = false;

	/** @var bool Whether QIT answered that request with a test run. */
	private $answered = false;

	/** @var array{stage: string, error_code: string, http_status: int|null}|null */
	private $failure;

	/** @var bool */
	private $report_available = false;

	/** @var array<string,string|null> */
	private $versions = [];

	/** @var array<int,array{message: string, http_status: int|null, download: bool}> */
	private $network_failures = [];

	/** @var bool Whether the tests run on QIT instead of on this machine. */
	private $remote = false;

	/** @var array<string,mixed> */
	private $details = [];

	/** @var array<int,\Throwable> The errors of globalSetup or setup commands that failed. */
	private $setup_errors = [];

	/** @var bool Whether a test package failed for another reason than its setup. */
	private $package_failed = false;

	/** Start recording a test run. */
	public function begin( bool $remote = false ): void {
		$this->active           = true;
		$this->remote           = $remote;
		$this->details          = [];
		$this->stage            = self::STAGE_CONFIGURATION;
		$this->test_run_id      = null;
		$this->unconfirmed      = false;
		$this->requested        = false;
		$this->answered         = false;
		$this->failure          = null;
		$this->report_available = false;
		$this->versions         = [];
		$this->network_failures = [];
		$this->setup_errors     = [];
		$this->package_failed   = false;
	}

	/** Forget the recording. The command turned out not to run a test. */
	public function stop(): void {
		$this->begin();
		$this->active = false;
	}

	public function enter( string $stage ): void {
		$this->stage = $stage;
	}

	/** The request that creates the test run is about to be sent. */
	public function request_test_run(): void {
		$this->requested = true;
	}

	/**
	 * QIT has a test run. It can be one that existed before this command started.
	 *
	 * @param int|string $test_run_id
	 */
	public function accept( $test_run_id ): void {
		$this->test_run_id = (int) $test_run_id;
		$this->answered    = $this->requested;
	}

	/**
	 * Remember a failed request, to recognise it if it turns out to be why the run failed.
	 * The error is often passed on as text only, and some failed requests are recovered from.
	 */
	public function note_network_failure( string $message, ?int $http_status, bool $download = false ): void {
		if ( $this->active && trim( $message ) !== '' ) {
			$this->network_failures[] = [
				'message'     => trim( $message ),
				'http_status' => self::http_error( $http_status ),
				'download'    => $download,
			];
		}
	}

	public function set_versions( ?string $wordpress, ?string $woocommerce, ?string $php ): void {
		$this->versions = [
			'wordpress_version'   => self::version( $wordpress ),
			'woocommerce_version' => self::version( $woocommerce ),
			'php_version'         => self::version( $php ),
		];
	}

	public function set_report_available( bool $available ): void {
		$this->report_available = $available;
	}

	/** A test package's globalSetup or setup command failed with this error, so its tests did not run. */
	public function note_setup_failure( \Throwable $error ): void {
		$this->setup_errors[] = $error;
	}

	/**
	 * A test package failed, and the run went on to the next package.
	 *
	 * @param \Throwable|null $error Null if it failed without an error, for example with failed tests that exited with 0.
	 */
	public function note_package_failure( ?\Throwable $error = null ): void {
		if ( ! $this->is_setup_error( $error ) ) {
			$this->package_failed = true;
		}
	}

	/**
	 * The tests ran and did not pass.
	 *
	 * @param string|null $error_code Null for tests run on this machine: they failed to set up if every package that failed did.
	 */
	public function tests_failed( ?string $error_code = null ): void {
		$setup_only = $this->setup_errors !== [] && ! $this->package_failed;

		$this->record( self::STAGE_TESTS, $error_code ?? ( $setup_only ? 'test_setup_failed' : 'tests_failed' ), null );
	}

	/**
	 * The run failed in the current stage. Only the first failure counts.
	 *
	 * @param \Throwable|null $error      What went wrong, if there is an exception for it.
	 * @param string|null     $error_code A more specific code than the stage has by itself.
	 */
	public function fail( ?\Throwable $error = null, ?string $error_code = null ): void {
		if ( ! $this->active || $this->failure !== null ) {
			return;
		}

		$network = $error === null ? null : $this->find_network_failure( $error->getMessage() );
		$status  = $network['http_status'] ?? null;

		if ( $error instanceof NetworkErrorException ) {
			$status = self::http_error( $error->get_http_status() );
		}

		if ( $this->stage === self::STAGE_SUBMISSION && $this->requested && ! $this->answered ) {
			$this->fail_submission( $error, $status, $error_code );

			return;
		}

		if ( $network !== null && $network['download'] ) {
			$this->record( self::STAGE_DOWNLOAD, 'download_failed', $status );

			return;
		}

		// A test package that is not valid, perhaps wrapped by the command that loaded it.
		if ( ! $this->requested && self::is_invalid_test_package( $error ) ) {
			$this->record( self::STAGE_CONFIGURATION, 'invalid_configuration', null );

			return;
		}

		if ( $error instanceof \InvalidArgumentException && ! $this->requested ) {
			$this->record( self::STAGE_CONFIGURATION, 'invalid_configuration', null );

			return;
		}

		$codes = [
			self::STAGE_CONFIGURATION => 'invalid_configuration',
			self::STAGE_ENVIRONMENT   => 'environment_failed',
			self::STAGE_SUBMISSION    => 'submission_not_sent',
			self::STAGE_TESTS         => $this->is_setup_error( $error ) ? 'test_setup_failed' : 'tests_not_completed',
			self::STAGE_RESULT        => 'result_not_saved',
		];

		$this->record( $this->stage, $error_code ?? $codes[ $this->stage ] ?? 'failed', $status );
	}

	public function is_active(): bool {
		return $this->active;
	}

	public function is_remote(): bool {
		return $this->remote;
	}

	/**
	 * Something else to report next to the outcome, however the run ends.
	 *
	 * @param string              $name  The key to report it under.
	 * @param array<string,mixed> $value What to report.
	 */
	public function set_detail( string $name, array $value ): void {
		$this->details[ $name ] = $value;
	}

	public function has_failed(): bool {
		return $this->failure !== null;
	}

	public function get_test_run_id(): ?int {
		return $this->test_run_id;
	}

	/**
	 * @return array<string,string|int|bool|null>
	 */
	public function to_array(): array {
		return [
			'stage'               => $this->failure['stage'] ?? null,
			'error_code'          => $this->failure['error_code'] ?? null,
			'http_status'         => $this->failure['http_status'] ?? null,
			'rerun_safety'        => $this->rerun_safety(),
			'report_available'    => $this->report_available,
			'wordpress_version'   => $this->versions['wordpress_version'] ?? null,
			'woocommerce_version' => $this->versions['woocommerce_version'] ?? null,
			'php_version'         => $this->versions['php_version'] ?? null,
		];
	}

	/**
	 * Add the outcome to a result, if a test run is being recorded.
	 *
	 * @param mixed $result Anything but an array is returned as it is.
	 *
	 * @return mixed
	 */
	public function add_to( $result ) {
		if ( ! $this->active || ! is_array( $result ) ) {
			return $result;
		}

		if ( $this->test_run_id !== null && empty( $result['test_run_id'] ) ) {
			$result['test_run_id'] = $this->test_run_id;
		}

		// An environment can know its versions by name only, such as "stable". QIT's record has the numbers.
		foreach ( [ 'wordpress_version', 'woocommerce_version', 'php_version' ] as $name ) {
			if ( ! isset( $this->versions[ $name ] ) && isset( $result[ $name ] ) && is_string( $result[ $name ] ) ) {
				$this->versions[ $name ] = self::version( $result[ $name ] );
			}
		}

		$result['outcome'] = $this->to_array();

		return $result + $this->details;
	}

	/** Whether the error, or one it wraps, is from a failed globalSetup or setup command. */
	private function is_setup_error( ?\Throwable $error ): bool {
		for ( ; $error !== null; $error = $error->getPrevious() ) {
			if ( in_array( $error, $this->setup_errors, true ) ) {
				return true;
			}
		}

		return false;
	}

	private function rerun_safety(): ?string {
		if ( $this->failure === null ) {
			return null;
		}

		if ( $this->test_run_id !== null ) {
			return self::RERUN_UNSAFE;
		}

		return $this->unconfirmed ? self::RERUN_UNCONFIRMED : self::RERUN_SAFE;
	}

	/** The request to create a test run went out, but no test run came back. */
	private function fail_submission( ?\Throwable $error, ?int $status, ?string $error_code ): void {
		// Whatever the next server answered, the one that redirected may have created the test run.
		if ( $error instanceof NetworkErrorException && $error->was_redirected() ) {
			$this->unconfirmed = true;
			$this->record( self::STAGE_SUBMISSION, 'submission_unconfirmed', $status );

			return;
		}

		if ( $status !== null && $status < 500 && ! in_array( $status, self::UNCLEAR_CLIENT_ERRORS, true ) ) {
			$this->record( self::STAGE_SUBMISSION, $error_code ?? 'submission_rejected', $status );

			return;
		}

		if ( $status === null && $error instanceof NetworkErrorException && in_array( $error->get_curl_error(), self::NOT_SENT_CURL_ERRORS, true ) ) {
			$this->record( self::STAGE_SUBMISSION, 'submission_not_sent', null );

			return;
		}

		$this->unconfirmed = true;
		$this->record( self::STAGE_SUBMISSION, 'submission_unconfirmed', $status );
	}

	private function record( string $stage, string $error_code, ?int $http_status ): void {
		if ( ! $this->active || $this->failure !== null ) {
			return;
		}

		$this->failure = [
			'stage'       => $stage,
			'error_code'  => $error_code,
			'http_status' => $http_status,
		];
	}

	/**
	 * @return array{message: string, http_status: int|null, download: bool}|null
	 */
	private function find_network_failure( string $message ): ?array {
		foreach ( array_reverse( $this->network_failures ) as $failure ) {
			if ( strpos( $message, $failure['message'] ) !== false ) {
				return $failure;
			}
		}

		return null;
	}

	private static function is_invalid_test_package( ?\Throwable $error ): bool {
		for ( $cause = $error; $cause !== null; $cause = $cause->getPrevious() ) {
			if ( $cause instanceof InvalidTestPackageException ) {
				return true;
			}
		}

		return false;
	}

	private static function http_error( ?int $status ): ?int {
		return $status !== null && $status >= 400 ? $status : null;
	}

	/** Channels such as "rc" are not a version the run can be pinned to. */
	private static function version( ?string $version ): ?string {
		return $version !== null && preg_match( '/^\d/', $version ) === 1 ? $version : null;
	}
}
