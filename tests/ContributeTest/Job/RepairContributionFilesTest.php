<?php declare(strict_types=1);

namespace ContributeTest\Job;

use CommonTest\AbstractHttpControllerTestCase;
use Contribute\Job\RecoverContributionFiles;
use ContributeTest\ContributeTestTrait;

/**
 * Check and repair of the files of the contributions, without any removal.
 *
 * @group job
 * @group file
 */
class RepairContributionFilesTest extends AbstractHttpControllerTestCase
{
    use ContributeTestTrait;

    protected $startTime;

    protected $extraFiles = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
        $this->startTime = time();
    }

    public function tearDown(): void
    {
        $this->cleanupResources();
        foreach ($this->extraFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        foreach (glob($this->basePath() . '/contribution_report/contribution-files-*.tsv') ?: [] as $path) {
            if (filemtime($path) >= $this->startTime) {
                @unlink($path);
            }
        }
        $services = $this->getServiceLocator();
        if ($services->has('Spreadsheet\Registry')) {
            $registry = $services->get('Spreadsheet\Registry');
            foreach ($registry->search(['module' => 'Contribute']) as $output) {
                if (strtotime((string) $output['created']) >= $this->startTime) {
                    $registry->delete($output);
                }
            }
        }
        parent::tearDown();
    }

    protected function basePath(): string
    {
        return ($this->getServiceLocator()->get('Config')['file_store']['local']['base_path'] ?? null)
            ?: (OMEKA_PATH . '/files');
    }

    protected $lastJobId;

    protected function repairJob(array $args): void
    {
        $this->lastJobId = $this->runJob(RecoverContributionFiles::class, $args)->getId();
        // The job clears the entity manager, so the identity is detached.
        $this->getServiceLocator()->get('Omeka\EntityManager')->clear();
        $this->logout();
        $this->loginAdmin();
    }

    protected function proposalWithFile(int $templateId, string $store, string $content, bool $withHash = true): array
    {
        $proposed = ['@value' => 'memoire.txt', 'store' => $store];
        if ($withHash) {
            $proposed['size'] = strlen($content);
            $proposed['sha256'] = hash('sha256', $content);
        }
        return [
            'template' => $templateId,
            'media' => [['file' => [['original' => ['@value' => null], 'proposed' => $proposed]]]],
            'dcterms:title' => [['original' => ['@value' => null], 'proposed' => ['@value' => 'Repair ' . $store]]],
        ];
    }

    /**
     * The report is written by the module Spreadsheet when it is available.
     */
    protected function lastReport(): array
    {
        $services = $this->getServiceLocator();
        if ($services->has('Spreadsheet\Registry')) {
            $outputs = array_filter(
                $services->get('Spreadsheet\Registry')->search(['module' => 'Contribute', 'job_id' => $this->lastJobId]),
                fn ($output) => strtotime((string) $output['created']) >= $this->startTime
            );
            $paths = array_column($outputs, 'path');
        } else {
            $paths = glob($this->basePath() . '/contribution_report/contribution-files-*-job' . $this->lastJobId . '-*.tsv') ?: [];
        }
        $this->assertNotEmpty($paths, 'A report should be written');
        $rows = [];
        $handle = fopen($paths[0], 'r');
        while (($row = fgetcsv($handle, 0, "\t", '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($handle);
        return array_slice($rows, 1);
    }

    protected function reportHas(array $rows, string $category, int $contributionId): bool
    {
        foreach ($rows as $row) {
            // The report displays the translated label of the category.
            if ($row[0] === (RecoverContributionFiles::categoryLabels()[$category] ?? $category) && (int) $row[1] === $contributionId) {
                return true;
            }
        }
        return false;
    }

    /**
     * A missing file is restored from an identical copy of the trash, only by
     * the repair, and the copy of the trash is kept.
     */
    public function testMissingFileIsRestoredByHashFromTrash(): void
    {
        $template = $this->createContributiveTemplate('Repair Hash Test');
        $store = 'repair-' . uniqid() . '.txt';
        $content = 'Content of the memoir ' . uniqid();
        $path = $this->createTestFile($store, $content);
        $contribution = $this->createContribution(null, $this->proposalWithFile($template->id(), $store, $content));

        $trashDir = $this->basePath() . '/contribution_trash';
        if (!is_dir($trashDir)) {
            mkdir($trashDir, 0775, true);
        }
        $trashed = $trashDir . '/moved-' . uniqid() . '.txt';
        rename($path, $trashed);
        $this->extraFiles[] = $trashed;

        $this->repairJob(['mode' => 'check']);
        $this->assertFileDoesNotExist($path, 'The check should not modify any file');
        $this->assertTrue($this->reportHas($this->lastReport(), 'restorable by hash', $contribution->id()));

        $this->repairJob(['mode' => 'repair']);
        $this->assertFileExists($path, 'The repair should restore the file');
        $this->assertStringEqualsFile($path, $content);
        $this->assertFileExists($trashed, 'The source of the copy should be kept');
    }

    /**
     * A missing file without any copy is reported as lost.
     */
    public function testMissingFileWithoutCopyIsLost(): void
    {
        $template = $this->createContributiveTemplate('Repair Lost Test');
        $store = 'repair-lost-' . uniqid() . '.txt';
        $content = 'Lost ' . uniqid();
        $path = $this->createTestFile($store, $content);
        $contribution = $this->createContribution(null, $this->proposalWithFile($template->id(), $store, $content));
        unlink($path);

        $this->repairJob(['mode' => 'repair']);
        $this->assertFileDoesNotExist($path);
        $this->assertTrue($this->reportHas($this->lastReport(), 'lost', $contribution->id()));
    }

    /**
     * A file replaced after the upload is reported.
     */
    public function testChangedFileIsReported(): void
    {
        $template = $this->createContributiveTemplate('Repair Changed Test');
        $store = 'repair-changed-' . uniqid() . '.txt';
        $path = $this->createTestFile($store, 'Uploaded');
        $contribution = $this->createContribution(null, $this->proposalWithFile($template->id(), $store, 'Uploaded'));
        file_put_contents($path, 'Replaced');

        $this->repairJob(['mode' => 'check']);
        $this->assertTrue($this->reportHas($this->lastReport(), 'changed', $contribution->id()));
        $this->assertStringEqualsFile($path, 'Replaced', 'The check should not modify any file');
    }

    /**
     * The orphan files of files/contribution are listed, never moved without
     * the explicit option, and never removed.
     */
    public function testOrphanFilesAreOnlyListed(): void
    {
        $orphan = 'repair-orphan-' . uniqid() . '.txt';
        $path = $this->createTestFile($orphan, 'Orphan');
        touch($path, time() - 3 * 86400);

        $this->repairJob(['mode' => 'repair']);
        $this->assertFileExists($path, 'An orphan file should be kept by default');

        $this->repairJob(['mode' => 'repair', 'trash_orphans' => true]);
        $trashed = $this->basePath() . '/contribution_trash/' . $orphan;
        $this->extraFiles[] = $trashed;
        $this->assertFileDoesNotExist($path);
        $this->assertFileExists($trashed, 'An orphan file should be moved to the trash, not removed');
    }

    /**
     * A contributor cannot attach the file of another contribution.
     */
    public function testStoreOfAnotherContributionIsRejected(): void
    {
        $template = $this->createContributiveTemplate('Repair Foreign Test');
        $store = 'repair-foreign-' . uniqid() . '.txt';
        $this->createTestFile($store, 'Foreign');
        $this->createContribution(null, $this->proposalWithFile($template->id(), $store, 'Foreign'));

        $other = $this->createContribution(null, $this->proposalWithFile($template->id(), $store, 'Foreign'));
        $this->assertSame([], \Contribute\File\Trash::proposalStores($other->proposal()));

        // The update of the owner of the file keeps it.
        $own = $this->createContribution(null, $this->proposalWithFile($template->id(), 'repair-own-' . uniqid() . '.txt', 'Own'));
        $proposal = $own->proposal();
        $response = $this->api()->update('contributions', $own->id(), ['o-module-contribute:proposal' => $proposal], [], ['isPartial' => true]);
        $this->assertCount(1, \Contribute\File\Trash::proposalStores($response->getContent()->proposal()));
    }

    /**
     * The ingester refuses a file modified since its upload.
     */
    public function testIngesterRefusesModifiedFile(): void
    {
        $item = $this->createItem([]);
        $store = 'repair-ingest-' . uniqid() . '.txt';
        $this->createTestFile($store, 'Modified');

        $this->expectException(\Omeka\Api\Exception\ValidationException::class);
        $this->api()->create('media', [
            'o:item' => ['o:id' => $item->id()],
            'o:ingester' => 'contribution',
            'store' => $store,
            'o:source' => 'memoire.txt',
            'sha256' => hash('sha256', 'Uploaded'),
        ]);
    }

    /**
     * The media of a validated contribution without media is created only by
     * the repair with the option, from a copy of the file.
     */
    public function testMissingMediaOfValidatedContributionIsCreated(): void
    {
        $template = $this->createContributiveTemplate('Repair Media Test');
        $item = $this->createItem([]);
        $store = 'repair-media-' . uniqid() . '.txt';
        $content = 'Validated memoir ' . uniqid();
        $path = $this->createTestFile($store, $content);
        $contribution = $this->createContribution($item, $this->proposalWithFile($template->id(), $store, $content), ['validated' => true]);

        $this->repairJob(['mode' => 'repair']);
        $this->assertTrue($this->reportHas($this->lastReport(), 'validated without media', $contribution->id()));
        // The page of the contributions proposes to create the media.
        $repairable = $this->getServiceLocator()->get('Omeka\Settings')->get('contribute_files_repairable');
        $this->assertGreaterThanOrEqual(1, $repairable['media'] ?? 0);
        $this->assertCount(0, $this->api()->read('items', $item->id())->getContent()->media());

        $this->repairJob(['mode' => 'repair', 'create_media' => true]);
        // A text file cannot be checked, so the report warns about it.
        $rows = $this->lastReport();
        $this->assertTrue($this->reportHas($rows, 'media created unconfirmed', $contribution->id()));
        $this->assertFalse($this->reportHas($rows, 'not restored', $contribution->id()), 'The original file of the created media should not be restored again');
        $medias = $this->api()->read('items', $item->id())->getContent()->media();
        $this->assertCount(1, $medias);
        $this->assertFalse($medias[0]->isPublic(), 'A media whose content is not confirmed should be private');
        $this->assertSame(hash('sha256', $content), $medias[0]->sha256());
        $this->assertFileExists($path, 'The file of the contribution should be kept');

        // The original file of the media is restored from the contribution.
        $original = $this->basePath() . '/original/' . $medias[0]->filename();
        unlink($original);
        $this->repairJob(['mode' => 'repair']);
        $this->assertFileExists($original, 'The original file of the media should be restored');
        $this->assertSame(hash('sha256', $content), hash_file('sha256', $original));
    }

    /**
     * An original file of a media replaced on the disk is reported, and the
     * ingested file is located when a copy exists.
     */
    public function testChangedMediaFileIsReported(): void
    {
        $template = $this->createContributiveTemplate('Repair Media Hash Test');
        $item = $this->createItem([]);
        $store = 'repair-media-hash-' . uniqid() . '.txt';
        $content = 'Ingested memoir ' . uniqid();
        $this->createTestFile($store, $content);
        $this->createContribution($item, $this->proposalWithFile($template->id(), $store, $content), ['validated' => true]);
        $this->repairJob(['mode' => 'repair', 'create_media' => true]);

        $media = $this->api()->read('items', $item->id())->getContent()->media()[0];
        $original = $this->basePath() . '/original/' . $media->filename();
        file_put_contents($original, 'Replaced on the disk');

        $this->repairJob(['mode' => 'check', 'check_media_hashes' => true]);
        $found = false;
        foreach ($this->lastReport() as $row) {
            if ($row[0] === 'media changed' && (int) $row[3] === $media->id()) {
                $found = true;
                $this->assertSame('contribution/' . $store, $row[5], 'The ingested file should be located in the contribution');
            }
        }
        $this->assertTrue($found, 'The replaced original file should be reported');
        $this->assertStringEqualsFile($original, 'Replaced on the disk', 'The check should not modify any file');
    }

    /**
     * A file replaced by the contributor is kept and reported as a former file
     * of its contribution, not as an unknown orphan.
     */
    public function testReplacedFileIsReportedWithItsContribution(): void
    {
        $template = $this->createContributiveTemplate('Repair Replaced Test');
        $old = 'repair-old-' . uniqid() . '.txt';
        $new = 'repair-new-' . uniqid() . '.txt';
        $oldPath = $this->createTestFile($old, 'First version');
        $this->createTestFile($new, 'Second version');
        $contribution = $this->createContribution(null, $this->proposalWithFile($template->id(), $old, 'First version'));

        $this->api()->update('contributions', $contribution->id(), [
            'o-module-contribute:proposal' => $this->proposalWithFile($template->id(), $new, 'Second version'),
        ], [], ['isPartial' => true]);
        touch($oldPath, time() - 3 * 86400);

        $this->repairJob(['mode' => 'check']);
        $this->assertTrue($this->reportHas($this->lastReport(), 'removed by contributor', $contribution->id()));
        $this->assertFileExists($oldPath, 'The replaced file should be kept');
    }

    /**
     * A file trashed by a previous version keeps its store name, so it is
     * restored even without recorded hash, and kept in the trash.
     */
    public function testTrashedFileWithSameStoreIsRestored(): void
    {
        $template = $this->createContributiveTemplate('Repair Trashed Test');
        $store = 'repair-trashed-' . uniqid() . '.txt';
        $path = $this->createTestFile($store, 'Trashed');
        $contribution = $this->createContribution(null, $this->proposalWithFile($template->id(), $store, 'Trashed', false));
        $trashDir = $this->basePath() . '/contribution_trash';
        if (!is_dir($trashDir)) {
            mkdir($trashDir, 0775, true);
        }
        rename($path, $trashDir . '/' . $store);
        touch($trashDir . '/' . $store, time() - 90 * 86400);
        $this->extraFiles[] = $trashDir . '/' . $store;

        $this->repairJob(['mode' => 'repair']);
        $this->assertTrue($this->reportHas($this->lastReport(), 'restored from trash', $contribution->id()));
        $this->assertStringEqualsFile($path, 'Trashed');
        $this->assertFileExists($trashDir . '/' . $store, 'The trashed file should be kept');
    }

    /**
     * Create a minimal pdf with a text on each page.
     */
    protected function pdf(string $text, int $pages = 1): string
    {
        $stream = 'BT /F1 12 Tf 72 720 Td (' . $text . ') Tj ET';
        $kids = [];
        for ($i = 0; $i < $pages; ++$i) {
            $kids[] = (5 + $i) . ' 0 R';
        }
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $pages . ' >>',
            '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        for ($i = 0; $i < $pages; ++$i) {
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 3 0 R /Resources << /Font << /F1 4 0 R >> >> >>';
        }
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        return $pdf . 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }

    /**
     * Create a media of the item from a new stored file.
     */
    protected function createMediaFromContent(int $itemId, string $store, string $content): void
    {
        $this->createTestFile($store, $content);
        $this->extraFiles[] = $this->basePath() . '/contribution/' . $store;
        $this->api()->create('media', [
            'o:item' => ['o:id' => $itemId],
            'o:ingester' => 'contribution',
            'store' => $store,
            'o:source' => $store,
            'sha256' => hash('sha256', $content),
        ]);
    }

    /**
     * A work published as a reworked file is not reported as not published.
     */
    public function testReworkedPublishedFileIsNotAnIssue(): void
    {
        $template = $this->createContributiveTemplate('Repair Reworked Test');
        $item = $this->createItem([]);
        $title = 'Biographie culturelle roche gravee samaipata';
        $this->createMediaFromContent($item->id(), 'repair-reworked-' . uniqid() . '.pdf', $this->pdf('Cover ' . $title));

        $store = 'repair-deposit-' . uniqid() . '.txt';
        $content = 'Deposit ' . uniqid();
        $this->createTestFile($store, $content);
        $proposal = $this->proposalWithFile($template->id(), $store, $content);
        $proposal['dcterms:title'][0]['proposed']['@value'] = $title;
        $contribution = $this->createContribution($item, $proposal, ['validated' => true]);

        $this->repairJob(['mode' => 'check']);
        $this->assertTrue($this->reportHas($this->lastReport(), 'file not published', $contribution->id()));

        $this->repairJob(['mode' => 'check', 'check_content' => true]);
        $rows = $this->lastReport();
        $this->assertTrue($this->reportHas($rows, 'published reworked', $contribution->id()));
        $this->assertFalse($this->reportHas($rows, 'file not published', $contribution->id()));
    }

    /**
     * An attachment removed after the publication is not a lost file.
     */
    public function testAttachmentRemovedAfterPublication(): void
    {
        $template = $this->createContributiveTemplate('Repair Removed Test');
        $item = $this->createItem([]);
        $workStore = 'repair-work-' . uniqid() . '.txt';
        $workContent = 'Work ' . uniqid();
        $this->createMediaFromContent($item->id(), $workStore, $workContent);

        $files = [];
        foreach ([[$workStore, $workContent], ['repair-authorization-' . uniqid() . '.docx', 'Authorization']] as [$store, $content]) {
            $files[] = ['file' => [['original' => ['@value' => null], 'proposed' => ['@value' => basename($store), 'store' => $store, 'size' => strlen($content), 'sha256' => hash('sha256', $content)]]]];
        }
        $proposal = $this->proposalWithFile($template->id(), 'unused', '');
        $proposal['media'] = $files;
        $contribution = $this->createContribution($item, $proposal, ['validated' => true]);

        $this->repairJob(['mode' => 'check']);
        $rows = $this->lastReport();
        $this->assertTrue($this->reportHas($rows, 'removed after publication', $contribution->id()));
        $this->assertFalse($this->reportHas($rows, 'validated without file', $contribution->id()));
    }

    /**
     * A missing work is reported even when the item has another media.
     */
    public function testMissingWorkWithAnotherMediaIsReported(): void
    {
        $template = $this->createContributiveTemplate('Repair Missing Work Test');
        $item = $this->createItem([]);
        $this->createMediaFromContent($item->id(), 'repair-form-' . uniqid() . '.txt', 'Form ' . uniqid());

        $store = 'repair-missing-work-' . uniqid() . '.pdf';
        $contribution = $this->createContribution($item, $this->proposalWithFile($template->id(), $store, 'Missing work'), ['validated' => true]);

        $this->repairJob(['mode' => 'check']);
        $rows = $this->lastReport();
        $this->assertTrue($this->reportHas($rows, 'validated without file', $contribution->id()));
        $this->assertFalse($this->reportHas($rows, 'removed after publication', $contribution->id()));
    }

    /**
     * With several files and no media, only the file confirmed by its content
     * is published: the attachments are not.
     */
    public function testAttachmentsAreNotPublished(): void
    {
        $template = $this->createContributiveTemplate('Repair Attachments Test');
        $item = $this->createItem([]);
        $files = [];
        foreach (['memoir', 'authorization'] as $name) {
            $store = 'repair-' . $name . '-' . uniqid() . '.docx';
            $content = ucfirst($name) . ' ' . uniqid();
            $this->createTestFile($store, $content);
            $files[] = ['original' => ['@value' => null], 'proposed' => ['@value' => $name . '.docx', 'store' => $store, 'size' => strlen($content), 'sha256' => hash('sha256', $content)]];
        }
        $proposal = $this->proposalWithFile($template->id(), 'unused', '');
        $proposal['media'] = [['file' => [$files[0]]], ['file' => [$files[1]]]];
        $contribution = $this->createContribution($item, $proposal, ['validated' => true]);

        $this->repairJob(['mode' => 'repair', 'create_media' => true]);
        $this->assertCount(0, $this->api()->read('items', $item->id())->getContent()->media());
        $this->assertTrue($this->reportHas($this->lastReport(), 'validated without media', $contribution->id()));
    }

    /**
     * The files of a contribution without hash are distinguished by their
     * declared number of pages.
     */
    public function testMissingFilesAreDistinguishedByPages(): void
    {
        $template = $this->createContributiveTemplate('Repair Pages Test');
        $stores = [];
        $files = [];
        foreach ([1, 3] as $pages) {
            $store = 'repair-pages-' . $pages . '-' . uniqid() . '.pdf';
            $stores[$pages] = $store;
            $files[] = ['file' => [['original' => ['@value' => null], 'proposed' => ['@value' => 'file-' . $pages . '.pdf', 'store' => $store]]], 'bibo:numPages' => [['original' => ['@value' => null], 'proposed' => ['@value' => (string) $pages]]]];
        }
        $proposal = $this->proposalWithFile($template->id(), 'unused', '');
        $proposal['media'] = $files;
        $proposal['dcterms:creator'] = [['original' => ['@value' => null], 'proposed' => ['@value' => 'Garonnier, Mathilde']]];
        $contribution = $this->createContribution(null, $proposal);

        // The orphan copies have the date of the contribution. A work of
        // another student has the same number of pages.
        $orphans = [];
        foreach ([1, 3] as $pages) {
            $orphans[$pages] = $this->basePath() . '/original/repair-orphan-' . $pages . '-' . uniqid() . '.pdf';
            file_put_contents($orphans[$pages], $this->pdf('Mathilde Garonnier ' . $pages, $pages));
            $this->extraFiles[] = $orphans[$pages];
        }
        $other = $this->basePath() . '/original/repair-orphan-other-' . uniqid() . '.pdf';
        file_put_contents($other, $this->pdf('Another student', 3));
        $this->extraFiles[] = $other;

        $this->repairJob(['mode' => 'repair', 'restore_by_date' => true]);
        foreach ([1, 3] as $pages) {
            $path = $this->basePath() . '/contribution/' . $stores[$pages];
            $this->extraFiles[] = $path;
            $this->assertFileExists($path);
            $this->assertSame(hash_file('sha256', $orphans[$pages]), hash_file('sha256', $path));
        }
        $this->assertFalse($this->reportHas($this->lastReport(), 'candidate', $contribution->id()));
    }
}
