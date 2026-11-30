<?php declare(strict_types=1);

namespace Contribute\Job;

use Contribute\Entity\Contribution;
use DateTime;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Job\AbstractJob;

/**
 * Convert the forms and the submissions of the module Collecting.
 *
 * Each distinct form becomes a contributive resource template (identical forms
 * share the same template) and each submission becomes a validated contribution
 * attached to the existing item, with the values of the item, the name, the
 * email and the date of the submission. The items and their visibility are
 * kept: the private items not reviewed are only listed, so they can be made
 * public manually.
 *
 * The module Collecting is not required: only its tables are read, so the job
 * can run when the module is inactive. The job can be run again: the forms
 * already converted reuse their template and the items that have already a
 * contribution are skipped.
 */
class ConvertCollecting extends AbstractJob
{
    /**
     * @var \Omeka\Api\Manager
     */
    protected $api;

    /**
     * @var \Doctrine\DBAL\Connection
     */
    protected $connection;

    /**
     * @var \Doctrine\ORM\EntityManager
     */
    protected $entityManager;

    /**
     * @var \Laminas\Log\Logger
     */
    protected $logger;

    public function perform(): void
    {
        $services = $this->getServiceLocator();
        $this->api = $services->get('Omeka\ApiManager');
        $this->connection = $services->get('Omeka\Connection');
        $this->entityManager = $services->get('Omeka\EntityManager');
        $this->logger = $services->get('Omeka\Logger');

        $referenceIdProcessor = new \Laminas\Log\Processor\ReferenceId();
        $referenceIdProcessor->setReferenceId('contribute/collecting/job_' . $this->job->getId());
        $this->logger->addProcessor($referenceIdProcessor);

        // The checkbox of the main settings is saved as a setting.
        $services->get('Omeka\Settings')->delete('contribute_convert_collecting');

        if (!static::hasCollectingTables($this->connection)) {
            $this->logger->warn(
                'There is no data from the module Collecting to convert.' // @translate
            );
            return;
        }

        // Two conversions at the same time would create the same templates.
        $sql = <<<'SQL'
            SELECT `id`
            FROM `job`
            WHERE `class` = :class
                AND `status` IN ("starting", "in_progress", "stopping")
                AND `id` < :id
            ORDER BY `id` ASC
            LIMIT 1
            SQL;
        $runningJobId = (int) $this->connection
            ->executeQuery($sql, ['class' => self::class, 'id' => $this->job->getId()])
            ->fetchOne();
        if ($runningJobId) {
            $this->logger->warn(
                'A conversion of the module Collecting is already running (job #{job_id}).', // @translate
                ['job_id' => $runningJobId]
            );
            return;
        }

        // The settings are converted first, so they are merged with the
        // templates when they are saved.
        $this->convertSettings();

        $templateIdsByForm = $this->convertForms();
        if (!$templateIdsByForm) {
            $this->logger->warn(
                'There is no form from the module Collecting to convert.' // @translate
            );
            return;
        }

        $this->convertSubmissions($templateIdsByForm);

        $this->convertPageBlocks($templateIdsByForm);

        $urlHelper = $services->get('ViewHelperManager')->get('url');
        $privateIds = static::privateItemIdsNotReviewed($this->connection);
        if ($privateIds) {
            // The module Log displays the anchor of the context as a link.
            $this->logger->notice(
                'The items submitted via Collecting are kept private. Check the {count} items not reviewed and make them public if needed: {link}items{link_end}.', // @translate
                [
                    'count' => count($privateIds),
                    'link' => sprintf('<a href="%s">', htmlspecialchars($urlHelper('admin/default', ['controller' => 'item'], ['query' => ['id' => implode(',', $privateIds)]]))),
                    'link_end' => '</a>',
                ]
            );
        }

        $this->logger->notice(
            'The conversion of the module Collecting ended. Check the configuration of the module Contribute in the {link}main settings{link_end} and in the converted resource templates (modes, roles, notifications, messages, item sets), before uninstalling the module Collecting.', // @translate
            [
                'link' => sprintf('<a href="%s">', htmlspecialchars($urlHelper('admin/default', ['controller' => 'setting'], ['fragment' => 'contribute']))),
                'link_end' => '</a>',
            ]
        );
    }

    /**
     * Convert the site settings of Collecting into the main settings.
     *
     * Only the empty settings of Contribute are filled. The settings of all
     * the sites with a form are merged.
     */
    protected function convertSettings(): void
    {
        $siteIds = $this->connection
            ->executeQuery('SELECT DISTINCT `site_id` FROM `collecting_form`')
            ->fetchFirstColumn();
        if (!$siteIds) {
            return;
        }

        $siteSettings = [];
        $sql = <<<'SQL'
            SELECT `site_id`, `id`, `value`
            FROM `site_setting`
            WHERE `site_id` IN (:site_ids)
                AND `id` IN ("collecting_roles", "collecting_notify", "collecting_notify_recipients", "collecting_email_notify")
            SQL;
        $rows = $this->connection
            ->executeQuery($sql, ['site_ids' => $siteIds], ['site_ids' => \Doctrine\DBAL\Connection::PARAM_INT_ARRAY])
            ->fetchAllAssociative();
        foreach ($rows as $row) {
            $siteSettings[(int) $row['site_id']][$row['id']] = json_decode((string) $row['value'], true);
        }

        $settings = $this->getServiceLocator()->get('Omeka\Settings');

        // The roles are a setting of the fork of Collecting: an empty list
        // means a public collecting.
        if (!$settings->get('contribute_modes')) {
            $isOpen = false;
            $roles = [];
            foreach ($siteIds as $siteId) {
                $siteRoles = array_filter((array) ($siteSettings[(int) $siteId]['collecting_roles'] ?? []));
                if ($siteRoles) {
                    $roles = array_merge($roles, $siteRoles);
                } else {
                    $isOpen = true;
                }
            }
            if ($isOpen) {
                $settings->set('contribute_modes', ['open']);
                $this->logger->notice(
                    'The contributions are open to any visitor, like with Collecting.' // @translate
                );
            } else {
                $roles = array_values(array_unique($roles));
                $settings->set('contribute_modes', ['user_role']);
                if (!$settings->get('contribute_filter_user_roles')) {
                    $settings->set('contribute_filter_user_roles', $roles);
                }
                $this->logger->notice(
                    'The contributions are limited to the roles used with Collecting: {roles}.', // @translate
                    ['roles' => implode(', ', $roles)]
                );
            }
        }

        if (!$settings->get('contribute_notify_recipients')) {
            $emails = [];
            foreach ($siteSettings as $values) {
                if (!empty($values['collecting_notify'])) {
                    $emails = array_merge($emails, (array) ($values['collecting_notify_recipients'] ?? []));
                }
                // The setting of the upstream module is a string.
                $emails = array_merge($emails, preg_split('~[\s,;]+~', (string) ($values['collecting_email_notify'] ?? '')));
            }
            $emails = array_values(array_unique(array_filter(array_map('trim', $emails), fn ($v) => (bool) filter_var($v, FILTER_VALIDATE_EMAIL))));
            if ($emails) {
                $settings->set('contribute_notify_recipients', array_fill_keys($emails, ''));
                $this->logger->notice(
                    'The contributions will be notified to {emails}, like with Collecting.', // @translate
                    ['emails' => implode(', ', $emails)]
                );
            }
        }

        if (!$settings->get('contribute_message_add')) {
            $text = $this->connection
                ->executeQuery('SELECT `success_text` FROM `collecting_form` WHERE `success_text` IS NOT NULL AND `success_text` != "" ORDER BY `id` ASC LIMIT 1')
                ->fetchOne();
            $text = trim(preg_replace('~\s+~', ' ', html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5)));
            if ($text !== '') {
                $settings->set('contribute_message_add', $text);
                $this->logger->notice(
                    'The message displayed after a contribution is the one of Collecting: {message}', // @translate
                    ['message' => $text]
                );
            }
        }
    }

    /**
     * Replace the page blocks of Collecting by a link to the converted form.
     */
    protected function convertPageBlocks(array $templateIdsByForm): void
    {
        $blocks = $this->connection
            ->executeQuery('SELECT `id`, `data` FROM `site_page_block` WHERE `layout` = "collecting" ORDER BY `id` ASC')
            ->fetchAllKeyValue();
        $count = 0;
        foreach ($blocks as $blockId => $data) {
            $data = json_decode((string) $data, true) ?: [];
            $formIds = array_map('intval', (array) ($data['forms'] ?? []));
            $templateId = null;
            foreach ($formIds as $formId) {
                if (isset($templateIdsByForm[$formId])) {
                    $templateId = $templateIdsByForm[$formId];
                    break;
                }
            }
            $this->connection->update(
                'site_page_block',
                ['layout' => 'contribute', 'data' => json_encode(['template' => $templateId, 'label' => ''])],
                ['id' => $blockId]
            );
            ++$count;
        }
        if ($count) {
            $this->logger->notice(
                '{count} page blocks of Collecting were replaced by a link to the contribution form.', // @translate
                ['count' => $count]
            );
        }
    }

    public static function hasCollectingTables($connection): bool
    {
        $tables = $connection
            ->executeQuery('SHOW TABLES LIKE "collecting\_%"')
            ->fetchFirstColumn();
        return !array_diff(['collecting_form', 'collecting_prompt', 'collecting_item', 'collecting_user'], $tables);
    }

    /**
     * Get the ids of the private items submitted via Collecting not reviewed.
     *
     * @return int[]
     */
    public static function privateItemIdsNotReviewed($connection): array
    {
        if (!static::hasCollectingTables($connection)) {
            return [];
        }
        $sql = <<<'SQL'
            SELECT `collecting_item`.`item_id`
            FROM `collecting_item`
            INNER JOIN `resource` ON `resource`.`id` = `collecting_item`.`item_id`
            WHERE `collecting_item`.`reviewed` = 0
                AND `resource`.`is_public` = 0
            ORDER BY `collecting_item`.`item_id` ASC
            SQL;
        return array_map('intval', $connection->executeQuery($sql)->fetchFirstColumn());
    }

    /**
     * Create a resource template for each distinct form.
     *
     * @return array Template id by form id.
     */
    protected function convertForms(): array
    {
        $forms = $this->connection
            ->executeQuery('SELECT `id`, `label` FROM `collecting_form` ORDER BY `id` ASC')
            ->fetchAllKeyValue();
        if (!$forms) {
            return [];
        }

        $prompts = $this->connection
            ->executeQuery('SELECT `form_id`, `property_id`, `type`, `text`, `input_type`, `custom_vocab`, `required` FROM `collecting_prompt` ORDER BY `form_id` ASC, `position` ASC')
            ->fetchAllAssociative();

        // The forms are identical when they have the same properties with the
        // same labels, requirements and data types, and the same media.
        $specsByForm = array_fill_keys(array_keys($forms), ['properties' => [], 'media' => false]);
        foreach ($prompts as $prompt) {
            $formId = (int) $prompt['form_id'];
            if (!isset($specsByForm[$formId])) {
                continue;
            }
            if ($prompt['type'] === 'media') {
                $specsByForm[$formId]['media'] = true;
            } elseif ($prompt['type'] === 'property' && $prompt['property_id']) {
                $propertyId = (int) $prompt['property_id'];
                // A property is used one time only in a resource template.
                $specsByForm[$formId]['properties'][$propertyId] ??= [
                    'label' => trim(strip_tags((string) $prompt['text'])),
                    'required' => (bool) $prompt['required'],
                    'data_types' => $this->dataTypes((string) $prompt['input_type'], (int) $prompt['custom_vocab']),
                ];
            }
        }

        $existingTemplateIds = $this->existingTemplateIdsByForm();

        $templateIdsByForm = [];
        $templateIdsBySpecs = [];
        $mediaTemplateId = null;
        foreach ($specsByForm as $formId => $specs) {
            if (isset($existingTemplateIds[$formId])) {
                $templateIdsByForm[$formId] = $existingTemplateIds[$formId];
                $templateIdsBySpecs[serialize($specs)] ??= $existingTemplateIds[$formId];
                continue;
            }
            $key = serialize($specs);
            if (isset($templateIdsBySpecs[$key])) {
                $templateIdsByForm[$formId] = $templateIdsBySpecs[$key];
                $this->addFormToTemplate($templateIdsBySpecs[$key], $formId);
                continue;
            }
            if ($specs['media'] && !$mediaTemplateId) {
                $mediaTemplateId = $this->mediaTemplateId();
            }
            $templateId = $this->createTemplate($forms[$formId], $formId, $specs, $specs['media'] ? $mediaTemplateId : null);
            if ($templateId) {
                $templateIdsByForm[$formId] = $templateId;
                $templateIdsBySpecs[$key] = $templateId;
            }
        }

        if (!$templateIdsByForm) {
            throw new \Common\Job\Exception\RuntimeException(
                'No resource template can be created for the {count} forms of the module Collecting.', // @translate
                ['count' => count($forms)]
            );
        }

        return $templateIdsByForm;
    }

    /**
     * Map the input type of a Collecting prompt to the data types of Omeka.
     */
    protected function dataTypes(string $inputType, int $customVocabId): array
    {
        if ($inputType === 'custom_vocab' && $customVocabId) {
            $dataTypes = ['customvocab:' . $customVocabId];
        } elseif ($inputType === 'item') {
            $dataTypes = ['resource:item'];
        } elseif ($inputType === 'url') {
            $dataTypes = ['uri'];
        } elseif (strpos($inputType, 'numeric:') === 0 || strpos($inputType, 'valuesuggest:') === 0) {
            $dataTypes = [$inputType];
        } else {
            $dataTypes = ['literal'];
        }
        $dataTypeManager = $this->getServiceLocator()->get('Omeka\DataTypeManager');
        return array_values(array_filter($dataTypes, [$dataTypeManager, 'has']));
    }

    /**
     * Get the templates already created for the forms by a previous run.
     *
     * @return array Template id by form id.
     */
    protected function existingTemplateIdsByForm(): array
    {
        $result = [];
        foreach ($this->templateDatas() as $templateId => $data) {
            foreach ($data['contribute_collecting_forms'] ?? [] as $formId) {
                $result[(int) $formId] = $templateId;
            }
        }
        return $result;
    }

    protected function addFormToTemplate(int $templateId, int $formId): void
    {
        $data = $this->templateDatas()[$templateId] ?? [];
        $data['contribute_collecting_forms'][] = $formId;
        $this->api->update('resource_templates', $templateId, ['o:data' => $data], [], ['isPartial' => true]);
    }

    /**
     * Get the data of the templates from the database.
     *
     * The representation caches the data statically, so it is not updated
     * during the job.
     *
     * @return array Data by template id.
     */
    protected function templateDatas(): array
    {
        $datas = $this->connection
            ->executeQuery('SELECT `resource_template_id`, `data` FROM `resource_template_data`')
            ->fetchAllKeyValue();
        return array_map(fn ($v) => json_decode((string) $v, true) ?: [], $datas);
    }

    /**
     * Get the template for the files, created by the module during install.
     */
    protected function mediaTemplateId(): ?int
    {
        $templates = $this->api->search('resource_templates', ['label' => 'Contribution File'])->getContent();
        if ($templates) {
            return reset($templates)->id();
        }
        $this->logger->warn(
            'The resource template "Contribution File" is missing, so the files cannot be contributed with the converted templates.' // @translate
        );
        return null;
    }

    protected function createTemplate(string $label, int $formId, array $specs, ?int $mediaTemplateId): ?int
    {
        // The label of a resource template is unique.
        $baseLabel = trim($label) ?: 'Collecting';
        $label = $baseLabel;
        $index = 1;
        while ($this->api->search('resource_templates', ['label' => $label])->getTotalResults()) {
            $label = $baseLabel . ' (' . ++$index . ')';
        }

        $templateProperties = [];
        foreach ($specs['properties'] as $propertyId => $property) {
            $templateProperties[] = [
                'o:property' => ['o:id' => $propertyId],
                'o:alternate_label' => $property['label'] === '' ? null : $property['label'],
                'o:alternate_comment' => null,
                'o:is_required' => $property['required'],
                'o:is_private' => false,
                'o:data_type' => $property['data_types'],
                'o:data' => [[
                    'editable' => true,
                    'fillable' => true,
                ]],
            ];
        }

        $data = [
            'contribute_template_contributable' => 'global',
            'contribute_collecting_forms' => [$formId],
        ];
        if ($mediaTemplateId) {
            $data['contribute_templates_media'] = [$mediaTemplateId];
        }

        try {
            $template = $this->api->create('resource_templates', [
                'o:label' => $label,
                'o:resource_template_property' => $templateProperties,
                'o:data' => $data,
            ])->getContent();
        } catch (\Throwable $e) {
            $this->logger->err(
                'The resource template for the Collecting form #{form_id} cannot be created: {message}', // @translate
                ['form_id' => $formId, 'message' => $e->getMessage()]
            );
            return null;
        }

        $this->logger->notice(
            'The resource template "{label}" (#{template_id}) was created for the Collecting form #{form_id}.', // @translate
            ['label' => $label, 'template_id' => $template->id(), 'form_id' => $formId]
        );

        return $template->id();
    }

    /**
     * Create a validated contribution for each submission without one.
     */
    protected function convertSubmissions(array $templateIdsByForm): void
    {
        $sql = <<<'SQL'
            SELECT
                `collecting_item`.`id`,
                `collecting_item`.`item_id`,
                `collecting_item`.`form_id`,
                `collecting_item`.`user_email`,
                `collecting_item`.`user_name`,
                `collecting_item`.`created`,
                `collecting_item`.`modified`,
                `user`.`id` AS `user_id`,
                `user`.`email` AS `email`
            FROM `collecting_item`
            INNER JOIN `item` ON `item`.`id` = `collecting_item`.`item_id`
            LEFT JOIN `collecting_user` ON `collecting_user`.`id` = `collecting_item`.`collecting_user_id`
            LEFT JOIN `user` ON `user`.`id` = `collecting_user`.`user_id`
            WHERE NOT EXISTS (
                SELECT 1 FROM `contribution` WHERE `contribution`.`resource_id` = `collecting_item`.`item_id`
            )
            ORDER BY `collecting_item`.`id` ASC
            SQL;
        $submissions = $this->connection->executeQuery($sql)->fetchAllAssociative();
        if (!$submissions) {
            $this->logger->notice(
                'There is no new submission from the module Collecting to convert.' // @translate
            );
            return;
        }

        $templates = [];
        $count = 0;
        $skipped = [];
        foreach ($submissions as $submission) {
            if ($this->shouldStop()) {
                $this->logger->warn(
                    'The conversion was stopped after {count} submissions. Run it again to convert the next ones.', // @translate
                    ['count' => $count]
                );
                break;
            }

            $templateId = $templateIdsByForm[(int) $submission['form_id']] ?? null;
            if (!$templateId) {
                $skipped[] = (int) $submission['item_id'];
                continue;
            }
            $templates[$templateId] ??= $this->api->read('resource_templates', $templateId)->getContent();

            /** @var \Omeka\Api\Representation\ItemRepresentation $item */
            $item = $this->api->read('items', (int) $submission['item_id'])->getContent();

            $email = $submission['user_email'] ?: $submission['email'];
            $name = trim((string) $submission['user_name']);
            $contribution = new Contribution();
            $contribution
                ->setResource($this->entityManager->getReference(\Omeka\Entity\Item::class, $item->id()))
                ->setOwner($submission['user_id'] ? $this->entityManager->getReference(\Omeka\Entity\User::class, (int) $submission['user_id']) : null)
                ->setEmail($email ? mb_substr($email, 0, 190) : null)
                ->setName($name === '' ? null : mb_substr($name, 0, 190))
                ->setPatch(false)
                ->setSubmitted(true)
                ->setUndertaken(true)
                ->setValidated(true)
                ->setProposal($this->proposal($item, $templates[$templateId]))
                ->setCreated(new DateTime($submission['created']))
                ->setModified($submission['modified'] ? new DateTime($submission['modified']) : null);
            $this->entityManager->persist($contribution);

            if (++$count % 100 === 0) {
                $this->entityManager->flush();
                $this->entityManager->clear();
                $templates = [];
            }
        }

        $this->entityManager->flush();
        $this->entityManager->clear();

        if ($skipped) {
            $this->logger->warn(
                'These {count} items were not converted, because the template of their form cannot be created: {item_ids}', // @translate
                ['count' => count($skipped), 'item_ids' => implode(', ', $skipped)]
            );
        }

        $this->logger->notice(
            '{count} submissions from the module Collecting were converted into validated contributions.', // @translate
            ['count' => $count]
        );
    }

    /**
     * Build the proposal of a new resource from the values of the item.
     */
    protected function proposal(ItemRepresentation $item, $template): array
    {
        $proposal = [
            'template' => $template->id(),
            'media' => [],
        ];
        $proposal += $this->proposalValues($item, $template);

        $mediaTemplateIds = $template->dataValue('contribute_templates_media') ?: [];
        $mediaTemplateId = $mediaTemplateIds ? (int) reset($mediaTemplateIds) : null;
        if ($mediaTemplateId) {
            $mediaTemplate = $this->api->read('resource_templates', $mediaTemplateId)->getContent();
            foreach ($item->media() as $media) {
                if (!$media->hasOriginal()) {
                    continue;
                }
                $proposal['media'][] = [
                    'template' => $mediaTemplateId,
                    'media' => [],
                    'file' => [[
                        'original' => ['@value' => null],
                        'proposed' => ['@value' => (string) $media->source()],
                    ]],
                ] + $this->proposalValues($media, $mediaTemplate);
            }
        }

        return $proposal;
    }

    /**
     * Get the values of a resource for the properties of a template.
     */
    protected function proposalValues($resource, $template): array
    {
        $result = [];
        foreach ($template->resourceTemplateProperties() as $templateProperty) {
            $term = $templateProperty->property()->term();
            foreach ($resource->value($term, ['all' => true]) as $value) {
                $valueResource = $value->valueResource();
                $uri = $value->uri();
                if ($valueResource) {
                    $prop = [
                        'original' => ['@resource' => null],
                        'proposed' => ['@resource' => $valueResource->id()],
                    ];
                } elseif ($uri) {
                    $prop = [
                        'original' => ['@uri' => null, '@label' => null],
                        'proposed' => ['@uri' => $uri, '@label' => (string) $value->value()],
                    ];
                } else {
                    $prop = [
                        'original' => ['@value' => null],
                        'proposed' => ['@value' => (string) $value->value()],
                    ];
                }
                if ($value->lang()) {
                    $prop['proposed']['@language'] = $value->lang();
                }
                $result[$term][] = $prop;
            }
        }
        return $result;
    }
}
