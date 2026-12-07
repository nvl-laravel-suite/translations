<?php

declare(strict_types=1);

namespace Nvl\Translations\Services;

use FilesystemIterator;
use Nvl\Translations\Exceptions\InvalidTranslationInputException;
use Nvl\Translations\Exceptions\TranslationsException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Validates configured roots and constructs safe translation file paths.
 *
 * @internal
 */
final class TranslationPathGuard
{
    /**
     * Normalize a configured absolute directory path and resolve its existing part with realpath.
     *
     * The configured root and its ancestors may be links (for example a shared deployment `storage` directory);
     * links below a root are rejected by child(), assertTree(), assertWithinRoot() and relativeToRoot().
     */
    public function root(string $path): string
    {
        return $this->canonicalize($this->absolute($path));
    }

    /**
     * Reject a symbolic link anywhere below an existing root. Directory listings do not follow links, so a linked
     * directory would otherwise vanish from imports, scans and stale-file pruning instead of failing.
     */
    public function assertTree(string $root): void
    {
        $path = $this->root($root);
        if (! is_dir($path)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($entries as $entry) {
            if ($entry instanceof SplFileInfo && $entry->isLink()) {
                throw new TranslationsException(
                    "Translation path [{$this->normalizeSeparators($entry->getPathname())}] is a symbolic link.",
                );
            }
        }
    }

    /**
     * Build a path below a trusted root from validated relative segments.
     */
    public function child(string $root, string ...$segments): string
    {
        $canonicalRoot = $this->root($root);
        $path = $canonicalRoot;

        foreach ($segments as $segment) {
            $normalized = trim($this->normalizeSeparators($segment), '/');

            if (
                $normalized === ''
                || str_contains($normalized, "\0")
                || in_array('..', explode('/', $normalized), true)
                || in_array('.', explode('/', $normalized), true)
            ) {
                throw new TranslationsException("Unsafe translation path segment [{$segment}].");
            }

            $path = rtrim($path, '/').'/'.$normalized;
        }

        $this->assertNoSymlinkBelow($canonicalRoot, $path);

        if (! file_exists($canonicalRoot)) {
            return $path;
        }

        $existingParent = $this->nearestExistingParent($path);
        $realParent = realpath($existingParent);

        if ($realParent !== false) {
            $normalizedParent = rtrim($this->normalizeSeparators($realParent), '/');

            if (! $this->pathIsWithin($normalizedParent, $canonicalRoot)) {
                throw new TranslationsException(
                    "Translation path [{$path}] escapes its configured root.",
                );
            }
        }

        return $path;
    }

    /**
     * Validate a locale used as a file or directory name.
     */
    public function locale(string $locale): string
    {
        $normalized = trim($locale);

        if (
            $normalized === ''
            || mb_strlen($normalized) > 35
            || preg_match('/^[A-Za-z0-9]+(?:[_.@-][A-Za-z0-9]+)*$/', $normalized) !== 1
        ) {
            throw new InvalidTranslationInputException("Invalid translation locale [{$locale}].");
        }

        return $normalized;
    }

    /**
     * Validate a PHP translation group path.
     */
    public function group(string $group): string
    {
        $normalized = trim($this->normalizeSeparators($group), '/');

        if (
            $normalized === ''
            || mb_strlen($normalized) > 255
            || in_array('..', explode('/', $normalized), true)
            || preg_match('/^[A-Za-z0-9_.@-]+(?:\/[A-Za-z0-9_.@-]+)*$/', $normalized) !== 1
        ) {
            throw new InvalidTranslationInputException("Invalid PHP translation group [{$group}].");
        }

        return $normalized;
    }

    /**
     * Assert that one absolute path remains within a trusted root without a link below that root.
     */
    public function assertWithinRoot(string $root, string $path): void
    {
        $this->below($root, $path);
    }

    /**
     * Return a validated path relative to its trusted root.
     */
    public function relativeToRoot(string $root, string $path): string
    {
        $canonicalRoot = $this->root($root);
        $canonicalPath = $this->below($root, $path);

        if ($canonicalPath === $canonicalRoot) {
            throw new TranslationsException(
                "Translation file [{$path}] must be below its configured root.",
            );
        }

        return ltrim(substr($canonicalPath, strlen(rtrim($canonicalRoot, '/'))), '/');
    }

    /**
     * Resolve a path that is lexically below a configured or canonical root, rejecting links beneath that root.
     */
    private function below(string $root, string $path): string
    {
        $canonicalRoot = $this->root($root);
        $lexicalPath = $this->absolute($path);

        foreach ([$canonicalRoot, $this->absolute($root)] as $prefix) {
            if (! $this->pathIsWithin($lexicalPath, $prefix)) {
                continue;
            }

            $relative = ltrim(substr($lexicalPath, strlen(rtrim($prefix, '/'))), '/');

            return $relative === '' ? $canonicalRoot : $this->child($canonicalRoot, $relative);
        }

        throw new TranslationsException(
            "Translation path [{$path}] escapes its configured root.",
        );
    }

    /**
     * Validate a local absolute path without touching the filesystem.
     */
    private function absolute(string $path): string
    {
        $normalized = $this->normalizeSeparators(trim($path));

        if ($normalized === '' || str_contains($normalized, "\0") || str_contains($normalized, '://')) {
            throw new TranslationsException('Translation paths must be local absolute directories.');
        }

        $isUnixAbsolute = str_starts_with($normalized, '/');
        $isWindowsAbsolute = preg_match('/^[A-Za-z]:\//', $normalized) === 1;

        if (! $isUnixAbsolute && ! $isWindowsAbsolute) {
            throw new TranslationsException("Translation path [{$path}] must be absolute.");
        }

        $segments = explode('/', $normalized);
        if (in_array('..', $segments, true) || in_array('.', $segments, true)) {
            throw new TranslationsException("Translation path [{$path}] contains ambiguous traversal segments.");
        }

        return $this->trimTrailingSeparators($normalized);
    }

    /**
     * Resolve the deepest existing ancestor with realpath and append the missing remainder, which cannot be a link.
     */
    private function canonicalize(string $path): string
    {
        $existing = $this->nearestExistingParent($path);
        $realExisting = realpath($existing);

        if ($realExisting === false) {
            throw new TranslationsException("Translation path [{$path}] cannot be resolved.");
        }

        $canonical = $this->trimTrailingSeparators($this->normalizeSeparators($realExisting));
        $remainder = ltrim(substr($path, strlen($existing)), '/');
        $resolved = $remainder === '' ? $canonical : rtrim($canonical, '/').'/'.$remainder;
        $this->assertNoSymlinkBelow($canonical, $resolved);

        return $resolved;
    }

    private function normalizeSeparators(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    /**
     * Reject existing (or dangling) links below a canonical root so a later read/write cannot escape.
     */
    private function assertNoSymlinkBelow(string $root, string $path): void
    {
        $current = rtrim($root, '/');
        $relative = ltrim(substr($path, strlen($current)), '/');

        foreach (explode('/', $relative) as $segment) {
            if ($segment === '') {
                continue;
            }

            $current .= '/'.$segment;

            if (is_link($current)) {
                throw new TranslationsException(
                    "Translation path [{$path}] contains a symbolic link.",
                );
            }
        }
    }

    private function nearestExistingParent(string $path): string
    {
        $candidate = $path;

        while (! file_exists($candidate) && dirname($candidate) !== $candidate) {
            $candidate = dirname($candidate);
        }

        return $candidate;
    }

    private function pathIsWithin(string $path, string $root): bool
    {
        $normalizedPath = $this->trimTrailingSeparators($this->normalizeSeparators($path));
        $normalizedRoot = $this->trimTrailingSeparators($this->normalizeSeparators($root));

        if ($normalizedPath === $normalizedRoot) {
            return true;
        }

        if ($normalizedRoot === '/') {
            return str_starts_with($normalizedPath, '/');
        }

        return str_starts_with($normalizedPath.'/', rtrim($normalizedRoot, '/').'/');
    }

    private function trimTrailingSeparators(string $path): string
    {
        if ($path === '/' || preg_match('/^[A-Za-z]:\\/$/', $path) === 1) {
            return $path;
        }

        return rtrim($path, '/');
    }
}
