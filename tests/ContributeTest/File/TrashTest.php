<?php declare(strict_types=1);

namespace ContributeTest\File;

use Contribute\File\Trash;
use PHPUnit\Framework\TestCase;

/**
 * The trash moves the files, never removes them.
 *
 * @group file
 */
class TrashTest extends TestCase
{
    protected $basePath;

    public function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/contribute-trash-' . uniqid();
        mkdir($this->basePath . '/contribution', 0775, true);
        mkdir($this->basePath . '/original/sub', 0775, true);
    }

    public function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->basePath, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $fileinfo) {
            $fileinfo->isDir() ? rmdir($fileinfo->getPathname()) : unlink($fileinfo->getPathname());
        }
        rmdir($this->basePath);
    }

    public function testMoveContributionFile(): void
    {
        file_put_contents($this->basePath . '/contribution/a.pdf', 'A');
        $target = (new Trash($this->basePath))->move('contribution/a.pdf');
        $this->assertSame($this->basePath . '/contribution_trash/a.pdf', $target);
        $this->assertFileDoesNotExist($this->basePath . '/contribution/a.pdf');
        $this->assertStringEqualsFile($target, 'A');
    }

    public function testMoveOtherFileKeepsTree(): void
    {
        file_put_contents($this->basePath . '/original/sub/b.pdf', 'B');
        $target = (new Trash($this->basePath))->move('original/sub/b.pdf');
        $this->assertSame($this->basePath . '/contribution_trash/files/original/sub/b.pdf', $target);
        $this->assertStringEqualsFile($target, 'B');
    }

    public function testIdenticalFileInTrashKeepsSource(): void
    {
        mkdir($this->basePath . '/contribution_trash');
        file_put_contents($this->basePath . '/contribution_trash/c.pdf', 'C');
        file_put_contents($this->basePath . '/contribution/c.pdf', 'C');
        $this->assertNull((new Trash($this->basePath))->move('contribution/c.pdf'));
        $this->assertFileExists($this->basePath . '/contribution/c.pdf');
        $this->assertFileExists($this->basePath . '/contribution_trash/c.pdf');
    }

    public function testOtherFileWithSameNameIsKeptWithSuffix(): void
    {
        mkdir($this->basePath . '/contribution_trash');
        file_put_contents($this->basePath . '/contribution_trash/d.pdf', 'Old');
        file_put_contents($this->basePath . '/contribution/d.pdf', 'New');
        $target = (new Trash($this->basePath))->move('contribution/d.pdf');
        $this->assertSame($this->basePath . '/contribution_trash/d.pdf.1', $target);
        $this->assertStringEqualsFile($this->basePath . '/contribution_trash/d.pdf', 'Old');
        $this->assertStringEqualsFile($target, 'New');
    }

    public function testUnsafePathIsRejected(): void
    {
        file_put_contents($this->basePath . '/e.pdf', 'E');
        $trash = new Trash($this->basePath . '/contribution');
        $this->assertNull($trash->move('../e.pdf'));
        $this->assertNull($trash->move('/e.pdf'));
        $this->assertFileExists($this->basePath . '/e.pdf');
    }

    public function testNoMoveWhenTrashCannotBeProtected(): void
    {
        file_put_contents($this->basePath . '/contribution/f.pdf', 'F');
        $target = (new Trash($this->basePath, fn () => false))->move('contribution/f.pdf');
        $this->assertNull($target);
        $this->assertFileExists($this->basePath . '/contribution/f.pdf');
    }

    public function testProposalStores(): void
    {
        $proposal = [
            'media' => [
                3 => ['file' => [['proposed' => ['@value' => 'a.pdf', 'store' => 'aaa.pdf']]]],
                5 => ['file' => [['proposed' => ['@value' => 'b.pdf', 'store' => '../b.pdf']]]],
            ],
            'file' => [['proposed' => ['@value' => 'c.pdf', 'store' => 'ccc.pdf']]],
        ];
        $this->assertSame(['ccc.pdf', 'aaa.pdf'], Trash::proposalStores($proposal));
    }
}
