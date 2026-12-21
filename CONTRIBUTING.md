# Contributing

Install dependencies and run the checks:

```bash
composer install
tests/tools/patch-leaf.sh
tests/tools/fetch-pam-runtime.sh
composer verify
tests/tools/e2e.sh
```

The worker tests and the end-to-end test need `pam` on the `PATH` (or
`PAM_BINARY`); without it, the worker tests are skipped. Before installing
dependencies, inspect `composer.json` and run `composer install --dry-run`.

Changes to request isolation, output buffering or error handling must come
with a regression test that fails without them. Performance claims must use the
same application, PHP version, worker count, response bytes and hardware for
every runtime compared.

File reproducible defects in the main PAM issue tracker, and report
vulnerabilities through private GitHub Security Advisories.
