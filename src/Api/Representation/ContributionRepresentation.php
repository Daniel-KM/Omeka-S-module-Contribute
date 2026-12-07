<?php declare(strict_types=1);

namespace Contribute\Api\Representation;

use Contribute\Job\RecoverContributionFiles;
use DateTime;
use Omeka\Api\Exception;
use Omeka\Api\Representation\AbstractEntityRepresentation;
use Omeka\Api\Representation\ResourceTemplateRepresentation;

class ContributionRepresentation extends AbstractEntityRepresentation
{
    /**
     * @var \Contribute\Entity\Contribution
     */
    protected $resource;

    /**
     * @var \Omeka\Api\Representation\AbstractResourceEntityRepresentation|null|false
     */
    protected $contributionResource = false;

    /**
     * @var \Omeka\Api\Representation\ResourceTemplateRepresentation|null|false
     */
    protected $contributionResourceTemplate = false;

    /**
     * @var array
     */
    protected $values;

    /**
     * @var array
     */
    protected $valuesMedias;

    /**
     * Get the resource name of the corresponding entity API adapter.
     */
    public function resourceName(): string
    {
        return 'contributions';
    }

    public function getControllerName()
    {
        return 'contribution';
    }

    public function getJsonLdType()
    {
        return 'o-module-contribute:Contribution';
    }

    public function getJsonLd()
    {
        $owner = $this->owner();
        $contributionResource = $this->resource();
        $token = $this->token();
        $modified = $this->modified();

        return [
            'o:id' => $this->id(),
            'o:resource' => $contributionResource ? $contributionResource->getReference()->jsonSerialize() : null,
            'o:owner' => $owner ? $owner->getReference()->jsonSerialize() : null,
            'o:email' => $owner ? null : $this->email(),
            'o:name' => $owner ? null : $this->name(),
            'o-module-contribute:patch' => $this->isPatch(),
            'o-module-contribute:submitted' => $this->isSubmitted(),
            'o-module-contribute:undertaken' => $this->isUndertaken(),
            'o-module-contribute:validated' => $this->isValidated(),
            'o-module-contribute:proposal' => $this->proposal(),
            'o-module-contribute:token' => $token ? $token->getReference()->jsonSerialize() : null,
            'o:created' => [
                '@value' => $this->getDateTime($this->created())->jsonSerialize(),
                '@type' => 'http://www.w3.org/2001/XMLSchema#dateTime',
            ],
            'o:modified' => $modified
                ? [
                    '@value' => $this->getDateTime($modified)->jsonSerialize(),
                    '@type' => 'http://www.w3.org/2001/XMLSchema#dateTime',
                ]
                : null,
        ];
    }

    public function primaryMedia()
    {
        $resource = $this->resource();
        if (!$resource) {
            return null;
        }
        $primary = $resource->primaryMedia();
        if ($primary) {
            return $primary;
        }
        $eventManager = $this->getEventManager();
        $args = $eventManager->prepareArgs(['resource' => $resource, 'primary' => null]);
        $eventManager->trigger('rep.resource.primary_media', $this, $args);
        return $args['primary'];
    }

    public function resource(): ?\Omeka\Api\Representation\AbstractResourceEntityRepresentation
    {
        if ($this->contributionResource === false) {
            $entity = $this->resource->getResource();
            $this->contributionResource = $entity
                ? $this->getAdapter('resources')->getRepresentation($entity)
                : null;
        }
        return $this->contributionResource;
    }

    public function owner(): ?\Omeka\Api\Representation\UserRepresentation
    {
        $owner = $this->resource->getOwner();
        return $owner
            ? $this->getAdapter('users')->getRepresentation($owner)
            : null;
    }

    public function email(): ?string
    {
        return $this->resource->getEmail();
    }

    public function name(): ?string
    {
        return $this->resource->getName();
    }

    public function isPatch(): bool
    {
        return $this->resource->getPatch();
    }

    public function isSubmitted(): bool
    {
        return $this->resource->getSubmitted();
    }

    public function isUndertaken(): bool
    {
        return $this->resource->getUndertaken();
    }

    public function isValidated(): ?bool
    {
        return $this->resource->getValidated();
    }

    public function isUpdatable(): bool
    {
        /** @var \AdvancedResourceTemplate\Api\Representation\ResourceTemplateRepresentation $template */
        $template = $this->resourceTemplate();
        if ($template) {
            $contributable = $template->dataValue('contribute_template_contributable');
            if ($contributable === 'global') {
                $settings = $this->getServiceLocator()->get('Omeka\Settings');
                $allowEditUntil = $settings->get('contribute_allow_edit_until') ?: 'undertaking';
            } elseif ($contributable === 'specific') {
                $allowEditUntil = $template->dataValue('contribute_allow_edit_until') ?: 'undertaking';
            } else {
                return false;
            }
        } else {
            return false;
        }

        if ($allowEditUntil === 'submission') {
            return !$this->resource->getSubmitted() && !$this->resource->getUndertaken() && !$this->resource->getValidated();
        } elseif ($allowEditUntil === 'undertaking') {
            return !$this->resource->getUndertaken() && !$this->resource->getValidated();
        } elseif ($allowEditUntil === 'validation') {
            // Null or false.
            return !$this->resource->getValidated();
        } else {
            return false;
        }
    }

    public function proposal(): array
    {
        return $this->resource->getProposal();
    }

    /**
     * Get all media proposals of this contribution.
     *
     * This is a shortcut to the key "media" of the proposal.
     */
    public function proposalMedias(): array
    {
        return $this->resource->getProposal()['media'] ?? [];
    }

    /**
     * The resource template is the resource one once submitted or when
     * correcting, else the one proposed by the user.
     */
    public function resourceTemplate(): ?ResourceTemplateRepresentation
    {
        if ($this->contributionResourceTemplate !== false) {
            return $this->contributionResourceTemplate;
        }
        $contributionResource = $this->resource();
        if ($contributionResource) {
            $resourceTemplate = $contributionResource->resourceTemplate();
        }
        if (empty($resourceTemplate)) {
            $proposal = $this->resource->getProposal();
            $resourceTemplate = $proposal['template'] ?? null;
            if ($resourceTemplate) {
                $templateAdapter = $this->getAdapter('resource_templates');
                try {
                    $resourceTemplate = $templateAdapter->findEntity(['id' => $resourceTemplate]);
                    $resourceTemplate = $templateAdapter->getRepresentation($resourceTemplate);
                } catch (Exception\NotFoundException $e) {
                    $resourceTemplate = null;
                }
            }
        }
        $this->contributionResourceTemplate = $resourceTemplate ?? null;
        return $this->contributionResourceTemplate;
    }

    public function token(): ?\Contribute\Api\Representation\TokenRepresentation
    {
        $token = $this->resource->getToken();
        return $token
            ? $this->getAdapter('contribution_tokens')->getRepresentation($token)
            : null;
    }

    public function created(): DateTime
    {
        return $this->resource->getCreated();
    }

    public function modified(): ?DateTime
    {
        return $this->resource->getModified();
    }

    /**
     * Get all proposed contributions for a term.
     */
    public function proposedValues(string $term): array
    {
        $data = $this->proposal();
        return empty($data[$term])
            ? []
            : $data[$term];
    }

    /**
     * Get a specific proposed contribution for a term.
     *
     * @return array|null Empty string value is used when the value is removed.
     */
    public function proposedValue(string $term, string $original): ?array
    {
        $proposed = $this->proposedValues($term);
        if (empty($proposed)) {
            return null;
        }
        foreach ($proposed as $value) {
            if (isset($value['original']['@value'])
                && $value['original']['@value'] === $original
            ) {
                return $value['proposed'];
            }
        }
        return null;
    }

    /**
     * Get a specific proposed contribution uri for a term.
     *
     * @return array|null Empty string uri is used when the value is removed.
     */
    public function proposedUriValue(string $term, string $originalUri, string $originalLabel): ?array
    {
        $proposed = $this->proposedValues($term);
        if (empty($proposed)) {
            return null;
        }
        foreach ($proposed as $value) {
            if (isset($value['original']['@uri'])
                && $value['original']['@uri'] === $originalUri
                && $value['original']['@label'] === $originalLabel
            ) {
                return $value['proposed'];
            }
        }
        return null;
    }

    /**
     * Check if a value is the same than the resource one.
     *
     * @return bool|null Null means no value, false if edited, true if
     * approved.
     */
    public function isApprovedValue(string $term, string $original): ?bool
    {
        $proposed = $this->proposedValues($term);
        if (empty($proposed)) {
            return null;
        }
        foreach ($proposed as $value) {
            if ($value['original']['@value'] === $original) {
                return $value['proposed']['@value'] === $value['original']['@value'];
            }
        }
        return null;
    }

    /**
     * Check if a value exists in original resource.
     */
    public function resourceValue(string $term, string $string): ?\Omeka\Api\Representation\ValueRepresentation
    {
        if ($string === '') {
            return null;
        }
        $contributionResource = $this->resource();
        if (!$contributionResource) {
            return null;
        }
        $values = $contributionResource->value($term, ['all' => true]);
        foreach ($values as $value) {
            if ((string) $value->value() === $string) {
                return $value;
            }
        }
        return null;
    }

    /**
     * Check if a resource value exists in original resource.
     */
    public function resourceValueResource(string $term, $intOrString): ?\Omeka\Api\Representation\ValueRepresentation
    {
        $int = (int) $intOrString;
        if (!$int) {
            return null;
        }
        $contributionResource = $this->resource();
        if (!$contributionResource) {
            return null;
        }
        $values = $contributionResource->value($term, ['all' => true]);
        $valueResource = null;
        foreach ($values as $value) {
            $valueResource = $value->valueResource();
            if ($valueResource && $valueResource->id() === $int) {
                return $value;
            }
        }
        return null;
    }

    /**
     * Check if a uri exists in original resource.
     */
    public function resourceValueUri(string $term, string $string): ?\Omeka\Api\Representation\ValueRepresentation
    {
        if ($string === '') {
            return null;
        }
        $contributionResource = $this->resource();
        if (!$contributionResource) {
            return null;
        }
        // To get only uris and value suggest/custom vocab values require to get all values.
        $values = $contributionResource->value($term, ['all' => true]);
        foreach ($values as $value) {
            if ($value->uri() === $string) {
                return $value;
            }
        }
        return null;
    }

    /**
     * Check proposed contribution against current resource and normalize it.
     *
     * The proposal does not manage the type of the values.
     * The sub-contributed medias are checked too via a recursive call.
     *
     * @todo Factorize with \Contribute\Site\ContributionController::prepareProposal()
     * @todo Factorize with \Contribute\View\Helper\ContributionFields
     * @todo Factorize with \Contribute\Api\Representation\ContributionRepresentation::proposalToResourceData()
     *
     * @todo Simplify when the status "is patch" or "new resource" (at least remove all original data).
     */
    public function proposalNormalizeForValidation(?int $indexProposalMedia = null): array
    {
        $contributive = $this->contributiveData();
        $proposal = $this->proposal();

        // Normalize sub-proposal.
        $isSubTemplateMedia = is_int($indexProposalMedia);
        if ($isSubTemplateMedia) {
            $contributive = $contributive->contributiveMedia();
            if (!$contributive) {
                return [];
            }
            $proposal = $proposal['media'][$indexProposalMedia] ?? [];
        }

        /** @var \Common\Stdlib\EasyMeta $easyMeta */
        $services = $this->getServiceLocator();
        $easyMeta = $services->get('Common\EasyMeta');
        $propertyIds = $easyMeta->propertyIds();

        // Use the resource template of the resource or the default one.
        $resourceTemplate = $contributive->template();

        // A template is required, but its check should be done somewhere else:
        // here, it's more about standardization of the proposal.
        // if (!$resourceTemplate) {
        //     return [];
        // }

        $medias = $proposal['media'] ?? [];
        $proposal['template'] = $resourceTemplate;
        $proposal['media'] = [];

        foreach ($proposal as $term => $propositions) {
            // Skip special keys.
            if ($term === 'template' || $term === 'media') {
                continue;
            }

            // File is specific: for media only, one value only, not updatable,
            // not a property and not in resource template.
            // The first key may not be 0.
            if ($term === 'file') {
                $file = is_array($propositions) ? reset($propositions) : null;
                if (!is_array($file) || !is_array($file['proposed'] ?? null)) {
                    unset($proposal[$term]);
                    continue;
                }
                $proposal[$term] = [[
                    'original' => is_array($file['original'] ?? null) ? $file['original'] : ['@value' => null],
                    'value' => null,
                    'value_updated' => $file['proposed']['@value'] ?? null,
                    'validated' => false,
                    'process' => 'append',
                ] + $file];
                continue;
            }

            $isEditable = $contributive->isTermEditable($term);
            $isFillable = $contributive->isTermFillable($term);
            if (!$isEditable && !$isFillable) {
                // Skipped in the case options changed between contributions and moderation.
                // continue;
            }

            // In the case that the property was removed.
            if (!isset($propertyIds[$term])) {
                unset($proposal[$term]);
                continue;
            }

            $mainType = null;
            $propertyId = $propertyIds[$term];
            $typeTemplate = null;
            if ($resourceTemplate) {
                $resourceTemplateProperty = $resourceTemplate->resourceTemplateProperty($propertyId);
                if ($resourceTemplateProperty) {
                    $typeTemplate = $resourceTemplateProperty->dataType();
                }
            }

            $mainTypeTemplate = $easyMeta->dataTypeMain($typeTemplate);
            $isCustomVocab = substr((string) $typeTemplate, 0, 12) === 'customvocab:';
            $isCustomVocabUri = $isCustomVocab && $mainTypeTemplate === 'uri';
            $uriLabels = $isCustomVocabUri ? $this->customVocabUriLabels($typeTemplate) : [];

            foreach ($propositions as $key => $proposition) {
                // The original may be missing in old proposals: use the keys of the
                // proposed value.
                if (!is_array($proposition['original'] ?? null)) {
                    $proposition['original'] = array_fill_keys(array_keys((array) ($proposition['proposed'] ?? [])), null);
                }
                // TODO Remove management of proposition without resource template (but the template may have been modified).
                if ($typeTemplate) {
                    $mainType = $mainTypeTemplate;
                } elseif (array_key_exists('@uri', $proposition['original'])) {
                    $mainType = 'uri';
                } elseif (array_key_exists('@resource', $proposition['original'])) {
                    $mainType = 'resource';
                } elseif (array_key_exists('@value', $proposition['original'])) {
                    $mainType = 'literal';
                } else {
                    $mainType = 'unknown';
                }

                $isTermDataType = $contributive->isTermDataType($term, $typeTemplate ?? $mainType);

                switch ($mainType) {
                    case 'literal':
                        $original = $proposition['original']['@value'] ?? '';
                        $proposed = $proposition['proposed']['@value'] ?? '';

                        // Nothing to do if there is no proposition and no original.
                        $hasOriginal = (bool) strlen($original);
                        $hasProposition = (bool) strlen($proposed);
                        if (!$hasOriginal && !$hasProposition) {
                            unset($proposal[$term][$key]);
                            continue 2;
                        }

                        // TODO Keep the key order of the value in the list of values of each term to simplify validation.

                        $prop = &$proposal[$term][$key];
                        if ($original === $proposed) {
                            $prop['value'] = $this->resourceValue($term, $original);
                            $prop['value_updated'] = $prop['value'];
                            $prop['validated'] = true;
                            $prop['process'] = 'keep';
                        } elseif (!strlen($proposed)) {
                            // If no proposition, the user wants to remove a value, so check if it still exists.
                            // Either the value is validated, either it is not (to be removed, edited or appended).
                            $prop['value'] = $this->resourceValue($term, $original);
                            $prop['value_updated'] = null;
                            $prop['validated'] = !$prop['value'];
                            $prop['process'] = $isEditable && $isTermDataType
                                ? 'remove'
                                // A value to remove is not a fillable value.
                                : 'keep';
                        } elseif (!strlen($original)
                            // Even if there is no original, check if a new
                            // value has been appended.
                            && !$this->resourceValue($term, $proposed)
                        ) {
                            // The original value may have been removed or appended:
                            // this is not really determinable.
                            $prop['value'] = null;
                            $prop['value_updated'] = $this->resourceValue($term, $proposed);
                            $prop['validated'] = (bool) $prop['value_updated'];
                            $prop['process'] = $isFillable && $isTermDataType
                                ? 'append'
                                // A value to append is not an editable value.
                                : 'keep';
                        } elseif ($proposedValue = $this->resourceValue($term, $proposed)) {
                            $prop['value'] = $this->resourceValue($term, $original);
                            $prop['value_updated'] = $proposedValue;
                            $prop['validated'] = true;
                            $prop['process'] = 'keep';
                        } elseif ($originalValue = $this->resourceValue($term, $original)) {
                            $prop['value'] = $originalValue;
                            $prop['value_updated'] = $this->resourceValue($term, $proposed);
                            $prop['validated'] = (bool) $prop['value_updated'];
                            $prop['process'] = $isEditable && $isTermDataType
                                ? 'update'
                                // A value to update is not a fillable value.
                                : 'keep';
                        } else {
                            $prop['value'] = null;
                            $prop['value_updated'] = $this->resourceValue($term, $proposed);
                            $prop['validated'] = (bool) $prop['value_updated'];
                            $prop['process'] = 'keep';
                        }
                        unset($prop);
                        break;

                    case 'resource':
                        $original = isset($proposition['original']['@resource']) ? (int) $proposition['original']['@resource'] : 0;
                        $proposed = isset($proposition['proposed']['@resource']) ? (int) $proposition['proposed']['@resource'] : 0;

                        // Nothing to do if there is no proposition and no original.
                        $hasOriginal = (bool) $original;
                        $hasProposition = (bool) $proposed;
                        if (!$hasOriginal && !$hasProposition) {
                            unset($proposal[$term][$key]);
                            continue 2;
                        }

                        // TODO Keep the key order of the value in the list of values of each term to simplify validation.

                        $prop = &$proposal[$term][$key];
                        if ($original === $proposed) {
                            $prop['value'] = $this->resourceValueResource($term, $original);
                            $prop['value_updated'] = $prop['value'];
                            $prop['validated'] = true;
                            $prop['process'] = 'keep';
                        } elseif (!$proposed) {
                            // If no proposition, the user wants to remove a value, so check if it still exists.
                            // Either the value is validated, either it is not (to be removed, edited or appended).
                            $prop['value'] = $this->resourceValueResource($term, $original);
                            $prop['value_updated'] = null;
                            $prop['validated'] = !$prop['value'];
                            $prop['process'] = $isEditable && $isTermDataType
                                ? 'remove'
                                // A value to remove is not a fillable value.
                                : 'keep';
                        } elseif (!$original
                            // Even if there is no original, check if a new
                            // value has been appended.
                            && !$this->resourceValueResource($term, $proposed)
                        ) {
                            // The original value may have been removed or appended:
                            // this is not really determinable.
                            $prop['value'] = null;
                            $prop['value_updated'] = $this->resourceValueResource($term, $proposed);
                            $prop['validated'] = (bool) $prop['value_updated'];
                            $prop['process'] = $isFillable && $isTermDataType
                                ? 'append'
                                // A value to append is not an editable value.
                                : 'keep';
                        } elseif ($proposedValue = $this->resourceValueResource($term, $proposed)) {
                            $prop['value'] = $this->resourceValueResource($term, $original);
                            $prop['value_updated'] = $proposedValue;
                            $prop['validated'] = true;
                            $prop['process'] = 'keep';
                        } elseif ($originalValue = $this->resourceValueResource($term, $original)) {
                            $prop['value'] = $originalValue;
                            $prop['value_updated'] = $this->resourceValueResource($term, $proposed);
                            $prop['validated'] = (bool) $prop['value_updated'];
                            $prop['process'] = $isEditable && $isTermDataType
                                ? 'update'
                                // A value to update is not a fillable value.
                                : 'keep';
                        } else {
                            $prop['value'] = null;
                            $prop['value_updated'] = $this->resourceValueResource($term, $proposed);
                            $prop['validated'] = (bool) $prop['value_updated'];
                            $prop['process'] = 'keep';
                        }
                        unset($prop);
                        break;

                    case 'uri':
                        if ($isCustomVocabUri) {
                            $proposedValue['@label'] = $uriLabels[$proposedValue['@uri'] ?? ''] ?? $proposedValue['@label'] ?? '';
                        }

                        $originalUri = $proposition['original']['@uri'] ?? '';
                        $originalLabel = $proposition['original']['@label'] ?? '';
                        $original = $originalUri . $originalLabel;

                        $proposedUri = $proposition['proposed']['@uri'] ?? '';
                        $proposedLabel = $proposition['proposed']['@label'] ?? '';
                        $proposed = $proposedUri . $proposedLabel;

                        // Nothing to do if there is no proposition and no original.
                        $hasOriginal = (bool) strlen($originalUri);
                        $hasProposition = (bool) strlen($proposedUri);
                        if (!$hasOriginal && !$hasProposition) {
                            unset($proposal[$term][$key]);
                            continue 2;
                        }

                        // TODO Keep the key order of the value in the list of values of each term to simplify validation.

                        $prop = &$proposal[$term][$key];
                        if ($original === $proposed) {
                            $prop['value'] = $this->resourceValueUri($term, $originalUri);
                            $prop['value_updated'] = $prop['value'];
                            $prop['validated'] = true;
                            $prop['process'] = 'keep';
                        } elseif (!strlen($proposed)) {
                            // If no proposition, the user wants to remove a value, so check if it still exists.
                            // Either the value is validated, either it is not (to be removed, edited or appended).
                            $prop['value'] = $this->resourceValueUri($term, $originalUri);
                            $prop['value_updated'] = null;
                            $prop['validated'] = !$prop['value'];
                            $prop['process'] = $isEditable && $isTermDataType
                                ? 'remove'
                                // A value to remove is not a fillable value.
                                : 'keep';
                        } elseif (!strlen($original)
                            // Even if there is no original, check if a new
                            // value has been appended.
                            && !$this->resourceValueUri($term, $proposedUri)
                        ) {
                            // The original value may have been removed or appended:
                            // this is not really determinable.
                            $prop['value'] = null;
                            $prop['value_updated'] = $this->resourceValueUri($term, $proposedUri);
                            $prop['validated'] = (bool) $prop['value_updated'];
                            $prop['process'] = $isFillable && $isTermDataType
                                ? 'append'
                                // A value to append is not an editable value.
                                : 'keep';
                        } elseif ($proposedValue = $this->resourceValueUri($term, $proposedUri)) {
                            $prop['value'] = $this->resourceValueUri($term, $originalUri);
                            $prop['value_updated'] = $proposedValue;
                            $prop['validated'] = true;
                            $prop['process'] = 'keep';
                        } elseif ($originalValue = $this->resourceValueUri($term, $originalUri)) {
                            $prop['value'] = $originalValue;
                            $prop['value_updated'] = $this->resourceValueUri($term, $proposedUri);
                            $prop['validated'] = (bool) $prop['value_updated'];
                            $prop['process'] = $isEditable && $isTermDataType
                                ? 'update'
                                // A value to update is not a fillable value.
                                : 'keep';
                        } else {
                            $prop['value'] = null;
                            $prop['value_updated'] = $this->resourceValueUri($term, $proposedUri);
                            $prop['validated'] = (bool) $prop['value_updated'];
                            $prop['process'] = 'keep';
                        }
                        unset($prop);
                        break;

                    default:
                        $original = $proposition['original']['@value'] ?? '';

                        // Nothing to do if there is no original.
                        $hasOriginal = (bool) strlen($original);
                        if (!$hasOriginal) {
                            unset($proposal[$term][$key]);
                            continue 2;
                        }

                        $prop = &$proposal[$term][$key];
                        $prop['value'] = null;
                        $prop['value_updated'] = null;
                        $prop['validated'] = false;
                        $prop['process'] = 'keep';
                        unset($prop);
                        break;
                }
            }
        }

        // Normalize sub-proposal.
        if (!$isSubTemplateMedia) {
            foreach ($medias ? array_keys($medias) : [] as $indexProposalMedia) {
                $indexProposalMedia = (int) $indexProposalMedia;
                // TODO Currently, only new media are managed as sub-resource: contribution for new resource, not contribution for existing item with media at the same time.
                $proposal['media'][$indexProposalMedia] = $this->proposalNormalizeForValidation($indexProposalMedia);
            }
        }

        return $proposal;
    }

    /**
     * Check values of the exiting resource with the proposal and get api data.
     *
     * @todo Factorize with \Contribute\Site\ContributionController::prepareProposal()
     * @todo Factorize with \Contribute\View\Helper\ContributionFields
     * @todo Factorize with \Contribute\Api\Representation\ContributionRepresentation::proposalNormalizeForValidation()
     *
     * @todo Simplify when the status "is patch" or "new resource" (at least remove all original data).
     *
     * @todo Keep existing media during update and check for item sets, sites, class, etc.
     *
     * @param string|null $proposedTerm Validate only a specific term.
     * @param int|null $proposedKey Validate only a specific key for the term.
     * @param ResourceTemplateRepresentation $templateItem Internal param for recursive call.
     * @param int $indexProposalMedia Internal param for recursive call.
     * @return array Data to be used for api. Files for media are in key "file".
     */
    public function proposalToResourceData(
        ?string $proposedTerm = null,
        ?int $proposedKey = null,
        ?ResourceTemplateRepresentation $templateItem = null,
        ?int $indexProposalMedia = null
    ): ?array {
        // The contribution requires a resource template in allowed templates.
        $contributive = $this->contributiveData();
        if (!$contributive->isContributive()) {
            return null;
        }

        $isSubTemplateMedia = !empty($templateItem);

        // Right to update the resource is already checked.
        // There is always a resource template.
        if ($isSubTemplateMedia) {
            $contributive = $contributive->contributiveMedia();
            // TODO Currently, only new media are managed as sub-resource: contribution for new resource, not contribution for existing item with media at the same time.
            $resource = null;
            $existingValues = [];
        } else {
            $resource = $this->resource();
            $existingValues = $resource ? $resource->values() : [];
        }

        $resourceTemplate = $contributive->template();
        $proposal = $this->proposalNormalizeForValidation($indexProposalMedia);
        $hasProposedTermAndKey = $proposedTerm && $proposedKey !== null;

        /** @var \Common\Stdlib\EasyMeta $easyMeta */
        $services = $this->getServiceLocator();
        $easyMeta = $services->get('Common\EasyMeta');
        $propertyIds = $easyMeta->propertyIds();

        // TODO How to update only one property to avoid to update unmodified terms? Not possible with core resource hydration. Simple optimization anyway.

        $data = [
            'o:resource_template' => null,
            'o:resource_class' => null,
            'o:media' => [],
            'file' => [],
        ];
        if ($resourceTemplate) {
            $resourceClass = $resourceTemplate->resourceClass();
            $data['o:resource_template'] = ['o:id' => $resourceTemplate->id()];
            $data['o:resource_class'] = $resourceClass ? ['o:id' => $resourceClass->id()] : null;
        }

        // File is specific: for media only, one value only, not updatable,
        // not a property and not in resource template.
        // A stored file always creates a media, even without source name, so
        // a file is never skipped silently. The recorded hash is checked by
        // the ingester, so a file changed since the upload is not published.
        $proposedFile = $proposal['file'][0]['proposed'] ?? [];
        $sourceName = (string) ($proposedFile['@value'] ?? '');
        $store = (string) ($proposedFile['store'] ?? '');
        if ($sourceName !== '' || $store !== '') {
            $data['o:ingester'] = 'contribution';
            $data['o:source'] = $sourceName !== '' ? $sourceName : $store;
            $data['store'] = $store !== '' ? $store : null;
            $data['sha256'] = $proposedFile['sha256'] ?? null;
            // Without recorded hash, the file may not be the uploaded one, so
            // its content is compared with the contribution.
            if (empty($data['sha256'])) {
                $mainProposal = $this->proposal();
                $pages = $proposal['bibo:numPages'][0]['proposed']['@value'] ?? null;
                $data['content_check'] = [
                    'creators' => RecoverContributionFiles::proposedValues($mainProposal, 'dcterms:creator'),
                    'title' => RecoverContributionFiles::proposedValues($mainProposal, 'dcterms:title')[0] ?? '',
                    'pages' => is_numeric($pages) ? (int) $pages : null,
                ];
            }
        }

        // Clean data for the special keys.
        $proposalMedias = $isSubTemplateMedia ? [] : ($proposal['media'] ?? []);
        unset($proposal['template'], $proposal['media']);

        // First loop to keep, update or remove existing values.
        foreach ($existingValues as $term => $propertyData) {
            // Keep all existing values.
            $data[$term] = array_map(fn ($v) => $v->jsonSerialize(), $propertyData['values']);
            if ($hasProposedTermAndKey && $proposedTerm !== $term) {
                continue;
            }
            if (!$contributive->isTermContributive($term)) {
                continue;
            }
            /** @var \Omeka\Api\Representation\ValueRepresentation $existingValue */
            foreach ($propertyData['values'] as $existingValue) {
                if (!isset($proposal[$term])) {
                    continue;
                }
                if (!$contributive->isTermDataType($term, $existingValue->type())) {
                    continue;
                }

                // Values have no id and the order key is not saved, so the
                // check should be redone.
                $existingVal = $existingValue->value();
                $existingUri = $existingValue->uri();
                $existingResource = $existingValue->valueResource();
                $existingResourceId = $existingResource ? $existingResource->id() : null;
                foreach ($proposal[$term] as $key => $proposition) {
                    if ($hasProposedTermAndKey && $proposedKey != $key) {
                        continue;
                    }
                    if ($proposition['validated']) {
                        continue;
                    }
                    if (!in_array($proposition['process'], ['remove', 'update'])) {
                        continue;
                    }

                    $isUri = array_key_exists('@uri', $proposition['original']);
                    $isResource = array_key_exists('@resource', $proposition['original']);
                    $isValue = array_key_exists('@value', $proposition['original']);

                    if ($isUri) {
                        if ($proposition['original']['@uri'] === $existingUri) {
                            switch ($proposition['process']) {
                                case 'remove':
                                    unset($data[$term][$key]);
                                    break;
                                case 'update':
                                    $data[$term][$key]['@id'] = $proposition['proposed']['@uri'];
                                    $data[$term][$key]['o:label'] = $proposition['proposed']['@label'];
                                    break;
                            }
                            break;
                        }
                    } elseif ($isResource) {
                        if ($proposition['original']['@resource'] === $existingResourceId) {
                            switch ($proposition['process']) {
                                case 'remove':
                                    unset($data[$term][$key]);
                                    break;
                                case 'update':
                                    $data[$term][$key]['value_resource_id'] = $proposition['proposed']['@resource'];
                                    break;
                            }
                            break;
                        }
                    } elseif ($isValue) {
                        if ($proposition['original']['@value'] === $existingVal) {
                            switch ($proposition['process']) {
                                case 'remove':
                                    unset($data[$term][$key]);
                                    break;
                                case 'update':
                                    $data[$term][$key]['@value'] = $proposition['proposed']['@value'];
                                    break;
                            }
                            break;
                        }
                    }
                }
            }
        }

        // Second loop to convert last remaining propositions into array.
        // Only process "append" should remain.
        foreach ($proposal as $term => $propositions) {
            if ($hasProposedTermAndKey && $proposedTerm !== $term) {
                continue;
            }
            if (!$contributive->isTermContributive($term)) {
                continue;
            }
            $propertyId = $propertyIds[$term] ?? null;
            if (!$propertyId) {
                continue;
            }

            $mainType = null;
            $typeTemplate = null;
            $isPublic = true;
            if ($resourceTemplate) {
                /** @var \Omeka\Api\Representation\ResourceTemplatePropertyRepresentation $resourceTemplateProperty */
                $resourceTemplateProperty = $resourceTemplate->resourceTemplateProperty($propertyId);
                if ($resourceTemplateProperty) {
                    $typeTemplate = $resourceTemplateProperty->dataType();
                    $isPublic = !$resourceTemplateProperty->isPrivate();
                }
            }

            $mainTypeTemplate = $easyMeta->dataTypeMain($typeTemplate);
            $isCustomVocab = substr((string) $typeTemplate, 0, 12) === 'customvocab:';
            $isCustomVocabUri = $isCustomVocab && $mainTypeTemplate === 'uri';
            $uriLabels = $isCustomVocabUri ? $this->customVocabUriLabels($typeTemplate) : [];

            foreach ($propositions as $key => $proposition) {
                // The original may be missing in old proposals: use the keys of the
                // proposed value.
                if (!is_array($proposition['original'] ?? null)) {
                    $proposition['original'] = array_fill_keys(array_keys((array) ($proposition['proposed'] ?? [])), null);
                }
                if ($hasProposedTermAndKey && $proposedKey != $key) {
                    continue;
                }
                if ($proposition['validated']) {
                    continue;
                }
                if ($proposition['process'] !== 'append') {
                    continue;
                }

                if ($typeTemplate) {
                    $mainType = $mainTypeTemplate;
                } elseif (array_key_exists('@uri', $proposition['original'])) {
                    $mainType = 'uri';
                } elseif (array_key_exists('@resource', $proposition['original'])) {
                    $mainType = 'resource';
                } elseif (array_key_exists('@value', $proposition['original'])) {
                    $mainType = 'literal';
                } else {
                    $mainType = 'unknown';
                }

                switch ($mainType) {
                    case 'literal':
                        $data[$term][] = [
                            'type' => $typeTemplate ?? $mainType,
                            'property_id' => $propertyId,
                            '@value' => $proposition['proposed']['@value'],
                            'is_public' => $isPublic,
                            '@language' => $proposition['proposed']['@language'] ?? null,
                        ];
                        break;
                    case 'resource':
                        $data[$term][] = [
                            'type' => $typeTemplate ?? $mainType,
                            'property_id' => $propertyId,
                            'o:label' => null,
                            'value_resource_id' => $proposition['proposed']['@resource'],
                            '@id' => null,
                            'is_public' => $isPublic,
                            '@language' => null,
                        ];
                        break;
                    case 'uri':
                        if ($isCustomVocabUri) {
                            $proposition['proposed']['@label'] = $uriLabels[$proposition['proposed']['@uri'] ?? ''] ?? $proposition['proposed']['@label'] ?? '';
                        }
                        $data[$term][] = [
                            'type' => $typeTemplate ?? $mainType,
                            'property_id' => $propertyId,
                            'o:label' => $proposition['proposed']['@label'],
                            '@id' => $proposition['proposed']['@uri'],
                            'is_public' => $isPublic,
                            '@language' => $proposition['proposed']['@language'] ?? null,
                        ];
                        break;
                    default:
                        // Nothing.
                        continue 2;
                }
            }
        }

        // Recursive call to this method for each media.
        if (!$isSubTemplateMedia) {
            foreach ($proposalMedias ? array_keys($proposalMedias) : [] as $indexProposalMedia) {
                $indexProposalMedia = (int) $indexProposalMedia;
                // TODO Currently, only new media are managed as sub-resource: contribution for new resource, not contribution for existing item with media at the same time.
                $mediaData = $this->proposalToResourceData($proposedTerm, $proposedKey, $resourceTemplate, $indexProposalMedia);
                // May be null when the media template is not contributive.
                // Skip to avoid null entry in "o:media", that breaks hydration.
                if ($mediaData === null) {
                    continue;
                }
                unset($mediaData['o:media'], $mediaData['file']);
                $data['o:media'][$indexProposalMedia] = $mediaData;
            }
        }

        return $data;
    }

    /**
     * Get contributive data (editable, fillable, etc.) via resource template.
     */
    public function contributiveData(): \Contribute\Mvc\Controller\Plugin\ContributiveData
    {
        static $contributive;
        if (!$contributive) {
            $contributive = $this->getServiceLocator()->get('ControllerPluginManager')
                ->get('contributiveData');
            $contributive = clone $contributive;
            $contributive($this->resourceTemplate());
        }
        return $contributive;
    }

    /**
     * A contribution is never public and is managed only by admins and owner.
     *
     * @todo Allow to make contribution public after submission and validation.
     *
     * This method is added only to simplify views.
     */
    public function isPublic(): bool
    {
        return false;
    }

    /**
     * Check if the proposal matches a resource-like query.
     *
     * The query is evaluated against the contribution proposal (the JSON stored
     * in column `proposal`), not against the underlying resource. Supports both
     * legacy `property[]` and AdvancedSearch `filter[]` DSLs, normalized by
     * ContributionAdapter::buildQuery().
     */
    public function match($query): bool
    {
        if (empty($query)) {
            return true;
        }
        if (!is_array($query)) {
            $query = trim((string) $query, "? \n\t\r");
            $params = [];
            parse_str($query, $params);
            $query = $params;
            unset($params);
        }
        if (empty($query)) {
            return true;
        }

        $query['id'] = $this->id();
        $query['limit'] = 0;
        $response = $this->getServiceLocator()->get('Omeka\ApiManager')
            ->search('contributions', $query);
        return $response->getTotalResults() > 0;
    }

    /**
     * Get the thumbnail of this resource (the contributed one).
     *
     * @return \Omeka\Api\Representation\AssetRepresentation|null
     */
    public function thumbnail()
    {
        $contributionResource = $this->resource();
        return $contributionResource
            ? $contributionResource->thumbnail()
            : null;
    }

    /**
     * Get the title of the contributed resource.
     */
    public function title(): string
    {
        $contributionResource = $this->resource();
        return $contributionResource
            ? (string) $contributionResource->getTitle()
            : '';
    }

    /**
     * Get the display title for this contribution.
     *
     * The title is the resource one if any, else the proposed one.
     */
    public function displayTitle(?string $default = null): ?string
    {
        $contributionResource = $this->resource();
        if ($contributionResource) {
            return $contributionResource->displayTitle($default);
        }

        $template = $this->resourceTemplate();
        $titleTerm = $template && $template->titleProperty()
            ? $template->titleProperty()->term()
            : 'dcterms:title';

        $titles = $this->proposedValues($titleTerm);

        return ($titles ? reset($titles)['proposed']['@value'] ?? null : null)
            ?? (($title = $this->title()) && strlen($title) ? $title : null)
            ?? $default
            ?? $this->getServiceLocator()->get('MvcTranslator')->translate('[Untitled]');
    }

    /**
     * Get all proposal of this contribution by term with template property.
     *
     * Values of the linked template (media) are not included.
     *
     * @see \Omeka\Api\Representation\AbstractResourceEntityRepresentation::values()
     * @uses \Contribute\View\Helper\ContributionFields
     */
    public function values(): array
    {
        if (isset($this->values)) {
            return $this->values;
        }

        /** @var \Contribute\View\Helper\ContributionFields $contributionFields */
        $contributionFields = $this->getViewHelper('contributionFields');
        // No event triggered for now.
        $contributionResource = $this->resource();
        $this->values = $contributionFields($contributionResource, $this);
        return $this->values;
    }

    /**
     * Get media proposals of this contribution by term with template property.
     *
     * @see \Omeka\Api\Representation\AbstractResourceEntityRepresentation::values()
     * @uses \Contribute\View\Helper\ContributionFields
     */
    public function valuesMedias(): array
    {
        if (isset($this->valuesMedias)) {
            return $this->valuesMedias;
        }

        $this->valuesMedias = [];

        // No event triggered for now.
        $contributionResource = $this->resource();
        if ($contributionResource && !$contributionResource instanceof \Omeka\Api\Representation\ItemRepresentation) {
            return [];
        }

        // This method allows to prepare the contributive data with the resource
        // template of the current contribution.
        $contributive = $this->contributiveData();
        // TODO Check if correction is still workiing for media? Has it worked like this anyway?
        $templateItem = $contributive->template();
        $contributiveMedia = $contributive->contributiveMedia();
        if (!$templateItem || !$contributiveMedia) {
            return [];
        }

        /** @var \Contribute\View\Helper\ContributionFields $contributionFields */
        $contributionFields = $this->getViewHelper('contributionFields');

        $resourceTemplateMedia = $contributiveMedia->template();
        foreach (array_keys($this->proposalMedias()) as $indexProposalMedia) {
            // TODO Currently, only new media are managed as sub-resource: contribution for new resource, not contribution for existing item with media at the same time.
            // So, there is no resource, but a proposal for a new media.
            $indexProposalMedia = (int) $indexProposalMedia;
            $this->valuesMedias[$indexProposalMedia] = $contributionFields(null, $this, $resourceTemplateMedia, $templateItem, $indexProposalMedia);
        }
        return $this->valuesMedias;
    }

    /**
     * Get the display markup for all values of this resource, medias included.
     *
     * Options:
     * - viewName: Name of view script, or a view model. Default
     *   "site/contribution-values"
     */
    public function displayValues(array $options = []): string
    {
        $options['site'] = $this->getServiceLocator()->get('ControllerPluginManager')->get('currentSite')();
        $options['contribution'] = $this;

        if (!isset($options['viewName'])) {
            $options['viewName'] = 'common/contribution-values';
        }

        // No event triggered for now.
        $options['values'] = $this->values();
        $options['valuesMedias'] = $this->valuesMedias();

        $template = $this->resourceTemplate();
        $options['templateProperties'] = $template ? $template->resourceTemplateProperties() : [];

        $partial = $this->getViewHelper('partial');
        return $partial($options['viewName'], $options);
    }

    /**
     * Get an HTML link to a resource (the contributed one).
     *
     * @param string $text The text to be linked
     * @param string $action
     * @param array $attributes HTML attributes, key and value
     */
    public function linkResource(string $text, ?string $action = null, array $attributes = []): string
    {
        $contributionResource = $this->resource();
        if (!$contributionResource) {
            return $text;
        }
        $link = $contributionResource->link($text, $action, $attributes);
        // When the resource is a new one, go directly to the resource, since
        // the contribution is the source of the resource.
        if (!$this->isPatch()) {
            return $link;
        }
        // TODO Improve the way to append the fragment.
        return preg_replace('~ href="(.+?)"~', ' href="$1#contribution"', $link, 1);
    }

    /**
     * Get a "pretty" link to this resource containing a thumbnail and
     * display title.
     *
     * @param string $thumbnailType Type of thumbnail to show
     * @param string|null $titleDefault See $default param for displayTitle()
     * @param string|null $action Action to link to (see link() and linkRaw())
     * @param array $attributes HTML attributes, key and value
     */
    public function linkPretty(
        $thumbnailType = 'square',
        $titleDefault = null,
        $action = null,
        ?array $attributes = null
    ): string {
        $escape = $this->getViewHelper('escapeHtml');
        $thumbnail = $this->getViewHelper('thumbnail');
        $linkContent = sprintf(
            '%s<span class="resource-name">%s</span>',
            $thumbnail($this, $thumbnailType),
            $escape($this->displayTitle($titleDefault))
        );
        if (empty($attributes['class'])) {
            $attributes['class'] = 'resource-link';
        } else {
            $attributes['class'] .= ' resource-link';
        }
        return $this->linkRaw($linkContent, $action, $attributes);
    }

    /**
     * Get a "pretty" link to this resource containing a thumbnail and
     * display title.
     *
     * @param string $thumbnailType Type of thumbnail to show
     * @param string|null $titleDefault See $default param for displayTitle()
     * @param string|null $action Action to link to (see link() and linkRaw())
     * @param array $attributes HTML attributes, key and value
     */
    public function linkPrettyResource(
        $thumbnailType = 'square',
        $titleDefault = null,
        $action = null,
        ?array $attributes = null
    ): string {
        $contributionResource = $this->resource();
        if (!$contributionResource) {
            return $this->displayTitle($titleDefault);
        }
        $link = $contributionResource->linkPretty($thumbnailType, $titleDefault, $action, $attributes);
        // TODO Improve the way to append the fragment.
        return preg_replace('~ href="(.+?)"~', ' href="$1#contribution"', $link, 1);
    }

    /**
     * Return the URL to this resource.
     *
     * Unlike parent method, the action is used for the site.
     *
     * {@inheritDoc}
     * @see \Omeka\Api\Representation\AbstractResourceRepresentation::url()
     */
    public function url($action = null, $canonical = false): ?string
    {
        $status = $this->getServiceLocator()->get('Omeka\Status');
        if ($status->isAdminRequest()) {
            return $this->adminUrl($action, $canonical);
        } elseif ($status->isSiteRequest()) {
            return $this->siteUrl($status->getRouteMatch()->getParam('site-slug'), $canonical, $action);
        } else {
            return null;
        }
    }

    /**
     * Get the site url of the contribution.
     *
     * An argument is added to set the action (add, edit, view, submit, etc.).
     *
     * {@inheritDoc}
     * @see \Omeka\Api\Representation\AbstractResourceRepresentation::siteUrl()
     */
    public function siteUrl($siteSlug = null, $canonical = false, $action = null, $asGuest = false): string
    {
        if (!$siteSlug) {
            $siteSlug = $this->getServiceLocator()->get('Application')
                ->getMvcEvent()->getRouteMatch()->getParam('site-slug');
        }
        $url = $this->getViewHelper('Url');
        return $url(
            $asGuest ? 'site/guest/contribution-id' : 'site/contribution-id',
            [
                'site-slug' => $siteSlug,
                'resource' => 'contribution',
                // TODO The default action "view" will be "show" later.
                'action' => $action ?? 'view',
                // Casting to integer avoids an issue when the id is not set.
                'id' => (int) $this->id(),
            ],
            ['force_canonical' => $canonical]
        );
    }

    /**
     * Get the site url of the current resource.
     */
    public function siteUrlResource($siteSlug = null, $canonical = false, $action = null): ?string
    {
        $contributionResource = $this->resource();
        return $contributionResource
            ? $contributionResource->siteUrl($siteSlug, $canonical, $action)
            : null;
    }

    /**
     * Get the list of uris and labels of a specific custom vocab.
     *
     * @see \Contribute\Controller\ContributionTrait::customVocabUriLabels()
     * @see \Contribute\Api\Representation\ContributionRepresentation::customVocabUriLabels()
     *
     * @todo Use EasyMeta or CustomVocab directly.
     */
    protected function customVocabUriLabels(string $dataType): array
    {
        static $uriLabels = [];
        if (!isset($uriLabels[$dataType])) {
            $uriLabels[$dataType] = [];
            $customVocabId = (int) substr($dataType, 12);
            if ($customVocabId) {
                $api = $this->getServiceLocator()->get('Omeka\ApiManager');
                try {
                    /** @var \CustomVocab\Api\Representation\CustomVocabRepresentation $customVocab */
                    $customVocab = $api->read('custom_vocabs', ['id' => $customVocabId])->getContent();
                    $uriLabels[$customVocabId] = $customVocab->listUriLabels() ?: [];
                } catch (\Throwable $e) {
                    // Skip.
                }
            }
        }
        return $uriLabels[$customVocabId];
    }
}
