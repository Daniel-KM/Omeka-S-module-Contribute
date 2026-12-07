<?php declare(strict_types=1);

namespace Contribute;

return [
    'service_manager' => [
        'factories' => [
            File\Contribution::class => Service\File\ContributionFactory::class,
            'Contribute\SpamChecker' => Service\SpamCheckerFactory::class,
        ],
    ],
    'api_adapters' => [
        'invokables' => [
            'contributions' => Api\Adapter\ContributionAdapter::class,
            'contribution_tokens' => Api\Adapter\TokenAdapter::class,
        ],
    ],
    'entity_manager' => [
        'mapping_classes_paths' => [
            dirname(__DIR__) . '/src/Entity',
        ],
        'proxy_paths' => [
            dirname(__DIR__) . '/data/doctrine-proxies',
        ],
    ],
    'media_ingesters' => [
        'factories' => [
            // This is an internal ingester.
            'contribution' => Service\Media\Ingester\ContributionFactory::class,
        ],
    ],
    'view_manager' => [
        'template_path_stack' => [
            dirname(__DIR__) . '/view',
        ],
        'strategies' => [
            'ViewJsonStrategy',
        ],
    ],
    'view_helpers' => [
        'invokables' => [
            'contributionForm' => View\Helper\ContributionForm::class,
        ],
        'factories' => [
            'canContribute' => Service\ViewHelper\CanContributeFactory::class,
            'contributionFields' => Service\ViewHelper\ContributionFieldsFactory::class,
            'contributionLink' => Service\ViewHelper\ContributionLinkFactory::class,
            'contributionSearchFilters' => Service\ViewHelper\ContributionSearchFiltersFactory::class,
        ],
    ],
    'form_elements' => [
        'invokables' => [
            Form\ContributeBlockFieldset::class => Form\ContributeBlockFieldset::class,
            Form\ContributeForm::class => Form\ContributeForm::class,
            Form\SendMessageForm::class => Form\SendMessageForm::class,
            Form\SettingsFieldset::class => Form\SettingsFieldset::class,
            Form\TemplateContributeFieldset::class => Form\TemplateContributeFieldset::class,
        ],
        'factories' => [
            Form\QuickSearchForm::class => Service\Form\QuickSearchFormFactory::class,
        ],
    ],
    'block_layouts' => [
        'invokables' => [
            'contribute' => Site\BlockLayout\Contribute::class,
        ],
    ],
    'resource_page_block_layouts' => [
        'invokables' => [
            'contributeLink' => Site\ResourcePageBlockLayout\ContributionLink::class,
        ],
    ],
    'navigation_links' => [
        'invokables' => [
            'contribute' => Site\Navigation\Link\Contribute::class,
            'contributions' => Site\Navigation\Link\Contributions::class,
        ],
    ],
    'controllers' => [
        'invokables' => [
            'Contribute\Controller\Site\Guest' => Controller\Site\GuestController::class,
        ],
        'factories' => [
            'Contribute\Controller\Admin\Contribution' => Service\Controller\AdminContributionControllerFactory::class,
            'Contribute\Controller\Site\Contribution' => Service\Controller\SiteContributionControllerFactory::class,
        ],
    ],
    'controller_plugins' => [
        'invokables' => [
            'checkToken' => Mvc\Controller\Plugin\CheckToken::class,
            'contributiveData' => Mvc\Controller\Plugin\ContributiveData::class,
        ],
    ],
    'navigation' => [
        'AdminModule' => [
            'contribution' => [
                'label' => 'Contributions', // @translate
                'class' => 'o-icon- contributions fa-edit',
                'route' => 'admin/contribution',
                'admin_section' => 'users',
                // 'resource' => Controller\Admin\ContributionController::class,
                // 'privilege' => 'browse',
                'pages' => [
                    [
                        'route' => 'admin/contribution/default',
                        'controller' => Controller\Admin\ContributionController::class,
                        'visible' => false,
                    ],
                    [
                        'route' => 'admin/contribution/id',
                        'controller' => Controller\Admin\ContributionController::class,
                        'visible' => false,
                    ],
                ],
            ],
        ],
    ],
    'router' => [
        'routes' => [
            'site' => [
                'child_routes' => [
                    'contribution' => [
                        'type' => \Laminas\Router\Http\Segment::class,
                        'options' => [
                            'route' => '/:resource/add',
                            'constraints' => [
                                'resource' => 'contribution|item-set|item|media',
                            ],
                            'defaults' => [
                                '__NAMESPACE__' => 'Contribute\Controller\Site',
                                'controller' => 'contribution',
                                'resource' => 'contribution',
                                'action' => 'add',
                            ],
                        ],
                    ],
                    'contribution-id' => [
                        'type' => \Laminas\Router\Http\Segment::class,
                        'options' => [
                            // TODO Use controller delegator or override the default site route?
                            // Overrides core public site resources for unused actions.
                            'route' => '/:resource/:id/:action',
                            'constraints' => [
                                'resource' => 'contribution|item-set|item|media',
                                'id' => '\d+',
                                // "show" can be used only for contribution, so use "view".
                                // "view" is always forwarded to "show".
                                // "add" is added to manage complex workflow. The id is useless for it.
                                'action' => 'add|view|edit|delete-confirm|delete|submit|download',
                            ],
                            'defaults' => [
                                '__NAMESPACE__' => 'Contribute\Controller\Site',
                                'controller' => 'contribution',
                                'resource' => 'contribution',
                                // Use automatically the core routes, since it is not in the constraints.
                                'action' => 'show',
                            ],
                        ],
                    ],
                    'guest' => [
                        // The default values for the guest user route are kept
                        // to avoid issues for visitors when an upgrade of
                        // module Guest occurs or when it is disabled.
                        'type' => \Laminas\Router\Http\Literal::class,
                        'options' => [
                            'route' => '/guest',
                        ],
                        'may_terminate' => true,
                        'child_routes' => [
                            'contribution' => [
                                'type' => \Laminas\Router\Http\Segment::class,
                                'options' => [
                                    'route' => '/contribution[/:action]',
                                    'constraints' => [
                                        'action' => 'add|browse',
                                    ],
                                    'defaults' => [
                                        '__NAMESPACE__' => 'Contribute\Controller\Site',
                                        'controller' => 'guest',
                                        'action' => 'browse',
                                    ],
                                ],
                            ],
                            'contribution-id' => [
                                'type' => \Laminas\Router\Http\Segment::class,
                                'options' => [
                                    'route' => '/contribution/:id[/:action]',
                                    'constraints' => [
                                        // TODO Remove "view".
                                        'action' => 'show|view|edit|delete-confirm|delete|submit',
                                        'id' => '\d+',
                                    ],
                                    'defaults' => [
                                        '__NAMESPACE__' => 'Contribute\Controller\Site',
                                        'controller' => 'guest',
                                        'action' => 'show',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'admin' => [
                'child_routes' => [
                    'contribution' => [
                        'type' => \Laminas\Router\Http\Literal::class,
                        'options' => [
                            'route' => '/contribution',
                            'defaults' => [
                                '__NAMESPACE__' => 'Contribute\Controller\Admin',
                                'controller' => 'contribution',
                                'action' => 'browse',
                            ],
                        ],
                        'may_terminate' => true,
                        'child_routes' => [
                            'default' => [
                                'type' => \Laminas\Router\Http\Segment::class,
                                'options' => [
                                    'route' => '/:action',
                                    'constraints' => [
                                        'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                                    ],
                                ],
                            ],
                            'id' => [
                                'type' => \Laminas\Router\Http\Segment::class,
                                'options' => [
                                    'route' => '/:id[/:action]',
                                    'constraints' => [
                                        'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                                        'id' => '\d+',
                                    ],
                                    'defaults' => [
                                        'action' => 'show',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    'translator' => [
        'translation_file_patterns' => [
            [
                'type' => \Laminas\I18n\Translator\Loader\Gettext::class,
                'base_dir' => dirname(__DIR__) . '/language',
                'pattern' => '%s.mo',
                'text_domain' => null,
            ],
        ],
    ],
    'js_translate_strings' => [
        'Contribute options', // @translate
        'Contribution', // @translate
        'Editable', // @translate
        'Fillable', // @translate
        'Show', // @translate
        'Submitted', // @translate
        'Not submitted', // @translate
        'Undertaken', // @translate
        'Not undertaken', // @translate
        'Undetermined', // @translate
        'Validated', // @translate
        'Rejected', // @translate
    ],
    'blocksdisposition' => [
        'views' => [
            /* No event currently.
             'item_set_show' => [
                'Contribute',
            ],
            */
            'item_show' => [
                'Contribute',
            ],
            /* No event currently.
             'media_show' => [
                'Contribute',
            ],
            */
            'item_browse' => [
                'Contribute',
            ],
        ],
    ],
    'contribute' => [
        'settings' => [
            // This setting is hidden. It merges main settings and templates
            // ones for quick check.
            'contribute_config' => [],
            // This setting is hidden. It counts the issues that the last check
            // of the files can repair.
            'contribute_files_repairable' => null,
            // Standard settings.
            'contribute_modes' => [],
            'contribute_filter_user_roles' => [],
            'contribute_filter_user_emails' => [],
            'contribute_filter_user_settings' => [],
            // Days.
            'contribute_token_duration' => 30,
            'contribute_allow_edit_until' => 'undertaking',
            'contribute_anonymous_name' => 'optional',
            'contribute_anonymous_email' => 'required',
            'contribute_sender_email' => '',
            'contribute_sender_name' => '',
            'contribute_notify_recipients' => [],
            'contribute_author_emails' => [],
            'contribute_accept_step' => '',
            'contribute_message_accept' => 'By checking this box, you accept the conditions of deposit and reuse of your work.', // @translate
            'contribute_message_add' => '',
            'contribute_message_edit' => '',
            'contribute_redirect_submit' => '',
            'contribute_author_confirmations' => [],
            'contribute_message_author_confirmation_subject' => '',
            'contribute_message_author_confirmation_body' => '',
            'contribute_message_reviewer_confirmation_subject' => '',
            'contribute_message_reviewer_confirmation_body' => '',
            'contribute_message_author_mail_subject' => 'Your contribution on {main_title}', // @translate
            'contribute_message_author_mail_body' => <<<'MAIL'
                Hello,
                
                Your contribution on {main_title} has been rejected.
                
                Follow the instructions to fill all required fields.
                
                Please contact us if you have any question.
                
                Sincerely,
                MAIL, // @translate
            'contribute_send_message_recipient_myself' => '',
            'contribute_send_message_recipients_cc' => [],
            'contribute_send_message_recipients_bcc' => [],
            'contribute_send_message_recipients_reply' => [],
        ],
    ],
];
