# SEO regression tests

Run from the repository root using PHP 8.2 or later with the Craft 5 Composer dependencies installed. The persistence suite also needs PDO SQLite and DOM. Each PHP command accepts an optional path to a Composer vendor directory.

```sh
php tests/security.php
php tests/controls.php
php tests/persistence.php
pnpm --dir resources install --frozen-lockfile
pnpm --dir resources test
```

The controls and persistence suites both include the fast security checks. They exercise Craft and Yii classes with in-memory fixtures for application services, permissions, sites and elements. The persistence suite uses real Active Record operations on an isolated SQLite database. It forces failed writes and checks that earlier changes roll back. The JavaScript suite uses Node 22 or later with stubbed editor objects and transport.

The tests do not boot a Craft site. Before a release, the remaining integration checks cover actual Craft control-panel requests, drafts and nested editors, MySQL and PostgreSQL, and Commerce product types when installed.

## Packaged JavaScript

Use the pnpm version pinned in `resources/package.json`. The editor bundles parse5 8.0.0 locally. The settings bundle uses CodeMirror 5.65.16. After editing their sources, regenerate both bundles and maps with esbuild 0.25.12.

```sh
pnpm --dir resources run build:js
pnpm --dir resources test
```

The JavaScript suite compares each shipped bundle and map byte for byte with a fresh in-memory build. The separate field-settings bundle and the stylesheets are outside this build command.
