<?php

declare(strict_types=1);

namespace Nvl\Translations\Console\Commands;

use Illuminate\Console\Command;
use Nvl\Support\Enums\SystemActor;
use Nvl\Translations\Services\TranslationExporter;
use Nvl\Translations\Support\TranslationSelection;

/**
 * Removes stale translation artifacts only after an explicit force flag, without resaving current files.
 */
final class TranslationsPruneCommand extends Command
{
    protected $signature = 'nvl:translations:prune
        {--scope=* : Scope tokens}
        {--locales= : Comma-separated locales}
        {--format=both : php|json|both}
        {--group-prefix=* : PHP group paths including their descendants}
        {--target=source : Configured export target}
        {--dry-run : Report stale artifacts without deleting}
        {--force : Confirm destructive pruning}';

    protected $description = 'Prune stale translation files with backups and an explicit confirmation';

    public function handle(TranslationExporter $action): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun && ! (bool) $this->option('force')) {
            $this->error('Translation pruning requires --force or --dry-run.');

            return self::FAILURE;
        }

        $scopes = array_values(array_filter(
            (array) $this->option('scope'),
            static fn (mixed $value): bool => is_string($value) && trim($value) !== '',
        ));
        $locales = array_values(array_filter(
            array_map('trim', explode(',', (string) $this->option('locales'))),
            static fn (string $value): bool => $value !== '',
        ));
        $format = (string) $this->option('format');

        if (! in_array($format, ['php', 'json', 'both'], true)) {
            $this->error('Invalid --format option. Allowed values: php, json, both.');

            return self::FAILURE;
        }

        $target = trim((string) $this->option('target'));
        if ($target === '') {
            $this->error('The --target option must name a configured nvl-translations.export_targets entry.');

            return self::FAILURE;
        }

        $selection = new TranslationSelection($scopes, $format, (array) $this->option('group-prefix'));
        $result = $action->prune(
            SystemActor::Background,
            $selection,
            locales: $locales === [] ? null : $locales,
            target: $target,
            dryRun: $dryRun,
        );

        $this->info(sprintf(
            '%s %d stale translation files.',
            $dryRun ? 'Would prune' : 'Pruned',
            $result['deleted'],
        ));

        foreach ($result['deleted_paths'] as $path) {
            $this->line($path);
        }

        return self::SUCCESS;
    }
}
