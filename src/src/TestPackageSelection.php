<?php

namespace QIT_CLI;

/**
 * Which test package a run uses, and how well it covers the WooCommerce version under test.
 *
 * Documented for callers in docs/json-results.md.
 */
class TestPackageSelection {
	/** The package was published for the WooCommerce version line under test. */
	public const COVERAGE_MATCH = 'match';

	/** The nightly package was chosen on purpose, for a version WooCommerce has not released. */
	public const COVERAGE_NIGHTLY = 'nightly';

	/** The package was written for a different WooCommerce version. */
	public const COVERAGE_FALLBACK = 'fallback';

	/** Whether the package covers the version could not be worked out. */
	public const COVERAGE_UNKNOWN = 'unknown';

	/** The caller named the package, so its coverage was not checked. */
	public const COVERAGE_NAMED = 'named';

	/** @var string|null */
	private $package;

	/** @var string */
	private $coverage;

	/** @var string|null */
	private $reason;

	/** @var string|null */
	private $requested;

	/** @var string|null */
	private $resolved;

	/** @var array<int,string> */
	private $other_packages;

	/**
	 * @param string|null       $package        The package reference, or null when the caller named several.
	 * @param string            $coverage       One of the COVERAGE_* constants.
	 * @param string|null       $reason         A stable code saying why the coverage is not a match.
	 * @param string|null       $requested      The WooCommerce version or channel asked for, if any.
	 * @param string|null       $resolved       The version that stands for, when known before the run.
	 * @param array<int,string> $other_packages The other test packages the run uses, which this says nothing about.
	 */
	public function __construct( ?string $package, string $coverage, ?string $reason, ?string $requested, ?string $resolved, array $other_packages = [] ) {
		$this->package        = $package;
		$this->coverage       = $coverage;
		$this->reason         = $reason;
		$this->requested      = $requested;
		$this->resolved       = $resolved;
		$this->other_packages = $other_packages;
	}

	/**
	 * @param array<int,string> $packages Every test package the run uses.
	 */
	public function with_packages( array $packages ): self {
		$selection                 = clone $this;
		$listed                    = $this->package === null ? [] : [ $this->package ];
		$selection->other_packages = [];
		foreach ( array_merge( $this->other_packages, $packages ) as $package ) {
			if ( ! self::is_listed( $package, $listed ) ) {
				$listed[]                    = $package;
				$selection->other_packages[] = $package;
			}
		}

		return $selection;
	}

	/**
	 * Whether a package is already listed, perhaps by another path to the same directory.
	 * env:up turns a relative path such as ./tests into an absolute one.
	 *
	 * @param string             $package The package reference or local path.
	 * @param array<int, string> $listed  Those listed so far.
	 */
	private static function is_listed( string $package, array $listed ): bool {
		if ( in_array( $package, $listed, true ) ) {
			return true;
		}

		$directory = is_dir( $package ) ? realpath( $package ) : false;
		if ( $directory === false ) {
			return false;
		}

		foreach ( $listed as $other ) {
			if ( is_dir( $other ) && realpath( $other ) === $directory ) {
				return true;
			}
		}

		return false;
	}

	public function get_package(): ?string {
		return $this->package;
	}

	/** Whether the claim depends on which WooCommerce version the environment installed. */
	public function needs_installed_version(): bool {
		return $this->coverage === self::COVERAGE_MATCH;
	}

	/**
	 * @param string $installed The WooCommerce version the environment installed, if known.
	 *
	 * @return array<string,string|null|array<int,string>>
	 */
	public function to_array( string $installed = '' ): array {
		$coverage = $this->coverage;
		$reason   = $this->reason;

		[ $name, $tag ] = array_pad( explode( ':', (string) $this->package, 2 ), 2, null );

		// The package is chosen before WooCommerce is installed. Around a release, the version
		// installed for "stable" can be a newer one than the Manager knows, so check the match.
		// Without a version number, such as "stable" or "rc" that nobody could read back, it is not one.
		if ( $coverage === self::COVERAGE_MATCH && self::major_minor( $installed ) !== $tag ) {
			$known    = self::major_minor( $installed ) !== null;
			$coverage = $known ? self::COVERAGE_FALLBACK : self::COVERAGE_UNKNOWN;
			$reason   = $known ? 'installed_version_differs' : 'installed_version_unknown';
		}

		return [
			'id'                            => $this->package,
			'name'                          => $this->package === null ? null : $name,
			'tag'                           => $tag,
			'coverage'                      => $coverage,
			'reason'                        => $reason,
			'requested_woocommerce_version' => $this->requested,
			'resolved_woocommerce_version'  => $this->resolved,
			'installed_woocommerce_version' => self::major_minor( $installed ) === null ? null : $installed,
			'other_packages'                => $this->other_packages,
		];
	}

	/** The "11.2" of "11.2.0-rc.1", or null when the string names no version. */
	public static function major_minor( string $version ): ?string {
		if ( preg_match( '/^(\d+)\.(\d+)(?:\D|$)/', trim( $version ), $matches ) !== 1 ) {
			return null;
		}

		return $matches[1] . '.' . $matches[2];
	}
}
