<?php

declare(strict_types=1);

namespace Nvl\Translations\Services;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\File;
use Nvl\Support\Enums\SystemActor;
use Nvl\Support\Events\DomainEventDispatcher;
use Nvl\Translations\Enums\TranslationFormat;
use Nvl\Translations\Enums\TranslationsAbility;
use Nvl\Translations\Enums\TranslationScopeType;
use Nvl\Translations\Enums\TranslationSyncStatus;
use Nvl\Translations\Events\TranslationsExported;
use Nvl\Translations\Exceptions\InvalidTranslationInputException;
use Nvl\Translations\Exceptions\TranslationsException;
use Nvl\Translations\Models\TranslationEntry;
use Nvl\Translations\Support\TranslationScope;
use Nvl\Translations\Support\TranslationSelection;
use Nvl\Translations\Support\TranslationValueHash;

/**
 * @api
 *
 * Resaves editable database translation rows as configured PHP or JSON files.
 *
 * Source synchronization owns a short database transaction after the durable
 * file batch because each row requires its value-specific source hash.
 *
 * @phpstan-type ArtifactWrite array{path:string,content:string,target_root:string}
 * @phpstan-type ArtifactDelete array{path:string,target_root:string}
 * @phpstan-type ExportResult array{scopes:int,locales:int,files:int,deleted:int,target:string,paths:list<string>,deleted_paths:list<string>}
 * @phpstan-type CompiledArtifacts array{
 * deleted:int,
 * writes:list<ArtifactWrite>,
 * deletes:list<ArtifactDelete>,
 * rows:Collection<int, TranslationEntry>
 * }
 */
final class TranslationExporter
{
    public function __construct(
        private readonly TranslationScopeResolver $scopeResolver,
        private readonly TranslationImporter $importer,
        private readonly SourceTranslationWorkspace $workspace,
        private readonly TranslationProcessLock $lock,
        private readonly DomainEventDispatcher $domainEvents,
        private readonly TranslationPathGuard $paths,
        private readonly TranslationArtifactWriter $artifactWriter,
    ) {}

    /**
     * Resave the selection, optionally deleting stale artifacts in the same batch.
     *
     * Every export first synchronizes the authoritative source files into the catalog, so the actor needs the
     * `synchronize` ability in addition to `export` (and `prune` when pruning).
     *
     * @param  list<string>|TranslationSelection  $scopeTokens
     * @param  list<string>|null  $locales
     * @return ExportResult
     */
    public function export(Authenticatable|SystemActor $actor, array|TranslationSelection $scopeTokens = [], ?array $locales = null, string $format = 'both', string $target = 'source', bool $prune = false, bool $dryRun = false): array
    {
        $this->workspace->authorize($actor, TranslationsAbility::Export);
        if ($prune) {
            $this->workspace->authorize($actor, TranslationsAbility::Prune);
        }

        return $this->run($actor, $scopeTokens, $locales, $format, $target, $prune, true, $dryRun);
    }

    /**
     * Delete stale artifacts of the selection without rewriting current files or changing row sync state.
     *
     * The same source synchronization as export runs first, so a source file that was never imported is not
     * treated as stale. Requires the `export`, `prune` and `synchronize` abilities.
     *
     * @param  list<string>|TranslationSelection  $scopeTokens
     * @param  list<string>|null  $locales
     * @return ExportResult
     */
    public function prune(Authenticatable|SystemActor $actor, array|TranslationSelection $scopeTokens = [], ?array $locales = null, string $format = 'both', string $target = 'source', bool $dryRun = false): array
    {
        $this->workspace->authorize($actor, TranslationsAbility::Export);
        $this->workspace->authorize($actor, TranslationsAbility::Prune);

        return $this->run($actor, $scopeTokens, $locales, $format, $target, true, false, $dryRun);
    }

    /**
     * @param  list<string>|TranslationSelection  $scopeTokens
     * @param  list<string>|null  $locales
     * @return ExportResult
     */
    private function run(Authenticatable|SystemActor $actor, array|TranslationSelection $scopeTokens, ?array $locales, string $format, string $target, bool $prune, bool $resave, bool $dryRun): array
    {
        if (! $dryRun && (new TranslationEntry)->getConnection()->transactionLevel() !== 0) {
            throw new TranslationsException('Translation export must start outside an existing catalog database transaction.');
        }
        $selection = TranslationSelection::resolve($scopeTokens, $format);
        $result = $this->lock->execute('export', (new TranslationEntry)->getConnection(), function () use ($actor, $selection, $locales, $target, $prune, $resave, $dryRun): array {
            $connection = (new TranslationEntry)->getConnection();
            if ($dryRun) {
                $connection->beginTransaction();
            }
            try {
                $import = $this->importer->synchronize($actor, $selection);
                if ($import['warnings'] !== []) {
                    throw new TranslationsException('Translation export stopped because the authoritative source read was incomplete: '.implode(' ', $import['warnings']));
                }

                return $this->write($selection, $locales, $target, $prune, $dryRun, $resave);
            } finally {
                if ($dryRun) {
                    $connection->rollBack();
                }
            }
        });
        if (! $dryRun) {
            $this->domainEvents->dispatch(new TranslationsExported($result), (new TranslationEntry)->getConnection());
        }

        return $result;
    }

    /**
     * Export selected scopes and formats to a configured named destination.
     *
     * Only files whose content changes are written and reported; without $resave only stale files are deleted.
     *
     * @param  list<string>|null  $locales
     * @return ExportResult
     */
    private function write(
        TranslationSelection $selection,
        ?array $locales,
        string $target,
        bool $prune,
        bool $dryRun,
        bool $resave = true,
    ): array {
        $scopes = $this->scopeResolver->resolveScopes($selection->scopeTokens);
        $targetRoots = $this->scopeResolver->resolveExportPaths($scopes, $target);
        foreach ($targetRoots as $targetRoot) {
            $this->paths->assertTree($targetRoot);
        }
        $selectedLocales = $this->normalizeLocales($locales);
        $filesDeleted = 0;
        $localesTouched = [];
        $synchronizeSource = $resave && (trim($target) === '' || trim($target) === 'source');
        $writes = [];
        $deletes = [];
        $rowsToSynchronize = new Collection;

        foreach ($scopes as $scope) {
            $targetRoot = $targetRoots[$scope->token()];
            $scopeLocales = $this->resolveLocalesForScope($scope, $selectedLocales, $selection);

            foreach ($scopeLocales as $locale) {
                if ($scope->type === TranslationScopeType::App && strtolower($locale) === 'vendor') {
                    throw new InvalidTranslationInputException(
                        'The application scope reserves [vendor] for vendor scopes; it is not a locale.',
                    );
                }

                $localesTouched[$scope->token().'|'.$locale] = true;

                if ($selection->includesFormat(TranslationFormat::Php)) {
                    $php = $this->exportPhpForScopeLocale(
                        $scope,
                        $targetRoot,
                        $locale,
                        $selection,
                        $prune,
                        $synchronizeSource,
                    );
                    $filesDeleted += $php['deleted'];
                    $writes = [...$writes, ...$php['writes']];
                    $deletes = [...$deletes, ...$php['deletes']];
                    $rowsToSynchronize = $rowsToSynchronize->merge($php['rows']);
                }

                if ($selection->includesFormat(TranslationFormat::Json)) {
                    $json = $this->exportJsonForScopeLocale(
                        $scope,
                        $targetRoot,
                        $locale,
                        $prune,
                        $synchronizeSource,
                    );
                    $filesDeleted += $json['deleted'];
                    $writes = [...$writes, ...$json['writes']];
                    $deletes = [...$deletes, ...$json['deletes']];
                    $rowsToSynchronize = $rowsToSynchronize->merge($json['rows']);
                }
            }
        }

        if (! $resave) {
            $writes = [];
        }

        $this->artifactWriter->validatePlan($writes, $deletes);
        $writes = $this->artifactWriter->changedWrites($writes);

        if (! $dryRun) {
            $this->artifactWriter->apply($writes, $deletes);

            if ($synchronizeSource) {
                $this->markSynchronized($rowsToSynchronize);
            }
        }

        return [
            'scopes' => count($scopes),
            'locales' => count($localesTouched),
            'files' => count($writes),
            'deleted' => $filesDeleted,
            'target' => trim($target) === '' ? 'source' : trim($target),
            'paths' => array_column($writes, 'path'),
            'deleted_paths' => array_column($deletes, 'path'),
        ];
    }

    /**
     * @param  list<string>|null  $selectedLocales
     * @return list<string>
     */
    private function resolveLocalesForScope(TranslationScope $scope, ?array $selectedLocales, TranslationSelection $selection): array
    {
        if ($selectedLocales !== null) {
            return $selectedLocales;
        }

        $query = TranslationEntry::query()->useWritePdo()
            ->where('scope_type', $scope->type->value)
            ->where('scope_name', $scope->name)
            ->orderBy('locale')
            ->distinct();
        $locales = $selection->hasGroupPrefixes()
            ? $query->where('format', TranslationFormat::Php->value)->get(['locale', 'group'])
                ->filter(static fn (TranslationEntry $entry): bool => $selection->includesGroup($entry->group))->pluck('locale')
            : $query->pluck('locale');

        $resolved = $locales
            ->filter(static fn (mixed $value): bool => is_string($value) && $value !== '')
            ->map(fn (string $locale): string => $this->paths->locale($locale))
            ->uniqueStrict()
            ->values()
            ->all();

        return array_values($resolved);
    }

    /**
     * @return CompiledArtifacts
     */
    private function exportPhpForScopeLocale(
        TranslationScope $scope,
        string $targetRoot,
        string $locale,
        TranslationSelection $selection,
        bool $prune,
        bool $synchronizeSource,
    ): array {
        $query = TranslationEntry::query()->useWritePdo()
            ->where('scope_type', $scope->type->value)
            ->where('scope_name', $scope->name)
            ->where('locale', $locale)
            ->where('format', TranslationFormat::Php->value)
            ->where('is_missing', false)
            ->where('group', '!=', '*')
            ->orderBy('group')
            ->orderBy('key');

        $rows = $query->get(['id', 'group', 'key', 'value', 'source_hash', 'sync_status']);
        $grouped = [];

        foreach ($rows as $row) {
            if (! $selection->includesGroup($row->group)) {
                continue;
            }

            $group = $this->paths->group($row->group);
            $grouped[$group] ??= ['payload' => [], 'rows' => []];
            $this->undotSet($grouped[$group]['payload'], $row->key, $row->value);
            $grouped[$group]['rows'][] = $row;
        }

        $expectedPaths = [];
        $writes = [];
        $rowsToSynchronize = new Collection;

        foreach ($grouped as $group => $groupData) {
            $payload = $groupData['payload'];
            $this->sortRecursively($payload);
            $targetPath = $this->paths->child($targetRoot, $locale, $group.'.php');
            $writes[] = [
                'path' => $targetPath,
                'content' => $this->renderPhpFile($payload),
                'target_root' => $targetRoot,
            ];
            $expectedPaths[$this->normalizedPath($targetPath)] = true;
            if ($synchronizeSource) {
                $rowsToSynchronize = $rowsToSynchronize->merge($groupData['rows']);
            }
        }

        $deletes = $prune
            ? $this->prunePhpFiles($targetRoot, $locale, $expectedPaths, $selection)
            : [];

        return [
            'deleted' => count($deletes),
            'writes' => $writes,
            'deletes' => $deletes,
            'rows' => $rowsToSynchronize,
        ];
    }

    /**
     * @return CompiledArtifacts
     */
    private function exportJsonForScopeLocale(
        TranslationScope $scope,
        string $targetRoot,
        string $locale,
        bool $prune,
        bool $synchronizeSource,
    ): array {
        $rows = TranslationEntry::query()->useWritePdo()
            ->where('scope_type', $scope->type->value)
            ->where('scope_name', $scope->name)
            ->where('locale', $locale)
            ->where('format', TranslationFormat::Json->value)
            ->where('is_missing', false)
            ->orderBy('key')
            ->get(['id', 'key', 'value', 'source_hash', 'sync_status']);

        $targetPath = $this->paths->child($targetRoot, $locale.'.json');

        if ($rows->isEmpty()) {
            if ($prune && File::exists($targetPath)) {
                return [
                    'deleted' => 1,
                    'writes' => [],
                    'deletes' => [[
                        'path' => $targetPath,
                        'target_root' => $targetRoot,
                    ]],
                    'rows' => new Collection,
                ];
            }

            return [
                'deleted' => 0,
                'writes' => [],
                'deletes' => [],
                'rows' => new Collection,
            ];
        }

        $payload = [];
        foreach ($rows as $row) {
            $payload[$row->key] = $row->value;
        }
        ksort($payload);

        $json = json_encode(
            $payload,
            JSON_FORCE_OBJECT
                | JSON_PRETTY_PRINT
                | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_THROW_ON_ERROR,
        );

        return [
            'deleted' => 0,
            'writes' => [[
                'path' => $targetPath,
                'content' => $json."\n",
                'target_root' => $targetRoot,
            ]],
            'deletes' => [],
            'rows' => $synchronizeSource ? $rows : new Collection,
        ];
    }

    /**
     * @param  array<string,bool>  $expectedPaths
     * @return list<ArtifactDelete>
     */
    private function prunePhpFiles(
        string $targetRoot,
        string $locale,
        array $expectedPaths,
        TranslationSelection $selection,
    ): array {
        $localePath = $this->paths->child($targetRoot, $locale);

        if (! File::isDirectory($localePath)) {
            return [];
        }

        $deletes = [];

        foreach (File::allFiles($localePath) as $file) {
            if ($file->getExtension() !== TranslationFormat::Php->value) {
                continue;
            }
            $group = substr($this->normalizedPath($file->getRelativePathname()), 0, -4);
            if (! $selection->includesGroup($group)) {
                continue;
            }

            $path = $this->normalizedPath($file->getPathname());

            if (! isset($expectedPaths[$path])) {
                $deletes[] = [
                    'path' => $file->getPathname(),
                    'target_root' => $targetRoot,
                ];
            }
        }

        return $deletes;
    }

    /**
     * Record the published source state; rows that already matched it keep their revision.
     *
     * @param  Collection<int, TranslationEntry>  $rows
     */
    private function markSynchronized(Collection $rows): void
    {
        $now = CarbonImmutable::now('UTC');
        $connection = (new TranslationEntry)->getConnection();

        $connection->transaction(function () use ($rows, $now, $connection): void {
            foreach ($rows as $row) {
                $sourceHash = TranslationValueHash::make($row->value);
                $changes = ['last_imported_at' => $now, 'last_exported_at' => $now];

                if ($row->sync_status !== TranslationSyncStatus::Synchronized || $row->source_hash !== $sourceHash) {
                    $changes += [
                        'source_hash' => $sourceHash,
                        'sync_status' => TranslationSyncStatus::Synchronized->value,
                        'conflict_metadata' => null,
                        'revision' => $connection->raw('revision + 1'),
                        'updated_at' => $now,
                    ];
                }

                TranslationEntry::query()->toBase()->where('id', $row->id)->update($changes);
            }
        });
    }

    /**
     * @param  array<array-key, mixed>  $target
     */
    private function undotSet(array &$target, string $dotKey, ?string $value): void
    {
        $segments = explode('.', $dotKey);

        $this->setNestedValue($target, $segments, $value, $dotKey);
    }

    /**
     * Set a recursively nested PHP translation leaf.
     *
     * @param  array<array-key, mixed>  $target
     * @param  list<string>  $segments
     */
    private function setNestedValue(
        array &$target,
        array $segments,
        ?string $value,
        string $dotKey,
    ): void {
        $segment = $segments[0] ?? '';

        if ($segment === '') {
            throw new TranslationsException("Invalid empty translation key segment in [{$dotKey}].");
        }

        if (count($segments) === 1) {
            if (array_key_exists($segment, $target) && is_array($target[$segment])) {
                throw new TranslationsException(
                    "Translation key [{$dotKey}] conflicts with a nested PHP key.",
                );
            }

            $target[$segment] = $value;

            return;
        }

        $hasChild = array_key_exists($segment, $target);
        $child = $hasChild ? $target[$segment] : null;

        if ($hasChild && ! is_array($child)) {
            throw new TranslationsException(
                "Translation key [{$dotKey}] conflicts with a scalar PHP key.",
            );
        }

        $nested = is_array($child) ? $child : [];
        $this->setNestedValue($nested, array_slice($segments, 1), $value, $dotKey);
        $target[$segment] = $nested;
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function renderPhpFile(array $payload): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nreturn ".$this->renderPhpArray($payload).";\n";
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function renderPhpArray(array $payload, int $depth = 0): string
    {
        if ($payload === []) {
            return '[]';
        }

        $indent = str_repeat('    ', $depth);
        $nextIndent = str_repeat('    ', $depth + 1);
        $lines = ['['];

        foreach ($payload as $key => $value) {
            $encodedValue = is_array($value)
                ? $this->renderPhpArray($value, $depth + 1)
                : var_export($value, true);

            $lines[] = sprintf(
                '%s%s => %s,',
                $nextIndent,
                var_export((string) $key, true),
                $encodedValue,
            );
        }

        $lines[] = $indent.']';

        return implode("\n", $lines);
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private function sortRecursively(array &$value): void
    {
        ksort($value);

        foreach ($value as $key => $child) {
            if (! is_array($child)) {
                continue;
            }

            $this->sortRecursively($child);
            $value[$key] = $child;
        }
    }

    /**
     * @param  list<string>|null  $locales
     * @return list<string>|null
     */
    private function normalizeLocales(?array $locales): ?array
    {
        if ($locales === null || $locales === []) {
            return null;
        }

        $normalized = array_map(
            fn (string $locale): string => $this->paths->locale($locale),
            $locales,
        );

        return array_values(array_unique($normalized));
    }

    private function normalizedPath(string $path): string
    {
        return str_replace('\\', '/', $path);
    }
}
