<?php

// Register our 'qit_json' filter.
if ( ! stream_filter_register( 'qit_json', \QIT_JSON_Filter::class ) ) {
	exit( 151 );
}

/**
 * Stream filter that only passes valid JSON, collecting non-JSON for error reporting.
 */
class QIT_JSON_Filter extends \php_user_filter {
	/** The filter parameter for a stream that one command uses to read the output of another. */
	public const INTERNAL = [ 'internal' => true ];

	/** @var string */
	private static $non_json_buffer = '';
	/** @var bool */
	private static $has_json_output = false;
	/** @var bool */
	private static $has_internal_json = false;
	/** @var bool */
	private static $initialized = false;

	/** JSON was written past the filter, so there is nothing left to report. */
	public static function mark_json_output(): void {
		self::$has_json_output = true;
	}

	public function onCreate(): bool {
		if ( ! self::$initialized ) {
			self::$initialized = true;
			register_shutdown_function( [ self::class, 'handle_shutdown' ] );
		}

		return true;
	}

	public function filter( $in, $out, &$consumed, $closing ): int {
		while ( $bucket = stream_bucket_make_writeable( $in ) ) { //phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			if ( null !== json_decode( $bucket->data ) ) {
				// Data is valid JSON, pass it on.
				$consumed += $bucket->datalen;
				stream_bucket_append( $out, $bucket );

				if ( $this->params === self::INTERNAL ) {
					// The caller reads this JSON. It is not the result of the command, and what came before it is settled.
					self::$non_json_buffer   = '';
					self::$has_internal_json = true;
				} else {
					self::$has_json_output = true;
				}
			} else {
				// Not JSON - buffer it
				self::$non_json_buffer .= $bucket->data;
				$consumed              += $bucket->datalen;
			}

			// Optionally log all output, including JSONs and non-jsons to a file.
			if ( ! empty( getenv( 'QIT_NON_JSON_OUTPUT' ) ) ) {
				file_put_contents( getenv( 'QIT_NON_JSON_OUTPUT' ), $bucket->data, FILE_APPEND );
			}
		}

		// No special handling here - we'll handle it in shutdown

		return PSFS_PASS_ON;
	}

	public static function handle_shutdown(): void {
		// Only output error JSON if:
		// 1. We have buffered non-JSON content AND
		// 2. We haven't seen any valid JSON output (indicating a complete failure) AND
		// 3. The command did not get past starting an environment, or its test run failed after that.
		// Not every command that starts an environment has a JSON result of its own.
		// 4. Or, with --json, a run failed before it printed anything, for example on Ctrl+C: it must not end in silence.
		// Without --json, the filter is only on env:up's own output, and the console already says what failed.
		$outcome = \QIT_CLI\App::make( \QIT_CLI\RunOutcome::class );
		$output  = trim( self::$non_json_buffer );
		if ( ! self::$has_json_output && ( $output === '' ? ( \QIT_CLI\App::getVar( 'QIT_JSON_MODE' ) && $outcome->has_failed() ) : ( ! self::$has_internal_json || $outcome->has_failed() ) ) ) {
			// No JSON output but have non-JSON - this is likely an error
			echo json_encode( $outcome->add_to( [
				'error'  => $output === '' ? 'Command failed without output' : 'Command failed with non-JSON output',
				'output' => $output,
			] ) ) . "\n";
		}

		// Reset for next use
		self::$non_json_buffer   = '';
		self::$has_json_output   = false;
		self::$has_internal_json = false;
	}
}
