<?php

declare(strict_types=1);

namespace Capell\TranslationManager\Support;

use Capell\Core\Events\StoredCopiesOutdated;
use Capell\TranslationManager\Actions\BuildTranslationMemorySuggestionsAction;
use Capell\TranslationManager\Contracts\TranslationFileStore;
use Capell\TranslationManager\Data\LocaleSummaryData;
use Capell\TranslationManager\Data\TranslationCsvImportResultData;
use Capell\TranslationManager\Data\TranslationEntryData;
use Capell\TranslationManager\Data\TranslationFileData;
use Capell\TranslationManager\Data\TranslationSourceData;
use Capell\TranslationManager\Data\TranslationWriteData;
use Capell\TranslationManager\Exceptions\TranslationFileWriteException;
use Capell\TranslationManager\Exceptions\TranslationImportFormatException;
use Capell\TranslationManager\Exceptions\TranslationValidationException;
use Closure;
use Illuminate\Filesystem\Filesystem;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use stdClass;
use Throwable;

final class FileTranslationFileStore implements TranslationFileStore
{
    /**
     * @var array<string, array<int, LocaleSummaryData>>
     */
    private array $localesCache = [];

    /**
     * @var array<string, array<int, TranslationFileData>>
     */
    private array $filesCache = [];

    /**
     * @var array<string, array<int, TranslationEntryData>>
     */
    private array $comparisonCache = [];

    public function __construct(
        private readonly Filesystem $filesystem,
        private readonly LocaleValidator $localeValidator,
    ) {}

    public function locales(TranslationSourceData $source): array
    {
        $cacheKey = $this->sourceCacheKey($source);

        if (array_key_exists($cacheKey, $this->localesCache)) {
            return $this->localesCache[$cacheKey];
        }

        $locales = [];

        foreach ([$source->sourcePath, $source->overridePath] as $path) {
            if (! $this->filesystem->isDirectory($path)) {
                continue;
            }

            foreach ($this->filesystem->directories($path) as $localePath) {
                $locale = basename((string) $localePath);

                if (! $this->localeValidator->isValid($locale)) {
                    continue;
                }

                $locales[$locale] ??= [
                    'locale' => $locale,
                    'source' => false,
                    'override' => false,
                ];

                if (str_starts_with((string) $localePath, $source->sourcePath)) {
                    $locales[$locale]['source'] = true;
                }

                if (str_starts_with((string) $localePath, $source->overridePath)) {
                    $locales[$locale]['override'] = true;
                }
            }

            $jsonPaths = glob($path . '/*.json');

            foreach (is_array($jsonPaths) ? $jsonPaths : [] as $jsonPath) {
                $locale = basename($jsonPath, '.json');

                if (! $this->localeValidator->isValid($locale)) {
                    continue;
                }

                $locales[$locale] ??= [
                    'locale' => $locale,
                    'source' => false,
                    'override' => false,
                ];

                if (str_starts_with($jsonPath, $source->sourcePath)) {
                    $locales[$locale]['source'] = true;
                }

                if (str_starts_with($jsonPath, $source->overridePath)) {
                    $locales[$locale]['override'] = true;
                }
            }
        }

        $summaries = collect($locales)
            ->map(fn (array $locale): LocaleSummaryData => new LocaleSummaryData(
                locale: $locale['locale'],
                fileCount: count($this->files($source, $locale['locale'], $locale['locale'])),
                sourceAvailable: $locale['source'],
                overrideAvailable: $locale['override'],
            ))
            ->sortBy(fn (LocaleSummaryData $locale): string => $locale->locale)
            ->values()
            ->all();

        return $this->localesCache[$cacheKey] = $summaries;
    }

    public function files(TranslationSourceData $source, string $sourceLocale, string $targetLocale): array
    {
        $this->localeValidator->assertValid($sourceLocale);
        $this->localeValidator->assertValid($targetLocale);

        $cacheKey = $this->filesCacheKey($source, $sourceLocale, $targetLocale);

        if (array_key_exists($cacheKey, $this->filesCache)) {
            return $this->filesCache[$cacheKey];
        }

        $files = [];

        foreach ([$sourceLocale, $targetLocale] as $locale) {
            foreach ([$source->sourcePath, $source->overridePath] as $basePath) {
                $localePath = $basePath . '/' . $locale;

                if (! $this->filesystem->isDirectory($localePath)) {
                    continue;
                }

                foreach ($this->filesystem->allFiles($localePath) as $file) {
                    if ($file->getExtension() !== 'php') {
                        continue;
                    }

                    $relativePath = str_replace('\\', '/', $file->getRelativePathname());
                    $name = substr($relativePath, 0, -4);
                    $files['php:' . $name] = new TranslationFileData(
                        key: 'php:' . $name,
                        label: $relativePath,
                        type: 'php',
                        relativePath: $relativePath,
                    );
                }
            }

            foreach ([$source->sourcePath, $source->overridePath] as $basePath) {
                if ($this->filesystem->exists($basePath . '/' . $locale . '.json')) {
                    $files['json'] = new TranslationFileData(
                        key: 'json',
                        label: (string) __('capell-translation-manager::package.json_translations'),
                        type: 'json',
                        relativePath: $locale . '.json',
                    );
                }
            }
        }

        $translationFiles = collect($files)
            ->sortBy(fn (TranslationFileData $file): string => $file->label)
            ->values()
            ->all();

        return $this->filesCache[$cacheKey] = $translationFiles;
    }

    public function comparison(TranslationSourceData $source, string $fileKey, string $sourceLocale, string $targetLocale): array
    {
        $this->localeValidator->assertValid($sourceLocale);
        $this->localeValidator->assertValid($targetLocale);

        $path = $this->path($source, $fileKey, $targetLocale, true);

        return $this->withExclusiveWriteLock($path, function () use ($fileKey, $path, $source, $sourceLocale, $targetLocale): array {
            $this->recoverInterruptedPublication($path);

            return $this->comparisonWhileLocked($source, $fileKey, $sourceLocale, $targetLocale);
        });
    }

    public function createLocale(TranslationSourceData $source, string $locale, string $sourceLocale): void
    {
        $this->localeValidator->assertValid($locale);

        foreach ($this->files($source, $sourceLocale, $sourceLocale) as $file) {
            // Laravel returns a present blank string without falling back, so a new locale
            // starts with no keys: every string stays missing here and shows the fallback text.
            $this->write(new TranslationWriteData(
                source: $source,
                fileKey: $file->key,
                locale: $locale,
                values: [],
            ));
        }
    }

    public function duplicateLocale(TranslationSourceData $source, string $fromLocale, string $targetLocale): void
    {
        $this->localeValidator->assertValid($fromLocale);
        $this->localeValidator->assertValid($targetLocale);

        foreach ($this->files($source, $fromLocale, $fromLocale) as $file) {
            $values = $this->withoutTranslatedKeys(
                $file->key,
                TranslationArray::flattenStrings($this->read($source, $file->key, $fromLocale, false)),
                TranslationArray::flattenStrings($this->read($source, $file->key, $targetLocale, false)),
            );

            if ($values === [] && $this->existingPath($source, $file->key, $targetLocale) !== null) {
                continue;
            }

            try {
                $this->write(new TranslationWriteData($source, $file->key, $targetLocale, $values));
            } catch (TranslationValidationException) {
                // One entry with a fault must not stop the copy half way: it stays missing, so it is found and mended.
                $this->write(new TranslationWriteData($source, $file->key, $targetLocale, array_filter(
                    $values,
                    fn (string $value, string $key): bool => $this->valueIsValid($source, $file->key, $targetLocale, $key, $value),
                    ARRAY_FILTER_USE_BOTH,
                )));
            }
        }
    }

    public function write(TranslationWriteData $write): void
    {
        $this->localeValidator->assertValid($write->locale);
        $this->assertTranslationIntegrity($write);
        $path = $this->path($write->source, $write->fileKey, $write->locale, true);

        $this->withExclusiveWriteLock($path, function () use ($path, $write): void {
            $this->recoverInterruptedPublication($path);
            $currentValues = $this->read($write->source, $write->fileKey, $write->locale, true);

            foreach ($write->values as $key => $value) {
                if ($write->fileKey === 'json') {
                    $currentValues[$key] = $value ?? '';

                    continue;
                }

                $currentValues = TranslationArray::setNestedValue($currentValues, $key, $value ?? '');
            }

            /** @var non-empty-list<array{path: string, contents: string, values: array<string, mixed>, type: 'json'|'php'}> $artifacts */
            $artifacts = [$this->translationArtifact($write->source, $write->fileKey, $write->locale, $currentValues)];
            $metadataArtifact = $this->sourceHashMetadataArtifact($write);

            if ($metadataArtifact !== null) {
                $artifacts[] = $metadataArtifact;
            }

            $this->publishArtifactsAtomically($artifacts);
        });
        $this->flushSourceCache($write->source);

        if ($write->values !== []) {
            // Visitors may read these words on any page, so the stored pages are made again: once, however many files change.
            defer(static function (): void {
                event(new StoredCopiesOutdated);
            }, 'capell-translation-manager:stored-copies', always: true);
        }
    }

    public function exportCsv(TranslationSourceData $source, string $fileKey, string $sourceLocale, string $targetLocale): string
    {
        $stream = fopen('php://temp', 'r+');

        throw_if($stream === false, InvalidArgumentException::class, 'Unable to open temporary translation CSV stream.');

        try {
            // Without this mark Excel reads the file in the system's own character set and shows "Ã¼" for "ü".
            fwrite($stream, "\u{FEFF}");
            fputcsv($stream, ['key', 'source_value', 'target_value', 'status'], escape: '\\');

            foreach ($this->comparison($source, $fileKey, $sourceLocale, $targetLocale) as $entry) {
                fputcsv($stream, [
                    $this->neutraliseCsvFormula($entry->key),
                    $this->neutraliseCsvFormula($entry->sourceValue ?? ''),
                    $this->neutraliseCsvFormula($entry->targetValue ?? ''),
                    $entry->status,
                ], escape: '\\');
            }

            rewind($stream);
            $contents = stream_get_contents($stream);

            return $contents === false ? '' : $contents;
        } finally {
            fclose($stream);
        }
    }

    public function importCsv(TranslationSourceData $source, string $fileKey, string $locale, string $contents, bool $dryRun = false): TranslationCsvImportResultData
    {
        $stream = fopen('php://temp', 'r+');

        throw_if($stream === false, InvalidArgumentException::class, 'Unable to open temporary translation CSV stream.');

        try {
            fwrite($stream, $this->readableCsv($contents));
            rewind($stream);

            $separator = $this->csvSeparator($contents);
            $headers = $this->readCsvHeaders($stream, $separator);
            $keyIndex = array_search('key', $headers, true);
            $targetValueIndex = array_search('target_value', $headers, true);

            throw_if(! is_int($keyIndex) || ! is_int($targetValueIndex), TranslationImportFormatException::class, 'csv_headers');

            $rows = [];
            $skippedCount = 0;
            $diagnostics = [];
            $position = 1;

            while (($row = fgetcsv($stream, separator: $separator, escape: '\\')) !== false) {
                $position++;
                $key = $this->csvCell($row, $keyIndex);

                if ($key === '') {
                    $skippedCount++;
                    if (count($diagnostics) < 10) {
                        $diagnostics[] = ['position' => $position, 'reason' => 'missing_key'];
                    }

                    continue;
                }

                $rows[] = ['position' => $position, 'key' => $key, 'value' => $this->csvCell($row, $targetValueIndex)];
            }

            $selection = TranslationImportFilter::filter(
                $rows,
                $source->key,
                $fileKey,
                $locale,
                $skippedCount,
                $diagnostics,
                fn (string $key, string $value): bool => $this->valueIsValid($source, $fileKey, $locale, $key, $value),
            );

            if (! $dryRun && $selection['values'] !== []) {
                $this->write(new TranslationWriteData(
                    source: $source,
                    fileKey: $fileKey,
                    locale: $locale,
                    values: $selection['values'],
                ));
            }

            return new TranslationCsvImportResultData(
                importedCount: count($selection['values']),
                skippedCount: $selection['skipped'],
                diagnostics: $selection['diagnostics'],
                dryRun: $dryRun,
            );
        } finally {
            fclose($stream);
        }
    }

    public function valueIsValid(TranslationSourceData $source, string $fileKey, string $locale, string $key, string $value): bool
    {
        try {
            $this->assertTranslationIntegrity(new TranslationWriteData($source, $fileKey, $locale, [$key => $value]));
        } catch (TranslationValidationException) {
            return false;
        }

        return true;
    }

    /**
     * What the target language already says stays: a copy only fills what is missing or blank there.
     *
     * @param  array<string, string>  $values
     * @param  array<string, string>  $translated
     * @return array<string, string>
     */
    private function withoutTranslatedKeys(string $fileKey, array $values, array $translated): array
    {
        $translated = array_filter($translated, static fn (string $value): bool => trim($value) !== '');
        $taken = $translated;

        if ($fileKey !== 'json') {
            // "nav.home" cannot be added beside a text called "nav", nor the other way round, without replacing it.
            foreach (array_keys($translated) as $key) {
                while (($dot = strrpos((string) $key, '.')) !== false) {
                    $key = substr((string) $key, 0, $dot);
                    $taken[$key] = '';
                }
            }
        }

        return array_filter($values, static function (string $key) use ($fileKey, $taken, $translated): bool {
            if (array_key_exists($key, $taken)) {
                return false;
            }

            while ($fileKey !== 'json' && ($dot = strrpos($key, '.')) !== false) {
                $key = substr($key, 0, $dot);

                if (array_key_exists($key, $translated)) {
                    return false;
                }
            }

            return true;
        }, ARRAY_FILTER_USE_KEY);
    }

    /**
     * @return array<int, TranslationEntryData>
     */
    private function comparisonWhileLocked(TranslationSourceData $source, string $fileKey, string $sourceLocale, string $targetLocale): array
    {
        $cacheKey = $this->comparisonCacheKey($source, $fileKey, $sourceLocale, $targetLocale);

        if (array_key_exists($cacheKey, $this->comparisonCache)) {
            return $this->comparisonCache[$cacheKey];
        }

        $fallbackLocale = $this->fallbackLocale($sourceLocale, $targetLocale);
        $sourceEntries = TranslationArray::flattenForEditor($this->read($source, $fileKey, $sourceLocale, false));
        $targetEntries = TranslationArray::flattenForEditor($this->read($source, $fileKey, $targetLocale, false));
        $fallbackEntries = $fallbackLocale === null ? [] : TranslationArray::flattenForEditor($this->read($source, $fileKey, $fallbackLocale, false));
        $targetSourceHashes = $this->readSourceHashMetadata($source, $fileKey, $targetLocale);
        $sourceModifiedAt = $this->fileModifiedAt($source, $fileKey, $sourceLocale);
        $targetModifiedAt = $this->fileModifiedAt($source, $fileKey, $targetLocale);
        $keys = collect([...array_keys($sourceEntries), ...array_keys($targetEntries)])->unique()->sort()->values();

        $entries = $keys
            ->map(function (string $key) use ($sourceEntries, $targetEntries, $fallbackEntries, $targetSourceHashes, $sourceModifiedAt, $targetModifiedAt): TranslationEntryData {
                $sourceEntry = $sourceEntries[$key] ?? ['value' => null, 'editable' => false, 'exists' => false];
                $targetEntry = $targetEntries[$key] ?? [
                    'value' => null,
                    'editable' => $sourceEntry['editable'],
                    'exists' => false,
                ];
                $fallbackEntry = $fallbackEntries[$key] ?? ['value' => null, 'editable' => false, 'exists' => false];
                $sourceValue = $sourceEntry['value'];
                $targetValue = $targetEntry['value'];
                $sourceExists = $sourceEntry['exists'];
                $targetExists = $targetEntry['exists'];
                $fallbackValue = $fallbackEntry['value'];

                return new TranslationEntryData(
                    key: $key,
                    sourceValue: is_string($sourceValue) ? $sourceValue : null,
                    targetValue: is_string($targetValue) ? $targetValue : null,
                    status: $this->status(
                        sourceExists: $sourceExists,
                        targetExists: $targetExists,
                        fallbackExists: $fallbackEntry['exists'],
                        sourceValue: is_string($sourceValue) ? $sourceValue : null,
                        targetValue: is_string($targetValue) ? $targetValue : null,
                        fallbackValue: is_string($fallbackValue) ? $fallbackValue : null,
                        sourceModifiedAt: $sourceModifiedAt,
                        targetModifiedAt: $targetModifiedAt,
                        sourceHash: is_string($sourceValue) ? $this->sourceHash($sourceValue) : null,
                        translatedSourceHash: $targetSourceHashes[$key] ?? null,
                    ),
                    editable: $sourceEntry['editable'] || $targetEntry['editable'],
                );
            })
            ->all();

        return $this->comparisonCache[$cacheKey] = $entries;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function withExclusiveWriteLock(string $path, Closure $callback): mixed
    {
        // The lock lives in storage, so taking it creates nothing beside the translations. A read must work on a host
        // whose release root is read-only; the publish step creates the translation directory when it writes.
        $lockPath = storage_path('framework/cache/capell-translation-manager/locks/' . hash('sha256', $path) . '.lock');
        $this->filesystem->ensureDirectoryExists(dirname($lockPath));

        try {
            // capell-security-scan: local-stream reads a lock file beside the translation files
            $lock = fopen($lockPath, 'c+b');
        } catch (Throwable $throwable) {
            throw TranslationFileWriteException::lockFailed($path, $throwable);
        }

        if ($lock === false) {
            throw TranslationFileWriteException::lockFailed($path);
        }

        try {
            if (! flock($lock, LOCK_EX)) {
                throw TranslationFileWriteException::lockFailed($path);
            }

            return $callback();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function assertTranslationIntegrity(TranslationWriteData $write): void
    {
        $sourceLocale = $write->sourceLocale ?? config('capell-translation-manager.source_locale', 'en');

        if (! is_string($sourceLocale) || $sourceLocale === '' || $sourceLocale === $write->locale) {
            return;
        }

        $sourceValues = TranslationArray::flattenStrings($this->read($write->source, $write->fileKey, $sourceLocale, false));

        foreach ($write->values as $key => $targetValue) {
            if (! is_string($targetValue)) {
                continue;
            }

            if ($targetValue === '') {
                continue;
            }

            $sourceValue = $sourceValues[$key] ?? null;
            if (! is_string($sourceValue)) {
                continue;
            }

            if ($sourceValue === '') {
                continue;
            }

            $this->assertPlaceholdersPreserved($key, $sourceValue, $targetValue);
            $this->assertPluralFormsPreserved($key, $write->locale, $sourceValue, $targetValue);
            $this->assertGlossaryTermsPreserved($key, $write->locale, $sourceValue, $targetValue);
        }
    }

    private function assertPlaceholdersPreserved(string $key, string $sourceValue, string $targetValue): void
    {
        // Laravel fills in :name, :Name and :NAME alike, and a translation may start with the word: ":Attribute muss ...".
        $targetPlaceholders = array_map(strtolower(...), $this->placeholders($targetValue));
        $missingPlaceholders = array_values(array_filter(
            $this->placeholders($sourceValue),
            static fn (string $placeholder): bool => ! in_array(strtolower($placeholder), $targetPlaceholders, true),
        ));

        throw_if($missingPlaceholders !== [], TranslationValidationException::class, __(
            'capell-translation-manager::package.validation_missing_placeholders',
            [
                'key' => $key,
                'placeholders' => implode(', ', $missingPlaceholders),
            ],
        ));
    }

    private function assertPluralFormsPreserved(string $key, string $locale, string $sourceValue, string $targetValue): void
    {
        $sourcePluralCount = substr_count($sourceValue, '|');

        // A pipe only separates plural forms in a plural string; "Home | About" is ordinary text.
        if ($sourcePluralCount === 0 || ! $this->isPluralString($sourceValue)) {
            return;
        }

        // Polish needs three forms where English has two, and Japanese one. Forms with their own numbers stay as they are.
        if (preg_match('/(?:^|\|)\s*[{\[]/', $sourceValue . '|' . $targetValue) !== 1
            && substr_count($targetValue, '|') + 1 === PluralForms::count($locale)) {
            return;
        }

        throw_unless(substr_count($targetValue, '|') === $sourcePluralCount, TranslationValidationException::class, __(
            'capell-translation-manager::package.validation_plural_forms',
            ['key' => $key],
        ));
    }

    private function isPluralString(string $value): bool
    {
        // Plural forms sit tight against the pipe ("One|Many") or start with a selector; a spaced
        // pipe is ordinary punctuation.
        return preg_match('/\S\|\S/', $value) === 1
            || preg_match('/(?:^|\|)\s*(?:\{[^}]*\}|\[[^\]]*\])/', $value) === 1
            || str_contains($value, ':count');
    }

    private function assertGlossaryTermsPreserved(string $key, string $locale, string $sourceValue, string $targetValue): void
    {
        foreach ($this->glossaryTerms($locale) as $sourceTerm => $targetTerm) {
            if (! str_contains(mb_strtolower($sourceValue), mb_strtolower($sourceTerm))) {
                continue;
            }

            throw_unless(str_contains(mb_strtolower($targetValue), mb_strtolower($targetTerm)), TranslationValidationException::class, __(
                'capell-translation-manager::package.validation_glossary_term',
                [
                    'key' => $key,
                    'source' => $sourceTerm,
                    'target' => $targetTerm,
                ],
            ));
        }
    }

    /**
     * @return array<string, string>
     */
    private function glossaryTerms(string $locale): array
    {
        $terms = config('capell-translation-manager.glossary.' . $locale, []);

        if (! is_array($terms)) {
            return [];
        }

        return collect($terms)
            ->filter(static fn (mixed $targetTerm, mixed $sourceTerm): bool => is_string($sourceTerm) && $sourceTerm !== '' && is_string($targetTerm) && $targetTerm !== '')
            ->all();
    }

    /**
     * @return list<string>
     */
    private function placeholders(string $value): array
    {
        preg_match_all('/(?<!:):[A-Za-z_]\w*/', $value, $matches);

        return array_values(array_unique($matches[0]));
    }

    /**
     * @return array<string, mixed>
     */
    private function read(TranslationSourceData $source, string $fileKey, string $locale, bool $forWrite): array
    {
        if (! $forWrite) {
            return $this->readMerged($source, $fileKey, $locale);
        }

        $path = $this->path($source, $fileKey, $locale, $forWrite);

        if ($fileKey === 'json') {
            if (! $this->filesystem->exists($path)) {
                return [];
            }

            try {
                $decoded = json_decode($this->filesystem->get($path), true, flags: JSON_THROW_ON_ERROR);

                return $this->validatedTranslationMap($decoded, 'JSON');
            } catch (Throwable $exception) {
                throw TranslationFileWriteException::readingFailed($path, $exception);
            }
        }

        if (! $this->filesystem->exists($path)) {
            return [];
        }

        try {
            $values = require $path;

            return $this->validatedTranslationMap($values, 'PHP');
        } catch (Throwable $throwable) {
            throw TranslationFileWriteException::readingFailed($path, $throwable);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedTranslationMap(mixed $values, string $format): array
    {
        if (! is_array($values)) {
            throw new RuntimeException(sprintf('%s translation files must contain a map.', $format));
        }

        $validated = [];

        foreach ($values as $key => $value) {
            if (! is_string($key)) {
                throw new RuntimeException(sprintf('%s translation file keys must be strings.', $format));
            }

            $validated[$key] = $value;
        }

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    private function readMerged(TranslationSourceData $source, string $fileKey, string $locale): array
    {
        $sourcePath = $this->rawPath($source->sourcePath, $fileKey, $locale);
        $overridePath = $this->rawPath($source->overridePath, $fileKey, $locale);
        $sourceValues = $this->readPath($sourcePath, $fileKey);

        if ($overridePath === $sourcePath) {
            return $sourceValues;
        }

        return array_replace_recursive($sourceValues, $this->readPath($overridePath, $fileKey));
    }

    /**
     * @return array<string, mixed>
     */
    private function readPath(string $path, string $fileKey): array
    {
        if (! $this->filesystem->exists($path)) {
            return [];
        }

        if ($fileKey === 'json') {
            $decoded = json_decode($this->filesystem->get($path), true);

            return is_array($decoded) ? $decoded : [];
        }

        $values = require $path;

        return is_array($values) ? $values : [];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array{path: string, contents: string, values: array<string, mixed>, type: 'json'|'php'}
     */
    private function translationArtifact(TranslationSourceData $source, string $fileKey, string $locale, array $values): array
    {
        $path = $this->path($source, $fileKey, $locale, true);

        if ($fileKey === 'json') {
            try {
                $encoded = json_encode($values === [] ? new stdClass : $values, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw TranslationFileWriteException::encodingFailed($path, $exception);
            }

            return [
                'path' => $path,
                'contents' => $encoded . PHP_EOL,
                'values' => $values,
                'type' => 'json',
            ];
        }

        return [
            'path' => $path,
            'contents' => $this->exportPhpArray($values),
            'values' => $values,
            'type' => 'php',
        ];
    }

    /**
     * @param  non-empty-list<array{path: string, contents: string, values: array<string, mixed>, type: 'json'|'php'}>  $artifacts
     */
    private function publishArtifactsAtomically(array $artifacts): void
    {
        /** @var array<string, string> $stagedPaths */
        $stagedPaths = [];
        /** @var array<string, array{exists: bool, contents: string|null}> $originals */
        $originals = [];
        $translationPath = $artifacts[0]['path'];
        $journalPath = $this->publicationJournalPath($translationPath);
        $journalPublished = false;

        try {
            foreach ($artifacts as $artifact) {
                $path = $artifact['path'];
                $this->filesystem->ensureDirectoryExists(dirname($path));
                $originals[$path] = $this->originalArtifact($path);
                $stagedPaths[$path] = $this->stageArtifact($artifact);
            }

            $this->publishPublicationJournal($journalPath, $originals, $stagedPaths);
            $journalPublished = true;

            foreach ($artifacts as $artifact) {
                $path = $artifact['path'];
                $this->publishStagedFile($stagedPaths[$path], $path);
            }

            if (! $this->filesystem->delete($journalPath)) {
                throw TranslationFileWriteException::publicationFailed($journalPath);
            }

            $journalPublished = false;
        } catch (Throwable $throwable) {
            if ($journalPublished && $this->filesystem->exists($journalPath)) {
                try {
                    $this->recoverInterruptedPublication($translationPath);
                } catch (Throwable $rollbackException) {
                    throw TranslationFileWriteException::rollbackFailed($translationPath, $rollbackException);
                }
            }

            throw $throwable;
        } finally {
            foreach ($stagedPaths as $temporaryPath) {
                if ($this->filesystem->exists($temporaryPath)) {
                    $this->filesystem->delete($temporaryPath);
                }
            }
        }
    }

    /**
     * @param  array{path: string, contents: string, values: array<string, mixed>, type: 'json'|'php'}  $artifact
     */
    private function stageArtifact(array $artifact): string
    {
        $temporaryPath = $this->stageContents($artifact['path'], $artifact['contents']);

        try {
            $this->validateStagedFile(
                $temporaryPath,
                $artifact['contents'],
                $artifact['values'],
                $artifact['type'],
                $artifact['path'],
            );
        } catch (Throwable $throwable) {
            $this->deleteTemporaryArtifact($temporaryPath);

            throw $throwable;
        }

        return $temporaryPath;
    }

    private function stageContents(string $path, string $contents): string
    {
        $temporaryPath = $path . '.tmp.' . bin2hex(random_bytes(8));

        try {
            $bytesWritten = $this->filesystem->put($temporaryPath, $contents, true);
        } catch (Throwable $throwable) {
            $this->deleteTemporaryArtifact($temporaryPath);

            throw TranslationFileWriteException::stagingFailed($path, $throwable);
        }

        if ($bytesWritten !== strlen($contents)) {
            $this->deleteTemporaryArtifact($temporaryPath);

            throw TranslationFileWriteException::stagingFailed($path);
        }

        try {
            if ($this->filesystem->get($temporaryPath) !== $contents) {
                throw TranslationFileWriteException::validationFailed($path);
            }
        } catch (TranslationFileWriteException $exception) {
            $this->deleteTemporaryArtifact($temporaryPath);

            throw $exception;
        } catch (Throwable $exception) {
            $this->deleteTemporaryArtifact($temporaryPath);

            throw TranslationFileWriteException::validationFailed($path, $exception);
        }

        return $temporaryPath;
    }

    /**
     * @param  array<string, mixed>  $expectedValues
     * @param  'json'|'php'  $type
     */
    private function validateStagedFile(
        string $temporaryPath,
        string $contents,
        array $expectedValues,
        string $type,
        string $path,
    ): void {
        try {
            if ($this->filesystem->get($temporaryPath) !== $contents) {
                throw TranslationFileWriteException::validationFailed($path);
            }

            $stagedValues = $type === 'json'
                ? json_decode($contents, true, flags: JSON_THROW_ON_ERROR)
                : (static fn (string $file): mixed => require $file)($temporaryPath);

            if ($stagedValues !== $expectedValues) {
                throw TranslationFileWriteException::validationFailed($path);
            }
        } catch (TranslationFileWriteException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw TranslationFileWriteException::validationFailed($path, $exception);
        }
    }

    /** @return array{path: string, contents: string, values: array<string, mixed>, type: 'json'}|null */
    private function sourceHashMetadataArtifact(TranslationWriteData $write): ?array
    {
        $sourceLocale = config('capell-translation-manager.source_locale', 'en');

        if (! is_string($sourceLocale) || $sourceLocale === '' || $sourceLocale === $write->locale) {
            return null;
        }

        $sourceValues = TranslationArray::flattenStrings($this->read($write->source, $write->fileKey, $sourceLocale, false));
        $metadata = $this->readSourceHashMetadata($write->source, $write->fileKey, $write->locale);

        foreach ($write->values as $key => $targetValue) {
            $sourceValue = $sourceValues[$key] ?? null;

            if (! is_string($sourceValue) || ! is_string($targetValue) || $targetValue === '') {
                unset($metadata[$key]);

                continue;
            }

            $metadata[$key] = $this->sourceHash($sourceValue);
        }

        $metadataPath = $this->metadataPath($write->source, $write->fileKey, $write->locale);

        try {
            $encoded = json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw TranslationFileWriteException::encodingFailed($metadataPath, $jsonException);
        }

        return [
            'path' => $metadataPath,
            'contents' => $encoded . PHP_EOL,
            'values' => $metadata,
            'type' => 'json',
        ];
    }

    /** @return array{exists: bool, contents: string|null} */
    private function originalArtifact(string $path): array
    {
        if (! $this->filesystem->exists($path)) {
            return ['exists' => false, 'contents' => null];
        }

        return ['exists' => true, 'contents' => $this->filesystem->get($path)];
    }

    private function publishStagedFile(string $temporaryPath, string $path): void
    {
        try {
            $published = $this->filesystem->move($temporaryPath, $path);
        } catch (Throwable $throwable) {
            throw TranslationFileWriteException::publicationFailed($path, $throwable);
        }

        if (! $published) {
            throw TranslationFileWriteException::publicationFailed($path);
        }

        // A rewritten PHP translation file must not keep serving its cached bytecode.
        if (str_ends_with($path, '.php') && function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
    }

    /**
     * @param  array<string, array{exists: bool, contents: string|null}>  $originals
     * @param  array<string, string>  $stagedPaths
     */
    private function publishPublicationJournal(string $journalPath, array $originals, array $stagedPaths): void
    {
        $artifacts = [];

        foreach ($originals as $path => $original) {
            $artifacts[] = [
                'path' => $path,
                'staged_path' => $stagedPaths[$path],
                'existed' => $original['exists'],
                'contents' => base64_encode($original['contents'] ?? ''),
            ];
        }

        try {
            $contents = json_encode([
                'version' => 1,
                'artifacts' => $artifacts,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
        } catch (JsonException $jsonException) {
            throw TranslationFileWriteException::encodingFailed($journalPath, $jsonException);
        }

        $this->publishContentsAtomically($journalPath, $contents);
    }

    private function recoverInterruptedPublication(string $translationPath): void
    {
        $journalPath = $this->publicationJournalPath($translationPath);

        if (! $this->filesystem->exists($journalPath)) {
            return;
        }

        try {
            $journal = json_decode($this->filesystem->get($journalPath), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable $throwable) {
            throw TranslationFileWriteException::rollbackFailed($translationPath, $throwable);
        }

        if (! is_array($journal) || ($journal['version'] ?? null) !== 1 || ! is_array($journal['artifacts'] ?? null)) {
            throw TranslationFileWriteException::rollbackFailed(
                $translationPath,
                new RuntimeException('Translation publication journal is invalid.'),
            );
        }

        $allowedPaths = [$translationPath, $translationPath . '.capell-meta.json'];

        foreach (array_reverse($journal['artifacts']) as $artifact) {
            if (! is_array($artifact)) {
                throw TranslationFileWriteException::rollbackFailed(
                    $translationPath,
                    new RuntimeException('Translation publication journal artifact is invalid.'),
                );
            }

            $path = $artifact['path'] ?? null;
            $stagedPath = $artifact['staged_path'] ?? null;
            $existed = $artifact['existed'] ?? null;
            $encodedContents = $artifact['contents'] ?? null;

            if (! is_string($path)
                || ! in_array($path, $allowedPaths, true)
                || ! is_string($stagedPath)
                || dirname($stagedPath) !== dirname($path)
                || ! str_starts_with(basename($stagedPath), basename($path) . '.tmp.')
                || ! is_bool($existed)
                || ! is_string($encodedContents)) {
                throw TranslationFileWriteException::rollbackFailed(
                    $translationPath,
                    new RuntimeException('Translation publication journal artifact is unsafe.'),
                );
            }

            $contents = base64_decode($encodedContents, true);

            if (! is_string($contents)) {
                throw TranslationFileWriteException::rollbackFailed(
                    $translationPath,
                    new RuntimeException('Translation publication journal contents are invalid.'),
                );
            }

            if (! $existed) {
                if ($this->filesystem->exists($path) && ! $this->filesystem->delete($path)) {
                    throw TranslationFileWriteException::publicationFailed($path);
                }
            } else {
                $this->publishContentsAtomically($path, $contents);
            }

            if ($this->filesystem->exists($stagedPath) && ! $this->filesystem->delete($stagedPath)) {
                throw TranslationFileWriteException::publicationFailed($stagedPath);
            }
        }

        if (! $this->filesystem->delete($journalPath)) {
            throw TranslationFileWriteException::publicationFailed($journalPath);
        }
    }

    private function publishContentsAtomically(string $path, string $contents): void
    {
        $temporaryPath = $this->stageContents($path, $contents);

        try {
            $this->publishStagedFile($temporaryPath, $path);
        } finally {
            $this->deleteTemporaryArtifact($temporaryPath);
        }
    }

    private function deleteTemporaryArtifact(string $path): void
    {
        if ($this->filesystem->exists($path)) {
            $this->filesystem->delete($path);
        }
    }

    private function publicationJournalPath(string $translationPath): string
    {
        return $translationPath . '.capell-transaction.json';
    }

    private function path(TranslationSourceData $source, string $fileKey, string $locale, bool $forWrite): string
    {
        $this->localeValidator->assertValid($locale);

        if ($fileKey === 'json') {
            return $this->basePath($source, $fileKey, $locale, $forWrite) . '/' . $locale . '.json';
        }

        $name = $this->phpFileName($fileKey);

        return $this->basePath($source, $fileKey, $locale, $forWrite) . '/' . $locale . '/' . $name . '.php';
    }

    private function metadataPath(TranslationSourceData $source, string $fileKey, string $locale): string
    {
        return $this->path($source, $fileKey, $locale, true) . '.capell-meta.json';
    }

    private function basePath(TranslationSourceData $source, string $fileKey, string $locale, bool $forWrite): string
    {
        if (! $forWrite) {
            $overridePath = $this->rawPath($source->overridePath, $fileKey, $locale);

            return $this->filesystem->exists($overridePath) ? $source->overridePath : $source->sourcePath;
        }

        if ($source->type === 'app') {
            return $source->sourcePath;
        }

        $overridePath = $this->rawPath($source->overridePath, $fileKey, $locale);

        if ($this->filesystem->exists($overridePath) || ! $source->sourceWritable) {
            return $source->overridePath;
        }

        return $source->sourcePath;
    }

    private function rawPath(string $basePath, string $fileKey, string $locale): string
    {
        if ($fileKey === 'json') {
            return $basePath . '/' . $locale . '.json';
        }

        return $basePath . '/' . $locale . '/' . $this->phpFileName($fileKey) . '.php';
    }

    private function existingPath(TranslationSourceData $source, string $fileKey, string $locale): ?string
    {
        foreach ([$source->overridePath, $source->sourcePath] as $basePath) {
            $path = $this->rawPath($basePath, $fileKey, $locale);

            if ($this->filesystem->exists($path)) {
                return $path;
            }
        }

        return null;
    }

    private function phpFileName(string $fileKey): string
    {
        if (! str_starts_with($fileKey, 'php:')) {
            throw new InvalidArgumentException(sprintf('Translation file key [%s] is not allowed.', $fileKey));
        }

        $name = substr($fileKey, 4);

        if ($name === '' || str_starts_with($name, '/') || str_contains($name, '\\') || str_contains($name, "\0")) {
            throw new InvalidArgumentException(sprintf('Translation file key [%s] is not allowed.', $fileKey));
        }

        foreach (explode('/', $name) as $segment) {
            if (in_array($segment, ['', '.', '..'], true)) {
                throw new InvalidArgumentException(sprintf('Translation file key [%s] is not allowed.', $fileKey));
            }
        }

        return $name;
    }

    private function status(
        bool $sourceExists,
        bool $targetExists,
        bool $fallbackExists,
        ?string $sourceValue,
        ?string $targetValue,
        ?string $fallbackValue,
        ?int $sourceModifiedAt,
        ?int $targetModifiedAt,
        ?string $sourceHash = null,
        ?string $translatedSourceHash = null,
    ): string {
        if (! $sourceExists && $targetExists) {
            return 'extra';
        }

        if (! $targetExists || $targetValue === null || $targetValue === '') {
            if ($fallbackExists && $fallbackValue !== null && $fallbackValue !== '') {
                return 'fallback';
            }

            return 'missing';
        }

        if ($sourceValue === $targetValue) {
            return 'same';
        }

        if ($sourceHash !== null && $translatedSourceHash !== null) {
            return $sourceHash === $translatedSourceHash ? 'changed' : 'stale';
        }

        if ($sourceModifiedAt !== null && $targetModifiedAt !== null && $sourceModifiedAt > $targetModifiedAt) {
            return 'stale';
        }

        return 'changed';
    }

    private function fileModifiedAt(TranslationSourceData $source, string $fileKey, string $locale): ?int
    {
        $path = $this->existingPath($source, $fileKey, $locale);

        if ($path === null) {
            return null;
        }

        $modifiedAt = $this->filesystem->lastModified($path);

        return is_int($modifiedAt) ? $modifiedAt : null;
    }

    private function fallbackLocale(string $sourceLocale, string $targetLocale): ?string
    {
        $fallbackLocale = config('app.fallback_locale');

        if (! is_string($fallbackLocale) || $fallbackLocale === '') {
            return null;
        }

        if (in_array($fallbackLocale, [$sourceLocale, $targetLocale], true)) {
            return null;
        }

        return $this->localeValidator->isValid($fallbackLocale) ? $fallbackLocale : null;
    }

    /**
     * @return array<string, string>
     */
    private function readSourceHashMetadata(TranslationSourceData $source, string $fileKey, string $locale): array
    {
        $path = $this->metadataPath($source, $fileKey, $locale);

        if (! $this->filesystem->exists($path)) {
            return [];
        }

        $decoded = json_decode($this->filesystem->get($path), true);

        if (! is_array($decoded)) {
            return [];
        }

        return collect($decoded)
            ->filter(static fn (mixed $hash, mixed $key): bool => is_string($key) && is_string($hash))
            ->all();
    }

    private function sourceHash(string $sourceValue): string
    {
        return hash('sha256', $sourceValue);
    }

    private function sourceCacheKey(TranslationSourceData $source): string
    {
        return hash('sha256', implode("\0", [
            $source->key,
            $source->sourcePath,
            $source->overridePath,
            $source->namespace ?? '',
            $source->type,
            $source->sourceWritable ? '1' : '0',
        ]));
    }

    private function filesCacheKey(TranslationSourceData $source, string $sourceLocale, string $targetLocale): string
    {
        return implode(':', [
            $this->sourceCacheKey($source),
            $sourceLocale,
            $targetLocale,
        ]);
    }

    private function comparisonCacheKey(TranslationSourceData $source, string $fileKey, string $sourceLocale, string $targetLocale): string
    {
        $fallbackLocale = config('app.fallback_locale');

        return implode(':', [
            $this->sourceCacheKey($source),
            $fileKey,
            $sourceLocale,
            $targetLocale,
            is_string($fallbackLocale) ? $fallbackLocale : '',
        ]);
    }

    private function flushSourceCache(TranslationSourceData $source): void
    {
        BuildTranslationMemorySuggestionsAction::forgetMemory();
        $sourceCacheKey = $this->sourceCacheKey($source);

        unset($this->localesCache[$sourceCacheKey]);

        foreach (array_keys($this->filesCache) as $cacheKey) {
            if (str_starts_with($cacheKey, $sourceCacheKey . ':')) {
                unset($this->filesCache[$cacheKey]);
            }
        }

        foreach (array_keys($this->comparisonCache) as $cacheKey) {
            if (str_starts_with($cacheKey, $sourceCacheKey . ':')) {
                unset($this->comparisonCache[$cacheKey]);
            }
        }
    }

    /**
     * @param  resource  $stream
     * @return array<int, string>
     */
    private function readCsvHeaders(mixed $stream, string $separator): array
    {
        $headers = fgetcsv($stream, separator: $separator, escape: '\\');

        throw_if($headers === false, TranslationImportFormatException::class, 'csv_headers');

        return array_map(
            static fn (mixed $header): string => ltrim(is_string($header) ? $header : '', "\u{FEFF}"),
            $headers,
        );
    }

    /** Excel's plain CSV is written in the Windows character set. */
    private function readableCsv(string $contents): string
    {
        return mb_check_encoding($contents, 'UTF-8')
            ? $contents
            : mb_convert_encoding($contents, 'UTF-8', 'Windows-1252');
    }

    /** Excel separates cells with a semicolon wherever the comma is the decimal sign, as in Germany. */
    private function csvSeparator(string $contents): string
    {
        $headers = (string) strtok($contents, "\r\n");

        return substr_count($headers, ';') > substr_count($headers, ',') ? ';' : ',';
    }

    /**
     * @param  array<int, string|null>  $row
     */
    private function csvCell(array $row, int $index): string
    {
        $value = $row[$index] ?? '';

        return is_string($value) ? $this->restoreCsvFormula($value) : '';
    }

    /**
     * Spreadsheets run cells that start with = + - @ or a control character as formulas, so
     * the export prefixes them with an apostrophe and the import removes it again.
     */
    private function neutraliseCsvFormula(string $value): string
    {
        return $this->startsLikeCsvFormula($value) ? "'" . $value : $value;
    }

    private function restoreCsvFormula(string $value): string
    {
        return $value !== '' && $value[0] === "'" && $this->startsLikeCsvFormula(substr($value, 1)) ? substr($value, 1) : $value;
    }

    /**
     * A value that starts with a formula character, or with an apostrophe in front of one, is
     * written with an extra apostrophe so the import can tell an escape from the original text.
     */
    private function startsLikeCsvFormula(string $value): bool
    {
        if ($value === '') {
            return false;
        }

        if (strpbrk($value[0], "=+-@\t\r") !== false) {
            return true;
        }

        return $value[0] === "'" && $this->startsLikeCsvFormula(substr($value, 1));
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function exportPhpArray(array $values): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nreturn " . $this->exportValue($values) . ";\n";
    }

    private function exportValue(mixed $value, int $depth = 0): string
    {
        if (! is_array($value)) {
            return var_export($value, true);
        }

        if ($value === []) {
            return '[]';
        }

        $indent = str_repeat('    ', $depth);
        $childIndent = str_repeat('    ', $depth + 1);
        $lines = ['['];

        foreach ($value as $key => $childValue) {
            $lines[] = sprintf(
                '%s%s => %s,',
                $childIndent,
                var_export($key, true),
                $this->exportValue($childValue, $depth + 1),
            );
        }

        $lines[] = $indent . ']';

        return implode(PHP_EOL, $lines);
    }
}
