<?php

namespace QIT_CLI\Exceptions;

class NetworkErrorException extends \Exception {
	/** @var int|null */
	private $http_status;

	/** @var int */
	private $curl_error = 0;

	/** @var int */
	private $redirects = 0;

	/**
	 * The status is kept apart from the exception code, which some commands use as their exit code.
	 *
	 * @param string $message     The error message.
	 * @param int    $http_status The HTTP status of the response, or 0 if there was none.
	 * @param int    $curl_error  The cURL error number, or 0 if there was no error.
	 * @param int    $code        The exception code.
	 * @param int    $redirects   How many redirects were followed: the first server got the request.
	 */
	public static function from_response( string $message, int $http_status, int $curl_error, int $code = 0, int $redirects = 0 ): self {
		$exception = new self( $message, $code );

		$exception->http_status = $http_status > 0 ? $http_status : null;
		$exception->curl_error  = $curl_error;
		$exception->redirects   = $redirects;

		return $exception;
	}

	public function get_http_status(): ?int {
		return $this->http_status;
	}

	public function get_curl_error(): int {
		return $this->curl_error;
	}

	public function was_redirected(): bool {
		return $this->redirects > 0;
	}
}
