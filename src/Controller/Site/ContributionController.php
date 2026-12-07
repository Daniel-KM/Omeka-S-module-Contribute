<?php declare(strict_types=1);

namespace Contribute\Controller\Site;

use Common\Stdlib\PsrMessage;
use Contribute\Api\Representation\ContributionRepresentation;
use Contribute\Controller\ContributionTrait;
use Contribute\Form\ContributeForm;
use Contribute\Spam\SpamCheckerInterface;
use Doctrine\ORM\EntityManager;
use Laminas\Http\PhpEnvironment\RemoteAddress;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\ViewModel;
// TODO Use the admin resource form, but there are some differences in features (validation by field, possibility to update the item before validate correction, anonymous, fields is more end user friendly and enough in most of the cases), themes and security issues, so not sure it is simpler.
// use Omeka\Form\ResourceForm;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Api\Representation\ResourceTemplateRepresentation;
use Omeka\File\TempFileFactory;
use Omeka\File\Uploader;
use Omeka\Stdlib\ErrorStore;

class ContributionController extends AbstractActionController
{
    use ContributionTrait;

    /**
     * @var \Doctrine\ORM\EntityManager
     */
    protected $entityManager;

    /**
     * @var \Omeka\File\TempFileFactory
     */
    protected $tempFileFactory;

    /**
     * @var \Omeka\File\Uploader
     */
    protected $uploader;

    /**
     * @var string
     */
    protected $basePath;

    /**
     * @var array
     */
    protected $config;

    /**
     * @var string
     */
    protected $string;

    /**
     * @var \Contribute\Spam\SpamCheckerInterface
     */
    protected $spamChecker;

    public function __construct(
        EntityManager $entityManager,
        TempFileFactory $tempFileFactory,
        Uploader $uploader,
        ?string $basePath,
        array $config,
        SpamCheckerInterface $spamChecker
    ) {
        $this->entityManager = $entityManager;
        $this->tempFileFactory = $tempFileFactory;
        $this->uploader = $uploader;
        $this->basePath = $basePath;
        $this->config = $config;
        $this->spamChecker = $spamChecker;
    }

    public function showAction()
    {
        $resourceType = $this->params('resource');
        $resourceId = $this->params('id');

        $resourceTypeMap = [
            'contribution' => 'Contribute\Controller\Site\Contribution',
            'item' => 'Omeka\Controller\Site\Item',
            'media' => 'Omeka\Controller\Site\Media',
            'item-set' => 'Omeka\Controller\Site\ItemSet',
        ];
        // Useless, because managed by route, but the config may be overridden.
        if (!isset($resourceTypeMap[$resourceType])) {
            return $this->notFoundAction();
        }
        $site = $this->currentSite();

        if ($resourceType !== 'contribution') {
            // TODO Use forward dispatch to avoid the redirect, but clear event context and params, else items events are not triggered.
            // return $this->forward()->dispatch($resourceTypeMap[$resourceType], [
            return $this->redirect()->toRoute('site/resource-id', [
                'site-slug' => $this->currentSite()->slug(),
                'controller' => $resourceType,
                'action' => 'show',
                'id' => $resourceId,
            ]);
        }

        // Rights are automatically checked.
        /** @var \Omeka\Api\Representation\AbstractResourceEntityRepresentation $resource */
        $contribution = $this->api()->read('contributions', ['id' => $resourceId])->getContent();

        $space = $this->params('space', 'default');

        $view = new ViewModel([
            'site' => $site,
            'resource' => $contribution->resource(),
            'contribution' => $contribution,
            'space' => $space,
        ]);
        return $view
            ->setTemplate($space === 'guest'
                ? 'guest/site/guest/contribution-show'
                : 'contribute/site/contribution/show'
            );
    }

    /**
     * The action "view" is a proxy to "show", that cannot be used because it is
     * used by the resources.
     * @deprecated Use show. Will be remove in a future release.
     */
    public function viewAction()
    {
        $params = $this->params()->fromRoute();
        $params['action'] = 'show';
        return $this->forward()->dispatch('Contribute\Controller\Site\Contribution', $params);
    }

    public function addAction()
    {
        $site = $this->currentSite();
        $resourceType = $this->params('resource');

        $resourceTypeMap = [
            'contribution' => 'items',
            'item' => 'items',
            'media' => 'media',
            'item-set' => 'item_sets',
            'digital-object' => 'digital_objects',
        ];
        // Useless, because managed by route, but the config may be overridden.
        if (!isset($resourceTypeMap[$resourceType])) {
            return $this->notFoundAction();
        }

        if ($resourceType === 'contribution') {
            $resourceType = 'item';
        }
        // TODO Use the resource name to store the contribution (always items here for now).
        $resourceName = $resourceTypeMap[$resourceType];

        $user = $this->identity();

        /** @var \Contribute\View\Helper\CanContribute $canContribute */
        $canContribute = $this->viewHelpers()->get('canContribute');
        $canEditWithoutToken = $canContribute(null, true);

        // TODO Allow to use a token to add a resource.
        // $token = $this->checkToken($resource);
        $token = null;
        // Check rights to edit without token. An anonymous visitor may have the
        // rights once logged in.
        if (!$token && !$canEditWithoutToken) {
            return $user
                ? $this->viewError403()
                : $this->redirectToLogin();
        }

        $user = $this->identity();

        // Prepare the resource template. Use the first if not queryied.

        /** @var \Contribute\Mvc\Controller\Plugin\ContributiveData $contributiveData */
        $plugins = $this->getPluginManager();
        $contributiveData = $plugins->get('contributiveData');

        $templates = [];
        $settings = $this->settings();
        $contributeConfig = $settings->get('contribute_config') ?: [];
        $contributables = $contributeConfig['contribute_template_contributable'] ?? [];
        if ($contributables) {
            foreach ($this->api()->search('resource_templates', ['id' => array_keys($contributables)])->getContent() as $template) {
                $contributive = $contributiveData($template);
                if ($contributive->isContributive() && $canContribute($template)) {
                    $templates[$template->id()] = $template;
                    $templateLabels[$template->id()] = $template->label();
                }
            }
        }

        $params = $this->params();

        // When there is an id, it means to show template readonly, else forward
        // to edit.
        $resourceId = $params->fromRoute('id') ?? null;
        if ($resourceId) {
            // Edition is always the right contribution or resource.
            $resourceTypeMap['contribution'] = 'contributions';
            $resourceName = $resourceTypeMap[$this->params('resource')];
            // Rights are automatically checked.
            /** @var \Contribute\Api\Representation\ContributionRepresentation|\Omeka\Api\Representation\AbstractResourceEntityRepresentation $resource */
            $resource = $this->api()->read($resourceName, ['id' => $resourceId])->getContent();
            $resourceTemplate = $resource->resourceTemplate();
            if ($resourceTemplate) {
                $contributive = clone $contributiveData($resourceTemplate);
                $resourceTemplate = $contributive->template();
            }
            $template = $resourceTemplate ? $resourceTemplate->id() : -1;
        } else {
            // A template is required to contribute: set by query or previous form.
            $template = $params->fromQuery('template') ?: $params->fromPost('template');
            /** @var \Contribute\Mvc\Controller\Plugin\ContributiveData $contributive */
            if ($template) {
                $contributive = clone $contributiveData($template);
                $resourceTemplate = $contributive->template();
            }
        }

        $space = $this->params('space', 'default');

        if (!count($templates) || ($template && !$resourceTemplate)) {
            $this->logger()->err('A template is required to add a resource. Ask the administrator for more information.'); // @translate
            $view = new ViewModel([
                'site' => $site,
                'user' => $user,
                'form' => null,
                'resourceTemplate' => null,
                'contribution' => null,
                'resource' => null,
                'fields' => [],
                'fieldsByMedia' => [],
                'fieldsMediaBase' => [],
                'action' => 'add',
                'mode' => 'read',
                'space' => $space,
            ]);
            return $view
                ->setTemplate($space === 'guest'
                    ? 'guest/site/guest/contribution-edit'
                    : 'contribute/site/contribution/edit'
                );
        }

        $singleTemplate = count($templates) === 1
            ? reset($templates) : null;

        if (!$template) {
            // Do not auto-select if acceptation check is at start.
            // Check template-specific setting when there is only
            // one template.
            $forceTemplateStep = $singleTemplate
                ? ($this->settingTemplateOrMainOrConfig($singleTemplate, 'contribute_accept_step') === 'start'
                    && $this->settingTemplateOrMainOrConfig($singleTemplate, 'contribute_message_accept'))
                : ($this->settings()->get('contribute_accept_step') === 'start'
                    && $this->settings()->get('contribute_message_accept'));
            if (count($templates) === 1 && !$forceTemplateStep) {
                $resourceTemplate = reset($templates);
                $contributive = clone $contributiveData($resourceTemplate);
            } else {
                $resourceTemplate = null;
            }
        }

        // The acceptation of the rights may be set by template, but the
        // template is not passed to the view during the first step, so resolve
        // the settings here, in particular when there is a single template.
        $acceptTemplate = $resourceTemplate ?: $singleTemplate;
        $acceptStep = $acceptTemplate
            ? $this->settingTemplateOrMainOrConfig($acceptTemplate, 'contribute_accept_step')
            : $this->settings()->get('contribute_accept_step');
        $acceptMessage = $acceptTemplate
            ? $this->settingTemplateOrMainOrConfig($acceptTemplate, 'contribute_message_accept')
            : $this->settings()->get('contribute_message_accept');

        $mode = $resourceId || $params->fromPost('mode', 'write') === 'read' ? 'read' : 'write';

        /** @var \Contribute\Form\ContributeForm $form */
        $formOptions = [
            'templates' => $templateLabels,
            'display_select_template' => $mode === 'read' || $resourceId || !$resourceTemplate,
        ];
        $form = $this->getForm(ContributeForm::class, $formOptions)
            // Use setOptions() + init(), not getForm(), because of the bug in csrf / getForm().
            // ->setOptions($formOptions)
            ->setAttribute('enctype', 'multipart/form-data')
            ->setAttribute('id', 'edit-resource');

        if ($mode === 'read') {
            $form->setDisplayTemplateSelect(true);
            $form->setAttribute('class', 'readonly');
            $form->get('template')->setAttribute('readonly', 'readonly');
            $form->get('submit')->setAttribute('disabled', 'disabled');
            $form->get('mode')->setValue('read');
        }
        if ($resourceTemplate) {
            $form->get('template')->setValue($resourceTemplate->id());
        }

        // First step: select a template if not set. Else mode is read only.
        // The read-only allows to use multi-steps form.
        if (!$resourceTemplate || $mode === 'read') {
            $view = new ViewModel([
                'site' => $site,
                'user' => $user,
                'form' => $form,
                'resourceTemplate' => $resourceTemplate,
                'contribution' => $resourceId && $resource && $resource instanceof ContributionRepresentation ? $resource : null,
                'resource' => $resourceId && $resource && $resource instanceof AbstractResourceEntityRepresentation ? $resource : null,
                'fields' => [],
                'fieldsByMedia' => [],
                'fieldsMediaBase' => [],
                'action' => 'add',
                'mode' => $resourceId ? 'read' : $mode,
                'space' => $space,
                'acceptStep' => $acceptStep,
                'acceptMessage' => $acceptMessage,
            ]);
            return $view
                ->setTemplate($space === 'guest'
                    ? 'guest/site/guest/contribution-edit'
                    : 'contribute/site/contribution/edit'
                );
        }

        // In all other cases (second step), the mode is write, else the called
        // method would be edit.
        if ($resourceId) {
            $params = $this->params()->fromRoute();
            $params['action'] = 'edit';
            return $this->forward()->dispatch('Contribute\Controller\Site\Contribution', $params);
        }

        $step = $params->fromPost('step');

        // Second step: fill the template and create a contribution, even partial.
        $contributorFields = $this->contributorFields($resourceTemplate, $user, $token);
        $contributorValues = [];
        $hasError = false;
        if ($this->getRequest()->isPost() && $step !== 'template') {
            $post = $params->fromPost();
            // The template cannot be changed once set.
            $post['template'] = $resourceTemplate->id();
            $form->setData($post);
            // Anonymous submissions are the spam surface: run the spam check
            // (SpamGuard when active, no-op otherwise) before any processing.
            if (!$user && $this->checkSpam($post)) {
                $this->messenger()->addError(
                    'Your contribution was detected as spam and was not saved. Please retry or contact us.' // @translate
                );
                return $this->redirect()->toUrl($this->getRequest()->getRequestUri());
            }
            $contributorValues = $this->contributorValues($contributorFields, $post);
            // TODO There is no check currently (html form), except the csrf.
            if ($form->isValid() && $this->contributorIsValid($contributorFields, $contributorValues)) {
                // TODO There is no validation by the form, except csrf, since elements are added through views. So use form (but includes non-updatable values, etc.).
                // $data = $form->getData();
                $data = array_diff_key($post, ['csrf' => null, 'edit-resource-submit' => null, 'contributor' => null]);
                $data = $this->checkAndIncludeFileData($data);
                // To simplify process, a direct submission is made with a
                // create then an update.
                $allowEditUntil = $this->settingTemplateOrMainOrConfig($resourceTemplate, 'contribute_allow_edit_until') ?: 'undertaking';
                $isDirectSubmission = $allowEditUntil === 'no';
                if (empty($data['has_error'])) {
                    $proposal = $this->prepareProposal($data);
                    if ($proposal) {
                        // When there is a resource, it isn’t updated, but the
                        // proposition of contribution is saved for moderation.
                        $data = [
                            'o:resource' => null,
                            'o:owner' => $user ? ['o:id' => $user->getId()] : null,
                            'o-module-contribute:token' => $token ? ['o:id' => $token->id()] : null,
                            'o:email' => $token ? $token->email() : ($user ? $user->getEmail() : ($contributorValues['email'] ?? null)),
                            'o:name' => $contributorValues['name'] ?? null,
                            'o-module-contribute:patch' => false,
                            'o-module-contribute:submitted' => false,
                            'o-module-contribute:undertaken' => false,
                            'o-module-contribute:validated' => false,
                            'o-module-contribute:proposal' => $proposal,
                        ];
                        $response = $this->api($form)->create('contributions', $data);
                        if ($response) {
                            /** @var \Contribute\Api\Representation\ContributionRepresentation $contribution $content */
                            $contribution = $response->getContent();
                            // $this->prepareContributionEmail($response->getContent(), 'prepare');
                            $eventManager = $this->getEventManager();
                            $eventManager->trigger('contribute.submit', $this, [
                                'contribution' => $contribution,
                                'resource' => null,
                                'data' => $data,
                            ]);
                            // For a direct submission, process via the normal
                            // submission.
                            // Note that the submission may be invalid for now.
                            // TODO Process a direct submission without full validation.
                            if ($isDirectSubmission) {
                                $params = $this->params()->fromRoute();
                                $params['controller'] = 'Contribute\Controller\Site\Contribution';
                                $params['__CONTROLLER__'] = 'contribution';
                                $params['action'] = 'submit';
                                $params['resource'] = 'contribution';
                                $params['id'] = $contribution->id();
                                $params['space'] = $space;
                                return $this->forward()->dispatch('Contribute\Controller\Site\Contribution', $params);
                            }
                            $message = $this->settings()->get('contribute_message_add');
                            if ($message) {
                                $this->messenger()->addSuccess($message);
                            } else {
                                $this->messenger()->addSuccess('Contribution successfully saved!'); // @translate
                                $this->messenger()->addWarning('Review it before its submission.'); // @translate
                            }
                            return $contribution->resource()
                                ? $this->redirect()->toUrl($contribution->resource()->siteUrl())
                                : $this->redirectContribution($contribution);
                        }
                    }
                }
            }
            $hasError = true;
        }

        if ($hasError) {
            // TODO Currently, the form has no element, so no validation and no automatic filling.
            $this->messenger()->addError('An error occurred: check your input.'); // @translate
            $this->messenger()->addFormErrors($form);
            // So create a fake contribution to fill form.
            $contribution = $this->fakeContribution($post);
        } else {
            $contribution = null;
        }

        /** @var \Contribute\View\Helper\ContributionFields $contributionFields */
        $contributionFields = $this->viewHelpers()->get('contributionFields');
        $fields = $contributionFields(null, $contribution, $resourceTemplate);

        // Only items can have a sub resource template for medias.
        // A template for media should be linked to a template for item.
        // A media template may have no fields but it should be prepared anyway.
        if (in_array($resourceName, ['contributions', 'items'])
            && $contributive->template()
            && $contributive->contributiveMedia()
        ) {
            $templateItem = $contributive->template();
            $resourceTemplateMedia = $contributive->contributiveMedia()->template();
            $fieldsByMedia = [];
            foreach ($contribution ? array_keys($contribution->proposalMedias()) : [] as $indexProposalMedia) {
                // TODO Match resource medias and contribution (for now only allowed until submission).
                $indexProposalMedia = (int) $indexProposalMedia;
                $fieldsByMedia[] = $contributionFields(null, $contribution, $resourceTemplateMedia, $templateItem, $indexProposalMedia);
            }
            // Add a list of fields without values for new media.
            $fieldsMediaBase = $contributionFields(null, $contribution, $contributive->contributiveMedia()->template(), $templateItem);
        } else {
            $resourceTemplateMedia = null;
            $fieldsByMedia = [];
            $fieldsMediaBase = [];
        }

        $view = new ViewModel([
            'site' => $site,
            'user' => $user,
            'form' => $form,
            'resourceTemplate' => $resourceTemplate,
            'contribution' => null,
            'resource' => null,
            'fields' => $fields,
            'templateMedia' => $resourceTemplateMedia,
            'fieldsByMedia' => $fieldsByMedia,
            'fieldsMediaBase' => $fieldsMediaBase,
            'action' => 'add',
            'mode' => 'write',
            'space' => $space,
            'acceptStep' => $acceptStep,
            'acceptMessage' => $acceptMessage,
            'contributorFields' => $contributorFields,
            'contributorValues' => $contributorValues,
        ]);
        return $view
            ->setTemplate($space === 'guest'
                ? 'guest/site/guest/contribution-edit'
                : 'contribute/site/contribution/edit'
            );
    }

    /**
     * Edit a new contribution or an existing item.
     *
     * Indeed, there are two types of edition:
     * - edit a contribution not yet approved, so the user is editing his
     *   contribution, one or multiple times;
     * - edit an existing item or resource, so this is a correction and each
     *   correction is a new correction (or a patch).
     *
     * It is always possible to correct an item, but a new contribution cannot
     * be modified after validation.
     *
     * Furthermore, the edition of a new contribution can be done in multi-steps
     * (template choice, metadata, files and medatada of files).
     *
     * @todo Separate all possible workflows.
     * @todo Move all the process to prepare data to view helper conributionForm().
     *
     * @return mixed|\Laminas\View\Model\ViewModel|\Laminas\Http\Response
     */
    public function editAction()
    {
        $params = $this->params();
        $mode = ($params->fromPost('mode') ?? $params->fromQuery('mode', 'write')) === 'read' ? 'read' : 'write';
        $isModeRead = $mode === 'read';
        $isModeWrite = !$isModeRead;
        $next = $params->fromQuery('next') ?? $params->fromPost('next') ?? '';
        if ($isModeRead && strpos($next, 'template') !== false) {
            $params = $params->fromRoute();
            $params['action'] = 'add';
            return $this->forward()->dispatch('Contribute\Controller\Site\Contribution', $params);
        }

        $site = $this->currentSite();
        $api = $this->api();
        $resourceType = $params->fromRoute('resource');
        $resourceId = $params->fromRoute('id');

        // Unlike addAction(), edition is always the right contribution or
        // resource.
        $resourceTypeMap = [
            'contribution' => 'contributions',
            'item' => 'items',
            'media' => 'media',
            'item-set' => 'item_sets',
            'digital-object' => 'digital_objects',
        ];
        // Useless, because managed by route, but the config may be overridden.
        if (!isset($resourceTypeMap[$resourceType])) {
            return $this->notFoundAction();
        }

        $resourceName = $resourceTypeMap[$resourceType];

        // Rights are automatically checked.
        /** @var \Omeka\Api\Representation\AbstractResourceEntityRepresentation $resource */
        $resource = $api->read($resourceName, ['id' => $resourceId])->getContent();

        $user = $this->identity();

        /** @var \Contribute\View\Helper\CanContribute $canContribute */
        $canContribute = $this->viewHelpers()->get('canContribute');

        // This is a contribution or a correction.
        $isContribution = $resourceName === 'contributions';
        if ($isContribution) {
            /**
             * @var \Contribute\Api\Representation\ContributionRepresentation|null $contribution
             * @var \Omeka\Api\Representation\AbstractResourceEntityRepresentation|null $resource
             */
            $contribution = $resource;
            $resource = $contribution->resource();
            $resourceTemplate = $contribution->resourceTemplate();
            $currentUrl = $this->url()->fromRoute(null, [], true);
            $canEdit = $canContribute($contribution->resourceTemplate());
            if (!$canEdit) {
                return $this->viewError403();
            }
        } else {
            $contribution = null;
            $token = $this->checkToken($resource);
            $canEditWithoutToken = $canContribute($resource->resourceTemplate(), true);
            if (!$token && !$canEditWithoutToken) {
                return $this->viewError403();
            }

            // There may be no contribution when it is a correction.
            // But if a user edit a resource, the last contribution is used.
            // Nevertheless, the user should be able to see previous corrections
            // and to do a new correction.
            if ($token) {
                $contribution = $api
                    ->searchOne('contributions', ['resource_id' => $resourceId, 'token_id' => $token->id(), 'patch' => true, 'sort_by' => 'id', 'sort_order' => 'desc'])
                    ->getContent();
                $currentUrl = $this->url()->fromRoute(null, [], ['query' => ['token' => $token->token()]], true);
            } elseif ($user) {
                $contribution = $api
                    ->searchOne('contributions', ['resource_id' => $resourceId, 'owner_id' => $user->getId(), 'patch' => true, 'sort_by' => 'id', 'sort_order' => 'desc'])
                    ->getContent();
                $currentUrl = $this->url()->fromRoute(null, [], true);
            } else {
                // An anonymous user cannot see existing contributions.
                $contribution = null;
                $currentUrl = $this->url()->fromRoute(null, [], true);
            }

            $resourceTemplate = $resource->resourceTemplate();
        }

        $space = $this->params('space', 'default');

        /** @var \Contribute\Mvc\Controller\Plugin\ContributiveData $contributive */
        $contributive = clone $this->contributiveData($resourceTemplate);
        if (!$resourceTemplate || !$contributive->isContributive()) {
            $this->logger()->warn('This resource cannot be edited: no resource template, no fields, or not allowed.'); // @translate
            $view = new ViewModel([
                'site' => $site,
                'user' => $user,
                'form' => null,
                'resourceTemplate' => $resourceTemplate,
                'contribution' => $contribution,
                'resource' => $resource,
                'fields' => [],
                'templateMedia' => null,
                'fieldsByMedia' => [],
                'fieldsMediaBase' => [],
                'action' => 'edit',
                'mode' => 'read',
                'space' => $space,
            ]);
            return $view
                ->setTemplate($space === 'guest'
                    ? 'guest/site/guest/contribution-edit'
                    : 'contribute/site/contribution/edit'
                );
        }

        // Here, there is a resource template.

        // $formOptions = [
        // ];

        /** @var \Contribute\Form\ContributeForm $form */
        $form = $this->getForm(ContributeForm::class)
            ->setAttribute('action', $currentUrl)
            ->setAttribute('enctype', 'multipart/form-data')
            ->setAttribute('id', 'edit-resource');

        if ($isModeRead) {
            $form->setAttribute('class', 'readonly');
            $form->get('template')->setAttribute('readonly', 'readonly');
            $form->get('submit')->setAttribute('disabled', 'disabled');
            $form->get('mode')->setValue('read');
        }

        if ($isModeWrite && $contribution) {
            $isCorrection = $contribution->isPatch();
            if ($isCorrection) {
                // For correction (is patch), the update is not allowed after
                // submission:
                // When a user wants to edit a resource, create a new correction.
                if (!$contribution->isUpdatable()) {
                    $contribution = null;
                }
            } else {
                // For contribution, the update is possible according to setting
                // "allow update".
                if (!$contribution->isUpdatable()) {
                    $this->messenger()->addWarning('This contribution has been submitted and cannot be edited.'); // @translate
                    return $this->redirect()->toRoute($space === 'guest' ? 'site/guest/contribution-id' : 'site/contribution-id', ['action' => 'view'], true);
                }
            }
        }

        // No need to set the template, but simplify view for form.
        $form->get('template')->setValue($resourceTemplate->id());

        // There is no step for edition: the resource template is always set.

        // Only a new correction of a resource asks the contributor.
        $contributorFields = empty($contribution) ? $this->contributorFields($resourceTemplate, $user, $token ?? null) : [];
        $contributorValues = [];
        $hasError = false;
        if ($this->getRequest()->isPost()) {
            $post = $params->fromPost();
            // The template cannot be changed once set.
            $post['template'] = $resourceTemplate->id();
            $form->setData($post);
            // Anonymous submissions are the spam surface: run the spam check
            // (SpamGuard when active, no-op otherwise) before any processing.
            if (!$user && $this->checkSpam($post)) {
                $this->messenger()->addError(
                    'Your contribution was detected as spam and was not saved. Please retry or contact us.' // @translate
                );
                return $this->redirect()->toUrl($this->getRequest()->getRequestUri());
            }
            $contributorValues = $this->contributorValues($contributorFields, $post);
            // TODO There is no check currently (html form), except the csrf.
            if ($isModeWrite && $form->isValid() && $this->contributorIsValid($contributorFields, $contributorValues)) {
                // $data = $form->getData();
                $data = array_diff_key($post, ['csrf' => null, 'edit-resource-submit' => null, 'contributor' => null]);
                $data = $this->checkAndIncludeFileData($data);
                if (empty($data['has_error'])) {
                    $proposal = $this->prepareProposal($data, $resource);
                    if ($proposal) {
                        // The resource isn’t updated, but the proposition of
                        // contribute is saved for moderation.
                        $response = null;
                        if (empty($contribution)) {
                            $data = [
                                'o:resource' => $resourceId ? ['o:id' => $resourceId] : null,
                                'o:owner' => $user ? ['o:id' => $user->getId()] : null,
                                'o-module-contribute:token' => $token ? ['o:id' => $token->id()] : null,
                                'o:email' => $token ? $token->email() : ($user ? $user->getEmail() : ($contributorValues['email'] ?? null)),
                                'o:name' => $contributorValues['name'] ?? null,
                                // Here, it's always a patch, else use "add".
                                'o-module-contribute:patch' => true,
                                // A patch is always a submission.
                                'o-module-contribute:submitted' => true,
                                'o-module-contribute:undertaken' => false,
                                'o-module-contribute:validated' => false,
                                'o-module-contribute:proposal' => $proposal,
                            ];
                            $response = $this->api($form)->create('contributions', $data);
                            if ($response) {
                                $this->messenger()->addSuccess('Contribution successfully submitted!'); // @translate
                                // $this->prepareContributionEmail($response->getContent(), 'submit');
                            }
                        } elseif (!$contribution->isUpdatable()) {
                            $this->messenger()->addWarning('This contribution is already submitted and cannot be updated.'); // @translate
                            $response = $this->api()->read('contributions', $contribution->id());
                        } elseif ($proposal === $contribution->proposal()) {
                            $this->messenger()->addWarning('No change.'); // @translate
                            $response = $this->api()->read('contributions', $contribution->id());
                        } else {
                            $data = [
                                // Do not change status of "undertaken".
                                'o-module-contribute:validated' => false,
                                'o-module-contribute:proposal' => $proposal,
                            ];
                            $response = $this->api($form)->update('contributions', $contribution->id(), $data, [], ['isPartial' => true]);
                            if ($response) {
                                $message = $this->settings()->get('contribute_message_edit');
                                if ($message) {
                                    $this->messenger()->addSuccess($message);
                                } else {
                                    $this->messenger()->addSuccess('Contribution successfully updated!'); // @translate
                                }
                                // $this->prepareContributionEmail($response->getContent(), 'update');
                            }
                        }
                        if ($response) {
                            $eventManager = $this->getEventManager();
                            $eventManager->trigger('contribute.submit', $this, [
                                'contribution' => $contribution,
                                'resource' => $resource,
                                'data' => $data,
                            ]);
                            /** @var \Contribute\Api\Representation\ContributionRepresentation $contribution $content */
                            $contribution = $response->getContent();
                            return $contribution->resource()
                                ? $this->redirect()->toUrl($contribution->resource()->siteUrl())
                                : $this->redirectContribution($contribution);
                        }
                    }
                }
            }
            $hasError = $isModeWrite;
        }

        if (strpos($next, 'template') !== false) {
            $params = $params->fromRoute();
            $params['action'] = 'add';
            return $this->forward()->dispatch('Contribute\Controller\Site\Contribution', $params);
        }

        if ($hasError) {
            // TODO Currently, the form has no element, so no validation and no automatic filling.
            $this->messenger()->addError('An error occurred: check your input.'); // @translate
            $this->messenger()->addFormErrors($form);
            // So create a fake contribution to fill form.
            $contribution = $this->fakeContribution($post, $contribution);
        }

        /** @var \Contribute\View\Helper\ContributionFields $contributionFields */
        $contributionFields = $this->viewHelpers()->get('contributionFields');
        $fields = $contributionFields($resource, $contribution);

        // Only items can have a sub resource template for medias.
        // A media template may have no fields but it should be prepared anyway.
        if (in_array($resourceName, ['contributions', 'items'])
            && $contributive->template()
            && $contributive->contributiveMedia()
        ) {
            $templateItem = $contributive->template();
            $resourceTemplateMedia = $contributive->contributiveMedia()->template();
            $fieldsByMedia = [];
            foreach ($contribution ? array_keys($contribution->proposalMedias()) : [] as $indexProposalMedia) {
                // TODO Match resource medias and contribution (for now only allowed until submission).
                $indexProposalMedia = (int) $indexProposalMedia;
                $fieldsByMedia[] = $contributionFields(null, $contribution, $resourceTemplateMedia, $templateItem, $indexProposalMedia);
            }
            // Add a list of fields without values for new media.
            $fieldsMediaBase = $contributionFields(null, null, $contributive->contributiveMedia()->template(), $templateItem);
        } else {
            $resourceTemplateMedia = null;
            $fieldsByMedia = [];
            $fieldsMediaBase = [];
        }

        $view = new ViewModel([
            'site' => $site,
            'user' => $user,
            'form' => $form,
            'resourceTemplate' => $resourceTemplate,
            'contribution' => $contribution,
            'resource' => $resource,
            'fields' => $fields,
            'templateMedia' => $resourceTemplateMedia,
            'fieldsByMedia' => $fieldsByMedia,
            'fieldsMediaBase' => $fieldsMediaBase,
            'action' => 'edit',
            'mode' => $mode,
            'space' => $space,
            'contributorFields' => $contributorFields,
            'contributorValues' => $contributorValues,
        ]);
        return $view
            ->setTemplate($space === 'guest'
                ? 'guest/site/guest/contribution-edit'
                : 'contribute/site/contribution/edit'
            );
    }

    public function deleteConfirmAction(): void
    {
        throw new \Omeka\Mvc\Exception\PermissionDeniedException('The delete confirm action is currently unavailable'); // @translate
    }

    public function deleteAction()
    {
        $id = $this->params('id');
        $space = $this->params('space', 'default');

        if (!$this->getRequest()->isPost()) {
            $this->messenger()->addError(new PsrMessage('Deletion can be processed only with a post.')); // @translate
            return $this->redirect()->toRoute($space === 'guest' ? 'site/guest/contribution-id' : 'site/contribution-id', ['action' => 'show'], true);
        }

        /** @var \Contribute\Api\Representation\ContributionRepresentation $contribution */
        $contribution = $this->api()->read('contributions', $id)->getContent();
        $resourceTemplate = $contribution->resourceTemplate();

        $allowEditUntil = $this->settingTemplateOrMainOrConfig($resourceTemplate, 'contribute_allow_edit_until') ?: 'undertaking';
        if (!in_array($allowEditUntil, ['submission', 'undertaking', 'validation'])) {
            $this->messenger()->addWarning('A contribution cannot be updated or deleted.'); // @translate
            return $this->redirect()->toRoute($space === 'guest' ? 'site/guest/contribution-id' : 'site/contribution-id', ['action' => 'view'], true);
        }

        if (!$contribution->userIsAllowed('delete')) {
            // TODO The user won't see this warning.
            $this->messenger()->addError('The user is not allowed to delete the contribution.'); // @translate
            return $this->redirect()->toRoute($space === 'guest' ? 'site/guest/contribution-id' : 'site/contribution-id', ['action' => 'view'], true);
        }

        if (!$contribution->isUpdatable()) {
            if ($contribution->isValidated() !== null) {
                $this->messenger()->addWarning('This contribution has been validated and cannot be deleted.'); // @translate
            } elseif ($contribution->isUndertaken()) {
                $this->messenger()->addWarning('This contribution has been taken in charge and cannot be deleted.'); // @translate
            } elseif ($contribution->isSubmitted()) {
                $this->messenger()->addWarning('This contribution has been submitted and cannot be deleted.'); // @translate
            } else {
                // For correction?
                $this->messenger()->addWarning('This contribution cannot be deleted.'); // @translate
            }
            return $this->redirect()->toRoute($space === 'guest' ? 'site/guest/contribution-id' : 'site/contribution-id', ['action' => 'view'], true);
        }

        try {
            $response = $this->api()->delete('contributions', $id);
        } catch (\Throwable $e) {
            $response = null;
        }
        if ($response) {
            $this->messenger()->addSuccess('Contribution successfully deleted.'); // @translate
        } else {
            $this->messenger()->addError('An issue occurred and the contribution was not deleted.'); // @translate
        }

        // Warning: the js reload the page, so this redirect is not used.
        return $space === 'guest'
            ? $this->redirect()->toRoute('site/guest/contribution', ['controller' => 'guest', 'action' => 'browse'], true)
            // TODO Update route when a main public browse of contributions will be available.
            // TODO Check this redirect. Is it delete?
            : $this->redirect()->toRoute('site', [], true);
    }

    public function submitAction()
    {
        $resourceType = $this->params('resource');
        $resourceId = $this->params('id');
        $space = $this->params('space', 'default');

        // Unlike addAction(), submission is always the right contribution or
        // resource.
        $resourceTypeMap = [
            'contribution' => 'contributions',
            'item' => 'items',
            'media' => 'media',
            'item-set' => 'item_sets',
            'digital-object' => 'digital_objects',
        ];
        // Useless, because managed by route, but the config may be overridden.
        if (!isset($resourceTypeMap[$resourceType])) {
            return $this->notFoundAction();
        }

        $resourceName = $resourceTypeMap[$resourceType];

        // Only whole contribution can be submitted: a patch is always submitted
        // directly.
        if ($resourceName !== 'contributions') {
            // TODO The user won't see this warning.
            $this->messenger()->addWarning('Only a whole contribution can be submitted.'); // @translate
            return $this->redirect()->toRoute('site/resource-id', ['action' => 'show'], true);
        }

        $api = $this->api();

        // Rights are automatically checked.
        /** @var \Contribute\Api\Representation\ContributionRepresentation $contribution */
        $contribution = $api->read('contributions', ['id' => $resourceId])->getContent();

        if (!$contribution->userIsAllowed('update')) {
            $this->messenger()->addError('Only the contributor can update a contribution.'); // @translate
            return $this->redirect()->toRoute($space === 'guest' ? 'site/guest/contribution-id' : 'site/contribution-id', ['action' => 'view'], true);
        }

        if (!$contribution->isUpdatable()) {
            if ($contribution->isValidated() !== null) {
                $this->messenger()->addWarning('This contribution has been validated and cannot be updated.'); // @translate
            } elseif ($contribution->isUndertaken()) {
                $this->messenger()->addWarning('This contribution has been taken in charge and cannot be updated.'); // @translate
            } elseif ($contribution->isSubmitted()) {
                $this->messenger()->addWarning('This contribution has already been submitted and cannot be updated.'); // @translate
            } else {
                // For correction?
                $this->messenger()->addWarning('This contribution cannot be updated.'); // @translate
            }
            return $this->redirect()->toRoute($space === 'guest' ? 'site/guest/contribution-id' : 'site/contribution-id', ['action' => 'view'], true);
        }

        // Validate the contribution with the contribution process.
        $resourceData = $contribution->proposalToResourceData();
        if (!$resourceData) {
            $message = new PsrMessage(
                'Contribution is not valid: check template.' // @translate
            );
            $this->messenger()->addError($message); // @translate
            return $this->redirect()->toRoute($space === 'guest' ? 'site/guest/contribution-id' : 'site/contribution-id', ['action' => 'view'], true);
        }

        // Validate the contribution with the api process.
        $errorStore = new ErrorStore();
        $this->validateOrCreateOrUpdate($contribution, $resourceData, $errorStore, '', '', true, true);
        if ($errorStore->hasErrors()) {
            return $this->redirect()->toRoute($space === 'guest' ? 'site/guest/contribution-id' : 'site/contribution-id', ['action' => 'view'], true);
        }

        $data = [];
        $data['o-module-contribute:submitted'] = true;
        $response = $api
            ->update('contributions', $resourceId, $data, [], ['isPartial' => true]);
        if (!$response) {
            $this->messenger()->addError('An error occurred: check your submission or ask an administrator.'); // @translate
            return $this->redirect()->toRoute($space === 'guest' ? 'site/guest/contribution-id' : 'site/contribution-id', ['action' => 'view'], true);
        }

        $this->messenger()->addSuccess('Contribution successfully submitted!'); // @translate
        $contribution = $response->getContent();
        $this
            ->notifyContribution($contribution, 'submit')
            ->confirmContribution($contribution, 'submit');

        $redirectUrl = $this->redirectUrl();
        return $this->redirect()->toUrl($redirectUrl);
    }

    /**
     * Manage a special redirection in order to manage complex form workflow.
     *
     * It uses the post value "next" (generally hidden), that can be overridden
     * by the query key "next".
     *
     * It allows to add files when separated in the form or to use a specific
     * show view to confirm.
     * Next step can be another "add", "edit" or "show" (default).
     * A query can be appended, separated with a "-", to be used in theme.
     */
    protected function redirectContribution(ContributionRepresentation $contribution)
    {
        $params = $this->params();
        $next = $params->fromQuery('next') ?? $params->fromPost('next') ?? '';
        $space = $this->params('space', 'default');
        if (!$next) {
            return $this->redirect()->toUrl($contribution->siteUrl(null, false, 'view', $space === 'guest'));
        }
        [$nextAction, $nextQuery] = strpos($next, '-') === false ? [$next, null] : explode('-', $next, 2);
        if (!$nextAction || $nextAction === 'show' || $nextAction === 'view') {
            $nextAction = null;
        }
        if ($nextQuery) {
            $nextQuery = '?next=' . rawurlencode($next);
        }
        return $this->redirect()->toUrl($contribution->siteUrl(null, false, $nextAction, $space === 'guest') . $nextQuery);
    }

    /**
     * Redirect to the login page of the site, then back to the current page.
     */
    protected function redirectToLogin()
    {
        $redirectUrl = $this->getRequest()->getUriString();
        // The core login and the single sign-on read the url in the session.
        \Laminas\Session\Container::getDefaultManager()->getStorage()->offsetSet('redirect_url', $redirectUrl);
        $siteSlug = $this->params()->fromRoute('site-slug');
        return class_exists('Guest\Module', false) && $siteSlug
            ? $this->redirect()->toRoute('site/guest/anonymous', ['site-slug' => $siteSlug, 'action' => 'login'], ['query' => ['redirect_url' => $redirectUrl]])
            : $this->redirect()->toRoute('login', [], ['query' => ['redirect_url' => $redirectUrl]]);
    }

    protected function redirectUrl(): string
    {
        $redirectUrl = $this->params()->fromQuery('redirect_url') ?: null;
        if ($redirectUrl) {
            return $redirectUrl;
        }

        /*
        $session = Container::getDefaultManager()->getStorage();
        $redirectUrl = $session->offsetGet('redirect_url');
        if ($redirectUrl) {
            return $redirectUrl;
        }
        */

        return $this->redirectAfterSubmit()
            ?: $this->url()->fromRoute('top');
    }

    /**
     * Redirect to a page of the site according to settings.
     *
     * Adapted:
     * @see \Contribute\Controller\Site\ContributionController::redirectAfterSubmit()
     * @see \Guest\Controller\Site\AbstractGuestController::redirectToAdminOrSite()
     * @see \Guest\Site\BlockLayout\TraitGuest::redirectToAdminOrSite()
     * @see \SingleSignOn\Controller\SsoController::redirectToAdminOrSite()
     */
    protected function redirectAfterSubmit(): ?string
    {
        $redirect = $this->settings()->get('contribute_redirect_submit');
        $user = $this->identity();
        $hasGuest = class_exists('Guest\Module', false);
        // Site slug may not be set for api.
        $siteSlug = $this->params()->fromRoute('site-slug') ?: $this->viewHelpers()->get('defaultSite')('slug');
        switch ($redirect) {
            case 'home':
                if ($this->userIsAllowed('Omeka\Controller\Admin\Index', 'index')) {
                    return $this->url()->fromRoute('admin');
                }
            case 'site':
                break;
            case 'top':
                return $this->url()->fromRoute('top');
            case 'me' && $user && $hasGuest && $siteSlug:
                return $this->url()->fromRoute('site/guest', ['site-slug' => $siteSlug]);
            case 'contributions':
            default:
                if ($user && $hasGuest && $siteSlug) {
                    return $this->url()->fromRoute('site/guest/contribution', ['site-slug' => $siteSlug, 'action' => 'browse']);
                }
                break;
        }
        return $siteSlug
            ? $this->url()->fromRoute('site', ['site-slug' => $siteSlug])
            : $this->url()->fromRoute('top');
    }

    /**
     * Create a fake contribution with data proposal.
     *
     * Should be used only for post issue: only data proposal are set and should
     * be used.
     *
     * @todo Remove fake contribution with a real form.
     */
    protected function fakeContribution(array $data, ?ContributionRepresentation $contribution = null): ContributionRepresentation
    {
        $adapterManager = $this->currentSite()->getServiceLocator()->get('Omeka\ApiAdapterManager');
        $contributionAdapter = $adapterManager->get('contributions');

        $entity = new \Contribute\Entity\Contribution();
        if ($contribution) {
            if ($resource = $contribution->resource()) {
                $entity->setResource($this->api()->read('resources', ['id' => $resource->id()], [], ['responseContent' => 'resource'])->getContent());
            }
            $entity->setUndertaken($contribution->isUndertaken());
            $entity->setValidated($contribution->isValidated());
        }

        unset($data['csrf'], $data['edit-resource-submit']);
        $proposal = $this->prepareProposal($data) ?: [];
        $entity->setProposal($proposal);

        return new ContributionRepresentation($entity, $contributionAdapter);
    }

    /**
     * Run the spam check on an anonymous submission and log the matched
     * reasons.
     *
     * @return string[] Reason keys, empty when the submission is not spam.
     */
    protected function checkSpam(array $post): array
    {
        $reasons = $this->spamChecker->check($this->spamContext($post));
        if ($reasons) {
            $this->logger()->warn(
                'A contribution was blocked as spam ({reasons}).', // @translate
                ['reasons' => implode(', ', $reasons)]
            );
        }
        return $reasons;
    }

    /**
     * Build the spam check context from the request and the posted values.
     */
    protected function spamContext(array $post): array
    {
        $texts = [];
        array_walk_recursive($post, function ($value) use (&$texts): void {
            if (is_string($value) && $value !== '') {
                $texts[] = $value;
            }
        });
        $email = $post['contributor']['email'] ?? null;
        return [
            'ip' => (new RemoteAddress())->getIpAddress(),
            'userAgent' => (string) $this->getRequest()->getServer('HTTP_USER_AGENT', ''),
            'email' => is_string($email) && trim($email) !== '' ? trim($email) : null,
            'body' => implode("\n", $texts),
        ];
    }

    /**
     * Get the fields to ask to a contributor without account nor token.
     *
     * @return array Requirement ("optional" or "required") by field ("name" or
     * "email"). Hidden fields are not included.
     */
    protected function contributorFields(?ResourceTemplateRepresentation $resourceTemplate, $user, $token): array
    {
        if ($user || $token) {
            return [];
        }
        $result = [];
        foreach (['name' => 'contribute_anonymous_name', 'email' => 'contribute_anonymous_email'] as $field => $key) {
            $requirement = $resourceTemplate
                ? $this->settingTemplateOrMainOrConfig($resourceTemplate, $key)
                : $this->settings()->get($key);
            if (in_array($requirement, ['optional', 'required'], true)) {
                $result[$field] = $requirement;
            }
        }
        return $result;
    }

    /**
     * Get the cleaned name and email posted by a contributor.
     */
    protected function contributorValues(array $contributorFields, array $post): array
    {
        $values = [];
        foreach (array_keys($contributorFields) as $field) {
            $value = $post['contributor'][$field] ?? '';
            $value = is_string($value) ? trim(strip_tags($value)) : '';
            $values[$field] = $value === '' ? null : mb_substr($value, 0, 190);
        }
        return $values;
    }

    /**
     * Check the name and email of a contributor and add a message on error.
     */
    protected function contributorIsValid(array $contributorFields, array $contributorValues): bool
    {
        $isValid = true;
        if (($contributorFields['name'] ?? null) === 'required' && empty($contributorValues['name'])) {
            $this->messenger()->addError('Your name is required.'); // @translate
            $isValid = false;
        }
        if (empty($contributorValues['email'])) {
            if (($contributorFields['email'] ?? null) === 'required') {
                $this->messenger()->addError('Your email is required.'); // @translate
                $isValid = false;
            }
        } elseif (!(new \Laminas\Validator\EmailAddress())->isValid($contributorValues['email'])) {
            $this->messenger()->addError('Your email is not valid.'); // @translate
            $isValid = false;
        }
        return $isValid;
    }

    protected function notifyContribution(ContributionRepresentation $contribution, string $action = 'update'): self
    {
        $emails = $this->filterEmails($contribution);
        if (empty($emails)) {
            return $this;
        }

        $translate = $this->getPluginManager()->get('translate');
        $actions = [
            'prepare' => $translate('prepare'), // @translate
            'update' => $translate('update'), // @translate
            'submit' => $translate('submit'), // @translate
        ];

        $action = isset($actions[$action]) ? $action : 'update';
        $actionMsg = $actions[$action];
        $contributionResource = $contribution->resource();
        $user = $this->identity();

        $subject = $this->settingTemplateOrMainOrConfig($contribution, 'contribute_message_reviewer_confirmation_subject') ?: sprintf($translate('[Omeka] Contribution %s'), $action);
        $body = $this->settingTemplateOrMainOrConfig($contribution, 'contribute_message_reviewer_confirmation_body');

        $senderEmail = $this->settingTemplateOrMainOrConfig($contribution, 'contribute_sender_email');
        $from = $senderEmail
            ? [$senderEmail => (string) $this->settingTemplateOrMainOrConfig($contribution, 'contribute_sender_name')]
            : null;

        if ($body) {
            $body = $this->replacePlaceholders($body, $contribution);
            if (mb_substr($body, 0, 1) !== '<') {
                $body = '<p>' . nl2br((string) $body) . '</p>';
            }
            $this->sendEmail($body, $subject, $emails, $from);
            return $this;
        }

        // Default message.
        switch (true) {
            case $contributionResource && $user:
                $body = '<p>' . new PsrMessage(
                    'User {user} has made a contribution for resource #{resource} ({title}) (action: {action}).', // @translate
                    [
                        'user' => '<a href="' . $this->url()->fromRoute('admin/id', ['controller' => 'user', 'id' => $user->getId()], ['force_canonical' => true]) . '">' . $user->getName() . '</a>',
                        'resource' => '<a href="' . $contributionResource->adminUrl('show', true) . '#contribution">' . $contributionResource->id() . '</a>',
                        'title' => $contributionResource->displayTitle(),
                        'action' => $actionMsg,
                    ]
                ) . '</p>';
                break;
            case $contributionResource:
                $body = '<p>' . new PsrMessage(
                    'An anonymous user has made a contribution for resource {resource} ({title}) (action: {action}).', // @translate
                    [
                        'resource' => '<a href="' . $contributionResource->adminUrl('show', true) . '#contribution">' . $contributionResource->id() . '</a>',
                        'title' => $contributionResource->displayTitle(),
                        'action' => $actionMsg,
                    ]
                ) . '</p>';
                break;
            case $user:
                $body = '<p>' . new PsrMessage(
                    'User {user} has made a contribution (action: {action}).', // @translate
                    [
                        'user' => '<a href="' . $this->url()->fromRoute('admin/id', ['controller' => 'user', 'id' => $user->getId()], ['force_canonical' => true]) . '">' . $user->getName() . '</a>',
                        'action' => $actionMsg,
                    ]
                ) . '</p>';
                break;
            default:
                $body = '<p>' . new PsrMessage(
                    'An anonymous user has made a contribution (action: {action}).', // @translate
                    ['action' => $actionMsg]
                ) . '</p>';
                break;
        }

        $this->sendEmail($body, $subject, $emails, $from);
        return $this;
    }

    protected function confirmContribution(ContributionRepresentation $contribution, string $action = 'update'): self
    {
        $confirms = $this->settingTemplateOrMainOrConfig($contribution, 'contribute_author_confirmations') ?: [];
        if (empty($confirms) || !in_array($action, $confirms)) {
            return $this;
        }

        $emails = $this->authorRecipients($contribution);
        if (empty($emails)) {
            $this->messenger()->err('The author of this contribution has no valid email. Check it or check the config.'); // @translate
            return $this;
        }

        $translate = $this->getPluginManager()->get('translate');

        $subject = $this->settingTemplateOrMainOrConfig($contribution, 'contribute_message_author_confirmation_subject')
            ?: $translate('[Omeka] Contribution');
        $body = $this->settingTemplateOrMainOrConfig($contribution, 'contribute_message_author_confirmation_body') ?: new PsrMessage(
            "Hi,\nThanks for your contribution.\n\nThe administrators will validate it as soon as possible.\n\nSincerely," // @translate
        );

        $body = $this->replacePlaceholders($body, $contribution);
        if (mb_substr($body, 0, 1) !== '<') {
            $body = '<p>' . nl2br((string) $body) . '</p>';
        }

        $senderEmail = $this->settingTemplateOrMainOrConfig($contribution, 'contribute_sender_email');
        $from = $senderEmail
            ? [$senderEmail => (string) $this->settingTemplateOrMainOrConfig($contribution, 'contribute_sender_name')]
            : null;

        $this->sendEmail($body, $subject, $emails, $from);
        return $this;
    }

    protected function replacePlaceholders($message, ?ContributionRepresentation $contribution): string
    {
        if (strpos((string) $message, '{') === false || !$contribution) {
            return (string) $message;
        }

        $url = $this->viewHelpers()->get('url');
        $api = $this->api();
        $settings = $this->settings();

        $replace = [];
        foreach ($contribution->proposalToResourceData() as $term => $value) {
            if (!is_array($value) || empty($value) || !isset(reset($value)['type'])) {
                continue;
            }
            $first = reset($value);
            if (!empty($first['@id'])) {
                $replace['{' . $term . '}'] = $first['@id'];
            } elseif (!empty($first['value_resource_id'])) {
                try {
                    $replace['{' . $term . '}'] = $api->read('resources', ['id' => $first['value_resource_id']], [], ['initialize' => false, 'finalize' => false])->getContent()->getTitle();
                } catch (\Throwable $e) {
                    $replace['{' . $term . '}'] = $this->translate('[Unknown resource]'); // @translate
                }
            } elseif (isset($first['@value']) && strlen((string) $first['@value'])) {
                $replace['{' . $term . '}'] = $first['@value'];
            }
        }

        if ($contribution) {
            $replace['{resource_id}'] = $contribution->id();
            $owner = $contribution->owner();
            $replace['{user_name}'] = $owner ? $owner->name() : ($contribution->name() ?: $this->translate('[Anonymous]')); // @translate
            $replace['{user_id}'] = $owner ? $owner->id() : 0;
            $replace['{user_email}'] = $contribution->email();
            // Like module Contact Us.
            $replace['{email}'] = $contribution->email();
        }

        $replace['{main_title}'] = $settings->get('installation_title', 'Omeka S');
        $replace['{main_url}'] = $url('top', [], ['force_canonical' => true]);
        $site = $this->currentSite();
        $replace['{site_title}'] = $site ? $site->title() : $replace['{main_title}'];
        $replace['{site_url}'] = $site ? $site->siteUrl(null, true) : $replace['{main_url}'];

        // TODO Store and add ip.

        return strtr((string) $message, $replace);
    }

    /**
     * Get list of emails for notification.
     *
     * The list  may be filtered with contribution metadata.
     */
    protected function filterEmails(?ContributionRepresentation $contribution = null): array
    {
        $emails = $this->settingTemplateOrMainOrConfig($contribution, 'contribute_notify_recipients') ?: [];
        if (empty($emails)) {
            return [];
        }

        // Validate emails in all cases.
        $result = [];
        foreach ($emails as $email => $query) {
            if ($email
                && filter_var($email, FILTER_VALIDATE_EMAIL)
                && ($contribution ? $contribution->match($query) : true)
            ) {
                $result[] = $email;
            }
        }

        return $result;
    }

    protected function authorRecipients(?ContributionRepresentation $contribution = null): array
    {
        $emails = [];
        $propertyEmails = $this->settingTemplateOrMainOrConfig($contribution, 'contribute_author_emails')
            ?: ['owner'];

        /*
        if ($contribution && !in_array('owner', $propertyEmails)) {
            $propertyEmails[] = 'owner';
        }
        */

        $resourceData = $contribution ? $contribution->proposalToResourceData() : [];

        foreach ($propertyEmails as $propertyEmail) {
            if ($propertyEmail === 'owner') {
                $owner = $contribution ? $contribution->owner() : null;
                if ($owner) {
                    $emails[$owner->email()] = $owner->name();
                }
            } elseif (strpos($propertyEmail, ':') && !empty($resourceData[$propertyEmail])) {
                foreach ($resourceData[$propertyEmail] as $resourceValue) {
                    if (isset($resourceValue['@value'])) {
                        $emails[$resourceValue['@value']] = '';
                    }
                }
            }
        }

        foreach (array_keys($emails) as $email) {
            if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                unset($emails[$email]);
            }
        }

        return $emails;
    }

    /**
     * Prepare the proposal for saving.
     *
     * The check is done comparing the keys of original values and the new ones.
     *
     * @todo Factorize with \Contribute\View\Helper\ContributionFields
     * @todo Factorize with \Contribute\Api\Representation\ContributionRepresentation::proposalNormalizeForValidation()
     * @todo Factorize with \Contribute\Api\Representation\ContributionRepresentation::proposalToResourceData()
     *
     * @todo Simplify when the status "is patch" or "new resource" (at least remove all original data).
     */
    protected function prepareProposal(
        array $proposal,
        ?AbstractResourceEntityRepresentation $resource = null,
        ?ResourceTemplateRepresentation $templateItem = null
    ): ?array {
        // TODO Rename or remove variable $isSubTemplateMedia.
        $isSubTemplateMedia = $templateItem !== null;

        // It's not possible to change the resource template of a resource in
        // public side.
        // A resource can be corrected only with a resource template (require
        // editable or fillable keys).
        if ($resource) {
            $resourceTemplate = $resource->resourceTemplate();
        } elseif (isset($proposal['template'])) {
            $resourceTemplate = $proposal['template'];
            try {
                $resourceTemplate = $this->api()->read('resource_templates', is_numeric($resourceTemplate) ? ['id' => $resourceTemplate] : ['label' => $resourceTemplate])->getContent();
            } catch (\Throwable $e) {
                return null;
            }
        }
        if (!isset($resourceTemplate)) {
            return null;
        }

        // The contribution requires a resource template in allowed templates.
        /** @var \Contribute\Mvc\Controller\Plugin\ContributiveData $contributive */
        $contributive = clone $this->contributiveData($resourceTemplate, $templateItem);
        if (!$contributive->isContributive()) {
            return null;
        }

        $resourceTemplate = $contributive->template();
        $result = [
            'template' => $resourceTemplate->id(),
            'media' => [],
        ];

        // File is specific: for media only, one value only, not updatable, not
        // a property and not in resource template. Keep the file when it has a
        // stored name ("store") even if the source name ("@value") is empty:
        // the store is the random name generated at upload and the only
        // reference to the stored file, so it must never be lost across the
        // steps of the form. A tampered hidden field could inject a path, so
        // only keep a store that is a safe flat filename.
        $fileValue = $proposal['file'][0]['@value'] ?? '';
        $store = $proposal['file'][0]['store'] ?? null;
        if (is_string($store)
            && (strpos($store, '..') !== false || strpos($store, '/') !== false)
        ) {
            $store = null;
        }
        if (($store !== null && $store !== '') || $fileValue !== '') {
            $result['file'] = [];
            $result['file'][0] = [
                'original' => [
                    '@value' => null,
                ],
                'proposed' => [
                    '@value' => $fileValue,
                    $store ? 'store' : 'file' => $store ?? ($proposal['file'][0]['file'] ?? null),
                ],
            ];
        }

        // Clean data for the special keys.
        $proposalMedias = $isSubTemplateMedia ? [] : ($proposal['media'] ?? []);
        unset($proposal['template'], $proposal['media']);

        foreach ($proposal as &$values) {
            // Manage specific posts.
            if (!is_array($values)) {
                continue;
            }
            foreach ($values as &$value) {
                if (isset($value['@value'])) {
                    $value['@value'] = $this->cleanString($value['@value']);
                }
                if (isset($value['@resource'])) {
                    $value['@resource'] = (int) $value['@resource'];
                }
                if (isset($value['@uri'])) {
                    $value['@uri'] = $this->cleanString($value['@uri']);
                }
                if (isset($value['@label'])) {
                    $value['@label'] = $this->cleanString($value['@label']);
                }
                if (isset($value['@language'])) {
                    $value['@language'] = $this->cleanString($value['@language']);
                }
            }
        }
        unset($values, $value);

        /** @var \Common\Stdlib\EasyMeta $easyMeta */
        $easyMeta = $this->easyMeta()();
        $propertyIds = $easyMeta->propertyIds();

        // Process only editable keys.

        // Process editable properties first.
        // TODO Remove whitelist/blacklist since a resource template is required (but take care of updated template).
        $matches = [];
        switch ($contributive->editableMode()) {
            case 'whitelist':
                $proposalEditableTerms = array_keys(array_intersect_key($proposal, $contributive->editableProperties()));
                break;
            case 'blacklist':
                $proposalEditableTerms = array_keys(array_diff_key($proposal, $contributive->editableProperties()));
                break;
            case 'all':
            default:
                $proposalEditableTerms = array_keys($proposal);
                break;
        }

        foreach ($proposalEditableTerms as $term) {
            // File is a special type: for media only, single value only, not updatable.
            if ($term === 'file') {
                continue;
            }

            /** @var \Omeka\Api\Representation\ValueRepresentation[] $values */
            $values = $resource ? $resource->value($term, ['all' => true]) : [];
            foreach ($values as $index => $value) {
                if (!isset($proposal[$term][$index])) {
                    continue;
                }
                $dataType = $value->type();
                if (!$contributive->isTermDataType($term, $dataType)) {
                    continue;
                }

                $mainTypeTemplate = $easyMeta->dataTypeMain($dataType);
                $isCustomVocab = substr((string) $dataType, 0, 12) === 'customvocab:';
                $isCustomVocabUri = $isCustomVocab && $mainTypeTemplate === 'uri';
                $uriLabels = $isCustomVocabUri ? $this->customVocabUriLabels($dataType) : [];

                // If a lang was set in the original value, it is kept, else use
                // the posted one, else use the default one of the template.
                $lang = $value->lang() ?: null;
                if (!$lang) {
                    if (!empty($proposal[$term][$index]['@language'])) {
                        $lang = $proposal[$term][$index]['@language'];
                    } else {
                        /** @var \AdvancedResourceTemplate\Api\Representation\ResourceTemplatePropertyRepresentation $templateProperty */
                        $templateProperty = $resourceTemplate->resourceTemplateProperty($value->property()->id());
                        if ($templateProperty) {
                            $lang = $templateProperty->mainDataValue('default_language') ?: null;
                        }
                    }
                }

                switch ($mainTypeTemplate) {
                    case 'literal':
                        if (!isset($proposal[$term][$index]['@value'])) {
                            continue 2;
                        }
                        $prop = [
                            'original' => [
                                '@value' => $value->value(),
                            ],
                            'proposed' => [
                                '@value' => $proposal[$term][$index]['@value'],
                            ],
                        ];
                        break;
                    case 'resource':
                        if (!isset($proposal[$term][$index]['@resource'])) {
                            continue 2;
                        }
                        $vr = $value->valueResource();
                        $prop = [
                            'original' => [
                                '@resource' => $vr ? $vr->id() : null,
                            ],
                            'proposed' => [
                                '@resource' => (int) $proposal[$term][$index]['@resource'] ?: null,
                            ],
                        ];
                        break;
                    case 'uri':
                        if (!isset($proposal[$term][$index]['@uri'])) {
                            continue 2;
                        }
                        if ($isCustomVocabUri) {
                            $proposal[$term][$index]['@label'] = $uriLabels[$proposal[$term][$index]['@uri']] ?? $proposal[$term][$index]['@label'] ?? '';
                        }
                        // Value suggest is stored as a link by js in form to
                        // get uri and label from the user.
                        elseif (preg_match('~^<a href="([^"]+)"[^>]*>\s*(.*)\s*</a>$~', $proposal[$term][$index]['@uri'], $matches)) {
                            if (!filter_var($matches[1], FILTER_VALIDATE_URL)) {
                                continue 2;
                            }
                            $proposal[$term][$index]['@uri'] = $matches[1];
                            $proposal[$term][$index]['@label'] = $matches[2];
                        } elseif (filter_var($proposal[$term][$index]['@uri'], FILTER_VALIDATE_URL)) {
                            $proposal[$term][$index]['@label'] ??= '';
                        } else {
                            continue 2;
                        }
                        $prop = [
                            'original' => [
                                '@uri' => $value->uri(),
                                '@label' => $value->value(),
                            ],
                            'proposed' => [
                                '@uri' => $proposal[$term][$index]['@uri'],
                                '@label' => $proposal[$term][$index]['@label'],
                            ],
                        ];
                        break;
                    default:
                        // Nothing to do.
                        continue 2;
                }
                if ($lang) {
                    $prop['proposed']['@language'] = $lang;
                }
                $result[$term][] = $prop;
            }
        }

        // Append fillable properties.
        switch ($contributive->fillableMode()) {
            case 'whitelist':
                $proposalFillableTerms = array_keys(array_intersect_key($proposal, $contributive->fillableProperties()));
                break;
            case 'blacklist':
                $proposalFillableTerms = array_diff_key($proposal, $contributive->fillableProperties());
                break;
            case 'all':
            default:
                $proposalFillableTerms = array_keys($proposal);
                break;
        }

        foreach ($proposalFillableTerms as $term) {
            if (!isset($propertyIds[$term])) {
                continue;
            }

            /** @var \AdvancedResourceTemplate\Api\Representation\ResourceTemplatePropertyRepresentation $templateProperty */
            $templateProperty = null;
            $propertyId = $propertyIds[$term];
            $mainType = null;
            $typeTemplate = null;
            if ($resourceTemplate) {
                $templateProperty = $resourceTemplate->resourceTemplateProperty($propertyId);
                if ($templateProperty) {
                    $typeTemplate = $templateProperty->dataType();
                }
            }

            $mainTypeTemplate = $easyMeta->dataTypeMain($typeTemplate);
            $isCustomVocab = substr((string) $typeTemplate, 0, 12) === 'customvocab:';
            $isCustomVocabUri = $isCustomVocab && $mainTypeTemplate === 'uri';
            $uriLabels = $isCustomVocabUri ? $this->customVocabUriLabels($typeTemplate) : [];

            foreach ($proposal[$term] as $index => $proposedValue) {
                /** @var \Omeka\Api\Representation\ValueRepresentation[] $values */
                $values = $resource ? $resource->value($term, ['all' => true]) : [];
                if (isset($values[$index])) {
                    continue;
                }

                if ($typeTemplate) {
                    $mainType = $mainTypeTemplate;
                } elseif (array_key_exists('@uri', $proposedValue)) {
                    $mainType = 'uri';
                } elseif (array_key_exists('@resource', $proposedValue)) {
                    $mainType = 'resource';
                } elseif (array_key_exists('@value', $proposedValue)) {
                    $mainType = 'literal';
                } else {
                    $mainType = 'unknown';
                }

                if (!$contributive->isTermDataType($term, $typeTemplate ?? $mainType)) {
                    continue;
                }

                // Use the posted language, else the default one of the template.
                if (!empty($proposedValue['@language'])) {
                    $lang = $proposedValue['@language'];
                } elseif ($templateProperty) {
                    $lang = $templateProperty->mainDataValue('default_language') ?: null;
                } else {
                    $lang = null;
                }

                switch ($mainType) {
                    case 'literal':
                        if (!isset($proposedValue['@value']) || $proposedValue['@value'] === '') {
                            continue 2;
                        }
                        $prop = [
                            'original' => [
                                '@value' => null,
                            ],
                            'proposed' => [
                                '@value' => $proposedValue['@value'],
                            ],
                        ];
                        break;
                    case 'resource':
                        if (!isset($proposedValue['@resource']) || !(int) $proposedValue['@resource']) {
                            continue 2;
                        }
                        $prop = [
                            'original' => [
                                '@resource' => null,
                            ],
                            'proposed' => [
                                '@resource' => (int) $proposedValue['@resource'],
                            ],
                        ];
                        break;
                    case 'uri':
                        if (!isset($proposedValue['@uri']) || $proposedValue['@uri'] === '') {
                            continue 2;
                        }
                        if ($isCustomVocabUri) {
                            $proposedValue['@label'] = $uriLabels[$proposedValue['@uri']] ?? $proposedValue['@label'] ?? '';
                        }
                        // Value suggest is stored as a link by js in form to
                        // get uri and label from the user.
                        elseif (preg_match('~^<a href="([^"]+)"[^>]*>\s*(.*)\s*</a>$~', $proposedValue['@uri'], $matches)) {
                            if (!filter_var($matches[1], FILTER_VALIDATE_URL)) {
                                continue 2;
                            }
                            $proposedValue['@uri'] = $matches[1];
                            $proposedValue['@label'] = $matches[2];
                        } elseif (filter_var($proposedValue['@uri'], FILTER_VALIDATE_URL)) {
                            $proposedValue['@label'] ??= '';
                        } else {
                            continue 2;
                        }
                        $prop = [
                            'original' => [
                                '@uri' => null,
                                '@label' => null,
                            ],
                            'proposed' => [
                                '@uri' => $proposedValue['@uri'],
                                '@label' => $proposedValue['@label'],
                            ],
                        ];
                        break;
                    default:
                        // Nothing to do.
                        continue 2;
                }
                if ($lang) {
                    $prop['proposed']['@language'] = $lang;
                }
                $result[$term][] = $prop;
            }
        }

        if (!$isSubTemplateMedia) {
            $templateItem = $contributive->template();
            $contributiveMedia = $contributive->contributiveMedia();
            if ($templateItem && $contributiveMedia) {
                $templateMedia = $contributiveMedia->template()->id();
                foreach ($proposalMedias ?: [] as $indexProposalMedia => $proposalMedia) {
                    // TODO Currently, only new media are managed as sub-resource: contribution for new resource, not contribution for existing item with media at the same time.
                    $proposalMedia['template'] = $templateMedia;
                    $proposalMediaClean = $this->prepareProposal($proposalMedia, null, $templateItem);
                    // Skip empty media (without keys "template" and "media").
                    if (count($proposalMediaClean) > 2) {
                        $result['media'][$indexProposalMedia] = $proposalMediaClean;
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Early check files and move data into main data.
     *
     * @todo Use the error store when the form will be ready and use only adapter anyway.
     */
    protected function checkAndIncludeFileData(array $data): array
    {
        $translate = $this->getPluginManager()->get('translate');
        $uploadErrorCodes = [
            UPLOAD_ERR_OK => $translate('File successfuly uploaded.'), // @translate
            UPLOAD_ERR_INI_SIZE => $translate('The total of file sizes exceeds the the server limit directive.'), // @translate
            UPLOAD_ERR_FORM_SIZE => $translate('The file size exceeds the specified limit.'), // @translate
            UPLOAD_ERR_PARTIAL => $translate('The file was only partially uploaded.'), // @translate
            UPLOAD_ERR_NO_FILE => $translate('No file was uploaded.'), // @translate
            UPLOAD_ERR_NO_TMP_DIR => $translate('The temporary folder to store the file is missing.'), // @translate
            UPLOAD_ERR_CANT_WRITE => $translate('Failed to write file to disk.'), // @translate
            UPLOAD_ERR_EXTENSION => $translate('A PHP extension stopped the file upload.'), // @translate
        ];

        // Make format compatible with default Omeka.
        // Only one file by media.
        $uploadeds = $this->getRequest()->getFiles()->toArray();
        $hasError = false;
        // TODO Support edition of a media directly (not in a sub template).
        foreach ($uploadeds['media'] ?? [] as $key => $mediaFiles) {
            $uploadeds['media'][$key]['file'] = empty($mediaFiles['file']) ? [] : array_values($mediaFiles['file']);
            foreach ($uploadeds['media'][$key]['file'] as $mediaFile) {
                $uploaded = $mediaFile['@value'];
                if (empty($uploaded) || $uploaded['error'] == UPLOAD_ERR_NO_FILE) {
                    // Preserve existing store value from hidden form fields.
                    // Only unset if there's no existing stored file reference.
                    $existingStore = $data['media'][$key]['file'][0]['store'] ?? null;
                    if (!$existingStore) {
                        unset($data['media'][$key]['file']);
                    }
                    // If store exists, keep $data as-is (hidden fields preserved).
                } elseif ($uploaded['error']) {
                    $hasError = true;
                    // On error, preserve existing store if available, otherwise unset.
                    $existingStore = $data['media'][$key]['file'][0]['store'] ?? null;
                    if (!$existingStore) {
                        unset($data['media'][$key]['file']);
                    }
                    $this->messenger()->addError(new PsrMessage(
                        'File {key}: {error}', // @translate
                        ['key' => $key, 'error' => $uploadErrorCodes[$uploaded['error']]]
                    ));
                } elseif (!$uploaded['size']) {
                    $hasError = true;
                    // On error, preserve existing store if available, otherwise unset.
                    $existingStore = $data['media'][$key]['file'][0]['store'] ?? null;
                    if (!$existingStore) {
                        unset($data['media'][$key]['file']);
                    }
                    $this->messenger()->addError(new PsrMessage(
                        'Empty file for key {key}', // @translate
                        ['key' => $key]
                    ));
                } else {
                    // Don't use uploader here, but only in adapter, else
                    // Laminas will believe it's an attack after renaming.
                    $tempFile = $this->tempFileFactory->build();
                    $tempFile->setSourceName($uploaded['name']);
                    $tempFile->setTempPath($uploaded['tmp_name']);
                    if (!(new \Omeka\File\Validator())->validate($tempFile)) {
                        $hasError = true;
                        // On validation error, preserve existing store if available.
                        $existingStore = $data['media'][$key]['file'][0]['store'] ?? null;
                        if (!$existingStore) {
                            unset($data['media'][$key]['file']);
                        }
                        $this->messenger()->addError(new PsrMessage(
                            'Invalid file type for key {key}', // @translate
                            ['key' => $key]
                        ));
                    } else {
                        // Take care of automatic rename of uploader (not used).
                        // New upload replaces any existing store.
                        $data['media'][$key]['file'] = [
                            [
                                '@value' => $uploaded['name'],
                                'file' => $uploaded,
                            ],
                        ];
                    }
                }
            }
        }
        if ($hasError) {
            $data['error'] = true;
        }
        return $data;
    }

    /**
     * Get the list of uris and labels of a specific custom vocab.
     *
     * @see \Contribute\Controller\ContributionTrait::customVocabUriLabels()
     * @see \Contribute\Api\Representation\ContributionRepresentation::customVocabUriLabels()
     */
    protected function customVocabUriLabels(string $dataType): array
    {
        static $uriLabels = [];
        if (!isset($uriLabels[$dataType])) {
            $uriLabels[$dataType] = [];
            $customVocabId = (int) substr($dataType, 12);
            if ($customVocabId) {
                /** @var \CustomVocab\Api\Representation\CustomVocabRepresentation $customVocab */
                try {
                    $customVocab = $this->api()->read('custom_vocabs', ['id' => $customVocabId])->getContent();
                    $uriLabels[$customVocabId] = $customVocab->listUriLabels() ?: [];
                } catch (\Throwable $e) {
                    // Skip.
                }
            }
        }
        return $uriLabels[$customVocabId];
    }

    /**
     * Trim and normalize end of lines of a string.
     */
    protected function cleanString($string): string
    {
        return strtr(trim((string) $string), ["\r\n" => "\n", "\n\r" => "\n", "\r" => "\n"]);
    }

    /**
     * Helper to return a message of error as normal view.
     */
    protected function viewError403(): ViewModel
    {
        // TODO Return a normal page instead of an exception.
        // throw new \Omeka\Api\Exception\PermissionDeniedException('Forbidden access.');
        $message = 'Forbidden access.'; // @translate
        $this->getResponse()
            ->setStatusCode(\Laminas\Http\Response::STATUS_CODE_403);
        $view = new ViewModel([
            'message' => $message,
        ]);
        return $view
            ->setTemplate('error/403');
    }

    /**
     * Download a proposed file of a contribution through the protected dir.
     */
    public function downloadAction()
    {
        return $this->sendContributionFile($this->params('id'), (string) $this->params()->fromQuery('store'));
    }
}
