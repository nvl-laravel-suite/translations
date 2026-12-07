# NVL Translations

Native Laravel 13 translation catalog scanning, editing, import and export. Requires PHP 8.4 and `nvl/core:^7.3`; `nvl/ownership:^7.0` optionally isolates owner copy overrides. Use `nvl/translatable` for localized Eloquent content.
Eloquent actors are reloaded from their class-defined canonical storage before source-workspace policies inspect them. Dirty keys, altered storage, detached actors and unavailable rows reject; caller attributes and loaded relations do not carry policy privileges. These entry points retain their persisted Eloquent-actor requirement; the host policy still decides access. Explicit system actors remain subject to that policy.


## Native API

Inject `Nvl\Translations\Services\TranslationImporter`, `TranslationExporter`, `TranslationScanner`, and `TranslationCatalog`. Every operation takes an explicit persisted `Authenticatable` or `SystemActor` first. Bind `TranslationsAuthorization` to a host policy; the default denies access until a Gate ability is configured, and system actors require an explicit policy binding.

```php
$summary = $importer->import($actor, ['app'], 'both', dryRun: false);
$artifacts = $exporter->export($actor, ['app'], ['en'], 'both', 'generated');
$paths = $artifacts['paths'];
$scan = $scanner->scan($actor);
$page = $catalog->paginate($actor, ['locale' => 'en', 'sort' => ['key']], 25);
$entry = $catalog->update($actor, $entry, ['value' => null, 'expected_revision' => $entry->revision]);
$statistics = $catalog->statistics($actor, ['is_missing' => true]);
$unused = $catalog->unused($actor, ['app'], days: 30);
```

Import and export use configured scope tokens and named destinations, never arbitrary caller paths. Export returns an array summary plus actual artifact paths; a batch can contain multiple PHP and JSON files. Scanning uses configured source roots. Catalog criteria allow `scope_type`, `scope_name`, `locale`, `format`, `group`, `key`, `key_contains`, `search`, `missing_value`, `changed_since_import`, `is_missing`, and `sort`. String fields accept exact strings or lists; `key_contains` matches a literal fragment without regard to letter case; state fields require booleans. Sorts are allowlisted and tied by ID. An entry identifier that is not a UUID is reported as not found.

`TranslationOverrideRepository` provides `get($actor, $key, $locale)`, `set($actor, $key, $locale, $value, $expectedRevision)`, `forget($actor, $key, $locale, $expectedRevision)` and `export($actor, $disk)` inside an admitted native owner context. Exports are private and return owner identity, disk, path, SHA-256 and size. Revision zero creates an override; positive revisions perform conditional changes. Configure literal `ownership.keys` and the optional override model before provider boot. Native adoption accepts reviewed mappings over populated native storage. The global catalog migrations intentionally omit the optional override table: reviewed Ownership adoption creates its captured storage and constraints before activation. Column or pivot override models require host-supplied schema. Running only the catalog migrations does not enable owner override operations.

Every override operation reloads authenticated actors from canonical writer storage before policy evaluation. Override values must be valid UTF-8. Revision-checked updates and deletes lock on the configured model connection and preserve model casts and lifecycle hooks, including rejection and caller rollback.

HTTP controllers, requests, editor projections, select options and frontend types belong to applications. The package publishes no management routes or consumer type metadata. Active HTTP regression fixtures demonstrate application adaptation under `tests/Fixtures` and are excluded from the package archive.

## Installation

```bash
composer require nvl/translations:^7.0
php artisan migrate
```

Configure `config/nvl-translations.php` and choose one migration owner: automatic loading (`migrations.enabled=true`), or published host migrations with automatic loading disabled. CLI workflows use `SystemActor::Background` and require the same explicit host policy as native calls. Source workspace operations are unavailable inside owner or public-site execution.

## File formats

Both native Laravel formats are independent and may be synchronized together or separately:

```text
lang/
├── en/
│   ├── messages.php
│   └── validation.php
├── bg/
│   └── messages.php
├── en.json
└── bg.json
```

- PHP catalogs use locale directories and nested arrays.
- JSON catalogs use one `<locale>.json` object per locale.
- PHP rows retain their group path, such as `messages` or `admin/actions`.
- JSON rows use Laravel's full source string as the key.
- Only valid UTF-8 string or null leaf values are managed. Booleans and numbers are rejected instead of being silently coerced. Nested PHP arrays are flattened and reconstructed, including numeric keys at the top level or inside arrays; empty arrays contain no translation leaves.
- Dots in PHP leaf identities represent nesting. Literal dots or empty strings inside an individual PHP array-key segment are rejected because they cannot be round-tripped without changing the array shape.


## Configure source locations

The application source defaults to Laravel's `lang_path()`, which is the root `lang` directory in Laravel 13:

```php
'paths' => [
    'app' => lang_path(),
    'vendor' => lang_path('vendor'),
],

'module_roots' => [],

'discovery' => [
    'modules' => false,
    'vendor' => false,
],
```

The conventions discovered automatically are:

- `app`
- `module:<ModuleName>` from `Modules/<Module>/lang` or `Modules/<Module>/Resources/lang`
- `vendor:<package>` from `lang/vendor/<package>`

Module and vendor discovery are disabled by default. Mail files remain ordinary application PHP groups (`mail` or `mail/*`), not a second overlapping storage scope.

Use `new Nvl\Translations\Support\TranslationSelection(['app'], 'php', ['mail'])` as the scope argument of `TranslationImporter::import()` or `TranslationExporter::export()`. On the CLI, pass `--scope=app --format=php --group-prefix=mail` to `sync`, `export`, or `prune`. Prefixes are case-sensitive whole groups and include their slash-delimited descendants. Preflight import, missing-entry reconciliation, export and pruning use the same selection.

### Adopt a legacy file catalog

Run the package migrations against empty staging storage first. Use a separate PostgreSQL schema or database connection if legacy and native index names overlap. Keep the legacy catalog quiescent and its integration active during staging.

Call `Nvl\Translations\Services\TranslationCatalogAdopter::plan($actor, $source)` to inspect `translation_entries` and `translation_usages`. The optional source map accepts `connection`, `entries_table`, `usages_table`, and `source_values`. Supply original nullable source values by entry UUID when legacy source hashes disagree with the current catalog values. Resolve reported duplicate identities in the reviewed source before proceeding. JSON null groups become `*` and the legacy `mail` scope maps to `app`.

Pass the reviewed `fingerprint` and the same source map to `apply($actor, $fingerprint, $source)`. If interrupted, retry with the same fingerprint to reconcile and reuse exact committed rows. Call `verify($actor, $fingerprint, $source)` before switching the host integration to the staged catalog. Start a native scan to establish a latest-scan marker for unused reports.

For large catalogs, run `php artisan nvl:adopt translations plan|apply|verify|activate <manifest.json>` with the same source map as JSON. It needs the Core adoption tables (`nvl-core.adoption.migrations.enabled`). Entries are staged before usages in committed batches under the workspace process lock; a failed `apply` resumes with `--run`, and a staged row that drifts from its reviewed baseline blocks the resume. Keep the legacy catalog quiescent until verify and activate pass.

Add explicit module roots before enabling module discovery:

```php
'module_roots' => [
    base_path('Modules'),
],
```

Additional configured file roots become `custom:<name>` scopes:

```php
'custom_scopes' => [
    'shared' => base_path('translations/shared'),
    'frontend' => resource_path('locales'),
],
```

Every configured path must be an absolute local directory. Scope tokens and locale names are validated; HTTP and CLI input is never interpreted as an arbitrary output path.


## Import files into the editable catalog

```bash
php artisan nvl:translations:sync
php artisan nvl:translations:sync --format=php
php artisan nvl:translations:sync --format=json
php artisan nvl:translations:sync --scope=app --scope=custom:shared --format=both
```

Programmatic use:

```php
$result = app(\Nvl\Translations\Services\TranslationImporter::class)->import(
    actor: $actor,
    scopeTokens: ['app'],
    format: 'both',
);
```

The result reports scopes, files, entries, created rows, updated rows, preserved database edits, conflicts, newly missing rows, and warnings.

Import is read-first and mutation-second. With strict mode enabled, a malformed source file stops synchronization before any selected scope changes in the database:

```php
'import' => [
    'fail_on_error' => true,
    'conflict_strategy' => 'fail',
],
```

Conflict strategies:

- `fail` rolls back the selected synchronization and throws a conflict exception, producing a non-zero command exit code.
- `prefer_file` uses the current file value.
- `prefer_database` preserves the editable workspace value.
- `--strategy=interactive` prompts for one of those strategies in an interactive terminal.

Missing configured directories are reported and skipped. A successfully read selected format marks rows absent from that source as missing; parse errors never cause missing markers.

PHP catalog loading is output-buffered: a catalog that emits output is rejected instead of corrupting a console or API response. Each PHP catalog is invalidated in OPcache before it is read, so an import never synchronizes from a compiled copy that predates the current file. Import, scan and export reject any symbolic link below a language, scan, export or backup root. A configured root itself (and its parents) is resolved with `realpath`, so a symlinked deployment directory such as a shared `storage` is accepted.


## Configure output directories

`source` writes back to each scope's configured source directory. Additional output locations are named, trusted maps:

```php
'export_targets' => [
    'source' => [],

    'generated' => [
        'app' => storage_path('translations/generated/app'),
        'custom:shared' => storage_path('translations/generated/shared'),
    ],
],
```

A named target must explicitly map every selected scope. This supports generated directories, deployment staging, frontend handoff directories, or other application-owned locations without accepting filesystem paths from requests.

Named destinations must be distinct from every source scope, the backup directory, and each other. Duplicate discovered scope tokens that point at different roots fail configuration validation.


## Resave files

```bash
php artisan nvl:translations:export --dry-run
php artisan nvl:translations:export --scope=app --format=php --force
php artisan nvl:translations:export --scope=app --format=json --locales=en,bg --force
php artisan nvl:translations:export --scope=app --target=generated --format=both --force
```

Programmatic use:

```php
$result = app(\Nvl\Translations\Services\TranslationExporter::class)->export(
    actor: $actor,
    scopeTokens: ['app'],
    locales: ['en', 'bg'],
    format: 'both',
    target: 'generated',
    prune: false,
);
```

Exports:

- rebuild nested PHP arrays from dot keys;
- sort groups and keys deterministically;
- emit strict PHP files and pretty UTF-8 JSON;
- create missing target directories;
- stage and validate every replacement before changing any target file;
- apply sibling-file atomic replacements as one backed-up batch and restore original contents if a later operation fails;
- preserve existing file permissions when possible;
- leave a file that already holds its exported content in place, without a new backup, and report only files actually written in `files`, `paths` and `TranslationsExported`; `deleted_paths` lists pruned files;
- never write outside the configured scope target.

A non-dry-run export must start outside an existing transaction on the actual `TranslationEntry` connection. The service rejects an ambient catalog transaction before source synchronization, backups or file publication; its immediate filesystem result cannot be undone by a caller’s later database rollback. This applies to source and named destinations. Dry runs may simulate the export inside an ambient transaction and restore their own nested changes without publishing files.

Every export performs a fresh authoritative-source read first, so the actor needs the `synchronize` ability as well as `export` (and `prune` when pruning). Export stops when that read is incomplete, including when best-effort importing is enabled, so an unreadable source file cannot be overwritten from a partial workspace.

Export locale discovery and PHP/JSON catalog reads use the writer connection after synchronization, preventing a lagging replica from replacing current edits with stale values.

Exporting to `source` updates the synchronization hash because the imported source was replaced. Exporting to another named target does not alter source tracking, so a later source import still preserves unexported database edits. Entries that an import or source export leaves unchanged keep their `revision` and `updated_at`, so an open editor's expected revision stays valid.

In the `app` scope `vendor` is the nested vendor-scope directory, never a locale; selecting it as an export or prune locale is rejected.


## Pruning

Pruning is opt-in because it deletes stale translation files:

```bash
php artisan nvl:translations:prune \
    --scope=app \
    --locales=en,bg \
    --format=both \
    --target=generated \
    --dry-run
```

`nvl:translations:prune` (`TranslationExporter::prune()`) only deletes stale files: it never rewrites current files, publishes pending database edits or marks rows synchronized. It runs the same source read as export first and needs the `export`, `prune` and `synchronize` abilities. Deleted files are backed up; the dry run lists every file it would delete. `export --prune` still resaves the selection and prunes in one batch.

Pruning is constrained to the selected configured target, scopes, locales, and formats:

- PHP pruning only considers `.php` files below the selected locale directory.
- JSON pruning only considers the selected `<locale>.json` file.
- Other extensions and unselected locales are untouched.


## Source usage scanning

Configure the application source paths and extensions scanned for literal Laravel translation keys:

```php
'scan' => [
    'paths' => [
        base_path('app'),
        base_path('extensions'),
        resource_path('views'),
        resource_path('js'),
    ],
    'extensions' => ['php', 'blade.php', 'js', 'jsx', 'ts', 'tsx', 'vue'],
    'retention_days' => 30,
    'namespaces' => [
        'content' => 'module:Content',
        'package-ui' => 'vendor:package-ui',
    ],
],
```

```bash
php artisan nvl:translations:scan
php artisan nvl:translations:unused --help
```

Dynamic keys cannot be discovered statically. Preserve them in unused reports with `nvl-translations.scan_allowlist`.

The scanner is intentionally heuristic: it records only configured literal-key call patterns. The package defaults cover Laravel helpers, `Lang::get`, `Lang::choice`, Blade `@lang`/`@choice`, and JavaScript `t`/`$t`, including single- or double-quoted keys that contain the other quote or an escaped one, JavaScript template literals, and a PHP `key:` named argument. Keys are recorded exactly as written, including surrounding whitespace and literal `$`; only a double-quoted PHP string that interpolates (`"Hello $name"`) and a template literal containing `${` are skipped; keys containing a NUL byte are skipped; override `scan.patterns` only with tested regular expressions whose first capture group is the key. A key without a namespace counts as a PHP group key only when it has at least two non-empty dot-separated segments made only of ASCII letters, digits, `_`, `-` and `/`, so `Loading...` and `messages.Welcome back` are JSON usage; list a PHP key outside that rule in `scan_allowlist`. Non-namespaced usages belong to the `app` scope; an unknown namespace is skipped rather than treated as a global usage. Successful scans prune usage history older than `scan.retention_days` when retention is greater than zero.

Each successful scan stores a durable run marker, including zero-hit scans. Latest-scan unused reports therefore do not reuse stale hits, and usage matching keeps PHP and JSON identities separate. Before the first completed scan the report lists every entry and `nvl:translations:unused` says so. Ambiguous namespace names must be resolved explicitly through `scan.namespaces`.

Workspace synchronization uses an atomic cache lock:

```php
'lock' => [
    'seconds' => 300,
    'wait_seconds' => 0,
],
'locks' => [
    'store' => 'redis', // null uses the Core lock store, then the application default
],
```

All application nodes must use the same lock-capable cache store. Size the lock lifetime above the longest expected import, export, or scan. An operation called inside your own open transaction keeps the lock until that transaction commits or rolls back, and later operations on the same connection in that transaction reuse it.


## Operational workflow

The safe database-editing cycle is:

```bash
php artisan nvl:translations:sync --scope=app --format=both
# Edit rows through the management application.
php artisan nvl:translations:export --scope=app --target=source --format=both --force
git diff -- lang
php artisan nvl:translations:sync --scope=app --format=both
```

Review file diffs before committing. Use `--prune` only when the database catalog is intentionally authoritative for the selected destination.

Inspect installation and workspace status without mutation:

```bash
php artisan nvl:translations:status --format=json
php artisan nvl:translations:doctor --strict --format=json
```


## Shared infrastructure options

Set `nvl-translations.locks.store`, or inherit `nvl-core.locks.store` and `cache.default`. Workspace process locking and the doctor's lock check use the selected store; `lock.seconds` and `lock.wait_seconds` retain their operation-specific behavior. Configure the catalog connection with `nvl-translations.connection`; `null` inherits `nvl-core.connection`, then the application default.


## Canonical configuration ownership

Use `nvl-translations` settings in `config/nvl-translations.php` and canonical package environment names. Legacy configuration aliases are removed. Keep logical package/resource IDs unchanged, rebuild configuration caches and restart workers after configuration changes.


## Error codes and events

All recognized package failures implement `Nvl\Support\Contracts\PackageException`; only `RespondableException` opts into safe response metadata. Keep native PHP programmer errors and Laravel/SDK exceptions distinct. The package registers no exception renderer: hosts map its exceptions themselves in `withExceptions`. The base class is `Nvl\Translations\Exceptions\TranslationsException`; its subclasses are `InvalidTranslationInputException`, `StaleTranslationWorkspaceException`, `TranslationConflictException` and `TranslationWorkspaceLockedException`. Request locale is host-owned; diagnostics/previous exceptions are not public copy. Event schemas and source connections are documented in [events](docs/events.md).

The table lists enum discriminators, including any successful codes retained for compatibility. A code is not itself an HTTP status; the throwing exception's `suggestedStatus()` is authoritative, especially legacy/custom constructors. Empty context renders as `{}`; only documented JSON-safe context is presented.

| Code | Suggested status | Public context | Translation key |
| --- | --- | --- | --- |
| `operation_failed` | Exception-defined; see `suggestedStatus()` | Declared safe scalar/array map; otherwise `{}` | `nvl-translations::responsecode.operation_failed` |
| `invalid_translation_input` | 422 | Declared safe scalar/array map; otherwise `{}` | `nvl-translations::responsecode.invalid_translation_input` |
| `stale_translation_workspace` | 409 | Declared safe scalar/array map; otherwise `{}` | `nvl-translations::responsecode.stale_translation_workspace` |
| `translation_sync_conflict` | 409 | Declared safe scalar/array map; otherwise `{}` | `nvl-translations::responsecode.translation_sync_conflict` |
| `translation_workspace_locked` | 423 | Declared safe scalar/array map; otherwise `{}` | `nvl-translations::responsecode.translation_workspace_locked` |
| `updated` | Exception-defined; see `suggestedStatus()` | Declared safe scalar/array map; otherwise `{}` | `nvl-translations::responsecode.updated` |
| `imported` | Exception-defined; see `suggestedStatus()` | Declared safe scalar/array map; otherwise `{}` | `nvl-translations::responsecode.imported` |
| `exported` | Exception-defined; see `suggestedStatus()` | Declared safe scalar/array map; otherwise `{}` | `nvl-translations::responsecode.exported` |
| `scanned` | Exception-defined; see `suggestedStatus()` | Declared safe scalar/array map; otherwise `{}` | `nvl-translations::responsecode.scanned` |



## License

Released under the [MIT License](LICENSE).

Shared [service contracts, model extensions and composition](https://github.com/nvl-laravel-suite/laravel-suite/blob/main/docs/consumer-api.md) apply alongside the package-specific rules above.
