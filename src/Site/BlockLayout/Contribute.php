<?php declare(strict_types=1);

namespace Contribute\Site\BlockLayout;

use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\SitePageBlockRepresentation;
use Omeka\Api\Representation\SitePageRepresentation;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Site\BlockLayout\AbstractBlockLayout;
use Omeka\Site\BlockLayout\TemplateableBlockLayoutInterface;

/**
 * Display a link to the form to add a contribution, for a template or not.
 */
class Contribute extends AbstractBlockLayout implements TemplateableBlockLayoutInterface
{
    const PARTIAL_NAME = 'common/block-layout/contribute';

    public function getLabel()
    {
        return 'Contribute: Add link'; // @translate
    }

    public function form(
        PhpRenderer $view,
        SiteRepresentation $site,
        ?SitePageRepresentation $page = null,
        ?SitePageBlockRepresentation $block = null
    ) {
        $data = ($block ? $block->data() : []) + ['template' => null, 'label' => ''];

        $fieldset = $site->getServiceLocator()->get('FormElementManager')
            ->get(\Contribute\Form\ContributeBlockFieldset::class);
        $fieldset->populateValues([
            'o:block[__blockIndex__][o:data][template]' => $data['template'],
            'o:block[__blockIndex__][o:data][label]' => $data['label'],
        ]);

        return $view->formCollection($fieldset, false);
    }

    public function render(PhpRenderer $view, SitePageBlockRepresentation $block, $templateViewScript = self::PARTIAL_NAME)
    {
        $templateId = (int) $block->dataValue('template');
        $resourceTemplate = null;
        if ($templateId) {
            try {
                $resourceTemplate = $view->api()->read('resource_templates', $templateId)->getContent();
            } catch (\Exception $e) {
            }
        }

        return $view->partial($templateViewScript, [
            'block' => $block,
            'resourceTemplate' => $resourceTemplate,
            'label' => (string) $block->dataValue('label'),
        ]);
    }
}
