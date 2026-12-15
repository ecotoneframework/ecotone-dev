<?php

declare(strict_types=1);

namespace Ecotone\SymfonyContainer;

use const DIRECTORY_SEPARATOR;

use Ecotone\Messaging\Support\AtomicFile;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

/**
 * licence Apache-2.0
 * @internal
 */
final class DumpedContainerDirectory
{
    private const LOADER_FILE = 'ecotone_container.php';
    private const CONTAINER_CLASS = 'EcotoneCachedContainer';
    private const CONTAINER_FOLDER_PREFIX = 'Container';
    private const REPLACED_CONTAINER_MARKER = '.replaced';
    private const UNFINISHED_COPY_PREFIX = 'copied_';
    private const REPLACED_CONTAINER_KEPT_FOR_SECONDS = 86400;
    private const REPLACED_CONTAINERS_KEPT = 10;
    private const LONGEST_SERVICE_FILE_NAME = 200;

    public function __construct(private readonly string $path)
    {
    }

    public function load(): ?Container
    {
        $loaderFile = $this->loaderFile();
        if (! is_file($loaderFile)) {
            return null;
        }

        $container = require $loaderFile;

        return $container instanceof Container ? $container : null;
    }

    public function dump(ContainerBuilder $containerBuilder): void
    {
        $files = $this->filesOf($containerBuilder);
        $containerFolder = dirname(array_key_first($files));

        foreach ($files as $file => $code) {
            $filePath = $this->path . DIRECTORY_SEPARATOR . $file;
            if (! is_file($filePath)) {
                AtomicFile::write($filePath, $code);
            }
        }
        AtomicFile::write($this->loaderFile(), self::loaderOf($containerFolder));

        $this->retireUnusedContainers();
    }

    /**
     * @return string[]
     */
    public function containerClassFiles(): array
    {
        $currentContainer = $this->currentContainer();

        return $currentContainer === null ? [] : [$currentContainer . DIRECTORY_SEPARATOR . self::CONTAINER_CLASS . '.php'];
    }

    public function clear(): void
    {
        is_file($this->loaderFile()) && @unlink($this->loaderFile());
        $this->clearKeepingContainerLoadable();
    }

    public function clearKeepingContainerLoadable(): void
    {
        $this->retireUnusedContainers();
        foreach (array_diff($this->storedPaths(), [...$this->containerFiles(), $this->loaderFile()]) as $storedPath) {
            if (is_dir($storedPath) && ! is_link($storedPath)) {
                (new self($storedPath))->clear();
                @rmdir($storedPath);
            } else {
                @unlink($storedPath);
            }
        }
    }

    public function rebuildContainerOnNextBoot(string $incompleteContainerFolder): void
    {
        $currentContainer = $this->currentContainer();
        if ($currentContainer !== null && basename($currentContainer) === $incompleteContainerFolder) {
            @unlink($this->loaderFile());
        }
    }

    public function copyContainersTo(string $path): void
    {
        foreach ($this->containerFolders() as $containerFolder) {
            $copiedContainer = $path . DIRECTORY_SEPARATOR . basename($containerFolder);
            if (is_dir($copiedContainer)) {
                continue;
            }
            $unfinishedCopy = $path . DIRECTORY_SEPARATOR . self::UNFINISHED_COPY_PREFIX . basename($containerFolder);
            @mkdir($unfinishedCopy, 0775, true);
            foreach (glob($containerFolder . DIRECTORY_SEPARATOR . '*.php') ?: [] as $serviceFile) {
                $copiedFile = $unfinishedCopy . DIRECTORY_SEPARATOR . basename($serviceFile);
                @link($serviceFile, $copiedFile) || @copy($serviceFile, $copiedFile);
            }
            @rename($unfinishedCopy, $copiedContainer);
            $replacedMarker = $containerFolder . self::REPLACED_CONTAINER_MARKER;
            if (is_file($replacedMarker)) {
                @touch($copiedContainer . self::REPLACED_CONTAINER_MARKER, (int) filemtime($replacedMarker));
            }
        }
        (new self($path))->retireUnusedContainers();
    }

    private function retireUnusedContainers(): void
    {
        $this->markReplacedContainers();

        $replacedContainers = [];
        foreach ($this->containerFolders() as $containerFolder) {
            $replacedMarker = $containerFolder . self::REPLACED_CONTAINER_MARKER;
            if (is_file($replacedMarker)) {
                $replacedContainers[$containerFolder] = (int) @filemtime($replacedMarker);
            }
        }
        arsort($replacedContainers);

        $mostRecentlyReplaced = array_slice($replacedContainers, 0, self::REPLACED_CONTAINERS_KEPT);
        foreach ($replacedContainers as $containerFolder => $replacedAt) {
            if (! isset($mostRecentlyReplaced[$containerFolder]) || $replacedAt < time() - self::REPLACED_CONTAINER_KEPT_FOR_SECONDS) {
                $this->removeContainer($containerFolder);
            }
        }
    }

    private function markReplacedContainers(): void
    {
        $currentContainer = $this->currentContainer();
        foreach ($this->containerFolders() as $containerFolder) {
            $replacedMarker = $containerFolder . self::REPLACED_CONTAINER_MARKER;
            $isMarked = is_file($replacedMarker);
            if ($containerFolder === $currentContainer && $isMarked) {
                @unlink($replacedMarker);
            } elseif ($containerFolder !== $currentContainer && ! $isMarked) {
                @touch($replacedMarker);
            }
        }
    }

    private function removeContainer(string $containerFolder): void
    {
        array_map(static fn (string $file): bool => @unlink($file), glob($containerFolder . DIRECTORY_SEPARATOR . '*') ?: []);
        @rmdir($containerFolder);
        @unlink($containerFolder . self::REPLACED_CONTAINER_MARKER);
    }

    private function currentContainer(): ?string
    {
        $loader = is_file($this->loaderFile()) ? (string) @file_get_contents($this->loaderFile()) : '';

        return preg_match('/\b' . self::CONTAINER_FOLDER_PREFIX . '\w+(?=\/' . self::CONTAINER_CLASS . ')/', $loader, $match) === 1
            ? $this->path . DIRECTORY_SEPARATOR . $match[0]
            : null;
    }

    private function loaderFile(): string
    {
        return $this->path . DIRECTORY_SEPARATOR . self::LOADER_FILE;
    }

    /**
     * @return string[]
     */
    private function containerFiles(): array
    {
        $containerFiles = [];
        foreach ($this->containerFolders() as $containerFolder) {
            $containerFiles[] = $containerFolder;
            $containerFiles[] = $containerFolder . self::REPLACED_CONTAINER_MARKER;
        }

        return $containerFiles;
    }

    /**
     * @return string[]
     */
    private function containerFolders(): array
    {
        return array_values(array_filter(
            $this->storedPaths(),
            static fn (string $storedPath): bool => str_starts_with(basename($storedPath), self::CONTAINER_FOLDER_PREFIX) && is_dir($storedPath),
        ));
    }

    /**
     * @return string[]
     */
    private function storedPaths(): array
    {
        return array_map(
            fn (string $name): string => $this->path . DIRECTORY_SEPARATOR . $name,
            array_values(array_diff(@scandir($this->path) ?: [], ['.', '..'])),
        );
    }

    /**
     * @return array<string, string>
     */
    private function filesOf(ContainerBuilder $containerBuilder): array
    {
        $files = array_filter(
            (new PhpDumper($containerBuilder))->dump([
                'class' => self::CONTAINER_CLASS,
                'base_class' => '\\' . ResilientDumpedContainer::class,
                'as_files' => true,
                'debug' => false,
                'build_time' => 0,
            ]),
            static fn (string $file): bool => str_contains($file, '/'),
            ARRAY_FILTER_USE_KEY,
        );

        return self::withShortenedServiceFileNames($files);
    }

    /**
     * @param array<string, string> $files
     * @return array<string, string>
     */
    private static function withShortenedServiceFileNames(array $files): array
    {
        $shortenedNames = [];
        foreach (array_keys($files) as $file) {
            $name = basename($file, '.php');
            if (strlen($name) > self::LONGEST_SERVICE_FILE_NAME) {
                $shortenedNames[$name] = substr($name, 0, self::LONGEST_SERVICE_FILE_NAME - 33) . '_' . md5($name);
            }
        }
        if ($shortenedNames === []) {
            return $files;
        }

        $renamedFiles = [];
        foreach ($files as $file => $code) {
            $renamedFiles[strtr($file, $shortenedNames)] = strtr($code, $shortenedNames);
        }

        return $renamedFiles;
    }

    private static function loaderOf(string $containerFolder): string
    {
        $containerClass = '\\' . $containerFolder . '\\' . self::CONTAINER_CLASS;
        $containerClassFile = $containerFolder . '/' . self::CONTAINER_CLASS . '.php';

        return <<<PHP
            <?php

            if (! is_file(__DIR__ . '/{$containerClassFile}')) {
                return null;
            }
            if (! class_exists({$containerClass}::class, false)) {
                require_once __DIR__ . '/{$containerClassFile}';
            }

            return new {$containerClass}([], __DIR__ . '/{$containerFolder}');
            PHP;
    }
}
