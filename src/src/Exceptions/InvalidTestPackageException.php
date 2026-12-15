<?php

namespace QIT_CLI\Exceptions;

/**
 * A test package is not valid as it is, for example because its qit-test.json is broken or missing.
 * Running again will not help, so a run that fails on one reports a configuration failure.
 */
class InvalidTestPackageException extends \RuntimeException {
}
