<?php declare(strict_types=1);

namespace Contribute\Job;

use Contribute\Entity\Contribution;
use Contribute\File\Trash;
use Omeka\Job\AbstractJob;

/**
 * Check the files of the contributions and of their items, and repair them.
 *
 * No file is ever removed. A missing file is restored by a copy and the source
 * is kept. The orphan files are only listed, unless they are explicitly moved
 * to the trash, that is never purged.
 *
 * Arguments:
 * - mode: "check" (default, nothing is modified) or "repair".
 * - create_media: in repair mode, create the media of a validated contribution
 *   whose file is not attached to the item.
 * - check_content: compare the pdf files with their contribution (pages,
 *   creator, title) to list the suspect ones. Requires pdfinfo and pdftotext.
 * - trash_orphans: in repair mode, move the files of files/contribution that
 *   are used by no contribution to files/contribution_trash.
 * - check_media_hashes: check the hash of the original file of each media.
 * - sync_index: in check mode, fill the index of the files too.
 * - restore_by_date: in repair mode, restore a missing file without recorded
 *   hash when it is the single candidate by date, confirmed by its content.
 *   Else, it is only listed as a candidate.
 *
 * A missing file is restored only when its content is certain: same hash than
 * the recorded one, or, without recorded hash, single candidate of a single
 * file by date and extension, confirmed by its content (number of pages,
 * creator or title). The other candidates are listed in the report.
 *
 * The report is written in files/contribution_report, protected.
 */
class RecoverContributionFiles extends AbstractJob
{
    /**
     * @var \Doctrine\DBAL\Connection
     */
    protected $connection;

    /**
     * @var \Laminas\Log\Logger
     */
    protected $logger;

    /**
     * @var \Omeka\Stdlib\Cli
     */
    protected $cli;

    /**
     * @var string
     */
    protected $basePath;

    /**
     * @var bool
     */
    protected $repair = false;

    /**
     * @var array Inventory of the files keyed by path relative to files/.
     */
    protected $files = [];

    /**
     * @var array Relative paths keyed by size.
     */
    protected $bySize = [];

    /**
     * @var array Hashes keyed by relative path.
     */
    protected $hashes = [];

    /**
     * @var array Report rows.
     */
    protected $rows = [];

    /**
     * @var array Counts by category.
     */
    protected $counts = [];

    /**
     * @var array Keys of the report rows, to skip the duplicates.
     */
    protected $rowKeys = [];

    /**
     * @var array Number of issues that the repair or the creation of media can
     * fix.
     */
    protected $repairable = ['repair' => 0, 'media' => 0];

    /**
     * @var array Number of pages by pdf file.
     */
    protected $pages = [];

    /**
     * @var bool
     */
    protected $restoreByDate = false;

    /**
     * @var string|null
     */
    protected $pdfinfo;

    /**
     * @var string|null
     */
    protected $pdftotext;

    public function perform(): void
    {
        $services = $this->getServiceLocator();
        $this->connection = $services->get('Omeka\Connection');
        $this->logger = $services->get('Omeka\Logger');
        $this->cli = $services->get('Omeka\Cli');

        if (!$services->get('Omeka\File\Store') instanceof \Omeka\File\Store\Local) {
            $this->logger->warn(
                'The file store is not local: the files of the contributions cannot be checked automatically.' // @translate
            );
            return;
        }

        $config = $services->get('Config');
        $this->basePath = rtrim($config['file_store']['local']['base_path'] ?: (OMEKA_PATH . '/files'), '/');
        $this->repair = $this->getArg('mode') === 'repair';
        $createMedia = $this->repair && !empty($this->getArg('create_media'));
        $checkContent = !empty($this->getArg('check_content'));
        $trashOrphans = $this->repair && !empty($this->getArg('trash_orphans'));
        $checkMediaHashes = !empty($this->getArg('check_media_hashes'));
        $this->restoreByDate = $this->repair && !empty($this->getArg('restore_by_date'));

        // The content is used to confirm a file recovered by date, and to list
        // the suspect files when asked. Without pdftotext, only the number of
        // pages and the metadata of the pdf are compared.
        $this->pdfinfo = $this->cli->getCommandPath('pdfinfo') ?: null;
        $this->pdftotext = $this->pdfinfo ? ($this->cli->getCommandPath('pdftotext') ?: null) : null;
        if (!$this->pdfinfo) {
            $this->logger->warn(
                'The command pdfinfo (package poppler-utils) is not available: the content of the files cannot be checked.' // @translate
            );
            $checkContent = false;
        } elseif (!$this->pdftotext) {
            $this->logger->warn(
                'The command pdftotext (package poppler-utils) is not available: only the number of pages and the metadata of the files are checked.' // @translate
            );
        }

        if ($this->repair) {
            $this->logger->notice('Repair of the files of the contributions started.'); // @translate
        } else {
            $this->logger->notice('Check of the files of the contributions started.'); // @translate
        }

        $this->inventory();
        $contributions = $this->loadContributions();

        $steps = [
            fn () => $this->checkContributionFiles($contributions, $checkContent),
            fn () => $this->checkValidatedContributions($contributions, $createMedia, $checkContent),
            fn () => $this->checkMediaFiles($checkMediaHashes),
            fn () => $this->checkSharedFiles($contributions),
            fn () => $this->checkOrphans($contributions, $trashOrphans),
        ];
        foreach ($steps as $step) {
            $this->keepConnection();
            if ($this->shouldStop()) {
                $this->logger->warn('The job was stopped before the end of the check.'); // @translate
                $this->finish();
                return;
            }
            $step();
            $this->keepConnection();
        }

        if ($this->repair || !empty($this->getArg('sync_index'))) {
            $this->syncIndex();
        }

        $this->finish();
    }

    /**
     * Reconnect to the database after a long check without query.
     *
     * The hash of a large directory may exceed the timeout of the server.
     */
    protected function keepConnection(): void
    {
        try {
            $this->connection->executeQuery('SELECT 1')->fetchOne();
        } catch (\Throwable $e) {
            $this->connection->close();
            $this->connection->connect();
        }
    }

    /**
     * List the files of files/original, files/contribution and of the trash.
     */
    protected function inventory(): void
    {
        $storageIds = $this->connection
            ->executeQuery('SELECT `storage_id` FROM `media` WHERE `storage_id` IS NOT NULL')
            ->fetchFirstColumn();
        $hasDigitalObject = (bool) $this->connection
            ->executeQuery("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'digital_object' LIMIT 1")
            ->fetchOne();
        if ($hasDigitalObject) {
            $storageIds = array_merge($storageIds, $this->connection
                ->executeQuery('SELECT `storage_id` FROM `digital_object` WHERE `storage_id` IS NOT NULL')
                ->fetchFirstColumn());
        }
        $referenceds = array_fill_keys($storageIds, true);

        foreach (['original', 'contribution', 'contribution_trash'] as $dir) {
            $path = $this->basePath . '/' . $dir;
            if (!is_dir($path)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $fileinfo) {
                if (!$fileinfo->isFile() || strpos($fileinfo->getFilename(), '.') === 0) {
                    continue;
                }
                $relativePath = substr($fileinfo->getPathname(), strlen($this->basePath) + 1);
                $extension = strtolower($fileinfo->getExtension());
                $orphan = $dir === 'contribution_trash';
                if ($dir === 'original') {
                    $sub = substr($relativePath, 9);
                    $storageId = strlen($extension) ? substr($sub, 0, -strlen($extension) - 1) : $sub;
                    $orphan = !isset($referenceds[$storageId]);
                }
                $this->addFile($relativePath, $dir, $fileinfo->getSize(), $fileinfo->getMTime(), $orphan);
            }
        }
    }

    protected function addFile(string $relativePath, string $dir, int $size, int $mtime, bool $orphan): void
    {
        $this->files[$relativePath] = [
            'path' => $relativePath,
            'dir' => $dir,
            'size' => $size,
            'mtime' => $mtime,
            'extension' => strtolower(pathinfo($relativePath, PATHINFO_EXTENSION)),
            'orphan' => $orphan,
        ];
        $this->bySize[$size][] = $relativePath;
    }

    protected function loadContributions(): array
    {
        $contributions = [];
        $rows = $this->connection
            ->executeQuery('SELECT `id`, `resource_id`, `proposal`, `created`, `modified` FROM `contribution` ORDER BY `id` ASC')
            ->fetchAllAssociative();
        foreach ($rows as $row) {
            $proposal = json_decode((string) $row['proposal'], true) ?: [];
            $contributions[(int) $row['id']] = [
                'id' => (int) $row['id'],
                'item' => $row['resource_id'] ? (int) $row['resource_id'] : null,
                'created' => $row['created'],
                'modified' => $row['modified'] ?: $row['created'],
                'files' => static::proposedFiles($proposal),
                'creators' => static::proposedValues($proposal, 'dcterms:creator'),
                'title' => static::proposedValues($proposal, 'dcterms:title')[0] ?? '',
            ];
        }
        return $contributions;
    }

    /**
     * Check that each file of each contribution exists and is the uploaded one,
     * and restore the missing ones.
     */
    protected function checkContributionFiles(array $contributions, bool $checkContent): void
    {
        $timeOffset = $this->timeOffset();

        $missings = [];
        foreach ($contributions as $contribution) {
            // A contribution may have attachments (forms, authorizations…)
            // that are not the work: it is suspect only when no file matches.
            $suspects = [];
            $hasMatch = false;
            foreach ($contribution['files'] as $file) {
                $path = 'contribution/' . $file['store'];
                if (!Trash::isSafeName($file['store'])) {
                    $this->add('unsafe store', $contribution, $path, 'The store is not a flat file name.'); // @translate
                    continue;
                }
                if (isset($this->files[$path])) {
                    $match = $this->checkPresentFile($contribution, $file, $path, $checkContent);
                    $hasMatch = $hasMatch || $match === true;
                    if ($match === false) {
                        $suspects[] = $path;
                    }
                    continue;
                }
                // The copy of a validated contribution is not needed when the
                // item has the media: it is checked separately.
                if ($contribution['item']) {
                    continue;
                }
                $missings[] = $file + [
                    'contribution' => $contribution['id'],
                    'extension' => strtolower(pathinfo($file['store'], PATHINFO_EXTENSION)),
                    // A file may have been moved when the contribution was
                    // submitted, not only at its last modification.
                    'references' => array_values(array_unique([
                        strtotime((string) $contribution['created']) + $timeOffset,
                        strtotime((string) $contribution['modified']) + $timeOffset,
                    ])),
                ];
            }
            if (!$hasMatch) {
                foreach ($suspects as $path) {
                    $this->add('suspect', $contribution, $path, 'The content of the file does not match the contribution (pages, creator, title): check it.'); // @translate
                }
            }
        }

        // A file moved to the trash by a previous version keeps its store name,
        // that is random and unique, so it is the missing file.
        foreach ($missings as $key => $missing) {
            $trashed = 'contribution_trash/' . $missing['store'];
            if (isset($this->files[$trashed])
                && (empty($missing['sha256']) || $this->hash($trashed) === $missing['sha256'])
            ) {
                $this->restore($trashed, 'contribution/' . $missing['store'], 'restored from trash', $contributions[$missing['contribution']]);
                unset($missings[$key]);
            }
        }

        // Search the missing files with a recorded hash in all directories.
        $withoutHash = [];
        foreach ($missings as $key => $missing) {
            if (empty($missing['sha256'])) {
                $withoutHash[$key] = $missing;
                continue;
            }
            $contribution = $contributions[$missing['contribution']];
            $found = $this->findByHash($missing['sha256'], $missing['size']);
            if ($found === null) {
                $this->add('lost', $contribution, 'contribution/' . $missing['store'], 'No file with the recorded hash was found. Ask the contributor to submit the file again.'); // @translate
                continue;
            }
            $this->restore($found, 'contribution/' . $missing['store'], 'restored by hash', $contribution);
        }

        if (!$withoutHash) {
            return;
        }

        // Without hash, match by date and extension only the single candidate
        // of a single missing file, then confirm it by its content.
        $orphans = [];
        foreach ($this->files as $relativePath => $file) {
            if ($file['orphan']) {
                $orphans[$relativePath] = $file + ['state' => null];
            }
        }
        $result = static::matchOrphans($withoutHash, $orphans, fn (string $path): string => $this->hash($path));
        foreach ($result['matches'] as $missingKey => $match) {
            $missing = $withoutHash[$missingKey];
            $contribution = $contributions[$missing['contribution']];
            $target = 'contribution/' . $missing['store'];
            $confirmation = $this->confirm($match['orphan'], $contribution, $missing);
            if ($confirmation === true && $this->restoreByDate) {
                $this->restore($match['orphan'], $target, 'restored by date, confirmed by content', $contribution);
            } elseif ($confirmation === true) {
                $this->add('candidate confirmed', $contribution, $target, 'A single file matches the date and the content: check it, then restore it with the repair by date.', $match['orphan']); // @translate
            } else {
                $this->add('candidate', $contribution, $target, $confirmation === false
                    ? 'A single file matches the date, but not the content: check it before attaching it.' // @translate
                    : 'A single file matches the date, but its content cannot be checked: check it before attaching it.', // @translate
                    $match['orphan']);
            }
        }
        $usedOrphans = [];
        foreach ($result['ambiguous'] as $missingKey => $orphanKeys) {
            $missing = $withoutHash[$missingKey];
            $contribution = $contributions[$missing['contribution']];
            $target = 'contribution/' . $missing['store'];
            // The declared number of pages distinguishes the files of a
            // contribution, for example a memoir and its forms.
            $samePages = $missing['pages']
                ? array_values(array_filter($orphanKeys, fn ($orphanKey) => $this->pdfPages($orphanKey) === $missing['pages']))
                : [];
            // Two works may have the same number of pages, so the creator or
            // the title is required too to choose one.
            $sameWork = array_values(array_filter($samePages, fn ($orphanKey) => $this->confirm($orphanKey, $contribution, ['pages' => null] + $missing) === true));
            if (count($sameWork) === 1 && !isset($usedOrphans[$sameWork[0]])) {
                $usedOrphans[$sameWork[0]] = true;
                if ($this->restoreByDate) {
                    $this->restore($sameWork[0], $target, 'restored by date, confirmed by content', $contribution);
                } else {
                    $this->add('candidate confirmed', $contribution, $target, 'A single file matches the date and the content: check it, then restore it with the repair by date.', $sameWork[0]); // @translate
                }
                continue;
            }
            // List first the candidates confirmed by their content.
            $confirmed = $samePages ?: array_values(array_filter($orphanKeys, fn ($orphanKey) => $this->confirm($orphanKey, $contribution, $missing) === true));
            $this->add('candidate', $contribution, $target,
                $confirmed
                    ? 'Several files match the date, and these ones match the content: check them before attaching one.' // @translate
                    : 'Several files match the date: check them before attaching one.', // @translate
                implode(' ; ', $confirmed ?: $orphanKeys));
        }
        foreach ($result['lost'] as $missingKey) {
            $missing = $withoutHash[$missingKey];
            $this->add('lost', $contributions[$missing['contribution']], 'contribution/' . $missing['store'],
                'No candidate file was found. Ask the contributor to submit the file again.'); // @translate
        }
    }

    /**
     * Check a present file and get the result of the check of its content.
     *
     * @return bool|null Null when the content is not checked.
     */
    protected function checkPresentFile(array $contribution, array $file, string $path, bool $checkContent): ?bool
    {
        if (!empty($file['sha256']) && $this->hash($path) !== $file['sha256']) {
            $found = $this->findByHash($file['sha256'], $file['size']);
            $this->add('changed', $contribution, $path, $found
                ? 'The file is not the uploaded one, that is available elsewhere.' // @translate
                : 'The file is not the uploaded one.', // @translate
                $found);
            return null;
        }
        return $checkContent && !$contribution['item']
            ? $this->confirm($path, $contribution, $file)
            : null;
    }

    /**
     * Check that each file of a validated contribution is a media of its item.
     */
    protected function checkValidatedContributions(array $contributions, bool $createMedia, bool $checkContent): void
    {
        foreach ($contributions as $contribution) {
            if (!$contribution['item'] || !$contribution['files']) {
                continue;
            }
            $medias = $this->connection->executeQuery(
                'SELECT `id`, `sha256`, `source`, `storage_id`, `extension` FROM `media` WHERE `item_id` = ?',
                [$contribution['item']]
            )->fetchAllAssociative();
            $mediaHashes = array_filter(array_column($medias, 'sha256'));
            $mediaSources = array_filter(array_column($medias, 'source'));
            $suspects = [];
            $hasMatch = false;
            $withoutMedia = [];
            $missingFiles = [];
            $hasMedia = false;
            foreach ($contribution['files'] as $file) {
                $path = 'contribution/' . $file['store'];
                $present = isset($this->files[$path]);
                $sha256 = $present ? $this->hash($path) : $file['sha256'];
                if (($sha256 && in_array($sha256, $mediaHashes, true))
                    || ($file['source'] !== '' && in_array($file['source'], $mediaSources, true))
                ) {
                    // The published file may be the one of another work.
                    $media = null;
                    foreach ($medias as $candidate) {
                        if (($sha256 && $candidate['sha256'] === $sha256) || (!$media && $candidate['source'] === $file['source'])) {
                            $media = $candidate;
                        }
                    }
                    $mediaPath = $media && $media['storage_id']
                        ? 'original/' . $media['storage_id'] . (strlen((string) $media['extension']) ? '.' . $media['extension'] : '')
                        : null;
                    $match = $checkContent && $mediaPath && isset($this->files[$mediaPath])
                        ? $this->confirm($mediaPath, $contribution, $file)
                        : null;
                    $hasMatch = $hasMatch || $match === true;
                    if ($match === false) {
                        $suspects[] = [(int) $media['id'], $mediaPath];
                    }
                    $hasMedia = true;
                    continue;
                }
                if (!$present) {
                    // Without file nor hash, the media cannot be compared, in
                    // particular when it was renamed: an item with as many
                    // media as files is presumed complete.
                    if (!$sha256 && count($medias) >= count($contribution['files'])) {
                        continue;
                    }
                    $missingFiles[] = $file;
                    continue;
                }
                $withoutMedia[] = $file;
            }
            // An attachment may be removed after the publication of the work,
            // but the work itself may be missing when the item has only an
            // attachment as media.
            if ($missingFiles) {
                $isWorkPublished = $hasMedia
                    || ($medias && $checkContent && $this->hasMediaMatchingContent($medias, $contribution, $missingFiles[0]));
                foreach ($missingFiles as $file) {
                    $path = 'contribution/' . $file['store'];
                    if ($isWorkPublished) {
                        $this->add('removed after publication', $contribution, $path, 'The file is missing, but the work is published: it may be an attachment removed after the publication.'); // @translate
                    } else {
                        $this->add('validated without file', $contribution, $path, 'The item has no media for this file and the file is missing.'); // @translate
                    }
                }
            }
            // When a file is published, the other ones are attachments that
            // are not published on purpose (forms, authorizations…).
            // An item with other media may publish a reworked file: the media
            // are created only for an item without any media.
            if (!$hasMedia && $withoutMedia) {
                // The work may be published as a reworked file (renamed,
                // converted, with a cover…): the media matches the contribution.
                $isPublished = $medias && $checkContent && $this->hasMediaMatchingContent($medias, $contribution, $withoutMedia[0]);
                $matches = [];
                foreach ($withoutMedia as $file) {
                    $matches[$file['store']] = $medias ? null : $this->confirm('contribution/' . $file['store'], $contribution, $file);
                }
                $hasWork = count($withoutMedia) > 1 && in_array(true, $matches, true);
                foreach ($withoutMedia as $file) {
                    $path = 'contribution/' . $file['store'];
                    if ($isPublished) {
                        $this->add('published reworked', $contribution, $path, 'The work is published as a reworked file: this file is an attachment or the original version.'); // @translate
                        continue;
                    }
                    if ($medias) {
                        $this->add('file not published', $contribution, $path, 'The item has other media: the file may have been replaced by a reworked one or not published on purpose.'); // @translate
                        continue;
                    }
                    // With several files, only the work is published, not the
                    // attachments (authorizations, forms…).
                    $match = $matches[$file['store']];
                    $isWork = count($withoutMedia) === 1 ? $match !== false : $match === true;
                    if (!$isWork && $hasWork) {
                        $this->add('file not published', $contribution, $path, 'This file does not match the work: it may be an attachment (authorization, form…), so it is not published.'); // @translate
                        continue;
                    }
                    if ($createMedia && $isWork && $this->createMedia($contribution, $file, $match === true)) {
                        continue;
                    }
                    if ($isWork) {
                        ++$this->repairable['media'];
                    }
                    $this->add('validated without media', $contribution, $path, $isWork
                        ? 'The item has no media: it can be created by the repair with the option to create the media.' // @translate
                        : 'The item has no media and the content of the file does not confirm that it is the work: check it.' // @translate
                    );
                }
            }
            if (!$hasMatch) {
                foreach ($suspects as [$mediaId, $mediaPath]) {
                    $this->add('suspect media', $contribution + ['media' => $mediaId], $mediaPath, 'The content of the media does not match the contribution (pages, creator, title): check it.'); // @translate
                }
            }
        }
    }

    /**
     * Check that the original file of each media of the items created by the
     * contributions exists, and restore it from an identical copy.
     *
     * The other media are checked by the module Easy Admin.
     */
    protected function checkMediaFiles(bool $checkHashes): void
    {
        $medias = $this->connection->executeQuery(
            'SELECT `media`.`id`, `media`.`item_id`, `media`.`storage_id`, `media`.`extension`, `media`.`sha256`, `media`.`size`, GROUP_CONCAT(DISTINCT `contribution`.`id` ORDER BY `contribution`.`id` SEPARATOR ", ") AS `contribution_ids`
            FROM `media`
            INNER JOIN `contribution` ON `contribution`.`resource_id` = `media`.`item_id`
            WHERE `media`.`has_original` = 1 AND `media`.`storage_id` IS NOT NULL
            GROUP BY `media`.`id`'
        )->fetchAllAssociative();
        foreach ($medias as $media) {
            $path = 'original/' . $media['storage_id'] . (strlen((string) $media['extension']) ? '.' . $media['extension'] : '');
            $row = ['id' => $media['contribution_ids'], 'item' => (int) $media['item_id'], 'media' => (int) $media['id']];
            if (isset($this->files[$path])) {
                if ($checkHashes && $media['sha256'] && $this->hash($path) !== strtolower($media['sha256'])) {
                    $found = $this->findByHash($media['sha256'], $media['size'] === null ? null : (int) $media['size']);
                    $this->add('media changed', $row, $path, $found
                        ? 'The original file of the media is not the ingested one, that is available elsewhere.' // @translate
                        : 'The original file of the media is not the ingested one.', // @translate
                        $found);
                }
                continue;
            }
            $found = $media['sha256']
                ? $this->findByHash($media['sha256'], $media['size'] === null ? null : (int) $media['size'])
                : null;
            if ($found === null) {
                $this->add('media without file', $row, $path, 'The original file of the media is missing and no identical copy was found.'); // @translate
                continue;
            }
            $this->restore($found, $path, 'media restored by hash', $row);
        }
    }

    /**
     * List the files used by several contributions.
     */
    protected function checkSharedFiles(array $contributions): void
    {
        $byStore = [];
        $byHash = [];
        foreach ($contributions as $contribution) {
            foreach ($contribution['files'] as $file) {
                $byStore[$file['store']][$contribution['id']] = $contribution['id'];
                $path = 'contribution/' . $file['store'];
                if (isset($this->files[$path])) {
                    $byHash[$this->hash($path)][$contribution['id']] = $contribution['id'];
                }
            }
        }
        foreach ($byStore as $store => $ids) {
            if (count($ids) > 1) {
                $ids = array_values($ids);
                $this->add('shared file', $contributions[$ids[0]], 'contribution/' . $store,
                    'The same stored file is used by several contributions: check that it is a common work.', // @translate
                    'contributions ' . implode(', ', $ids));
            }
        }
        foreach ($byHash as $ids) {
            if (count($ids) > 1) {
                $ids = array_values($ids);
                $this->add('same content', $contributions[$ids[0]], '',
                    'Several contributions have a file with the same content: check that it is a common work.', // @translate
                    'contributions ' . implode(', ', $ids));
            }
        }
    }

    /**
     * List the files of files/contribution used by no contribution.
     */
    protected function checkOrphans(array $contributions, bool $trashOrphans): void
    {
        $stores = [];
        foreach ($contributions as $contribution) {
            foreach ($contribution['files'] as $file) {
                $stores[$file['store']] = true;
            }
        }
        // The files removed or replaced by a contributor are known by the
        // index.
        $removeds = [];
        $rows = $this->connection->executeQuery(
            'SELECT `store`, `contribution_id`, `source_name`, `removed` FROM `contribution_file` WHERE `removed` IS NOT NULL ORDER BY `removed` ASC'
        )->fetchAllAssociative();
        foreach ($rows as $row) {
            $removeds[$row['store']] = $row;
        }

        $trash = $trashOrphans ? $this->trash() : null;
        // Keep the files uploaded recently: their proposal may be saved later.
        $limit = time() - 86400;
        foreach ($this->files as $relativePath => $file) {
            $store = substr($relativePath, 13);
            if ($file['dir'] !== 'contribution' || isset($stores[$store])) {
                continue;
            }
            $removed = $removeds[$store] ?? null;
            $contribution = $removed ? ['id' => (int) $removed['contribution_id']] : null;
            $category = $removed ? 'removed by contributor' : 'orphan';
            $detail = $removed
                ? 'Former file of the contribution, removed or replaced by the contributor on %1$s (%2$s).' // @translate
                : 'The file is used by no contribution.'; // @translate
            $args = $removed ? [$removed['removed'], $removed['source_name'] ?: '-'] : [];
            $target = $trash && $file['mtime'] < $limit ? $trash->move($relativePath) : null;
            if ($target) {
                $this->add($category . ' moved to trash', $contribution, $relativePath, $detail, substr($target, strlen($this->basePath) + 1), $args);
            } else {
                $this->add($category, $contribution, $relativePath, $detail, null, $args);
            }
        }
    }

    /**
     * Fill the index of the stored files from the proposals.
     */
    protected function syncIndex(): void
    {
        $services = $this->getServiceLocator();
        $entityManager = $services->get('Omeka\EntityManager');
        // The module manager does not give the instance of the module.
        require_once dirname(__DIR__, 2) . '/Module.php';
        $module = new \Contribute\Module();
        $module->setServiceLocator($services);

        $repository = $entityManager->getRepository(Contribution::class);
        $ids = $this->connection
            ->executeQuery('SELECT `id` FROM `contribution` ORDER BY `id` ASC')
            ->fetchFirstColumn();
        $count = 0;
        foreach ($ids as $id) {
            $contribution = $repository->find($id);
            if (!$contribution) {
                continue;
            }
            $module->syncContributionFiles($contribution);
            if (++$count % 100 === 0) {
                $entityManager->flush();
                $entityManager->clear();
                $repository = $entityManager->getRepository(Contribution::class);
            }
        }
        $entityManager->flush();
        $entityManager->clear();
    }

    /**
     * Copy a file to its expected path, the source is kept.
     */
    protected function restore(string $source, string $target, string $category, ?array $contribution): void
    {
        if (!$this->repair) {
            $restorables = [
                'restored by hash' => 'restorable by hash',
                'restored by date, confirmed by content' => 'restorable by date, confirmed by content',
                'media restored by hash' => 'media restorable by hash',
                'restored from trash' => 'restorable from trash',
            ];
            $this->add($restorables[$category] ?? 'restorable', $contribution, $target, 'The file can be restored by the repair.', $source); // @translate
            return;
        }
        $targetPath = $this->basePath . '/' . $target;
        if (file_exists($targetPath)) {
            $this->add('not restored', $contribution, $target, 'A file exists already at the expected path.', $source); // @translate
            return;
        }
        $dir = dirname($targetPath);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->add('not restored', $contribution, $target, 'The directory cannot be created.', $source); // @translate
            return;
        }
        if (!@copy($this->basePath . '/' . $source, $targetPath)
            || hash_file('sha256', $targetPath) !== $this->hash($source)
        ) {
            $this->add('not restored', $contribution, $target, 'The copy failed.', $source); // @translate
            return;
        }
        $this->addFile($target, strtok($target, '/'), (int) filesize($targetPath), time(), false);
        $this->hashes[$target] = $this->hash($source);
        $this->add($category, $contribution, $target, '', $source);
    }

    /**
     * Check if a media of the item matches the content of the contribution.
     */
    protected function hasMediaMatchingContent(array $medias, array $contribution, array $file): bool
    {
        foreach ($medias as $media) {
            if (!$media['storage_id']) {
                continue;
            }
            $mediaPath = 'original/' . $media['storage_id'] . (strlen((string) $media['extension']) ? '.' . $media['extension'] : '');
            if (isset($this->files[$mediaPath]) && $this->confirm($mediaPath, $contribution, $file) === true) {
                return true;
            }
        }
        return false;
    }

    protected function createMedia(array $contribution, array $file, bool $isConfirmed = true): bool
    {
        try {
            $isPublic = (bool) $this->connection
                ->executeQuery('SELECT `is_public` FROM `resource` WHERE `id` = ?', [$contribution['item']])
                ->fetchOne();
            $media = $this->getServiceLocator()->get('Omeka\ApiManager')->create('media', [
                'o:item' => ['o:id' => $contribution['item']],
                'o:ingester' => 'contribution',
                'store' => $file['store'],
                'o:source' => $file['source'] !== '' ? $file['source'] : $file['store'],
                'sha256' => $file['sha256'],
                // A file whose content is not confirmed is checked before.
                'o:is_public' => $isConfirmed && $isPublic,
            ])->getContent();
        } catch (\Throwable $e) {
            $this->add('media not created', $contribution, 'contribution/' . $file['store'], $e->getMessage());
            return false;
        }
        // The check of the media files uses the inventory made before.
        $original = 'original/' . $media->filename();
        if (is_file($this->basePath . '/' . $original)) {
            $this->addFile($original, 'original', (int) filesize($this->basePath . '/' . $original), time(), false);
        }
        if ($isConfirmed) {
            $this->add('media created', $contribution, 'contribution/' . $file['store'], '', 'media #' . $media->id());
        } else {
            $detail = 'The content of the file cannot be checked (not a pdf or no pdfinfo): the media is private, check that it is the work and not an attachment.'; // @translate
            $this->add('media created unconfirmed', $contribution, 'contribution/' . $file['store'], $detail, 'media #' . $media->id());
        }
        return true;
    }

    /**
     * Find a file by its hash, preferably in files/contribution.
     */
    protected function findByHash(string $sha256, ?int $size): ?string
    {
        $sha256 = strtolower($sha256);
        $paths = $size === null ? array_keys($this->files) : ($this->bySize[$size] ?? []);
        usort($paths, fn ($a, $b) => [$this->files[$a]['dir'] !== 'contribution', $a] <=> [$this->files[$b]['dir'] !== 'contribution', $b]);
        foreach ($paths as $path) {
            if ($this->hash($path) === $sha256) {
                return $path;
            }
        }
        return null;
    }

    protected function hash(string $relativePath): string
    {
        return $this->hashes[$relativePath] ??= (string) @hash_file('sha256', $this->basePath . '/' . $relativePath);
    }

    /**
     * Check that a pdf file matches a contribution.
     *
     * @return bool|null Null when the content cannot be checked.
     */
    /**
     * Get the id of a check or a repair of the files started recently and not
     * ended, for example after a double click.
     */
    public static function runningJobId(\Doctrine\DBAL\Connection $connection): ?int
    {
        $id = $connection->executeQuery(
            'SELECT `id` FROM `job` WHERE `class` = ? AND `status` IN ("starting", "in_progress") AND (`started` IS NULL OR `started` > DATE_SUB(NOW(), INTERVAL 1 HOUR)) ORDER BY `id` DESC LIMIT 1',
            [static::class]
        )->fetchOne();
        return $id ? (int) $id : null;
    }

    /**
     * Get the number of pages of a pdf file.
     */
    protected function pdfPages(string $relativePath): ?int
    {
        if (array_key_exists($relativePath, $this->pages)) {
            return $this->pages[$relativePath];
        }
        $pages = null;
        if ($this->pdfinfo && strtolower(pathinfo($relativePath, PATHINFO_EXTENSION)) === 'pdf') {
            $output = [];
            exec($this->pdfinfo . ' ' . escapeshellarg($this->basePath . '/' . $relativePath) . ' 2>/dev/null', $output, $code);
            if ($code === 0 && preg_match('~^Pages:\s*(\d+)~m', implode("\n", $output), $matches)) {
                $pages = (int) $matches[1];
            }
        }
        return $this->pages[$relativePath] = $pages;
    }

    protected function confirm(string $relativePath, array $contribution, array $file): ?bool
    {
        if (!$this->pdfinfo || strtolower(pathinfo($relativePath, PATHINFO_EXTENSION)) !== 'pdf') {
            return null;
        }
        [$text, $pages] = static::pdfContent($this->basePath . '/' . $relativePath, $this->pdfinfo, $this->pdftotext);
        return static::matchContent($text, $pages, $contribution['creators'], $contribution['title'], $file['pages'] ?? null);
    }

    /**
     * Get the text of the first pages and the metadata of a pdf, and its pages.
     *
     * @return array The text and the number of pages, or null.
     */
    public static function pdfContent(string $filepath, string $pdfinfo, ?string $pdftotext): array
    {
        // The errors of a damaged or protected pdf are not logged.
        $run = function (string $command): string {
            $output = [];
            exec($command . ' 2>/dev/null', $output, $code);
            return $code === 0 ? implode("\n", $output) : '';
        };
        $path = escapeshellarg($filepath);
        $info = $run($pdfinfo . ' ' . $path);
        $pages = preg_match('~^Pages:\s*(\d+)~m', $info, $matches) ? (int) $matches[1] : null;
        $text = $pdftotext ? $run($pdftotext . ' -l 3 ' . $path . ' -') : '';
        return [$text . ' ' . $info, $pages];
    }

    /**
     * Compare a text extracted from a file with the metadata of a contribution.
     *
     * The file matches when its number of pages is the declared one, or when
     * the surname of each creator is found, or when most of the significant
     * words of the title are found.
     *
     * @return bool|null Null when there is nothing to compare.
     */
    public static function matchContent(string $text, ?int $pages, array $creators, string $title, ?int $declaredPages): ?bool
    {
        $normalize = function (string $string): string {
            if (class_exists('Normalizer')) {
                $string = \Normalizer::normalize($string, \Normalizer::FORM_KD) ?: $string;
            }
            $string = (string) preg_replace('~\p{Mn}+~u', '', $string);
            return ' ' . trim((string) preg_replace('~[^a-z0-9]+~', ' ', mb_strtolower($string))) . ' ';
        };
        $text = $normalize($text);
        if (trim($text) === '' && !$pages) {
            return null;
        }
        if ($declaredPages && $pages && $declaredPages === $pages) {
            return true;
        }

        // An email set as creator is not a name.
        $surnames = [];
        foreach ($creators as $creator) {
            if (strpos($creator, '@') !== false) {
                continue;
            }
            $surname = explode(',', $creator)[0];
            foreach (explode(' ', trim($normalize($surname))) as $word) {
                if (mb_strlen($word) > 2) {
                    $surnames[] = $word;
                }
            }
        }
        if ($surnames && !array_filter($surnames, fn ($word) => strpos($text, ' ' . $word . ' ') === false)) {
            return true;
        }

        $words = array_unique(array_filter(explode(' ', trim($normalize($title))), fn ($word) => mb_strlen($word) > 3));
        if (count($words) >= 3) {
            $found = count(array_filter($words, fn ($word) => strpos($text, ' ' . $word . ' ') !== false));
            if ($found / count($words) >= 0.6) {
                return true;
            }
        }

        return ($surnames || count($words) >= 3 || $declaredPages) ? false : null;
    }

    /**
     * Calibrate the offset between file system times and database datetimes.
     */
    protected function timeOffset(): int
    {
        $medias = $this->connection
            ->executeQuery('SELECT `media`.`storage_id`, `media`.`extension`, `resource`.`created` FROM `media` INNER JOIN `resource` ON `resource`.`id` = `media`.`id` WHERE `media`.`storage_id` IS NOT NULL AND `media`.`has_original` = 1 ORDER BY `media`.`id` DESC LIMIT 200')
            ->fetchAllAssociative();
        $offsets = [];
        foreach ($medias as $media) {
            $path = 'original/' . $media['storage_id'] . (strlen((string) $media['extension']) ? '.' . $media['extension'] : '');
            if (isset($this->files[$path])) {
                $offsets[] = $this->files[$path]['mtime'] - strtotime($media['created']);
            }
        }
        if (!$offsets) {
            return 0;
        }
        sort($offsets);
        return $offsets[intdiv(count($offsets), 2)];
    }

    protected function trash(): Trash
    {
        $directoryManager = $this->getServiceLocator()->get('Common\DirectoryManager');
        return new Trash($this->basePath, fn (string $dir): bool => (bool) $directoryManager->checkDestinationDir($dir, true));
    }

    /**
     * @param string $detail A translatable message, formatted with the args.
     */
    protected function add(string $category, ?array $contribution, string $path, string $detail, ?string $other = null, array $args = []): void
    {
        // The same issue may be found from several identical files.
        $key = implode('|', [$category, $contribution['id'] ?? '', $contribution['media'] ?? '', $path, $other ?? '']);
        if (isset($this->rowKeys[$key])) {
            return;
        }
        $this->rowKeys[$key] = true;
        if (in_array($category, ['candidate confirmed', 'media restorable by hash', 'restorable', 'restorable by date, confirmed by content', 'restorable by hash', 'restorable from trash'], true)) {
            ++$this->repairable['repair'];
        }
        $this->counts[$category] = ($this->counts[$category] ?? 0) + 1;
        $this->rows[] = [
            $category,
            $contribution['id'] ?? '',
            $contribution['item'] ?? '',
            $contribution['media'] ?? '',
            $path,
            $other ?? '',
            $detail,
            $args,
        ];
    }

    /**
     * Get the translatable labels of the categories of the report.
     */
    public static function categoryLabels(): array
    {
        return [
            'candidate' => 'candidate', // @translate
            'candidate confirmed' => 'candidate confirmed by content', // @translate
            'changed' => 'changed file', // @translate
            'file not published' => 'file not published', // @translate
            'lost' => 'lost file', // @translate
            'media changed' => 'media changed', // @translate
            'media created' => 'media created', // @translate
            'media created unconfirmed' => 'media created, content not confirmed', // @translate
            'media not created' => 'media not created', // @translate
            'media restorable by hash' => 'media restorable by hash', // @translate
            'media restored by hash' => 'media restored by hash', // @translate
            'media without file' => 'media without file', // @translate
            'not restored' => 'not restored', // @translate
            'orphan' => 'orphan', // @translate
            'orphan moved to trash' => 'orphan moved to trash', // @translate
            'published reworked' => 'published as a reworked file', // @translate
            'removed by contributor' => 'removed by the contributor', // @translate
            'removed by contributor moved to trash' => 'removed by the contributor, moved to trash', // @translate
            'removed after publication' => 'removed after the publication', // @translate
            'restorable' => 'restorable', // @translate
            'restorable by date, confirmed by content' => 'restorable by date, confirmed by content', // @translate
            'restorable by hash' => 'restorable by hash', // @translate
            'restorable from trash' => 'restorable from the trash', // @translate
            'restored from trash' => 'restored from the trash', // @translate
            'restored by date, confirmed by content' => 'restored by date, confirmed by content', // @translate
            'restored by hash' => 'restored by hash', // @translate
            'same content' => 'same content', // @translate
            'shared file' => 'shared file', // @translate
            'suspect' => 'suspect file', // @translate
            'suspect media' => 'suspect media', // @translate
            'unsafe store' => 'unsafe store', // @translate
            'validated without file' => 'validated without file', // @translate
            'validated without media' => 'validated without media', // @translate
        ];
    }

    /**
     * Write the report with the module Spreadsheet, that displays it in a table.
     */
    protected function finishWithSpreadsheet(\Spreadsheet\Stdlib\Registry $registry): void
    {
        $translator = $this->getServiceLocator()->get('MvcTranslator');
        $labels = static::categoryLabels();
        $columns = [
            ['key' => 'category', 'label' => 'Category'], // @translate
            ['key' => 'contribution', 'label' => 'Contribution', 'type' => 'api:contributions'], // @translate
            ['key' => 'item', 'label' => 'Item', 'type' => 'item'], // @translate
            ['key' => 'media', 'label' => 'Media', 'type' => 'media'], // @translate
            ['key' => 'file', 'label' => 'File'], // @translate
            ['key' => 'other_file', 'label' => 'Other file'], // @translate
            ['key' => 'detail', 'label' => 'Detail'], // @translate
        ];
        foreach ($columns as &$column) {
            $column['header'] = $translator->translate($column['label']);
        }
        unset($column);

        $mode = $this->repair ? 'repair' : 'check';
        $writer = $registry->createWriter('Contribute', 'contribution_files_' . $mode, $columns, $this->job, 'report', 'Contribution files (' . $mode . ')');
        foreach ($this->rows as $row) {
            $args = array_pop($row);
            $row[0] = $translator->translate($labels[$row[0]] ?? $row[0]);
            $row[6] = $row[6] === '' ? '' : vsprintf($translator->translate($row[6]), $args);
            $writer->writeRow($row);
        }
        $meta = $writer->close();

        $this->logSummary();
        $this->logger->notice(
            'Report ({count} rows): {link}{report}{link_end}.', // @translate
            [
                'count' => $meta['rows'],
                'link' => sprintf('<a href="%s">', htmlspecialchars($this->getServiceLocator()->get('ViewHelperManager')->get('url')(
                    'admin/spreadsheet/output',
                    ['module' => 'Contribute', 'file' => $meta['file']]
                ))),
                'report' => $meta['file'],
                'link_end' => '</a>',
            ]
        );
        $this->logByCategory();
    }

    protected function finish(): void
    {
        $services = $this->getServiceLocator();

        // The page of the contributions proposes the repair only when needed.
        $services->get('Omeka\Settings')->set('contribute_files_repairable', $this->repairable + ['job_id' => $this->job->getId()]);

        $translator = $services->get('MvcTranslator');
        $labels = static::categoryLabels();

        // The module Spreadsheet displays the report in a table. Else or on
        // error, the report is a tsv file.
        if ($this->rows && $services->has('Spreadsheet\Registry')) {
            try {
                $this->finishWithSpreadsheet($services->get('Spreadsheet\Registry'));
                return;
            } catch (\Throwable $e) {
                $this->logger->warn(
                    'The report cannot be written with the module Spreadsheet, so it is written as a tsv file: {message}', // @translate
                    ['message' => $e->getMessage()]
                );
            }
        }

        $directoryManager = $services->get('Common\DirectoryManager');
        $dir = $this->basePath . '/contribution_report';
        // The report contains private data, so the fallback is the temp dir
        // of the server, not a public directory.
        if ($this->rows && !$directoryManager->checkDestinationDir($dir, true)) {
            $dir = rtrim($services->get('Config')['temp_dir'] ?? '', '/') ?: sys_get_temp_dir();
            $this->logger->warn(
                'The report is written in the temporary directory {directory}: check the rights of the directory files/contribution_report.', // @translate
                ['directory' => $dir]
            );
        }
        $reportPath = null;
        if ($this->rows && is_dir($dir) && is_writeable($dir)) {
            $reportPath = $dir . '/contribution-files-' . date('Ymd-His') . '-job' . $this->job->getId() . '-' . ($this->repair ? 'repair' : 'check') . '.tsv';
            $handle = fopen($reportPath, 'w');
            if ($handle) {
                fputcsv($handle, [
                    $translator->translate('Category'), // @translate
                    $translator->translate('Contribution'), // @translate
                    $translator->translate('Item'), // @translate
                    $translator->translate('Media'), // @translate
                    $translator->translate('File'), // @translate
                    $translator->translate('Other file'), // @translate
                    $translator->translate('Detail'), // @translate
                ], "\t", '"', '');
                foreach ($this->rows as $row) {
                    $args = array_pop($row);
                    $row[0] = $translator->translate($labels[$row[0]] ?? $row[0]);
                    $row[6] = $row[6] === '' ? '' : vsprintf($translator->translate($row[6]), $args);
                    fputcsv($handle, $row, "\t", '"', '');
                }
                fclose($handle);
            } else {
                $reportPath = null;
            }
        }

        // The report in the protected directory is downloadable by the admins.
        $link = '';
        if ($reportPath && strpos($reportPath, $this->basePath . '/contribution_report/') === 0) {
            try {
                $url = $this->getServiceLocator()->get('ViewHelperManager')->get('url');
                $link = sprintf('<a href="%s">', htmlspecialchars($url('admin/contribution/default', ['action' => 'report'], ['query' => ['file' => basename($reportPath)]])));
            } catch (\Throwable $e) {
                $link = '';
            }
        }
        $this->logSummary();
        // In a separate short message, because a long message is truncated
        // without its links in the list of the logs.
        if ($reportPath) {
            $this->logger->notice(
                'Report: {link}{report}{link_end}.', // @translate
                [
                    'link' => $link,
                    // Display the path relative to the directory of the files.
                    'report' => strpos($reportPath, $this->basePath . '/') === 0 ? 'files/' . substr($reportPath, strlen($this->basePath) + 1) : $reportPath,
                    'link_end' => $link ? '</a>' : '',
                ]
            );
        }

        $this->logByCategory();
    }

    protected function logSummary(): void
    {
        $translator = $this->getServiceLocator()->get('MvcTranslator');
        $labels = static::categoryLabels();
        // The counts are files, the lists by category are contributions.
        $contributions = [];
        foreach ($this->rows as $row) {
            if ($row[1] !== '') {
                $contributions[$row[0]][$row[1]] = true;
            }
        }
        ksort($this->counts);
        $summary = [];
        foreach ($this->counts as $category => $count) {
            // Some issues are not related to a contribution (orphan files).
            $summary[] = isset($contributions[$category])
                ? sprintf(
                    $translator->translate('%1$s: %2$d contributions (%3$d files)'), // @translate
                    $translator->translate($labels[$category] ?? $category),
                    count($contributions[$category]),
                    $count
                )
                : sprintf(
                    $translator->translate('%1$s: %2$d files'), // @translate
                    $translator->translate($labels[$category] ?? $category),
                    $count
                );
        }
        $summary = $summary ? implode('; ', $summary) : $translator->translate('no issue'); // @translate
        $message = $this->repair
            ? 'Repair of the files of the contributions done: {summary}.' // @translate
            : 'Check of the files of the contributions done: {summary}.'; // @translate
        $this->logger->notice($message, ['summary' => $summary]);
    }

    protected function logByCategory(): void
    {
        $translator = $this->getServiceLocator()->get('MvcTranslator');
        $labels = static::categoryLabels();
        $byCategory = [];
        foreach ($this->rows as $row) {
            if ($row[1] !== '') {
                $byCategory[$row[0]][$row[1]] = $row[1];
            }
        }
        ksort($byCategory);
        foreach ($byCategory as $category => $ids) {
            $this->logger->info(
                '{category}: contributions {contribution_ids} ({count} files).', // @translate
                [
                    'category' => $translator->translate($labels[$category] ?? $category),
                    'count' => $this->counts[$category] ?? count($ids),
                    // The module Log links each contribution.
                    'contribution_ids' => implode(', ', $ids),
                ]
            );
        }
    }

    /**
     * Get the stored files of a proposal, with their metadata.
     */
    public static function proposedFiles(array $proposal): array
    {
        $files = [];
        $add = function ($fileData, array $media) use (&$files): void {
            $proposed = is_array($fileData) ? ($fileData['proposed'] ?? []) : [];
            if (!is_array($proposed) || empty($proposed['store']) || !is_string($proposed['store'])) {
                return;
            }
            $pages = $media['bibo:numPages'][0]['proposed']['@value'] ?? null;
            $files[] = [
                'store' => $proposed['store'],
                'source' => is_string($proposed['@value'] ?? null) ? $proposed['@value'] : '',
                'size' => isset($proposed['size']) && is_numeric($proposed['size']) ? (int) $proposed['size'] : null,
                'sha256' => isset($proposed['sha256']) && is_string($proposed['sha256']) ? strtolower($proposed['sha256']) : null,
                'pages' => is_numeric($pages) ? (int) $pages : null,
            ];
        };
        $medias = $proposal['media'] ?? [];
        foreach (is_array($medias) ? $medias : [] as $media) {
            $media = is_array($media) ? $media : [];
            foreach (is_array($media['file'] ?? null) ? $media['file'] : [] as $fileData) {
                $add($fileData, $media);
            }
        }
        foreach (is_array($proposal['file'] ?? null) ? $proposal['file'] : [] as $fileData) {
            $add($fileData, $proposal);
        }
        return $files;
    }

    public static function proposedValues(array $proposal, string $term): array
    {
        $values = [];
        foreach (is_array($proposal[$term] ?? null) ? $proposal[$term] : [] as $value) {
            $string = is_array($value) ? ($value['proposed']['@value'] ?? null) : null;
            if (is_string($string) && trim($string) !== '') {
                $values[] = trim($string);
            }
        }
        return $values;
    }

    /**
     * Match the missing files of the contributions with the orphan files.
     *
     * A missing file with a recorded hash is matched only by its hash. Else it
     * is matched by its extension, its size if known and its date, but only
     * when the orphan is its single candidate and is not a candidate for
     * another missing file, so a file is never assigned by a guess.
     *
     * @param array $missings Missing files with keys contribution, store,
     *   extension, references (timestamps, or reference for a single one),
     *   size and sha256 (or null).
     * @param array $orphans Orphan files with keys path, extension, mtime,
     *   size and state (null when available).
     * @param callable $hash Get the sha256 of a path.
     * @return array Keys "matches" (missing key => orphan key and method),
     *   "ambiguous" (missing key => candidate orphan keys) and "lost" (missing
     *   keys).
     */
    public static function matchOrphans(array $missings, array $orphans, callable $hash, int $window = 3600): array
    {
        $result = ['matches' => [], 'ambiguous' => [], 'lost' => []];
        $hashes = [];

        $candidates = [];
        foreach ($missings as $missingKey => $missing) {
            if (!empty($missing['sha256'])) {
                foreach (array_keys($orphans) as $orphanKey) {
                    $orphan = $orphans[$orphanKey];
                    if ($orphan['state'] !== null
                        || (($missing['size'] ?? null) !== null && isset($orphan['size']) && $orphan['size'] !== $missing['size'])
                    ) {
                        continue;
                    }
                    $hashes[$orphanKey] ??= $hash($orphan['path']);
                    if ($hashes[$orphanKey] === $missing['sha256']) {
                        $result['matches'][$missingKey] = ['orphan' => $orphanKey, 'method' => 'hash'];
                        $orphans[$orphanKey]['state'] = 'recovered';
                        continue 2;
                    }
                }
                $result['lost'][] = $missingKey;
                continue;
            }
            $candidates[$missingKey] = [];
        }

        // Without hash, list the candidates first, so a file wanted by several
        // contributions is detected whatever the order of the contributions.
        $wanted = [];
        foreach (array_keys($candidates) as $missingKey) {
            $missing = $missings[$missingKey];
            $references = $missing['references'] ?? [$missing['reference']];
            foreach ($orphans as $orphanKey => $orphan) {
                if ($orphan['state'] === null
                    && $orphan['extension'] === $missing['extension']
                    && (($missing['size'] ?? null) === null || !isset($orphan['size']) || $orphan['size'] === $missing['size'])
                    && array_filter($references, fn ($reference) => abs($orphan['mtime'] - $reference) <= $window)
                ) {
                    $candidates[$missingKey][] = $orphanKey;
                    $wanted[$orphanKey][] = $missingKey;
                }
            }
        }
        foreach ($candidates as $missingKey => $orphanKeys) {
            if (!$orphanKeys) {
                $result['lost'][] = $missingKey;
            } elseif (count($orphanKeys) === 1 && count($wanted[$orphanKeys[0]]) === 1) {
                $result['matches'][$missingKey] = ['orphan' => $orphanKeys[0], 'method' => 'date'];
            } else {
                $result['ambiguous'][$missingKey] = $orphanKeys;
            }
        }

        return $result;
    }
}
