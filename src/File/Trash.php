<?php declare(strict_types=1);

namespace Contribute\File;

/**
 * Move files to the trash of the contributions, never remove them.
 *
 * The files of files/contribution are moved to files/contribution_trash and the
 * other files of files/ to files/contribution_trash/files, with the same tree,
 * so they can be restored by a simple move. The trash is never purged.
 */
class Trash
{
    /**
     * @var string
     */
    protected $basePath;

    /**
     * @var callable|null
     */
    protected $protectDir;

    /**
     * @param callable|null $protectDir Create and protect a directory from a
     *   direct web access. Return false on failure.
     */
    public function __construct(string $basePath, ?callable $protectDir = null)
    {
        $this->basePath = rtrim($basePath, '/');
        $this->protectDir = $protectDir;
    }

    /**
     * Get the trash path of a path relative to files/.
     */
    public function trashPath(string $relativePath): string
    {
        $relativePath = ltrim($relativePath, '/');
        return strpos($relativePath, 'contribution/') === 0
            ? $this->basePath . '/contribution_trash/' . substr($relativePath, 13)
            : $this->basePath . '/contribution_trash/files/' . $relativePath;
    }

    /**
     * Move a file relative to files/ to the trash.
     *
     * When an identical file is already in the trash, the file is kept in
     * place. When another file has the same name, a suffix is appended.
     *
     * @return string|null The path in the trash, or null when not moved.
     */
    public function move(string $relativePath): ?string
    {
        $relativePath = ltrim($relativePath, '/');
        if (!static::isSafePath($relativePath)) {
            return null;
        }
        $source = $this->basePath . '/' . $relativePath;
        if (!is_file($source) || is_link($source)) {
            return null;
        }

        $target = $this->trashPath($relativePath);
        if ($this->protectDir && !($this->protectDir)($this->basePath . '/contribution_trash')) {
            return null;
        }
        $dir = dirname($target);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return null;
        }

        if (file_exists($target)) {
            if (filesize($target) === filesize($source)
                && hash_file('sha256', $target) === hash_file('sha256', $source)
            ) {
                return null;
            }
            $index = 1;
            while (file_exists($target . '.' . $index)) {
                ++$index;
            }
            $target .= '.' . $index;
        }

        if (@rename($source, $target)) {
            return $target;
        }

        // The rename may fail across file systems: the source is removed only
        // when the copy is identical.
        if (@copy($source, $target)
            && filesize($source) === filesize($target)
            && hash_file('sha256', $source) === hash_file('sha256', $target)
        ) {
            @unlink($source);
            return $target;
        }
        if (file_exists($target) && file_exists($source)) {
            @unlink($target);
        }
        return null;
    }

    /**
     * Get the stored files of a proposal (store names in files/contribution).
     *
     * @return string[]
     */
    public static function proposalStores(array $proposal): array
    {
        $stores = [];
        $medias = $proposal['media'] ?? [];
        $fileDatas = $proposal['file'] ?? [];
        foreach (is_array($medias) ? $medias : [] as $media) {
            foreach (is_array($media['file'] ?? null) ? $media['file'] : [] as $fileData) {
                $fileDatas[] = $fileData;
            }
        }
        foreach (is_array($fileDatas) ? $fileDatas : [] as $fileData) {
            $store = is_array($fileData) ? ($fileData['proposed']['store'] ?? null) : null;
            if (is_string($store) && static::isSafeName($store)) {
                $stores[$store] = $store;
            }
        }
        return array_values($stores);
    }

    /**
     * Check that a store name is a flat file name.
     */
    public static function isSafeName(string $name): bool
    {
        return $name !== ''
            && $name !== '.'
            && $name !== '..'
            && strpos($name, '/') === false
            && strpos($name, '\\') === false
            && strpos($name, "\0") === false;
    }

    /**
     * Check that a path relative to files/ does not go outside.
     */
    public static function isSafePath(string $path): bool
    {
        return $path !== ''
            && strpos($path, "\0") === false
            && strpos($path, '/') !== 0
            && !in_array('..', explode('/', $path), true);
    }
}
