# Reading test results in CI

`run:activation`, `run:woo-api` and `run:woo-e2e` say which test package they used and how well it covers the WooCommerce version under test. A passing run can use a package written for another version, so check this before you treat it as proof for the version you asked for.

The `test_package_selection` object is in:

- the output of these commands with `--json`
- `last-run.json` in the QIT directory (`qit qit:dir`), with or without `--json`

It is there for runs on your machine or CI runner that got as far as running the tests. It is missing:

- if the run failed earlier, for example because the environment did not start
- for `run:e2e`, which does not choose a package for you
- with `--extension_set`, where the test runs on QIT

In those cases `last-run.json` can still hold an earlier run. Delete it before you start if you are going to read it.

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

## Coverage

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
| `installed_version_unknown` | `unknown` | QIT chose a package for the version you asked for, but could not tell which version the environment installed. |
| `unreleased_version` | `nightly` | The version is newer than every published package and is not released yet. |
| `woocommerce_supplied_as_artifact` | `unknown` | WooCommerce came from a ZIP, directory or URL, so its version was not known when the package was chosen. |
| `no_published_versions` | `unknown` | The QIT Manager does not say which versions have a package. |
| `version_not_resolved` | `unknown` | QIT does not know which version the requested name, or `stable` if you named none, stands for. |
| `named_by_caller` | `named` | You chose the package. |

New values can be added. Treat a value you do not know as `unknown`.

## Versions

| Field | Meaning |
|---|---|
| `requested_woocommerce_version` | What you asked for, such as `11.0.1`, `stable` or `rc`. `null` if you named no version, or if WooCommerce came as an artifact. |
| `resolved_woocommerce_version` | The version it stood for when the package was chosen. `null` if it was not known, for example for `nightly`. |
| `installed_woocommerce_version` | The version the environment installed. If you asked for `stable` or `rc` and the package matched, QIT reads it from WordPress. `null` if it is not known, which is always so for `nightly`. |

## Packages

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
