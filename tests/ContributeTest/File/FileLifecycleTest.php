<?php declare(strict_types=1);

namespace ContributeTest\File;

use CommonTest\AbstractHttpControllerTestCase;
use ContributeTest\ContributeTestTrait;

/**
 * End-to-end tests for the lifecycle of the files of contributions.
 *
 * These tests verify that:
 * - No file is removed nor moved when a contribution is deleted.
 * - The trash is never purged.
 * - The table contribution_file is synchronized with the proposals.
 * - A validation without flush does not store files inside files/original.
 *
 * @group file
 * @group lifecycle
 */
class FileLifecycleTest extends AbstractHttpControllerTestCase
{
    use ContributeTestTrait;

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
    }

    public function tearDown(): void
    {
        $this->cleanupResources();
        parent::tearDown();
    }

    protected function basePath(): string
    {
        return ($this->getServiceLocator()->get('Config')['file_store']['local']['base_path'] ?? null)
            ?: (OMEKA_PATH . '/files');
    }

    protected function trashFileExists(string $filename): bool
    {
        return file_exists($this->basePath() . '/contribution_trash/' . $filename);
    }

    protected function proposalWithFile(int $templateId, string $filename, string $sourceName, $mediaKey = 0): array
    {
        return [
            'template' => $templateId,
            'media' => [
                $mediaKey => [
                    'file' => [
                        0 => [
                            'original' => ['@value' => null],
                            'proposed' => ['@value' => $sourceName, 'store' => $filename],
                        ],
                    ],
                ],
            ],
            'dcterms:title' => [
                ['original' => ['@value' => null], 'proposed' => ['@value' => 'Lifecycle ' . $sourceName]],
            ],
        ];
    }

    /**
     * No file is removed nor moved when a contribution is deleted, even old
     * ones and even the ones of the deleted contribution: they may be needed
     * to recover another contribution.
     */
    public function testDeleteContributionKeepsAllFiles(): void
    {
        $template = $this->createContributiveTemplate('Lifecycle Keep Test');

        $filenameA = 'lifecycle-a-' . uniqid() . '.txt';
        $filenameB = 'lifecycle-b-' . uniqid() . '.txt';
        $orphan = 'lifecycle-orphan-' . uniqid() . '.txt';
        $pathA = $this->createTestFile($filenameA, 'Content A');
        $pathB = $this->createTestFile($filenameB, 'Content B');
        $pathOrphan = $this->createTestFile($orphan, 'Orphan');
        touch($pathA, time() - 7200);
        touch($pathB, time() - 7200);
        touch($pathOrphan, time() - 40 * 86400);

        // The non-sequential key "1" creates a json object in the proposal.
        $contributionA = $this->createContribution(null, $this->proposalWithFile($template->id(), $filenameA, 'a.txt', 1));
        $contributionB = $this->createContribution(null, $this->proposalWithFile($template->id(), $filenameB, 'b.txt'));

        $this->api()->delete('contributions', $contributionB->id());

        $this->assertTrue($this->contributionFileExists($filenameA), 'The file of the remaining contribution should be kept');
        $this->assertTrue($this->contributionFileExists($filenameB), 'The file of the deleted contribution should be kept');
        $this->assertTrue($this->contributionFileExists($orphan), 'An orphan file should be kept');
        $this->assertFalse($this->trashFileExists($filenameB), 'No file should be moved to the trash automatically');
        $this->assertNotEmpty($contributionA->id());
    }

    /**
     * The trash is never purged, even for old files.
     */
    public function testTrashIsNeverPurged(): void
    {
        $template = $this->createContributiveTemplate('Lifecycle Purge Test');

        $trashPath = $this->basePath() . '/contribution_trash';
        if (!is_dir($trashPath)) {
            mkdir($trashPath, 0775, true);
        }
        $oldTrashed = 'lifecycle-old-' . uniqid() . '.txt';
        file_put_contents($trashPath . '/' . $oldTrashed, 'Old');
        touch($trashPath . '/' . $oldTrashed, time() - 365 * 86400);

        $filename = 'lifecycle-purge-' . uniqid() . '.txt';
        $this->createTestFile($filename, 'Purge');
        $contribution = $this->createContribution(null, $this->proposalWithFile($template->id(), $filename, 'p.txt'));
        $this->api()->delete('contributions', $contribution->id());

        $this->assertTrue($this->trashFileExists($oldTrashed), 'A trashed file should never be purged');

        @unlink($trashPath . '/' . $oldTrashed);
    }

    /**
     * The protective ".htaccess" of the directory of the contributions must be
     * kept.
     */
    public function testHtaccessIsKept(): void
    {
        $template = $this->createContributiveTemplate('Lifecycle Htaccess Test');

        $filename = 'lifecycle-htaccess-' . uniqid() . '.txt';
        $this->createTestFile($filename, 'Htaccess');
        $contribution = $this->createContribution(null, $this->proposalWithFile($template->id(), $filename, 'h.txt'));

        $htaccess = $this->basePath() . '/contribution/.htaccess';
        if (!file_exists($htaccess)) {
            $this->markTestSkipped('The directory of the contributions is not protected in this environment.');
        }

        $this->api()->delete('contributions', $contribution->id());

        $this->assertFileExists($htaccess, 'The protective .htaccess should be kept');
    }

    /**
     * The table contribution_file must be synchronized on create, update and
     * delete of a contribution.
     */
    public function testContributionFileTableSync(): void
    {
        $template = $this->createContributiveTemplate('Lifecycle Sync Test');

        $filename = 'lifecycle-sync-' . uniqid() . '.txt';
        $content = 'Sync content';
        $this->createTestFile($filename, $content);

        $contribution = $this->createContribution(null, $this->proposalWithFile($template->id(), $filename, 'sync.txt'));

        $connection = $this->getServiceLocator()->get('Omeka\Connection');
        $row = $connection->executeQuery(
            'SELECT * FROM `contribution_file` WHERE `contribution_id` = :id',
            ['id' => $contribution->id()]
        )->fetchAssociative();

        $this->assertNotFalse($row, 'A row should be created for the stored file');
        $this->assertEquals($filename, $row['store']);
        $this->assertEquals('sync.txt', $row['source_name']);
        $this->assertEquals(strlen($content), (int) $row['size']);
        $this->assertEquals(hash('sha256', $content), $row['sha256']);

        // Update the contribution without the file: the row should be removed.
        $proposal = $this->proposalWithFile($template->id(), $filename, 'sync.txt');
        $proposal['media'] = [];
        $this->api()->update('contributions', $contribution->id(), [
            'o-module-contribute:proposal' => $proposal,
        ], [], ['isPartial' => true]);

        $removed = $connection->executeQuery(
            'SELECT `removed` FROM `contribution_file` WHERE `contribution_id` = :id AND `store` = :store',
            ['id' => $contribution->id(), 'store' => $filename]
        )->fetchOne();
        $this->assertNotEmpty($removed, 'The row should be kept with the date of removal when the file is removed from the proposal');
        $this->assertTrue($this->contributionFileExists($filename), 'The removed file should be kept');

        // Attach the file again: the row is active again.
        $this->api()->update('contributions', $contribution->id(), [
            'o-module-contribute:proposal' => $this->proposalWithFile($template->id(), $filename, 'sync.txt'),
        ], [], ['isPartial' => true]);
        $removed = $connection->executeQuery(
            'SELECT `removed` FROM `contribution_file` WHERE `contribution_id` = :id AND `store` = :store',
            ['id' => $contribution->id(), 'store' => $filename]
        )->fetchOne();
        $this->assertNull($removed, 'The row should be active again when the file is attached again');

        // Delete the contribution: the rows should be deleted in cascade.
        $filename2 = 'lifecycle-sync-2-' . uniqid() . '.txt';
        $this->createTestFile($filename2, 'Sync 2');
        $contribution2 = $this->createContribution(null, $this->proposalWithFile($template->id(), $filename2, 'sync2.txt'));
        $contribution2Id = $contribution2->id();
        $this->api()->delete('contributions', $contribution2Id);
        $count = $connection->executeQuery(
            'SELECT COUNT(*) FROM `contribution_file` WHERE `contribution_id` = :id',
            ['id' => $contribution2Id]
        )->fetchOne();
        $this->assertEquals(0, (int) $count, 'The rows should be deleted in cascade with the contribution');
    }

    /**
     * An original filename with special characters (accents, quotes, cjk,
     * emoji, spaces) must round-trip exactly in the table contribution_file,
     * and a very long name must be truncated on characters, not bytes.
     */
    public function testSpecialCharactersInSourceName(): void
    {
        $template = $this->createContributiveTemplate('Lifecycle Charset Test');

        $filename = 'lifecycle-charset-' . uniqid() . '.txt';
        $this->createTestFile($filename, 'Charset');

        // The store name is always a random hex plus a lowercased ascii
        // extension, so the special characters only live in the source name.
        $sourceName = 'Résumé — «présence» de l’élève, 日本語 & <b>tag</b> 😀.PDF';
        $contribution = $this->createContribution(null, $this->proposalWithFile($template->id(), $filename, $sourceName));

        $connection = $this->getServiceLocator()->get('Omeka\Connection');
        $row = $connection->executeQuery(
            'SELECT * FROM `contribution_file` WHERE `contribution_id` = :id',
            ['id' => $contribution->id()]
        )->fetchAssociative();

        $this->assertNotFalse($row, 'A row should be created');
        $this->assertSame(
            $sourceName,
            $row['source_name'],
            'The special characters of the source name must round-trip byte for byte'
        );
        $this->assertSame($filename, $row['store'], 'The store name must stay ascii and unchanged');

        // A very long multibyte name must be truncated on characters (max 1000)
        // without cutting a multibyte character.
        $longName = str_repeat('é', 1500) . '.pdf';
        $filename2 = 'lifecycle-charset-2-' . uniqid() . '.txt';
        $this->createTestFile($filename2, 'Charset 2');
        $contribution2 = $this->createContribution(null, $this->proposalWithFile($template->id(), $filename2, $longName));

        $stored = $connection->executeQuery(
            'SELECT `source_name` FROM `contribution_file` WHERE `contribution_id` = :id',
            ['id' => $contribution2->id()]
        )->fetchOne();

        $this->assertLessThanOrEqual(1000, mb_strlen($stored, 'UTF-8'), 'The name must be truncated to 1000 characters');
        $this->assertSame(
            $stored,
            mb_convert_encoding($stored, 'UTF-8', 'UTF-8'),
            'The truncated name must remain valid UTF-8 (no multibyte character cut)'
        );
    }

    /**
     * The validation of a contribution on submission (validate only, without
     * flush) must not store the original file nor the thumbnails.
     */
    public function testValidateOnlyDoesNotStoreOriginal(): void
    {
        $services = $this->getServiceLocator();
        $entityManager = $services->get('Omeka\EntityManager');

        $filename = 'lifecycle-validate-' . uniqid() . '.txt';
        $this->createTestFile($filename, 'Validate only');

        $originalPath = $this->basePath() . '/original';
        $before = is_dir($originalPath) ? scandir($originalPath) : [];

        // Same api call as ContributionTrait::validateOrCreateOrUpdate() on
        // submission, with the media marked "validateOnly".
        $resourceData = [
            'o:is_public' => false,
            'dcterms:title' => [
                [
                    'type' => 'literal',
                    'property_id' => 1,
                    '@value' => 'Validate Only Test',
                ],
            ],
            'o:media' => [
                [
                    'o:ingester' => 'contribution',
                    'o:source' => 'validate.txt',
                    'store' => $filename,
                    'validateOnly' => true,
                    'dcterms:title' => [
                        [
                            'type' => 'literal',
                            'property_id' => 1,
                            '@value' => 'Validate Only Media',
                        ],
                    ],
                ],
            ],
        ];

        try {
            $this->api(null, true)->create('items', $resourceData, [], [
                'flushEntityManager' => false,
                'validateOnly' => true,
                'isContribution' => true,
            ]);
        } catch (\Omeka\Api\Exception\ValidationException $e) {
            // The exception is the expected way to end a validation without
            // flush: the error "validateOnly" means there is no other error.
            $errors = $e->getErrorStore()->getErrors();
            $this->assertArrayHasKey('validateOnly', $errors, 'The validation should end with the marker error only');
        } finally {
            $entityManager->clear();
        }

        $after = is_dir($originalPath) ? scandir($originalPath) : [];
        $this->assertEquals(
            $before,
            $after,
            'No file should be stored inside files/original during a validation without flush'
        );
        $this->assertTrue(
            $this->contributionFileExists($filename),
            'The file should be kept inside files/contribution'
        );
    }
}
