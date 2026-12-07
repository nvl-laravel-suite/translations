<?php

declare(strict_types=1);

namespace Nvl\Translations\Services;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Nvl\Support\Enums\SystemActor;
use Nvl\Support\Events\DomainEventDispatcher;
use Nvl\Translations\Enums\TranslationConflictStrategy;
use Nvl\Translations\Enums\TranslationFormat;
use Nvl\Translations\Enums\TranslationsAbility;
use Nvl\Translations\Enums\TranslationScopeType;
use Nvl\Translations\Enums\TranslationSyncStatus;
use Nvl\Translations\Events\TranslationsImported;
use Nvl\Translations\Exceptions\TranslationConflictException;
use Nvl\Translations\Exceptions\TranslationsException;
use Nvl\Translations\Models\TranslationEntry;
use Nvl\Translations\Support\TranslationConfiguration;
use Nvl\Translations\Support\TranslationIdentity;
use Nvl\Translations\Support\TranslationScope;
use Nvl\Translations\Support\TranslationSelection;
use Nvl\Translations\Support\TranslationValueHash;
use ReflectionObject;
use stdClass;
use Throwable;

/**
 * @api
 *
 * Synchronizes configured PHP and JSON translation files into editable database rows.
 *
 * This stable synchronization boundary owns its database transaction so direct
 * programmatic callers receive the same all-or-nothing guarantees.
 *
 * @phpstan-type TranslationRow array{
 * id:string,
 * identity_hash:string,
 * scope_type:string,
 * scope_name:string,
 * locale:string,
 * format:string,
 * group:string,
 * key:string,
 * value:string|null,
 * source_hash:string,
 * is_missing:bool,
 * last_imported_at:CarbonImmutable,
 * revision:int,
 * sync_status:string,
 * conflict_metadata:string|null,
 * created_at:CarbonImmutable,
 * updated_at:CarbonImmutable
 * }
 * @phpstan-type ParsedScope array{
 * files:int,
 * rows:array<string, TranslationRow>,
 * warnings:list<string>
 * }
 */
final class TranslationImporter
{
    public function __construct(
        private readonly TranslationScopeResolver $scopeResolver,
        private readonly SourceTranslationWorkspace $workspace,
        private readonly TranslationProcessLock $lock,
        private readonly DomainEventDispatcher $domainEvents,
        private readonly TranslationPathGuard $paths,
    ) {}

    /** @param list<string>|TranslationSelection $scopeTokens
     * @return array{scopes:int,files:int,entries:int,created:int,updated:int,preserved:int,conflicts:int,missing:int,warnings:list<string>}
     */
    public function import(Authenticatable|SystemActor $actor, array|TranslationSelection $scopeTokens = [], string $format = 'both', bool $dryRun = false): array
    {
        $result = $this->lock->execute('sync', (new TranslationEntry)->getConnection(), fn (): array => $this->synchronize($actor, $scopeTokens, $format, $dryRun));
        if (! $dryRun) {
            $this->domainEvents->dispatch(new TranslationsImported($result), (new TranslationEntry)->getConnection());
        }

        return $result;
    }

    /**
     * Synchronize under the caller-held workspace lock (export preflight and import only).
     *
     * @internal
     *
     * @param  list<string>|TranslationSelection  $scopeTokens
     * @return array{
     * scopes:int,
     * files:int,
     * entries:int,
     * created:int,
     * updated:int,
     * preserved:int,
     * conflicts:int,
     * missing:int,
     * warnings:list<string>
     * }
     */
    public function synchronize(
        Authenticatable|SystemActor $actor,
        array|TranslationSelection $scopeTokens = [],
        string $format = 'both',
        bool $dryRun = false,
    ): array {
        $this->workspace->authorize($actor, TranslationsAbility::Synchronize);
        $selection = TranslationSelection::resolve($scopeTokens, $format);
        $scopes = $this->scopeResolver->resolveScopes($selection->scopeTokens);
        $summary = [
            'scopes' => count($scopes),
            'files' => 0,
            'entries' => 0,
            'created' => 0,
            'updated' => 0,
            'preserved' => 0,
            'conflicts' => 0,
            'missing' => 0,
            'warnings' => [],
        ];
        $parsedScopes = [];

        foreach ($scopes as $scope) {
            if (! File::isDirectory($scope->path)) {
                $summary['warnings'][] = "Translation source directory [{$scope->path}] does not exist.";

                continue;
            }

            $this->paths->assertTree($scope->path);
            $parsed = $this->readScope($scope, $selection);
            $summary['files'] += $parsed['files'];
            $summary['entries'] += count($parsed['rows']);
            $summary['warnings'] = [...$summary['warnings'], ...$parsed['warnings']];
            $parsedScopes[] = ['scope' => $scope, 'parsed' => $parsed];
        }

        $readWarnings = array_values(array_filter(
            $parsedScopes,
            static fn (array $item): bool => $item['parsed']['warnings'] !== [],
        ));

        if ($readWarnings !== [] && (bool) config('nvl-translations.import.fail_on_error', true)) {
            throw new TranslationsException(
                'Translation import stopped before database synchronization: '.
                implode(' ', array_merge(...array_map(
                    static fn (array $item): array => $item['parsed']['warnings'],
                    $readWarnings,
                ))),
            );
        }

        (new TranslationEntry)->getConnection()->transaction(function () use (
            $parsedScopes,
            $selection,
            $dryRun,
            &$summary,
        ): void {
            foreach ($parsedScopes as $item) {
                /** @var TranslationScope $scope */
                $scope = $item['scope'];
                $parsed = $item['parsed'];
                $sync = $this->syncScope(
                    $scope,
                    $parsed['rows'],
                    $parsed['warnings'] === [],
                    $selection,
                    $dryRun,
                );

                foreach (['created', 'updated', 'preserved', 'conflicts', 'missing'] as $counter) {
                    $summary[$counter] += $sync[$counter];
                }
            }
        });

        return $summary;
    }

    /**
     * @return array{
     *     files:int,
     *     rows:array<string, TranslationRow>,
     *     warnings:list<string>
     * }
     */
    private function readScope(TranslationScope $scope, TranslationSelection $selection): array
    {
        $result = ['files' => 0, 'rows' => [], 'warnings' => []];
        $now = CarbonImmutable::now('UTC');

        if ($selection->includesFormat(TranslationFormat::Php)) {
            $this->readPhpFiles($scope, $selection, $now, $result);
        }

        if ($selection->includesFormat(TranslationFormat::Json)) {
            $this->readJsonFiles($scope, $now, $result);
        }

        return $result;
    }

    /**
     * @param  ParsedScope  $result
     */
    private function readPhpFiles(TranslationScope $scope, TranslationSelection $selection, CarbonImmutable $now, array &$result): void
    {
        foreach (File::directories($scope->path) as $localeDirectory) {
            if (! is_string($localeDirectory)) {
                continue;
            }

            if ($scope->type === TranslationScopeType::App
                && basename($localeDirectory) === 'vendor') {
                continue;
            }

            $localeName = basename($localeDirectory);

            try {
                $locale = $this->paths->locale($localeName);
            } catch (TranslationsException) {
                continue;
            }

            try {
                $safeLocaleDirectory = $this->paths->child($scope->path, $localeName);
            } catch (TranslationsException $exception) {
                $result['warnings'][] = $exception->getMessage();

                continue;
            }

            foreach (File::allFiles($safeLocaleDirectory) as $phpFile) {
                if ($phpFile->getExtension() !== TranslationFormat::Php->value) {
                    continue;
                }

                $normalizedPhpPath = str_replace('\\', '/', $phpFile->getPathname());
                $normalizedLocaleDirectory = rtrim(
                    str_replace('\\', '/', $safeLocaleDirectory),
                    '/',
                );
                $relativePath = Str::after(
                    $normalizedPhpPath,
                    $normalizedLocaleDirectory.'/',
                );
                $group = Str::of($relativePath)->replaceEnd('.php', '')->trim('/')->value();
                if (! $selection->includesGroup($group)) {
                    continue;
                }

                try {
                    $group = $this->paths->group($group);
                    $phpPath = $this->paths->child(
                        $scope->path,
                        $localeName,
                        $relativePath,
                    );
                } catch (TranslationsException $exception) {
                    $result['warnings'][] = $exception->getMessage();

                    continue;
                }

                try {
                    $payload = $this->loadPhpPayload($phpPath);
                } catch (Throwable $exception) {
                    $result['warnings'][] = sprintf('Failed to read %s: %s', $phpPath, $exception->getMessage());

                    continue;
                }

                if (! is_array($payload)) {
                    $result['warnings'][] = sprintf('Skipping %s because it does not return an array.', $phpPath);

                    continue;
                }

                foreach ($this->flattenPhpPayload($payload, $phpPath, $result['warnings']) as $key => $value) {
                    $row = $this->buildRow(
                        $scope,
                        $locale,
                        TranslationFormat::Php,
                        $group,
                        (string) $key,
                        $value,
                        $now,
                    );
                    $result['rows'][$this->rowIdentity($row)] = $row;
                }

                $result['files']++;
            }
        }
    }

    /**
     * @param  ParsedScope  $result
     */
    private function readJsonFiles(TranslationScope $scope, CarbonImmutable $now, array &$result): void
    {
        foreach (File::files($scope->path) as $jsonFile) {
            if ($jsonFile->getExtension() !== TranslationFormat::Json->value) {
                continue;
            }

            try {
                $locale = $this->paths->locale($jsonFile->getFilenameWithoutExtension());
                $jsonPath = $this->paths->child($scope->path, $jsonFile->getFilename());
                $decoded = json_decode((string) File::get($jsonPath), false, 512, JSON_THROW_ON_ERROR);
            } catch (Throwable $exception) {
                $result['warnings'][] = sprintf(
                    'Failed to read JSON translation file %s: %s',
                    $jsonFile->getPathname(),
                    $exception->getMessage(),
                );

                continue;
            }

            if (! $decoded instanceof stdClass) {
                $result['warnings'][] = sprintf(
                    'Skipping %s because it must contain a JSON object.',
                    $jsonPath,
                );

                continue;
            }

            foreach ((new ReflectionObject($decoded))->getProperties() as $property) {
                $key = $property->getName();
                $value = $property->getValue($decoded);

                if (! mb_check_encoding($key, 'UTF-8')) {
                    $result['warnings'][] = "Skipping invalid UTF-8 translation key in [{$jsonPath}].";

                    continue;
                }

                if (str_contains($key, "\0")) {
                    $result['warnings'][] = "Skipping NUL-containing translation key in [{$jsonPath}].";

                    continue;
                }

                $normalized = $this->normalizeValue(
                    $value,
                    $jsonPath,
                    $key,
                    $result['warnings'],
                );

                if ($normalized === false) {
                    continue;
                }

                $row = $this->buildRow(
                    $scope,
                    $locale,
                    TranslationFormat::Json,
                    '*',
                    $key,
                    $normalized,
                    $now,
                );
                $result['rows'][$this->rowIdentity($row)] = $row;
            }

            $result['files']++;
        }
    }

    /**
     * Load one PHP catalog while preventing accidental output from corrupting callers.
     */
    private function loadPhpPayload(string $path): mixed
    {
        // A catalog replaced by an earlier export must not be served from a compiled copy.
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }

        $bufferLevel = ob_get_level();

        if (! ob_start()) {
            throw new TranslationsException("Failed to buffer PHP translation file [{$path}].");
        }

        try {
            $payload = include $path;

            if (ob_get_level() !== $bufferLevel + 1) {
                throw new TranslationsException(
                    "PHP translation file [{$path}] altered output buffering.",
                );
            }

            $output = ob_get_clean();

            if ($output !== '') {
                throw new TranslationsException("PHP translation file [{$path}] emitted output.");
            }

            return $payload;
        } catch (Throwable $exception) {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }

            throw $exception;
        }
    }

    /**
     * Flatten a PHP catalog without silently conflating literal dots with nesting.
     *
     * @param  array<array-key, mixed>  $payload
     * @param  list<string>  $warnings
     * @param  list<string>  $parents
     * @return array<string, string|null>
     */
    private function flattenPhpPayload(
        array $payload,
        string $path,
        array &$warnings,
        array $parents = [],
    ): array {
        $flattened = [];

        foreach ($payload as $segment => $value) {
            $keySegment = (string) $segment;

            if ($keySegment === '' || str_contains($keySegment, '.')) {
                $warnings[] = "Skipping ambiguous PHP translation key segment [{$keySegment}] in [{$path}].";

                continue;
            }

            if (! mb_check_encoding($keySegment, 'UTF-8')) {
                $warnings[] = "Skipping invalid UTF-8 translation key in [{$path}].";

                continue;
            }

            if (str_contains($keySegment, "\0")) {
                $warnings[] = "Skipping NUL-containing translation key in [{$path}].";

                continue;
            }

            $segments = [...$parents, $keySegment];

            if (is_array($value)) {
                foreach ($this->flattenPhpPayload($value, $path, $warnings, $segments) as $key => $nestedValue) {
                    $flattened[$key] = $nestedValue;
                }

                continue;
            }

            $key = implode('.', $segments);
            $normalized = $this->normalizeValue($value, $path, $key, $warnings);

            if ($normalized !== false) {
                $flattened[$key] = $normalized;
            }
        }

        return $flattened;
    }

    /**
     * @param  array<string, TranslationRow>  $rows
     * @return array{created:int,updated:int,preserved:int,conflicts:int,missing:int}
     */
    private function syncScope(
        TranslationScope $scope,
        array $rows,
        bool $completeRead,
        TranslationSelection $selection,
        bool $dryRun,
    ): array {
        return (new TranslationEntry)->getConnection()->transaction(function () use (
            $scope,
            $rows,
            $completeRead,
            $selection,
            $dryRun,
        ): array {
            $existingRows = TranslationEntry::query()
                ->where('scope_type', $scope->type->value)
                ->where('scope_name', $scope->name)
                ->lockForUpdate()
                ->get()
                ->keyBy(fn (TranslationEntry $entry): string => $entry->identity_hash);

            $strategy = TranslationConflictStrategy::tryFrom(TranslationConfiguration::string(
                'nvl-translations.import.conflict_strategy',
                TranslationConflictStrategy::Fail->value,
            )) ?? TranslationConflictStrategy::Fail;

            $created = 0;
            $updated = 0;
            $preserved = 0;
            $conflicts = 0;
            $missing = 0;
            $upserts = [];

            foreach ($rows as $identity => $row) {
                $existing = $existingRows->get($identity);

                if (! $existing instanceof TranslationEntry) {
                    $created++;
                    $upserts[] = $row;

                    continue;
                }

                $databaseChanged = $existing->source_hash !== null
                    && ! hash_equals($existing->source_hash, TranslationValueHash::make($existing->value));
                $fileChanged = $existing->source_hash !== null
                    && ! hash_equals($existing->source_hash, $row['source_hash']);
                $valuesConverged = $existing->value === $row['value'];
                $unknownBaseline = $existing->source_hash === null && $existing->value !== null;
                $row['revision'] = $existing->revision;
                $row['sync_status'] = 'synchronized';
                $row['conflict_metadata'] = null;

                if (! $valuesConverged && (($databaseChanged && $fileChanged) || $unknownBaseline)) {
                    $conflicts++;
                    $row['conflict_metadata'] = json_encode([
                        'database_hash' => TranslationValueHash::make($existing->value),
                        'file_hash' => $row['source_hash'],
                        'detected_at' => CarbonImmutable::now('UTC')->toIso8601String(),
                        'strategy' => $strategy->value,
                    ], JSON_THROW_ON_ERROR);

                    if ($strategy === TranslationConflictStrategy::Fail) {
                        throw TranslationConflictException::forIdentity($scope->token(), $identity);
                    }

                    if ($strategy === TranslationConflictStrategy::PreferDatabase) {
                        $row['value'] = $existing->value;
                        $row['sync_status'] = 'conflict';
                        $preserved++;
                    } else {
                        $row['sync_status'] = 'conflict';
                        $updated++;
                    }

                    $row['revision'] = $existing->revision + 1;
                } elseif ($valuesConverged && ($databaseChanged || $fileChanged)) {
                    $updated++;
                    $row['revision'] = $existing->revision + 1;
                } elseif ($databaseChanged) {
                    $row['value'] = $existing->value;
                    $row['sync_status'] = $existing->sync_status === TranslationSyncStatus::Conflict
                        ? TranslationSyncStatus::Conflict->value
                        : TranslationSyncStatus::Edited->value;
                    $row['conflict_metadata'] = $existing->conflict_metadata === null
                        ? null
                        : json_encode($existing->conflict_metadata, JSON_THROW_ON_ERROR);
                    $preserved++;
                } elseif ($fileChanged
                    || $existing->value !== $row['value']
                    || $existing->is_missing) {
                    $updated++;
                    $row['revision'] = $existing->revision + 1;
                }

                if ($row['revision'] === $existing->revision && $existing->updated_at !== null) {
                    $row['updated_at'] = $existing->updated_at;
                }

                $upserts[] = $row;
            }

            if (! $dryRun) {
                foreach (array_chunk($upserts, 500) as $chunk) {
                    TranslationEntry::query()->upsert(
                        $chunk,
                        ['identity_hash'],
                        [
                            'scope_type',
                            'scope_name',
                            'locale',
                            'format',
                            'group',
                            'key',
                            'value',
                            'source_hash',
                            'is_missing',
                            'last_imported_at',
                            'updated_at',
                            'revision',
                            'sync_status',
                            'conflict_metadata',
                        ],
                    );
                }
            }

            if ($completeRead) {
                $seenIdentities = array_fill_keys(array_keys($rows), true);

                foreach ($existingRows as $entry) {
                    if (! $selection->includes($entry->format, $entry->group)) {
                        continue;
                    }

                    if (isset($seenIdentities[$this->entryIdentity($entry)])) {
                        continue;
                    }

                    if ($entry->is_missing) {
                        continue;
                    }

                    $missing++;

                    if (! $dryRun && $entry->update(['is_missing' => true, 'sync_status' => 'missing']) !== true) {
                        throw new TranslationsException("Translation entry [{$entry->id}] was not marked missing.");
                    }
                }
            }

            return compact('created', 'updated', 'preserved', 'conflicts', 'missing');
        });
    }

    /**
     * @param  list<string>  $warnings
     */
    private function normalizeValue(mixed $value, string $path, string $key, array &$warnings): string|null|false
    {
        if ($value === null || is_string($value)) {
            if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                $warnings[] = "Skipping invalid UTF-8 translation [{$key}] in [{$path}].";

                return false;
            }

            if (is_string($value) && str_contains($value, "\0")) {
                $warnings[] = "Skipping NUL-containing translation [{$key}] in [{$path}].";

                return false;
            }

            return $value;
        }

        if ($value === []) {
            return false;
        }

        $warnings[] = "Skipping non-string translation [{$key}] in [{$path}].";

        return false;
    }

    /**
     * @return TranslationRow
     */
    private function buildRow(
        TranslationScope $scope,
        string $locale,
        TranslationFormat $format,
        string $group,
        string $key,
        ?string $value,
        CarbonImmutable $now,
    ): array {
        return [
            'id' => (string) Str::uuid(),
            'identity_hash' => TranslationIdentity::entry(
                $scope->type->value,
                $scope->name,
                $locale,
                $format->value,
                $group,
                $key,
            ),
            'scope_type' => $scope->type->value,
            'scope_name' => $scope->name,
            'locale' => $locale,
            'format' => $format->value,
            'group' => $group,
            'key' => $key,
            'value' => $value,
            'source_hash' => TranslationValueHash::make($value),
            'is_missing' => false,
            'last_imported_at' => $now,
            'revision' => 1,
            'sync_status' => 'synchronized',
            'conflict_metadata' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * @param  TranslationRow  $row
     */
    private function rowIdentity(array $row): string
    {
        return $row['identity_hash'];
    }

    private function entryIdentity(TranslationEntry $entry): string
    {
        return $entry->identity_hash;
    }
}
