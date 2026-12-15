# Reading test results in CI

QIT adds two objects to its results, so that a script can act on them without searching console text:

- [`outcome`](#outcome): where a run failed, and whether it is safe to start it again
- [`test_package_selection`](#test-package): whether the test package covers the WooCommerce version under test

They are in:

- the output of the `run:*` commands with `--json`, also when the run fails
- `last-run.json` in the QIT directory (`qit qit:dir`), with or without `--json`, for tests that run on your machine or CI runner

They are missing if the command itself could not start, for example because of an unknown option or because QIT could not be reached for its settings. `last-run.json` is removed when a run starts and written when it ends, so it is missing if the process was stopped. `run:performance` and `run:group` do not have these objects yet.

New fields and values can be added. Treat a `coverage` or `rerun_safety` value you do not know as `unknown` or `unconfirmed`.

## Outcome

```json
{
  "error": "Command failed with non-JSON output",
  "output": "Couldn't communicate with QIT Manager servers to record test run.",
  "outcome": {
    "stage": "submission",
    "error_code": "submission_unconfirmed",
    "http_status": 504,
    "rerun_safety": "unconfirmed",
    "report_available": false,
    "wordpress_version": "6.9",
    "woocommerce_version": "11.1.2",
    "php_version": "8.3"
  }
}
```

`stage`, `error_code`, `http_status` and `rerun_safety` are `null` if nothing failed. The exit code and `status` mean the same as before.

| `stage` | `error_code` | Meaning |
|---|---|---|
| `configuration` | `invalid_configuration` | An option, the extension, `qit.json` or a test package is not valid, or QIT has no test package of that name. |
| `download` | `download_failed` | A test package or extension could not be downloaded. |
| `environment` | `environment_failed` | The test environment did not start. |
| `submission` | `submission_not_sent` | The run stopped before QIT was asked to create a test run, or QIT could not be reached. |
| `submission` | `submission_rejected` | QIT turned the request down. |
| `submission` | `submission_unconfirmed` | QIT was asked, but gave no clear answer. |
| `tests` | `tests_failed` | The tests did not pass. For tests run on QIT, this includes a test package that failed while it was setting up. |
| `tests` | `test_setup_failed` | Every test package that failed did so in its `globalSetup` or `setup` commands, so its tests did not run. Only for tests run on this machine. If anything else failed too, such as another package's tests or a teardown, this is `tests_failed`. |
| `tests` | `tests_not_completed` | There was nothing to run, or the tests stopped before they finished. |
| `tests` | `run_cancelled`, `run_hanged` | QIT ended the test run. |
| any | `interrupted` | The command was stopped, for example with Ctrl+C. |
| `result` | `result_not_saved` | The tests ran, but the result could not be sent to QIT. |
| `result` | `result_timed_out` | QIT has the test run, but it did not finish in time. |

`http_status` is the status of the request that failed, if there was one.

| `rerun_safety` | Meaning |
|---|---|
| `safe` | QIT has no test run, so starting again does not create a duplicate. It does not mean that it will work: a 404 stays a 404. |
| `unsafe` | QIT has a test run. Starting again creates another one. Use its ID instead. |
| `unconfirmed` | QIT may have a test run. Check before you start again. |

The ID of the test run is in `test_run_id`, next to `outcome`, whenever it is known. Commands that test locally also print `Test run created with ID: ...` as soon as QIT has the run. Neither contains the link to the report. `report_available` says whether there is one.

The versions are `null` if they are not known, for example because the environment did not start. A run without `--json` also has no number for a version you asked for by name, such as the default `stable` WordPress.

## Test package

`run:activation`, `run:woo-api` and `run:woo-e2e` choose a test package for the WooCommerce version. A passing run can use a package written for another version, so check this before you treat it as proof for the version you asked for.

`test_package_selection` is there for tests that run on your machine or CI runner. It is missing for `run:e2e`, which does not choose a package for you, and with `--extension_set`, where the test runs on QIT.

```json
{
  "test_package_selection": {
    "id": "woocommerce/core-e2e-tests:latest",
    "name": "woocommerce/core-e2e-tests",
    "tag": "latest",
    "coverage": "fallback",
    "reason": "no_package_for_version",
    "requested_woocommerce_version": "11.0.1",
    "resolved_woocommerce_version": "11.0.1",
    "installed_woocommerce_version": "11.0.1",
    "other_packages": []
  }
}
```

### Coverage

| `coverage` | Meaning |
|---|---|
| `match` | The package was published for this WooCommerce version line, such as 11.1 for 11.1.2. |
| `nightly` | WooCommerce has not released this version, so the nightly package was used on purpose. |
| `fallback` | The package was written for a different WooCommerce version. The result does not verify the one you asked for. |
| `unknown` | QIT could not work out whether the package covers the version. Do not read it as a match. |
| `named` | You chose the package with `--test-package`, so QIT did not check its coverage. |

`reason` is `null` for a match. Otherwise it is one of these codes:

| `reason` | `coverage` | Meaning |
|---|---|---|
| `no_package_for_version` | `fallback` | No package is published for this version. |
| `installed_version_differs` | `fallback` | The environment installed a different version line than the package was chosen for. This can happen around a WooCommerce release. |
| `installed_version_unknown` | `unknown` | QIT chose a package for the version you asked for, but could not tell which version the environment installed, for example because it did not start. |
| `unreleased_version` | `nightly` | The version is newer than every published package and is not released yet. |
| `woocommerce_supplied_as_artifact` | `unknown` | WooCommerce came from a ZIP, directory or URL, so its version was not known when the package was chosen. |
| `no_published_versions` | `unknown` | The QIT Manager does not say which versions have a package. |
| `version_not_resolved` | `unknown` | QIT does not know which version the requested name, or `stable` if you named none, stands for. |
| `named_by_caller` | `named` | You chose the package. |

### Versions

| Field | Meaning |
|---|---|
| `requested_woocommerce_version` | What you asked for, such as `11.0.1`, `stable` or `rc`. `null` if you named no version, or if WooCommerce came as an artifact. |
| `resolved_woocommerce_version` | The version it stood for when the package was chosen. `null` if it was not known, for example for `nightly`. |
| `installed_woocommerce_version` | The version the environment installed. If you asked for `stable` or `rc` and the package matched, QIT reads it from WordPress. `null` if it is not known, which is always so for `nightly`. |

### Packages

`id` is the package that `coverage` describes, and `name` and `tag` are its two parts. `tag` is `null` if the package has none, such as a local directory. All three are `null` if you named more than one package.

`other_packages` lists any other test packages in the same run, such as those in the `test_packages` of a `qit.json` profile, or a `qit-test.json` in the working directory. `coverage` says nothing about them, but they count towards the result of the run.

## Example: require a match

This fails unless the tests passed with a package published for the WooCommerce version under test:

```bash
status=0
qit run:woo-e2e my-extension --zip=my-extension.zip --woo=11.0.1 --json > result.json || status=$?

coverage=$(jq -r '.test_package_selection.coverage // "unknown"' result.json)
if [ "$coverage" != "match" ]; then
  echo "The tests do not verify WooCommerce 11.0.1 (coverage: $coverage)."
  [ "$status" -ne 0 ] || status=1
fi
exit "$status"
```

To test on stable WooCommerce as well, run the command again with `--woo=stable` and write to another file. Each file then keeps its own `test_run_id` and versions.
