<?php declare(strict_types=1);

namespace ContributeTest\Job;

use Contribute\Job\RecoverContributionFiles;
use PHPUnit\Framework\TestCase;

/**
 * Matching of the missing files of the contributions with the orphan files.
 *
 * @group job
 */
class RecoverContributionFilesTest extends TestCase
{
    protected function missing(int $contribution, int $reference, ?string $sha256 = null, ?int $size = null): array
    {
        return [
            'contribution' => $contribution,
            'store' => $contribution . '.pdf',
            'extension' => 'pdf',
            'reference' => $reference,
            'size' => $size,
            'sha256' => $sha256,
        ];
    }

    protected function orphan(string $path, int $mtime, int $size = 100): array
    {
        return [
            'path' => $path,
            'extension' => 'pdf',
            'mtime' => $mtime,
            'size' => $size,
            'state' => null,
        ];
    }

    protected function hash(): callable
    {
        return fn (string $path): string => 'sha-' . $path;
    }

    public function testSingleCandidateIsMatchedByDate(): void
    {
        $result = RecoverContributionFiles::matchOrphans(
            ['m' => $this->missing(1, 1000)],
            ['o' => $this->orphan('a', 1100)],
            $this->hash()
        );
        $this->assertSame(['m' => ['orphan' => 'o', 'method' => 'date']], $result['matches']);
        $this->assertSame([], $result['ambiguous']);
    }

    public function testFilesOfNeighboursAreNotAssignedInChain(): void
    {
        // Two contributions modified at 38 minutes of interval, each with its
        // own file: no file may be given to the other contribution.
        $result = RecoverContributionFiles::matchOrphans(
            [
                'saintemarie' => $this->missing(8193, 40000),
                'gouret' => $this->missing(8332, 37720),
            ],
            [
                'gouret-file' => $this->orphan('gouret', 37720),
                'saintemarie-file' => $this->orphan('saintemarie', 40000),
            ],
            $this->hash()
        );
        $this->assertSame([], $result['matches']);
        $this->assertSame(['gouret-file', 'saintemarie-file'], $result['ambiguous']['saintemarie']);
        $this->assertSame(['gouret-file', 'saintemarie-file'], $result['ambiguous']['gouret']);
    }

    public function testFileWantedByAnotherContributionIsNotAssigned(): void
    {
        // The second contribution has two candidates, so the first one, whose
        // single candidate is also wanted by the second, is not assigned.
        $result = RecoverContributionFiles::matchOrphans(
            [
                'first' => $this->missing(1, 1000),
                'second' => $this->missing(2, 4000),
            ],
            [
                'shared' => $this->orphan('shared', 2500),
                'late' => $this->orphan('late', 6000),
            ],
            $this->hash()
        );
        $this->assertSame([], $result['matches']);
        $this->assertArrayHasKey('first', $result['ambiguous']);
        $this->assertArrayHasKey('second', $result['ambiguous']);
    }

    public function testKnownHashIsMatchedWhateverTheDate(): void
    {
        $result = RecoverContributionFiles::matchOrphans(
            ['m' => $this->missing(1, 1000, 'sha-good', 100)],
            [
                'near' => $this->orphan('near', 1000),
                'good' => $this->orphan('good', 900000),
            ],
            $this->hash()
        );
        $this->assertSame(['m' => ['orphan' => 'good', 'method' => 'hash']], $result['matches']);
    }

    public function testKnownHashWithoutMatchIsLost(): void
    {
        $result = RecoverContributionFiles::matchOrphans(
            ['m' => $this->missing(1, 1000, 'sha-absent')],
            ['near' => $this->orphan('near', 1000)],
            $this->hash()
        );
        $this->assertSame([], $result['matches']);
        $this->assertSame(['m'], $result['lost']);
    }

    public function testFileMatchedByHashIsNotCandidateByDate(): void
    {
        $result = RecoverContributionFiles::matchOrphans(
            [
                'hashed' => $this->missing(1, 1000, 'sha-a'),
                'dated' => $this->missing(2, 1000),
            ],
            [
                'a' => $this->orphan('a', 1000),
                'b' => $this->orphan('b', 1200),
            ],
            $this->hash()
        );
        $this->assertSame(['orphan' => 'a', 'method' => 'hash'], $result['matches']['hashed']);
        $this->assertSame(['orphan' => 'b', 'method' => 'date'], $result['matches']['dated']);
    }

    public function testNoCandidateIsLost(): void
    {
        $result = RecoverContributionFiles::matchOrphans(
            ['m' => $this->missing(1, 1000)],
            ['far' => $this->orphan('far', 100000)],
            $this->hash()
        );
        $this->assertSame(['m'], $result['lost']);
    }

    public function testCandidateWithAnotherSizeIsNotMatched(): void
    {
        $result = RecoverContributionFiles::matchOrphans(
            ['m' => $this->missing(1, 1000, null, 200)],
            ['other' => $this->orphan('other', 1000, 100)],
            $this->hash()
        );
        $this->assertSame(['m'], $result['lost']);
    }

    public function testContentMatchesByDeclaredPages(): void
    {
        $this->assertTrue(RecoverContributionFiles::matchContent('Sommaire', 76, ['Durand, Anne'], 'Un titre sans rapport', 76));
    }

    public function testContentMatchesBySurnameWithAccents(): void
    {
        $this->assertTrue(RecoverContributionFiles::matchContent('Mémoire présenté par Éve BRÉNOT, master 2', 115, ['Brénot, Eve'], 'Autre titre ici', 120));
    }

    public function testEmailAsCreatorIsNotAName(): void
    {
        $text = 'Présenté par Selma Bennani, année 2021';
        $this->assertTrue(RecoverContributionFiles::matchContent($text, null, ['Bennani, Selma', 'selma.bennani@example.org'], '', null));
    }

    public function testContentMatchesByTitleWords(): void
    {
        $text = 'Introduction : transmettre la mémoire de la Shoah par la bande dessinée en classe de troisième';
        $this->assertTrue(RecoverContributionFiles::matchContent($text, 137, ['Condoumy, Clara'], 'Transmettre la mémoire de la Shoah à travers la bande dessinée', 140));
    }

    public function testContentOfAnotherWorkDoesNotMatch(): void
    {
        $text = 'Regarder pour comprendre : le rôle des supports visuels. Présenté par MAHMOUDI Assia';
        $this->assertFalse(RecoverContributionFiles::matchContent($text, 91, ['Labeille, Alice'], 'Entre émotions et couleurs : travailler les stéréotypes en arts plastiques', 83));
    }

    public function testNothingToCompare(): void
    {
        $this->assertNull(RecoverContributionFiles::matchContent('', null, [], '', null));
        $this->assertNull(RecoverContributionFiles::matchContent('Some text', 10, [], 'Two words', null));
    }

    public function testProposedFiles(): void
    {
        $proposal = [
            'media' => [
                2 => [
                    'file' => [['proposed' => ['@value' => 'Mémoire.pdf', 'store' => 'abc.pdf', 'size' => '12', 'sha256' => 'ABC']]],
                    'bibo:numPages' => [['proposed' => ['@value' => '76']]],
                ],
                4 => ['file' => [['proposed' => ['@value' => 'empty.pdf']]]],
            ],
        ];
        $this->assertSame([[
            'store' => 'abc.pdf',
            'source' => 'Mémoire.pdf',
            'size' => 12,
            'sha256' => 'abc',
            'pages' => 76,
        ]], RecoverContributionFiles::proposedFiles($proposal));
    }

    public function testCandidateNearTheCreationIsMatched(): void
    {
        $missing = $this->missing(1, 100000);
        unset($missing['reference']);
        $missing['references'] = [1000, 100000];
        $result = RecoverContributionFiles::matchOrphans(
            ['m' => $missing],
            ['submitted' => $this->orphan('submitted', 1200)],
            $this->hash()
        );
        $this->assertSame(['orphan' => 'submitted', 'method' => 'date'], $result['matches']['m']);
    }
}
