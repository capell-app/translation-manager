<?php

declare(strict_types=1);

namespace Capell\TranslationManager\Support;

use Capell\TranslationManager\Contracts\TranslationSourceResolver;
use Capell\TranslationManager\Data\TranslationSourceData;
use Composer\InstalledVersions;
use Illuminate\Translation\Translator;
use InvalidArgumentException;
use ReflectionClass;

final class ConfigTranslationSourceResolver implements TranslationSourceResolver
{
    /**
     * @var array<int, TranslationSourceData>|null
     */
    private ?array $resolvedSources = null;

    /**
     * @var array<string, list<string>>|null
     */
    private ?array $registeredNamespaces = null;

    public function sources(): array
    {
        if ($this->resolvedSources !== null) {
            return $this->resolvedSources;
        }

        $this->resolvedSources = collect([
            $this->appSource(),
            ...$this->packageSources(),
            ...$this->vendorSources(),
        ])
            ->filter(fn (TranslationSourceData $source): bool => is_dir($source->sourcePath))
            ->unique(fn (TranslationSourceData $source): string => $source->key)
            ->sortBy(fn (TranslationSourceData $source): string => $source->label)
            ->values()
            ->all();

        return $this->resolvedSources;
    }

    public function source(string $key): TranslationSourceData
    {
        $source = collect($this->sources())->first(
            fn (TranslationSourceData $candidate): bool => $candidate->key === $key,
        );

        return $source instanceof TranslationSourceData
            ? $source
            : throw new InvalidArgumentException(sprintf('Translation source [%s] is not configured.', $key));
    }

    private function appSource(): TranslationSourceData
    {
        $config = config('capell-translation-manager.app_source', []);
        $path = $config['path'] ?? null;
        $sourcePath = is_string($path) && $path !== '' ? $path : lang_path();
        $key = $config['key'] ?? 'app';
        $label = $config['label'] ?? $this->defaultAppSourceLabel();
        $writable = $config['writable'] ?? true;

        return new TranslationSourceData(
            key: is_string($key) ? $key : 'app',
            label: is_string($label) ? $label : $this->defaultAppSourceLabel(),
            sourcePath: $sourcePath,
            overridePath: $sourcePath,
            namespace: null,
            type: 'app',
            sourceWritable: is_bool($writable) ? $writable : true,
        );
    }

    private function defaultAppSourceLabel(): string
    {
        return (string) __('capell-translation-manager::package.application_source');
    }

    /**
     * @return array<int, TranslationSourceData>
     */
    private function packageSources(): array
    {
        $sources = $this->composerPackageSources();
        $packagePaths = config('capell-translation-manager.package_paths', []);

        if (! is_array($packagePaths)) {
            return [];
        }

        foreach ($packagePaths as $packagePath) {
            if (! is_string($packagePath)) {
                continue;
            }

            if ($packagePath === '') {
                continue;
            }

            $languagePaths = glob($packagePath, GLOB_ONLYDIR);

            foreach (is_array($languagePaths) ? $languagePaths : [] as $languagePath) {
                $source = $this->packageSourceFromPath($languagePath);

                if ($source instanceof TranslationSourceData) {
                    $sources[] = $source;
                }
            }
        }

        return $sources;
    }

    /**
     * @return array<int, TranslationSourceData>
     */
    private function composerPackageSources(): array
    {
        $sources = [];

        foreach (InstalledVersions::getInstalledPackages() as $packageName) {
            $packagePath = InstalledVersions::getInstallPath($packageName);

            if (! is_string($packagePath)) {
                continue;
            }

            $source = $this->packageSourceFromPath($packagePath . '/resources/lang');

            if ($source instanceof TranslationSourceData) {
                $sources[] = $source;
            }
        }

        return $sources;
    }

    private function packageSourceFromPath(string $languagePath): ?TranslationSourceData
    {
        $packagePath = dirname($languagePath, 2);
        $composerPath = $packagePath . '/composer.json';

        if (! is_file($composerPath)) {
            return null;
        }

        // capell-security-scan: local-stream reads a package's composer.json in the local installation
        $composer = json_decode((string) file_get_contents($composerPath), true);

        if (! is_array($composer) || ! isset($composer['name']) || ! is_string($composer['name'])) {
            return null;
        }

        $packageName = $composer['name'];
        $namespace = $this->registeredNamespace($languagePath, $this->packageTranslationNamespace($composer, $packageName));
        $label = str($packageName)->after('/')->headline()->toString();

        return new TranslationSourceData(
            key: 'package:' . $packageName,
            label: $label,
            sourcePath: $languagePath,
            overridePath: lang_path('vendor/' . $namespace),
            namespace: $namespace,
            type: 'package',
            sourceWritable: config('capell-translation-manager.package_source_writes', false) === true,
        );
    }

    /**
     * Laravel reads a site's own copy of a package's wording from the folder named after the namespace the package
     * registered. A copy saved under any other name is never shown, so the guess only stands in for a package that
     * is switched off.
     */
    private function registeredNamespace(string $languagePath, string $guess): string
    {
        $namespaces = $this->registeredNamespaces()[(string) realpath($languagePath)] ?? [];

        return $namespaces === [] || in_array($guess, $namespaces, true) ? $guess : $namespaces[0];
    }

    /**
     * @return array<string, list<string>>
     */
    private function registeredNamespaces(): array
    {
        if ($this->registeredNamespaces !== null) {
            return $this->registeredNamespaces;
        }

        $registered = [];

        foreach (resolve(Translator::class)->getLoader()->namespaces() as $namespace => $path) {
            $directory = realpath($path);

            if ($directory !== false) {
                $registered[$directory][] = $namespace;
            }
        }

        return $this->registeredNamespaces = $registered;
    }

    /**
     * @param  array<string, mixed>  $composer
     */
    private function packageTranslationNamespace(array $composer, string $packageName): string
    {
        $providers = $composer['extra']['laravel']['providers'] ?? [];
        $provider = is_array($providers) ? collect($providers)->first(fn (mixed $candidate): bool => is_string($candidate)) : null;

        if (! is_string($provider) || ! class_exists($provider)) {
            return str_replace('/', '-', $packageName);
        }

        $reflection = new ReflectionClass($provider);

        if (! $reflection->hasProperty('name')) {
            return str_replace('/', '-', $packageName);
        }

        $property = $reflection->getProperty('name');

        if (! $property->isStatic() || ! $property->isPublic()) {
            return str_replace('/', '-', $packageName);
        }

        $value = $property->getValue();

        return is_string($value) && $value !== ''
            ? $value
            : str_replace('/', '-', $packageName);
    }

    /**
     * @return array<int, TranslationSourceData>
     */
    private function vendorSources(): array
    {
        $sources = [];
        $vendors = config('capell-translation-manager.vendor_namespaces', []);

        if (! is_array($vendors)) {
            return [];
        }

        foreach ($vendors as $namespace => $config) {
            if (! is_string($namespace)) {
                continue;
            }

            if (! is_array($config)) {
                continue;
            }

            $path = $config['path'] ?? null;
            if (! is_string($path)) {
                continue;
            }

            if ($path === '') {
                continue;
            }

            $sources[] = new TranslationSourceData(
                key: 'vendor:' . $namespace,
                label: (string) ($config['label'] ?? str($namespace)->headline()->toString()),
                sourcePath: $path,
                overridePath: lang_path('vendor/' . $namespace),
                namespace: $namespace,
                type: 'vendor',
                sourceWritable: (bool) ($config['writable'] ?? false),
            );
        }

        return $sources;
    }
}
