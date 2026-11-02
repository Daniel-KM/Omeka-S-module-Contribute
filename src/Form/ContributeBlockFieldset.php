<?php declare(strict_types=1);

namespace Contribute\Form;

use Laminas\Form\Element;
use Laminas\Form\Fieldset;
use Omeka\Form\Element as OmekaElement;

class ContributeBlockFieldset extends Fieldset
{
    public function init(): void
    {
        $this
            ->add([
                'name' => 'o:block[__blockIndex__][o:data][template]',
                'type' => OmekaElement\ResourceTemplateSelect::class,
                'options' => [
                    'label' => 'Resource template', // @translate
                    'info' => 'When empty, the visitor chooses the template among the contributive ones.', // @translate
                    'empty_option' => '',
                ],
                'attributes' => [
                    'id' => 'contribute-template',
                    'class' => 'chosen-select',
                    'required' => false,
                    'data-placeholder' => 'Select a template…', // @translate
                ],
            ])
            ->add([
                'name' => 'o:block[__blockIndex__][o:data][label]',
                'type' => Element\Text::class,
                'options' => [
                    'label' => 'Label of the link', // @translate
                ],
                'attributes' => [
                    'id' => 'contribute-label',
                    'placeholder' => 'Add a new record', // @translate
                ],
            ]);
    }
}
