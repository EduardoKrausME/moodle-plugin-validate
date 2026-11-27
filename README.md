# Moodle Plugin Validate

Static PHP validator for Moodle plugin structure, metadata, subplugins, and language strings. It does not bootstrap or install Moodle, so it can run before the heavier `moodle-plugin-ci` installation step.

Every executed validation is printed. Successful checks appear as `OK`; invalid configuration appears as `ERROR` and makes the command return exit code `1`. Advisory architecture checks appear as `WARNING` and do not fail CI.

## Validations

### Project root

The validator checks that the plugin repository contains:

- a license file in the project root: `LICENSE`, `LICENSE.md`, `LICENSE.txt`, `COPYING`, or `COPYING.txt`;
- a README in the project root: `README.md`, `README`, `README.txt`, or `README.rst`;
- `version.php` in the plugin root;
- a valid `$plugin->component`;
- a positive numeric `$plugin->version`.

### Plugin stylesheets

Moodle automatically discovers and includes `styles.css` in the root of each plugin.

- A root-level `style.css` (singular) is an **error**. Rename it to `styles.css`.
- PHP calls to `$PAGE->requires->css()` that explicitly load a plugin's root `styles.css` are **errors**, because Moodle already loads that file.
- The check scans real PHP calls, including multiline calls and `new moodle_url(...)` arguments, without treating comments or quoted PHP examples as executable code.
- Explicitly loading separate CSS assets from subdirectories remains valid, and a plugin is not required to have a stylesheet.

Use `--ignore=css` only when these checks must be intentionally disabled.

### Direct request superglobal access

The `direct_superglobal_access` rule rejects direct PHP access to `$_POST`, `$_GET` and `$_REQUEST` in first-party PHP files, including nested subplugins. Findings are errors and fail CI; this rule cannot be disabled with `--ignore`.

Use Moodle's typed parameter APIs or validate structured data returned by `data_submitted()`. The tokenizer ignores comments and literal string examples, but detects actual variable interpolation, reads and writes. Other superglobals are outside the scope of this rule. Third-party dependency directories and symbolic links are not scanned.

### Language strings

The base language file is validated against Moodle metadata:

| Source | Required language string |
| --- | --- |
| Plugin | `pluginname` |
| `db/subplugins.json` | `subplugintype_<type>` and `subplugintype_<type>_plural` |
| `db/access.php` | `<pluginname>:<capability>` |
| `db/messages.php` | `messageprovider:<provider>` |
| `db/caches.php` | `cachedef_<definition>` |
| `classes/privacy/provider.php` | every literal `privacy:*` key referenced by the provider |
| PHP source | literal `get_string(<key>, <current component>)` calls |

Missing strings fail validation. Required strings with an empty value also fail by default.

The `langquotes` validator enforces single-quoted keys and values in every `lang/<locale>/*.php` file, including `en`, `pt_br`, and additional translations. This is an error (not a warning) and fails CI. The mandatory format is:

```php
$string['key'] = 'value';
```

Double-quoted keys or values, mixed quoting, and non-literal assignments are rejected; comments and text containing example assignments are ignored. The `.chatgpt/scripts/normalize_lang.py` finishing step can rewrite supported one-line assignments in `en` and `pt_br` while preserving their runtime meaning. Use `--check` to validate without modifying files.


`get_string()` validation intentionally checks only calls where both the key and component are literal strings and the component is the plugin currently being validated. One-argument core calls such as `get_string('savechanges')`, calls for other components, and dynamically generated keys are ignored.

Privacy validation reads `classes/privacy/provider.php` statically and validates every unique literal string beginning with `privacy:` against the base language file.

### `db/subplugins.json`

`db/subplugins.json` is optional for a normal Moodle plugin. If it is absent and no nested Moodle plugins are found, that check is reported as `OK`.

If nested Moodle plugins are detected in the repository but `db/subplugins.json` is missing, validation fails.

The canonical file name is exactly:

```text
db/subplugins.json
```

Names such as `db/sub-plugins.json`, `db/sub_plugins.json`, or a root-level `subplugins.json` are reported as errors.

When `db/subplugins.json` exists, the validator checks:

- valid JSON;
- top-level tags are `plugintypes` and/or `subplugintypes`;
- declared tags are non-empty JSON objects;
- no unknown top-level tags are present;
- subplugin type names contain only lowercase letters, numbers, and underscores;
- paths are valid relative paths and do not contain `..`, leading `/`, trailing `/`, or backslashes;
- when both `plugintypes` and `subplugintypes` are declared, both contain the same type keys;
- when both formats are declared, their paths refer to the same location;
- the local directory declared for each subplugin type exists;
- both required language strings exist for every declared subplugin type.

For plugin types whose Moodle root path can be derived directly, the legacy `plugintypes` path is checked exactly against the modern `subplugintypes` path. This currently includes `local`, `mod`, `tool`, and `editor` parent plugins.

Example:

```json
{
  "plugintypes": {
    "recerttask": "local/kopere_recert/recerttask"
  },
  "subplugintypes": {
    "recerttask": "recerttask"
  }
}
```

### Bundled subplugins

Every immediate subdirectory inside a declared subplugin type directory is treated as a bundled subplugin and checked independently.

For example:

```text
recerttask/
├── activitycompletion/
│   └── version.php
├── competency/
│   └── version.php
└── forum/
    └── version.php
```

For `recerttask/activitycompletion`, the expected component is:

```php
$plugin->component = 'recerttask_activitycompletion';
```

The validator checks for every bundled subplugin:

- `version.php` exists;
- `$plugin->component` is exactly `<subplugintype>_<directoryname>`;
- `$plugin->version` is numeric and greater than zero;
- `$plugin->dependencies` explicitly contains the parent plugin component;
- the minimum parent version required by the subplugin is not newer than the parent version bundled in the same repository.

A subplugin may require an older parent version. For example, this is valid when the current parent version is `2026081302`:

```php
$plugin->dependencies = [
    'local_kopere_recert' => 2026081204,
];
```

`ANY_VERSION` is also accepted as a valid explicit dependency.

## AMD modules

The validator checks the plugin AMD module layout without executing JavaScript.

For every JavaScript file under `amd/src/`, the same relative module path must have a compiled `amd/build/*.min.js` file. For example:

```text
amd/src/course/player.js
amd/build/course/player.min.js
```

The validator also rejects any file under `amd/build/` ending in `*.min.min.js`, which normally indicates that an already-minified filename was processed again.

Literal references to the current plugin are checked in:

- PHP calls such as `$PAGE->requires->js_call_amd('local_example/player', 'init')`;
- Mustache `{{#js}}` blocks using RequireJS arrays such as `require(['local_example/player'], ...)`.

References to `core/*` or another plugin component are intentionally ignored because this validator does not bootstrap a complete Moodle installation. A current-plugin reference is accepted when either its source file or compiled build exists; independently, every source file still requires its corresponding compiled build.

## Advisory warnings

Warnings are reported but do not change the successful exit code when there are no errors.

### Legacy AJAX

The validator warns when it finds a PHP endpoint declaring `AJAX_SCRIPT` directly or a jQuery `$.ajax()` call pointing to a PHP endpoint. PHP handlers using `$_FILES` are ignored because multipart upload endpoints may legitimately need a dedicated handler.

### Large HTML fragments in JavaScript

The validator warns when `innerHTML`, jQuery `.html()`, or `insertAdjacentHTML()` receives a literal HTML fragment of at least 200 bytes. The warning suggests moving substantial markup to a Mustache template. Minified JavaScript and `amd/build` output are ignored.

## Static analysis

PHP metadata files are inspected without executing them. The validator does not `require` `access.php`, `messages.php`, `caches.php`, or subplugin `version.php` files.

That means Moodle constants and classes such as these do not need to exist in the validation environment:

```php
CAP_ALLOW
CONTEXT_COURSE
RISK_CONFIG
cache_store::MODE_APPLICATION
```

## Command line

```bash
php bin/moodle-string-validate /path/to/plugin
```

For GitHub annotations:

```bash
php bin/moodle-string-validate /path/to/plugin --format=github
```

For machine-readable structured output:

```bash
php bin/moodle-string-validate /path/to/plugin --format=json
```

The JSON contract is the same structured result exposed by the PHP library. It contains the component, overall status, summary counters, validation groups, and each individual check with status, rule, file, line, key, target, and message.

Options:

```text
--lang=en       Language directory to validate. Default: en
--allow-empty   Do not fail when a required string exists but is empty
--ignore=...    Comma-separated granular checks to ignore (for example: table-prefix)
--format=text   Human-readable output. Default
--format=github GitHub Actions annotations
--format=json   Structured JSON output for integrations
```

Exit codes:

```text
0  No validation errors were found (warnings are allowed)
1  One or more validation errors were found
2  Invalid arguments or runtime error
```

### Mustache URL attributes

The `mustacheurl` rule accepts ordinary escaped interpolation in quoted HTML
`href` and `src` attributes, including mixed literal/variable URLs. Pass a raw
URL to Mustache (for example, `moodle_url::out(false)`) and render it as
`href="{{url}}"`. HTML escaping writes query separators as `&amp;`, which the
HTML parser decodes back to `&` in the attribute value. Percent-encoded
signatures, query parameter order and values are not rewritten by the rule.

Triple braces and ampersand interpolation bypass escaping. In quoted URL
attributes they produce a security warning, because a static template scan
cannot prove whether the producer already escaped the value for that exact
HTML context. Prefer normal escaped interpolation and do not pre-escape it.
Unquoted dynamic URL attributes are errors: HTML escaping alone does not
protect whitespace and other unquoted attribute delimiters. Use quoted
attributes with normal interpolation.

The check recognizes delimiter changes (including Moodle App templates),
ignores comments and raw-text element bodies, and does not treat `data-src`,
`data-href` or Angular bindings as ordinary HTML URL attributes. It is a
static check, not a complete HTML/Mustache parser or security audit:
validate allowed URL schemes and provider origins separately, and do not
assume HTML escaping makes an arbitrary URL safe. Use
`--ignore=mustacheurl` only for explicitly reviewed exceptions.

## PHP library API

Integrations that already run in PHP should not execute the CLI and parse its text output. Load the library and consume the structured result directly:

```php
require '/path/to/moodle-plugin-validate/autoload.php';

use EduardoKraus\MoodleStringValidate\Validator;

$result = (new Validator())->validateResult('/path/to/plugin');
$data = $result->toArray();
```

The returned structure follows this contract:

```json
{
  "schema": 1,
  "component": "local_example",
  "success": false,
  "status": "error",
  "summary": {
    "total": 12,
    "ok": 10,
    "warnings": 1,
    "errors": 1
  },
  "groups": [
    {
      "rule": "version",
      "status": "ok",
      "summary": {
        "total": 3,
        "ok": 3,
        "warnings": 0,
        "errors": 0
      },
      "checks": [
        {
          "status": "ok",
          "rule": "version",
          "file": "version.php",
          "line": 1,
          "key": "",
          "target": "version.php",
          "message": "version.php exists in project root.",
          "explanation": "",
          "howToFix": "",
          "languageString": false
        }
      ]
    }
  ]
}
```

For errors and warnings, structured checks also contain `explanation` and `howToFix`. The first explains why the finding matters in Moodle; the second gives an actionable correction. Successful checks leave both fields empty.

The CLI format is now only a presentation layer over this result: GitHub Actions uses `--format=github`, terminal use can keep `--format=text`, and integrations can use `--format=json` or consume `ValidationResult` directly.

## GitHub Action

```yaml
- name: Validate Moodle plugin
  uses: EduardoKrausME/moodle-string-validate@main
  with:
    plugin: ./plugin
    ignore: table-prefix
```

The `ignore` input accepts a comma-separated list of granular checks. Currently `table-prefix` disables only the plugin table-prefix requirement in `db/install.xml`; the remaining XMLDB validations still run.

After creating a stable `v1` tag, consumers can use:

```yaml
- name: Validate Moodle plugin
  uses: EduardoKrausME/moodle-string-validate@v1
  with:
    plugin: ./plugin
```

For a workflow using `moodle-plugin-ci`, place this validation after PHP setup and before `moodle-plugin-ci install` so metadata problems fail quickly.

## Output example

```text
Moodle Plugin Validate
======================

OK [repository] license file exists in project root: LICENSE.
OK [repository] README file exists in project root: README.md.
OK [version] version.php exists in project root.
OK [version] Plugin component is correctly configured as 'local_kopere_recert'.
OK [version] Plugin version is configured: 2026081302.
OK [pluginname] $string['pluginname']
OK [subplugin] db/subplugins.json exists and contains valid JSON.
OK [subplugin] The 'plugintypes' tag is correctly configured as a non-empty JSON object.
OK [subplugin] The 'subplugintypes' tag is correctly configured as a non-empty JSON object.
OK [subplugin] The 'plugintypes' and 'subplugintypes' tags contain the same type keys.
OK [subplugin] Subplugin type 'recerttask' has matching legacy and modern paths.
OK [subplugin] $string['subplugintype_recerttask']
OK [subplugin] $string['subplugintype_recerttask_plural']
OK [subplugin] Subplugin 'activitycompletion' correctly identifies itself as 'recerttask_activitycompletion'.
OK [subplugin] Subplugin 'recerttask_activitycompletion' declares dependency on parent 'local_kopere_recert'.
OK [subplugin] Subplugin 'recerttask_activitycompletion' parent dependency version 2026081204 is compatible with bundled parent version 2026081302.

15 OK, 0 warnings, 0 errors.
```

## Local development

The validator supports PHP 7.4 and newer, including the PHP runtime used by Moodle 3.10 CI jobs. PHP 8 string helpers and qualified-name token identifiers have compatibility fallbacks on PHP 7.4. There are no required Composer dependencies.

```bash
php tests/run.php
```

Composer is optional. The project includes PSR-4 metadata and a Composer `bin` entry for installations that prefer using it as a development dependency.
