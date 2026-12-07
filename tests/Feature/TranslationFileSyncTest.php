<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Nvl\Support\Contracts\DomainEvent;
use Nvl\Support\Enums\SystemActor;
use Nvl\Translations\Contracts\TranslationsAuthorization;
use Nvl\Translations\Events\TranslationEntryUpdated;
use Nvl\Translations\Events\TranslationsExported;
use Nvl\Translations\Events\TranslationsImported;
use Nvl\Translations\Events\TranslationsScanned;
use Nvl\Translations\Exceptions\InvalidTranslationInputException;
use Nvl\Translations\Exceptions\StaleTranslationWorkspaceException;
use Nvl\Translations\Exceptions\TranslationsException;
use Nvl\Translations\Exceptions\TranslationWorkspaceLockedException;
use Nvl\Translations\Models\TranslationEntry;
use Nvl\Translations\Services\ConfiguredTranslationsAuthorization;
use Nvl\Translations\Services\TranslationArtifactWriter;
use Nvl\Translations\Services\TranslationCatalog;
use Nvl\Translations\Services\TranslationExporter;
use Nvl\Translations\Services\TranslationImporter;
use Nvl\Translations\Services\TranslationPathGuard;
use Nvl\Translations\Services\TranslationScanner;
use Nvl\Translations\Services\TranslationScopeResolver;

beforeEach(function (): void {
    $this->translationSyncRoot = storage_path('framework/testing/nvl-translations-'.Str::uuid());
    $this->translationSource = $this->translationSyncRoot.'/source';
    $this->translationTarget = $this->translationSyncRoot.'/target';

    File::ensureDirectoryExists($this->translationSource);

    config([
        'nvl-translations.paths.app' => $this->translationSource,
        'nvl-translations.discovery.modules' => false,
        'nvl-translations.discovery.vendor' => false,
        'nvl-translations.custom_scopes' => [],
        'nvl-translations.export_targets' => [
            'source' => [],
            'generated' => [
                'app' => $this->translationTarget,
            ],
        ],
        'nvl-translations.import.conflict_strategy' => 'prefer_database',
        'nvl-translations.import.fail_on_error' => true,
        'nvl-translations.backup.directory' => $this->translationSyncRoot.'/backups',
    ]);
});

afterEach(function (): void {
    File::deleteDirectory($this->translationSyncRoot);
});

test('exports current catalog edits rather than stale read replica values', function (string $format, string $target): void {
    $connection = (new TranslationEntry)->getConnection();
    if ($connection->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('This fixture exercises separate in-memory SQLite read and write connections.');
    }
    $payload = ['headline' => 'Original source'];
    $relativePath = $format === 'php' ? '/en/messages.php' : '/en.json';
    File::ensureDirectoryExists($this->translationSource.'/en');
    File::put($this->translationSource.$relativePath, $format === 'php' ? '<?php return '.var_export($payload, true).';' : json_encode($payload, JSON_THROW_ON_ERROR));
    app(TranslationImporter::class)->import(SystemActor::Background, ['app'], $format);
    $entry = TranslationEntry::query()->sole();
    $primary = $connection->getPdo();
    $replica = new PDO('sqlite::memory:');
    $statement = $primary->prepare('SELECT sql FROM sqlite_master WHERE type = ? AND name = ?');
    $statement->execute(['table', $entry->getTable()]);
    $replica->exec($statement->fetchColumn());
    $statement->closeCursor();
    $table = $connection->getQueryGrammar()->wrapTable($entry->getTable());
    $row = $entry->getRawOriginal();
    $columns = array_map($connection->getQueryGrammar()->wrap(...), array_keys($row));
    $replica->prepare('INSERT INTO '.$table.' ('.implode(', ', $columns).') VALUES ('.implode(', ', array_fill(0, count($row), '?')).')')->execute(array_values($row));
    app(TranslationCatalog::class)->update(SystemActor::Background, $entry, ['value' => 'Current edit', 'expected_revision' => $entry->revision]);
    $connection->setReadPdo($replica);
    try {
        app(TranslationExporter::class)->export(SystemActor::Background, ['app'], null, $format, $target);
    } finally {
        $connection->setReadPdo(null);
    }
    $path = ($target === 'source' ? $this->translationSource : $this->translationTarget).$relativePath;
    $exported = $format === 'php' ? require $path : json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
    expect($exported)->toBe(['headline' => 'Current edit'])
        ->and($entry->fresh()->value)->toBe('Current edit');
})->with(['php', 'json'])->with(['source', 'generated']);

test('top-level numeric PHP keys round trip through the translation workspace', function (): void {
    File::ensureDirectoryExists($this->translationSource.'/en');
    $payload = [0 => 'Zero', 42 => 'Forty-two', 'nested' => [0 => 'Nested zero']];
    File::put(
        $this->translationSource.'/en/numbers.php',
        '<?php return '.var_export($payload, true).';',
    );

    $imported = app(TranslationImporter::class)->import(SystemActor::Background, ['app'], 'php');

    expect($imported['entries'])->toBe(3)
        ->and(TranslationEntry::query()->where('key', '0')->firstOrFail()->value)->toBe('Zero');

    app(TranslationExporter::class)->export(SystemActor::Background, ['app'], ['en'], 'php', 'generated');

    expect(require $this->translationTarget.'/en/numbers.php')->toBe($payload);
});

test('PHP and JSON files round trip through editable database rows into a configured target', function (): void {
    File::ensureDirectoryExists($this->translationSource.'/en');
    File::put($this->translationSource.'/en/messages.php', <<<'PHP'
<?php

declare(strict_types=1);

return [
    'actions' => [
        'save' => 'Save',
    ],
];
PHP);
    File::put($this->translationSource.'/bg.json', <<<'JSON'
{
    "Save": "Запази"
}
JSON);

    $imported = app(TranslationImporter::class)->import(SystemActor::Background, ['app']);

    expect($imported)
        ->toMatchArray([
            'scopes' => 1,
            'files' => 2,
            'entries' => 2,
            'created' => 2,
            'warnings' => [],
        ])
        ->and(TranslationEntry::query()->count())->toBe(2);

    $phpEntry = TranslationEntry::query()
        ->where('format', 'php')
        ->where('locale', 'en')
        ->firstOrFail();

    app(TranslationCatalog::class)->update(SystemActor::Background,
        $phpEntry,
        [
            'value' => 'Save changes',
            'expected_revision' => $phpEntry->revision,
        ],
    );

    $reimported = app(TranslationImporter::class)->import(SystemActor::Background, ['app']);

    expect($reimported['preserved'])->toBe(1)
        ->and($phpEntry->fresh()->value)->toBe('Save changes');

    $exported = app(TranslationExporter::class)->export(SystemActor::Background,
        ['app'],
        null,
        'both',
        'generated',
    );

    expect($exported)->toMatchArray([
        'files' => 2,
        'deleted' => 0,
        'target' => 'generated',
    ]);

    $phpPayload = include $this->translationTarget.'/en/messages.php';
    $jsonPayload = json_decode(
        (string) File::get($this->translationTarget.'/bg.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    expect($phpPayload)->toBe(['actions' => ['save' => 'Save changes']])
        ->and($jsonPayload)->toBe(['Save' => 'Запази']);

    app(TranslationImporter::class)->import(SystemActor::Background, ['app']);

    expect($phpEntry->fresh()->value)->toBe('Save changes');
});

test('JSON-only locales import without requiring a matching PHP locale directory', function (): void {
    File::put($this->translationSource.'/fr.json', '{"Continue":"Continuer"}');

    $result = app(TranslationImporter::class)->import(SystemActor::Background, ['app'], 'json');

    expect($result['files'])->toBe(1)
        ->and($result['entries'])->toBe(1)
        ->and(TranslationEntry::query()->firstOrFail())
        ->locale->toBe('fr')
        ->group->toBe('*')
        ->format->toBe('json')
        ->value->toBe('Continuer');
});

test('format selection leaves unselected catalog formats untouched', function (): void {
    File::ensureDirectoryExists($this->translationSource.'/en');
    File::put($this->translationSource.'/en/messages.php', "<?php\n\nreturn ['save' => 'Save'];\n");
    File::put($this->translationSource.'/en.json', '{"Save":"Save"}');

    app(TranslationImporter::class)->import(SystemActor::Background, ['app'], 'json');

    expect(TranslationEntry::query()->pluck('format')->all())->toBe(['json']);
});

test('strict malformed input does not partially mutate the database catalog', function (): void {
    TranslationEntry::query()->create([
        'scope_type' => 'app',
        'scope_name' => 'app',
        'locale' => 'en',
        'format' => 'json',
        'group' => '*',
        'key' => 'Existing',
        'value' => 'Keep me',
        'source_hash' => hash('sha256', 'Keep me'),
        'is_missing' => false,
    ]);
    File::put($this->translationSource.'/en.json', '{"Existing":"Changed"}');
    File::put($this->translationSource.'/bg.json', '{"Broken":');

    expect(fn () => app(TranslationImporter::class)->import(SystemActor::Background, ['app'], 'json'))
        ->toThrow(TranslationsException::class, 'stopped before database synchronization');

    $entry = TranslationEntry::query()->firstOrFail();

    expect($entry->value)->toBe('Keep me')
        ->and($entry->is_missing)->toBeFalse();
});

test('pruning is explicit and limited to the selected locale and configured target', function (): void {
    File::ensureDirectoryExists($this->translationSource.'/en');
    File::put($this->translationSource.'/en/messages.php', "<?php\n\nreturn ['save' => 'Save'];\n");
    app(TranslationImporter::class)->import(SystemActor::Background, ['app'], 'php');

    File::ensureDirectoryExists($this->translationTarget.'/en');
    File::ensureDirectoryExists($this->translationTarget.'/bg');
    File::put($this->translationTarget.'/en/stale.php', "<?php\n\nreturn ['stale' => 'Stale'];\n");
    File::put($this->translationTarget.'/en/keep.txt', 'not a translation file');
    File::put($this->translationTarget.'/bg/stale.php', "<?php\n\nreturn ['stale' => 'Остаряло'];\n");

    $withoutPrune = app(TranslationExporter::class)->export(SystemActor::Background,
        ['app'],
        ['en'],
        'php',
        'generated',
        false,
    );

    expect($withoutPrune['deleted'])->toBe(0)
        ->and(File::exists($this->translationTarget.'/en/stale.php'))->toBeTrue();

    $withPrune = app(TranslationExporter::class)->export(SystemActor::Background,
        ['app'],
        ['en'],
        'php',
        'generated',
        true,
    );

    expect($withPrune['deleted'])->toBe(1)
        ->and(File::exists($this->translationTarget.'/en/stale.php'))->toBeFalse()
        ->and(File::exists($this->translationTarget.'/en/keep.txt'))->toBeTrue()
        ->and(File::exists($this->translationTarget.'/bg/stale.php'))->toBeTrue();
});

test('scope and destination selection only accepts configured names and safe locales', function (): void {
    $resolver = app(TranslationScopeResolver::class);

    expect(fn () => $resolver->resolveScopes(['custom:missing']))
        ->toThrow(TranslationsException::class, 'Unknown translation scope')
        ->and(fn () => app(TranslationExporter::class)->export(SystemActor::Background,
            ['app'],
            null,
            'json',
            'arbitrary-path',
        ))
        ->toThrow(TranslationsException::class, 'Unknown translation export target')
        ->and(fn () => app(TranslationExporter::class)->export(SystemActor::Background,
            ['app'],
            ['../outside'],
            'json',
            'generated',
        ))
        ->toThrow(TranslationsException::class, 'Invalid translation locale');
});

test('custom file scopes resolve from configuration', function (): void {
    $customPath = $this->translationSyncRoot.'/shared';
    config([
        'nvl-translations.custom_scopes' => [
            'shared' => $customPath,
        ],
        'nvl-translations.export_targets.generated.custom:shared' => $this->translationSyncRoot.'/shared-output',
    ]);

    $scope = app(TranslationScopeResolver::class)->resolveScopes(['custom:shared'])[0];

    expect($scope->token())->toBe('custom:shared')
        ->and($scope->path)->toBe($customPath)
        ->and(app(TranslationScopeResolver::class)->resolveExportPath($scope, 'generated'))
        ->toBe($this->translationSyncRoot.'/shared-output');
});

test('translation synchronization events are commit-aware', function (): void {
    expect(is_subclass_of(TranslationEntryUpdated::class, DomainEvent::class))->toBeTrue()
        ->and(is_subclass_of(TranslationsImported::class, DomainEvent::class))->toBeTrue()
        ->and(is_subclass_of(TranslationsExported::class, DomainEvent::class))->toBeTrue()
        ->and(is_subclass_of(TranslationsScanned::class, DomainEvent::class))->toBeTrue();

    Event::fake([TranslationsImported::class]);
    File::put($this->translationSource.'/en.json', '{"Save":"Save"}');
    app(TranslationImporter::class)->import(SystemActor::Background, ['app'], 'json');

    Event::assertDispatched(TranslationsImported::class);
});

test('workspace edits require the current optimistic revision', function (): void {
    File::put($this->translationSource.'/en.json', '{"Save":"Save"}');
    app(TranslationImporter::class)->import(SystemActor::Background, ['app'], 'json');
    $entry = TranslationEntry::query()->sole();
    $revision = $entry->revision;
    $action = app(TranslationCatalog::class);

    $updated = $action->update(SystemActor::Background,
        $entry,
        [
            'value' => 'Save changes',
            'expected_revision' => $revision,
        ],
    );

    expect($updated->revision)->toBe($revision + 1)
        ->and($updated->sync_status->value)->toBe('edited')
        ->and(fn () => $action->update(SystemActor::Background,
            $updated,
            [
                'value' => 'Overwrite',
                'expected_revision' => $revision,
            ],
        ))->toThrow(StaleTranslationWorkspaceException::class);
});

test('dry runs report import and export plans without changing state', function (): void {
    File::put($this->translationSource.'/en.json', '{"Save":"Save"}');

    $sync = app(TranslationImporter::class)->import(SystemActor::Background, ['app'], 'json', true);

    expect($sync['created'])->toBe(1)
        ->and(TranslationEntry::query()->count())->toBe(0);

    app(TranslationImporter::class)->import(SystemActor::Background, ['app'], 'json');
    $plan = app(TranslationExporter::class)->export(SystemActor::Background,
        ['app'],
        null,
        'json',
        'generated',
        false,
        true,
    );

    expect($plan['files'])->toBe(1)
        ->and(File::exists($this->translationTarget.'/en.json'))->toBeFalse();
});

test('conflicts fail safely and explicit strategies retain conflict metadata', function (): void {
    File::put($this->translationSource.'/en.json', '{"Save":"Save"}');
    app(TranslationImporter::class)->import(SystemActor::Background, ['app'], 'json');
    $entry = TranslationEntry::query()->sole();
    app(TranslationCatalog::class)->update(SystemActor::Background,
        $entry,
        [
            'value' => 'Database edit',
            'expected_revision' => $entry->revision,
        ],
    );
    File::put($this->translationSource.'/en.json', '{"Save":"File edit"}');

    config()->set('nvl-translations.import.conflict_strategy', 'fail');

    expect(fn () => app(TranslationImporter::class)->import(SystemActor::Background, ['app'], 'json'))
        ->toThrow(TranslationsException::class, 'sync conflict');

    config()->set('nvl-translations.import.conflict_strategy', 'prefer_file');
    $result = app(TranslationImporter::class)->import(SystemActor::Background, ['app'], 'json');
    $resolved = $entry->fresh();

    expect($result['conflicts'])->toBe(1)
        ->and($resolved->value)->toBe('File edit')
        ->and($resolved->sync_status->value)->toBe('conflict')
        ->and($resolved->conflict_metadata)->toMatchArray([
            'strategy' => 'prefer_file',
        ]);
});

test('export re-reads authoritative files and creates replacement backups', function (): void {
    File::put($this->translationSource.'/en.json', '{"Save":"Save"}');
    app(TranslationImporter::class)->import(SystemActor::Background, ['app'], 'json');
    File::put($this->translationSource.'/en.json', '{"Save":"File edit"}');

    app(TranslationExporter::class)->export(SystemActor::Background,
        ['app'],
        null,
        'json',
        'generated',
    );

    expect(TranslationEntry::query()->sole()->value)->toBe('File edit')
        ->and(json_decode(
            (string) File::get($this->translationTarget.'/en.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        ))->toBe(['Save' => 'File edit']);

    $entry = TranslationEntry::query()->sole();
    app(TranslationCatalog::class)->update(SystemActor::Background,
        $entry,
        [
            'value' => 'Database replacement',
            'expected_revision' => $entry->revision,
        ],
    );
    config()->set('nvl-translations.import.conflict_strategy', 'prefer_database');
    app(TranslationExporter::class)->export(SystemActor::Background, ['app'], null, 'json', 'source');

    expect(File::allFiles($this->translationSyncRoot.'/backups'))->not->toBeEmpty();
});

test('path guards reject symlink escapes and workspace locks reject concurrent sync', function (): void {
    $outside = $this->translationSyncRoot.'/outside';
    File::ensureDirectoryExists($outside);
    symlink($outside, $this->translationSource.'/linked');

    expect(fn () => app(TranslationPathGuard::class)
        ->child($this->translationSource, 'linked', 'en.json'))
        ->toThrow(TranslationsException::class, 'symbolic link')
        ->and(app(TranslationPathGuard::class)->root('/'))->toBe('/');

    File::delete($this->translationSource.'/linked');
    File::put($this->translationSource.'/en.json', '{"Save":"Save"}');
    $lock = Cache::lock('nvl:translations:workspace', 30);
    expect($lock->get())->toBeTrue();

    try {
        expect(fn () => app(TranslationImporter::class)->import(SystemActor::Background, ['app'], 'json'))
            ->toThrow(TranslationWorkspaceLockedException::class);
    } finally {
        $lock->release();
    }
});

test('a symlinked configured root such as shared deployment storage is resolved while links below it stay rejected', function (): void {
    $sharedStorage = $this->translationSyncRoot.'/shared-storage';
    File::ensureDirectoryExists($sharedStorage);
    File::ensureDirectoryExists($this->translationSyncRoot.'/outside');
    symlink($sharedStorage, $this->translationSyncRoot.'/storage');
    symlink($this->translationSyncRoot.'/outside', $sharedStorage.'/escape');
    config()->set('nvl-translations.backup.directory', $this->translationSyncRoot.'/storage/translations/backups');
    $guard = app(TranslationPathGuard::class);

    File::put($this->translationSource.'/en.json', '{"Save":"Save"}');
    app(TranslationExporter::class)->export(SystemActor::Background, ['app'], null, 'json', 'generated');
    File::put($this->translationSource.'/en.json', '{"Save":"Save now"}');
    $result = app(TranslationExporter::class)->export(SystemActor::Background, ['app'], null, 'json', 'generated');

    expect($result['files'])->toBe(1)
        ->and(File::allFiles($sharedStorage.'/translations/backups'))->toHaveCount(1)
        ->and($guard->root($this->translationSyncRoot.'/storage/translations'))->toBe($sharedStorage.'/translations')
        ->and(fn () => $guard->child($this->translationSyncRoot.'/storage', 'escape', 'en.json'))
        ->toThrow(TranslationsException::class, 'symbolic link')
        ->and(fn () => $guard->assertWithinRoot($this->translationSyncRoot.'/storage', $sharedStorage.'/escape/en.json'))
        ->toThrow(TranslationsException::class, 'symbolic link')
        ->and(fn () => $guard->assertWithinRoot($this->translationSource, $this->translationTarget.'/en.json'))
        ->toThrow(TranslationsException::class, 'escapes its configured root');
});

test('artifact batches preserve file permissions and restore replaced files after a later failure', function (): void {
    $writer = app(TranslationArtifactWriter::class);
    $root = $this->translationTarget;
    $kept = $root.'/en/messages.php';
    $locked = $root.'/bg/messages.php';
    File::ensureDirectoryExists(dirname($kept));
    File::ensureDirectoryExists(dirname($locked));
    File::put($kept, "<?php\n\nreturn ['a' => 'Original'];\n");
    File::put($locked, "<?php\n\nreturn ['b' => 'Locked'];\n");
    chmod($kept, 0640);

    $writer->apply([['path' => $kept, 'content' => "<?php\n\nreturn ['a' => 'Changed'];\n", 'target_root' => $root]], []);

    expect(fileperms($kept) & 0777)->toBe(0640);

    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $this->markTestSkipped('A read-only directory does not block deletion for root.');
    }

    chmod(dirname($locked), 0555);

    try {
        expect(fn () => $writer->apply(
            [['path' => $kept, 'content' => "<?php\n\nreturn ['a' => 'Lost'];\n", 'target_root' => $root]],
            [['path' => $locked, 'target_root' => $root]],
        ))->toThrow(TranslationsException::class, 'Failed to delete translation file');
    } finally {
        chmod(dirname($locked), 0755);
    }

    expect(File::get($kept))->toBe("<?php\n\nreturn ['a' => 'Changed'];\n")
        ->and(fileperms($kept) & 0777)->toBe(0640)
        ->and(File::exists($locked))->toBeTrue();
});

test('doctor and status commands report a healthy standalone workspace', function (): void {
    $this->artisan('nvl:translations:doctor', [
        '--strict' => true,
        '--format' => 'json',
    ])->assertSuccessful();

    $this->artisan('nvl:translations:status', [
        '--scope' => ['app'],
        '--format' => 'json',
    ])->assertSuccessful();
});

test('doctor strict mode promotes disabled backup warnings to failures', function (): void {
    config()->set('nvl-translations.backup.enabled', false);

    $this->artisan('nvl:translations:doctor', [
        '--format' => 'json',
    ])->assertSuccessful();

    $this->artisan('nvl:translations:doctor', [
        '--strict' => true,
        '--format' => 'json',
    ])->assertFailed();
});

test('native catalog mutations preserve explicit null and reject protected fields and transient actors', function (): void {
    File::put($this->translationSource.'/en.json', '{"Save":"Save"}');
    $actor = SystemActor::Background;
    app(TranslationImporter::class)->import($actor, ['app'], 'json');
    $entry = TranslationEntry::query()->sole();
    $catalog = app(TranslationCatalog::class);
    expect(fn () => $catalog->update($actor, $entry, ['value' => 'Changed', 'expected_revision' => $entry->revision, 'locale' => 'bg']))
        ->toThrow(InvalidTranslationInputException::class);
    expect(fn () => $catalog->update($actor, $entry, ['expected_revision' => $entry->revision]))
        ->toThrow(InvalidTranslationInputException::class);
    expect($catalog->update($actor, $entry, ['value' => null, 'expected_revision' => $entry->revision])->value)->toBeNull();
    $transient = new class extends User {};
    expect(fn () => $catalog->paginate($transient))->toThrow(AuthorizationException::class);
});

test('native source operations reject denied actors before protected reads and writes', function (): void {
    app()->bind(TranslationsAuthorization::class, ConfiguredTranslationsAuthorization::class);
    $actor = SystemActor::Background;
    $connection = (new TranslationEntry)->getConnection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    foreach ([
        fn () => app(TranslationImporter::class)->import($actor),
        fn () => app(TranslationExporter::class)->export($actor),
        fn () => app(TranslationScanner::class)->scan($actor),
        fn () => app(TranslationCatalog::class)->paginate($actor),
    ] as $operation) {
        expect($operation)->toThrow(AuthorizationException::class);
    }
    expect($connection->getQueryLog())->toBeEmpty();
    $connection->disableQueryLog();
});

test('source export cannot outlive a rolled back catalog edit', function (): void {
    File::put($this->translationSource.'/en.json', '{"Save":"Original"}');
    app(TranslationImporter::class)->import(SystemActor::Background, ['app'], 'json');
    $entry = TranslationEntry::query()->where('key', 'Save')->firstOrFail();
    $connection = $entry->getConnection();
    expect($connection->transactionLevel())->toBe(0);
    $connection->beginTransaction();
    try {
        app(TranslationCatalog::class)->update(SystemActor::Background, $entry->id, ['value' => 'Uncommitted edit', 'expected_revision' => $entry->revision]);
        expect(fn () => app(TranslationExporter::class)->export(SystemActor::Background, ['app'], ['en'], 'json', 'source'))
            ->toThrow(TranslationsException::class, 'outside an existing catalog database transaction');
    } finally {
        $connection->rollBack();
    }
    expect($entry->fresh()->value)->toBe('Original')
        ->and(json_decode(File::get($this->translationSource.'/en.json'), true))->toBe(['Save' => 'Original']);
    app(TranslationCatalog::class)->update(SystemActor::Background, $entry->id, ['value' => 'Committed edit', 'expected_revision' => $entry->revision]);
    app(TranslationExporter::class)->export(SystemActor::Background, ['app'], ['en'], 'json', 'source');
    expect(json_decode(File::get($this->translationSource.'/en.json'), true))->toBe(['Save' => 'Committed edit'])
        ->and($entry->fresh()->sync_status->value)->toBe('synchronized');
});

test('export dry runs preserve ambient catalog edits without publishing files', function (): void {
    File::put($this->translationSource.'/en.json', '{"Save":"Original"}');
    app(TranslationImporter::class)->import(SystemActor::Background, ['app'], 'json');
    $entry = TranslationEntry::query()->where('key', 'Save')->firstOrFail();
    $connection = $entry->getConnection();
    $connection->beginTransaction();
    try {
        app(TranslationCatalog::class)->update(SystemActor::Background, $entry->id, ['value' => 'Uncommitted edit', 'expected_revision' => $entry->revision]);
        $result = app(TranslationExporter::class)->export(SystemActor::Background, ['app'], ['en'], 'json', 'source', false, true);
        expect($result['files'])->toBe(1)
            ->and($entry->fresh()->value)->toBe('Uncommitted edit')
            ->and(json_decode(File::get($this->translationSource.'/en.json'), true))->toBe(['Save' => 'Original'])
            ->and($connection->transactionLevel())->toBe(1);
    } finally {
        $connection->rollBack();
    }
    expect($entry->fresh()->value)->toBe('Original');
});

test('export checks its configured catalog source connection before filesystem effects', function (): void {
    File::put($this->translationSource.'/en.json', '{"Save":"Original"}');
    $name = 'translation-export-source';
    config()->set('database.connections.'.$name, ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    config()->set('nvl-translations.connection', $name);
    $connection = (new TranslationEntry)->getConnection();
    expect($connection->getName())->toBe($name);
    $connection->beginTransaction();
    try {
        expect(fn () => app(TranslationExporter::class)->export(SystemActor::Background, ['app'], ['en'], 'json', 'source'))
            ->toThrow(TranslationsException::class, 'outside an existing catalog database transaction');
    } finally {
        $connection->rollBack();
    }
    expect(DB::transactionLevel())->toBe(0)
        ->and(File::get($this->translationSource.'/en.json'))->toBe('{"Save":"Original"}')
        ->and(File::isDirectory($this->translationSyncRoot.'/backups'))->toBeFalse();
});
