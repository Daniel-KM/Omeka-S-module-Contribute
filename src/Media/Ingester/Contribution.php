<?php declare(strict_types=1);

namespace Contribute\Media\Ingester;

use Common\Stdlib\PsrMessage;
use Contribute\File\Contribution as FileContribution;
use Contribute\Job\RecoverContributionFiles;
use Laminas\Log\Logger;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Request;
use Omeka\Entity\Media;
use Omeka\Media\Ingester\IngesterInterface;
use Omeka\Mvc\Controller\Plugin\Messenger;
use Omeka\Stdlib\Cli;
use Omeka\Stdlib\ErrorStore;

class Contribution implements IngesterInterface
{
    /**
     * @var \Contribute\File\Contribution
     */
    protected $fileContribution;

    /**
     * @var \Omeka\Stdlib\Cli
     */
    protected $cli;

    /**
     * @var \Laminas\Log\Logger
     */
    protected $logger;

    /**
     * @var \Omeka\Mvc\Controller\Plugin\Messenger
     */
    protected $messenger;

    public function __construct(FileContribution $fileContribution, Cli $cli, Logger $logger, Messenger $messenger)
    {
        $this->fileContribution = $fileContribution;
        $this->cli = $cli;
        $this->logger = $logger;
        $this->messenger = $messenger;
    }

    public function getLabel()
    {
        return 'Contribution'; // @translate
    }

    public function getRenderer()
    {
        return 'file';
    }

    /**
     * Ingest from a contribution stored in "/contribution".
     *
     * {@inheritDoc}
     */
    public function ingest(Media $media, Request $request, ErrorStore $errorStore): void
    {
        $data = $request->getContent();
        if (!isset($data['store'])) {
            $errorStore->addError('error', 'The store for file is not set.'); // @translate
            return;
        }

        $sourceName = $data['o:source'] ?? null;

        $tempFile = $this->fileContribution->toTempFile($data['store'], $sourceName, $errorStore);
        if (!$tempFile) {
            return;
        }

        // The file must be the one uploaded by the contributor.
        $expectedSha256 = $data['sha256'] ?? null;
        if (is_string($expectedSha256) && $expectedSha256 !== ''
            && hash_file('sha256', $tempFile->getTempPath()) !== strtolower($expectedSha256)
        ) {
            $errorStore->addError('store', new \Omeka\Stdlib\Message(
                'The file "%s" was modified since its upload: check it before validation.', // @translate
                $sourceName ?: $data['store']
            ));
            return;
        }

        // Keep standard ingester name to simplify management: this is only an
        // internal intermediate temporary ingester.
        $media->setIngester('upload');

        if (!array_key_exists('o:source', $data)) {
            $media->setSource($tempFile->getSourceName());
        }

        // A file without recorded hash may not be the uploaded one, so it is
        // published only when its content does not contradict the contribution.
        if (!empty($data['content_check']) && empty($data['validateOnly']) && $this->isOtherContent($tempFile->getTempPath(), $data['content_check'])) {
            $media->setIsPublic(false);
            $message = new PsrMessage(
                'The content of the file "{file}" does not match the contribution (pages, creator, title): the media is private, check it.', // @translate
                ['file' => $sourceName ?: $data['store']]
            );
            $this->logger->warn($message->getMessage(), $message->getContext());
            $this->messenger->addWarning($message);
        }

        // When the contribution is only validated (on submission), the resource
        // is not persisted, so don't store the original file and the
        // thumbnails, that would be orphan files. The file metadata are still
        // hydrated to process the full validation.
        $validateOnly = !empty($data['validateOnly']);
        $storeOriginal = !$validateOnly;
        $storeThumbnails = !$validateOnly;
        // Keep temp files to avoid losses when contribution is validated.
        // TODO The file will be removed later (after hydration: see Module).
        $deleteTempFile = false;
        $hydrateFileMetadataOnStoreOriginalFalse = true;
        $tempFile->mediaIngestFile(
            $media,
            $request,
            $errorStore,
            $storeOriginal,
            $storeThumbnails,
            $deleteTempFile,
            $hydrateFileMetadataOnStoreOriginalFalse
        );
    }

    /**
     * Check if the content of a pdf contradicts the contribution.
     */
    protected function isOtherContent(string $filepath, array $check): bool
    {
        $pdfinfo = $this->cli->getCommandPath('pdfinfo');
        if (!$pdfinfo || mime_content_type($filepath) !== 'application/pdf') {
            return false;
        }
        [$text, $pages] = RecoverContributionFiles::pdfContent($filepath, $pdfinfo, $this->cli->getCommandPath('pdftotext') ?: null);
        return RecoverContributionFiles::matchContent($text, $pages, $check['creators'] ?? [], (string) ($check['title'] ?? ''), $check['pages'] ?? null) === false;
    }

    public function form(PhpRenderer $view, array $options = [])
    {
        return $view->translate('Used only for internal contribution process.'); // @translate
    }
}
