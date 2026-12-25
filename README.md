# Build

What a plugin's build runs: gives the bundled libraries' strings the plugin's
text domain, writes its `.pot`, and checks that the prefixed autoloader and
the zip are what a customer can load.

Development only. It is a `require-dev` package: Strauss never copies it and
no zip ever holds it.

## What it does

A plugin that bundles the SugarCommerce packages with Strauss has three ways
to ship broken that say nothing at build time:

* The libraries write their strings in `sugarcommerce`. Shipped that way, a
  language pack for the plugin never translates them.
* Composer's classmap generator silently skips a class whose filename does not
  match its name. One typo (`SIgner.php`) removes a class from the build, and
  the first to find out is whoever activates the plugin.
* A name Strauss did not rename stays `SugarCommerce\…`, and with SugarCart
  active finds SugarCart's copy: another plugin's classes, at another version.
* Strauss copies only what its list names, and skips a name it cannot find
  without a word: the plugin ships without a dependency it declares.
* Strauss copies and never deletes. A class a package moved or dropped stays
  in the build from the last run, so the build keeps passing on code no
  release has; and code still naming the old class fatals only when that line
  runs.

Every plugin carried its own copy of the two scripts that catch these, and the
copies had drifted. This is the one copy.

## Features

* Check a plugin's own translations, and compile them for WordPress
* Give the bundled libraries' strings the plugin's text domain, in PHP and in
  scripts, built or not
* Write the plugin's `.pot` from a built copy, library strings included
* Empty the Strauss folder before a build, so it holds this run's copy only
* Check that every package named for Strauss to copy was copied, every file
  the plugin requires is there, and every prefixed type resolves through its
  autoloader
* Check that every class the code names is in the build: the plugin's own
  code against what Strauss wrote, the libraries against each other
* Check an unpacked zip: no development or hidden file, no library text
  domain, no unprefixed `SugarCommerce\` name
* Make a build's copy of Composer's loader fit for Plugin Check

## Installation

```bash
composer require --dev sugarcommerce/build
```

## Quick start

`composer.json`:

```json
"scripts": {
    "prefix": [
        "@setup-strauss",
        "sugar-build clean",
        "@php -d error_reporting=E_ALL^E_DEPRECATED bin/strauss.phar",
        "sugar-build verify"
    ],
    "pot": [
        "@build",
        "sugar-build textdomain pot my-plugin build/my-plugin languages/my-plugin.pot"
    ]
}
```

`verify` checks the folder it is run from, under the folder its composer.json
tells Strauss to write to (`extra.strauss.target_directory`, `vendor-prefixed`
when unset; `--target=` overrides it). The build script installs the
staging copy with `--no-dev`, where this package is absent, so it puts the
working tree's `vendor/bin` on the `PATH` first:

```sh
PATH="$ROOT/vendor/bin:$PATH"
export PATH
```

## Commands

```bash
# Give the library strings under a folder the plugin's domain. PHP by
# tokenizer, scripts built or not; only the domain argument of a gettext call
# changes.
sugar-build textdomain rewrite my-plugin build/my-plugin/vendor-prefixed

# Write each my-plugin-{locale}.po in a folder as the .l10n.php WordPress
# reads, and check them against the my-plugin.pot beside them: a string left
# out, a placeholder lost or made up, a tag not closed, the wrong number of
# plurals, or a file not built since its .po changed.
sugar-build languages build my-plugin languages
sugar-build languages check my-plugin languages

# Put new or changed strings in the .pot and every .po at once, then build:
# [ { "msgid": "Sold out", "in": { "de_DE": "Ausverkauft", "ja": "売り切れ" } } ]
# with msgid_plural, msgctxt and notes where a string has them, a list of forms
# for a plural, or "remove": true.
sugar-build languages put my-plugin languages strings.json

# Exit 1 if a library domain is left.
sugar-build textdomain check build/my-plugin

# Write the plugin's .pot from a built copy, library strings and scripts included.
sugar-build textdomain pot my-plugin build/my-plugin languages/my-plugin.pot

# Empty the folder Strauss writes to, before it writes. Only a folder Strauss
# has built (it holds autoload.php), never the plugin's own src/, vendor/ and
# the like, whatever composer.json says.
sugar-build clean

# The working tree: every file the entry files require is there, every type
# under vendor-prefixed/ resolves through its autoloader, and every class the
# code names is declared in the build.
sugar-build verify

# An unpacked zip: no development file and no hidden one (WordPress.org
# refuses a zip for a single dotfile, however deep), the autoloader present,
# no library text domain and no unprefixed SugarCommerce\ name.
sugar-build verify --dist=/tmp/check/my-plugin

# The same, for a plugin whose runtime is one of the development names: the
# blocks wp-scripts compiles into build/ and the plugin registers from there.
sugar-build verify --dist=/tmp/check/my-plugin --ships=build

# A build's copy of Composer's loader, made fit for Plugin Check: drops
# InstalledVersions and platform_check.php, cuts autoload.php down to the
# lines that load the classes, and puts `defined( 'ABSPATH' ) || exit;` in
# every Composer file that is not namespaced. Run on the staging copy only.
sugar-build loader build/my-plugin/libraries 'My\Plugin'
```

Exit 0 when the build is good, 1 when it is not, 2 for a command that is not
one of these.

## What `verify` leaves alone

* A package that gives Composer no way to find its classes (no `psr-4`,
  `psr-0` or `classmap`) loads them itself: the Freemius SDK from `start.php`,
  Action Scheduler from its entry file. The autoloader is not asked for them.
* A second class in a file whose first one resolves loads with it, and is
  noted rather than failed (stripe-php's `Reason.php` declares two).
* A path in the plugin's own entry files counts when it is built on the
  plugin's folder: `__DIR__ . '/…'`, or a constant the file defines as that
  folder (`plugin_dir_path( __FILE__ )`). A `vendor/` path is a development
  fallback the build deletes, and is not asked for.
* A file its own package loads with `require_once __DIR__ . '/File.php'` is
  not meant to resolve through the autoloader. A type no file requires and no
  autoloader resolves still fails.
* Test files in a package are reported, not failed: that package is missing
  an `export-ignore` rule.
* Names are read with PHP's tokenizer, so comments, docblocks and strings
  never count, and neither do functions, constants or a member named like a
  class (`$this->schema::class`, a method called `use`).
* The plugin's own code is checked under Strauss's prefix and any namespace it
  leaves unprefixed (`exclude_from_prefix.namespaces`). Its `tests/`, `bin/`,
  `build/`, `vendor/` and hidden folders are not shipped code and are skipped,
  and so is whatever its `.distignore` keeps out of the zip.
* The libraries are checked in `vendor/`, before Strauss renames anything,
  against the namespaces of the runtime packages installed. The files a plugin
  keeps out of its copy (`exclude_from_copy.file_patterns`) are skipped: what
  they name was left out on purpose.

## Requirements

* PHP 8.3 or later, with the tokenizer and mbstring extensions
* No WordPress needed: it runs from the command line

## License

GPL-2.0-or-later
