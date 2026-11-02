<?php declare(strict_types=1);

namespace Contribute\Form;

use Common\Form\Element as CommonElement;
use Laminas\Form\Element;
use Omeka\Form\Element as OmekaElement;

trait TraitSettingsFieldset
{
    protected function appendGlobalAndTemplateCommonSettings(): self
    {
        $this
            ->add([
                'name' => 'contribute_modes',
                'type' => CommonElement\OptionalMultiCheckbox::class,
                'options' => [
                    'element_group' => 'contribution',
                    // The label is different for main settings and templates.
                    // Here, the label is for main settings.
                    'label' => 'Contribution modes for all contributable templates', // @translate
                    'value_options' => [
                        'open' => 'Open to any visitor', // @translate
                        'token' => 'With token', // @translate
                        'user' => 'Authenticated users', // @translate
                        'user_token' => 'Authenticated users with a token', // @translate
                        'auth_cas' => 'Authenticated users from cas', // @translate
                        'auth_ldap' => 'Authenticated users from ldap', // @translate
                        'auth_sso' => 'Authenticated users from sso', // @translate
                        'user_role' => 'Roles', // @translate
                        'user_email' => 'Authenticated users with defined emails below', // @translate
                        'user_settings' => 'Users filtered on their settings, in particular IdP attributes mapped via Single Sign-On', // @translate
                    ],
                ],
                'attributes' => [
                    'id' => 'contribute_modes',
                    'data-setting-key' => 'contribute_modes',
                ],
            ])

            ->add([
                // This element is a select built with a factory, not a class.
                // Anyway, it cannot be used simply, because it requires a value.
                // 'type' => 'Omeka\Form\Element\RoleSelect',
                'type' => CommonElement\OptionalRoleSelect::class,
                'name' => 'contribute_filter_user_roles',
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Roles allowed to contribute (option "Roles" above)', // @translate
                    'empty_option' => '',
                ],
                'attributes' => [
                    'id' => 'contribute_filter_user_roles',
                    'data-setting-key' => 'contribute_filter_user_roles',
                    'multiple' => true,
                    'required' => false,
                    'class' => 'chosen-select',
                    'data-placeholder' => 'Select roles…', // @translate
                ],
            ])

            ->add([
                'name' => 'contribute_filter_user_emails',
                'type' => OmekaElement\ArrayTextarea::class,
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Filter on emails of users allowed to contribute (option above)', // @translate
                    'info' => 'The filters may be a raw email or a regex wrapped with "~". They are independant: a single rule should be true to allow contribution.', // @translate
                ],
                'attributes' => [
                    'id' => 'contribute_filter_user_emails',
                    'data-setting-key' => 'contribute_filter_user_emails',
                    'placeholder' => <<<'TXT'
                        alpha@beta.com
                        ~^(\w+\.gamma@delta\.com)$~
                        TXT,
                    'rows' => '3',
                ],
            ])

            ->add([
                'name' => 'contribute_filter_user_settings',
                'type' => OmekaElement\ArrayTextarea::class,
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Filters on settings of users allowed to contribute (option above)', // @translate
                    'info' => 'The filters may be a raw string or a regex wrapped with "~". They are cumulative: all filters should be true.', // @translate
                    'as_key_value' => true,
                ],
                'attributes' => [
                    'id' => 'contribute_filter_user_settings',
                    'data-setting-key' => 'contribute_filter_user_settings',
                    'placeholder' => <<<'TXT'
                        connection_idp = https://idp.example.org/idp/shibboleth
                        singlesignon_person_affiliation = student
                        singlesignon_entite_affectation = ~^(RAN|PUR|MMP|DEN|PHA)$~
                        TXT,
                    'rows' => '3',
                ],
            ])

            ->add([
                'name' => 'contribute_token_duration',
                'type' => CommonElement\OptionalNumber::class,
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Days for token to expire', // @translate
                    'info' => 'Allow to set the default expiration date of a token. Let empty to remove expiration.', // @translate
                ],
                'attributes' => [
                    'id' => 'contribute_token_duration',
                    'data-setting-key' => 'contribute_token_duration',
                    'min' => '0',
                    'step' => '1',
                    'data-placeholder' => '90', // @translate
                    'value' => '90',
                ],
            ])

            ->add([
                'name' => 'contribute_allow_edit_until',
                'type' => CommonElement\OptionalRadio::class,
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Allow to edit a contribution', // @translate
                    'value_options' => [
                        'no' => 'No (directly submitted)', // @translate
                        'submission' => 'Until submission', // @translate
                        'undertaking' => 'Until undertaking', // @translate
                        'validation' => 'Until validation', // @translate
                    ],
                ],
                'attributes' => [
                    'id' => 'contribute_allow_edit_until',
                    'data-setting-key' => 'contribute_allow_edit_until',
                    'value' => 'undertaking',
                ],
            ])

            ->add([
                'name' => 'contribute_anonymous_name',
                'type' => CommonElement\OptionalRadio::class,
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Name of the contributor without account nor token', // @translate
                    'value_options' => [
                        'hidden' => 'Hidden', // @translate
                        'optional' => 'Optional', // @translate
                        'required' => 'Required', // @translate
                    ],
                ],
                'attributes' => [
                    'id' => 'contribute_anonymous_name',
                    'data-setting-key' => 'contribute_anonymous_name',
                    'value' => 'optional',
                ],
            ])

            ->add([
                'name' => 'contribute_anonymous_email',
                'type' => CommonElement\OptionalRadio::class,
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Email of the contributor without account nor token', // @translate
                    'info' => 'The email is checked by the module SpamGuard, when it is enabled.', // @translate
                    'value_options' => [
                        'hidden' => 'Hidden', // @translate
                        'optional' => 'Optional', // @translate
                        'required' => 'Required', // @translate
                    ],
                ],
                'attributes' => [
                    'id' => 'contribute_anonymous_email',
                    'data-setting-key' => 'contribute_anonymous_email',
                    'value' => 'required',
                ],
            ])

            ->add([
                'name' => 'contribute_sender_email',
                'type' => CommonElement\OptionalEmail::class,
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Email of the sender (else no-reply user or administrator)', // @translate
                    'info' => 'The no-reply email can be set via module EasyAdmin. The administrator email can be set above.', // @translate
                ],
                'attributes' => [
                    'id' => 'contribute_sender_email',
                    'data-setting-key' => 'contribute_sender_email',
                    'required' => false,
                ],
            ])
            ->add([
                'name' => 'contribute_sender_name',
                'type' => Element\Text::class,
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Name of the sender when email above is set', // @translate
                ],
                'attributes' => [
                    'id' => 'contribute_sender_name',
                    'data-setting-key' => 'contribute_sender_name',
                    'required' => false,
                ],
            ])

            ->add([
                'name' => 'contribute_notify_recipients',
                'type' => OmekaElement\ArrayTextarea::class,
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Emails to notify contributions', // @translate
                    'info' => 'A query can be appended to limit notifications to specific contributions. The query supports resource_template_id, resource_class_id, property[] and the AdvancedSearch filter[] DSL (types eq, res, in), and operates on the contribution proposal (not the underlying resource). Coverage is partial but handles the most common cases; unsupported types or arguments are logged with a warning, so check the logs after configuring a query.', // @translate
                    'as_key_value' => true,
                ],
                'attributes' => [
                    'id' => 'contribute_notify_recipients',
                    'data-setting-key' => 'contribute_notify_recipients',
                    'required' => false,
                    'placeholder' => <<<'TXT'
                        contact@example.org
                        info@example2.org = resource_template_id[]=2&property[0][property]=dcterms:provenance&property[0][type]=eq&property[0][text]=ut2j
                        TXT,
                ],
            ])

            ->add([
                'name' => 'contribute_author_emails',
                'type' => CommonElement\OptionalPropertySelect::class,
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Emails of the author', // @translate
                    'empty_option' => '',
                    'prepend_value_options' => [
                        'owner' => 'Contributor', // @translate
                    ],
                    'term_as_value' => true,
                ],
                'attributes' => [
                    'id' => 'contribute_author_emails',
                    'data-setting-key' => 'contribute_author_emails',
                    'multiple' => true,
                    'required' => false,
                    'class' => 'chosen-select',
                    'data-placeholder' => 'Select a property…', // @translate
                ],
            ])

            ->add([
                'name' => 'contribute_author_confirmations',
                'type' => CommonElement\OptionalMultiCheckbox::class,
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Confirmations to author', // @translate
                    'value_options' => [
                        // 'prepare' => 'On prepare', // @translate
                        // 'update' => 'On update', // @translate
                        'submit' => 'On submit', // @translate
                    ],
                ],
                'attributes' => [
                    'id' => 'contribute_author_confirmations',
                    'data-setting-key' => 'contribute_author_confirmations',
                    'required' => false,
                ],
            ])
        ;

        return $this;
    }

    protected function appendMessagesSettings(): self
    {
        $this
            ->add([
                'name' => 'contribute_accept_step',
                'type' => CommonElement\OptionalRadio::class,
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Step to display conditions acceptance', // @translate
                    'value_options' => [
                        '' => 'None', // @translate
                        'start' => 'First step (resource template selection)', // @translate
                        'end' => 'Last step (deposit)', // @translate
                    ],
                ],
                'attributes' => [
                    'id' => 'contribute_accept_step',
                    'data-setting-key' => 'contribute_accept_step',
                    'value' => '',
                ],
            ])

            ->add([
                'name' => 'contribute_message_accept',
                'type' => Element\Textarea::class,
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Message to accept conditions', // @translate
                ],
                'attributes' => [
                    'id' => 'contribute_message_accept',
                    'data-setting-key' => 'contribute_message_accept',
                    'placeholder' => 'By checking this box, you accept the conditions of deposit and reuse of your work.', // @translate
                    'rows' => 5,
                ],
            ])

            ->add([
                'name' => 'contribute_message_add',
                'type' => Element\Text::class,
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Message displayed when a contribution is added', // @translate
                ],
                'attributes' => [
                    'id' => 'contribute_message_add',
                    'data-setting-key' => 'contribute_message_add',
                ],
            ])

            ->add([
                'name' => 'contribute_message_edit',
                'type' => Element\Text::class,
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Message displayed when a contribution is edited', // @translate
                ],
                'attributes' => [
                    'id' => 'contribute_message_edit',
                    'data-setting-key' => 'contribute_message_edit',
                ],
            ])

            ->add([
                'name' => 'contribute_message_author_confirmation_subject',
                'type' => Element\Text::class,
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Subject of the email of confirmation to the author', // @translate
                    'info' => 'May be overridden by a specific subject set in the resource template', // @translate
                ],
                'attributes' => [
                    'id' => 'contribute_message_author_confirmation_subject',
                    'data-setting-key' => 'contribute_message_author_confirmation_subject',
                ],
            ])
            ->add([
                'name' => 'contribute_message_author_confirmation_body',
                'type' => Element\Textarea::class,
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Message of confirmation to the author', // @translate
                    'info' => 'Placeholders: wrap properties with "{}", for example "{dcterms:title}".', // @translate
                ],
                'attributes' => [
                    'id' => 'contribute_message_author_confirmation_body',
                    'data-setting-key' => 'contribute_message_author_confirmation_body',
                    'rows' => 5,
                ],
            ])

            ->add([
                'name' => 'contribute_message_reviewer_confirmation_subject',
                'type' => Element\Text::class,
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Subject of the email of confirmation to the reviewers', // @translate
                    'info' => 'May be overridden by a specific subject set in the resource template', // @translate
                ],
                'attributes' => [
                    'id' => 'contribute_message_reviewer_confirmation_subject',
                    'data-setting-key' => 'contribute_message_reviewer_confirmation_subject',
                ],
            ])
            ->add([
                'name' => 'contribute_message_reviewer_confirmation_body',
                'type' => Element\Textarea::class,
                'options' => [
                    'element_group' => 'contribution',
                    'label' => 'Message of confirmation to the reviewers', // @translate
                    'info' => 'Placeholders: wrap properties with "{}", for example "{dcterms:title}".', // @translate
                ],
                'attributes' => [
                    'id' => 'contribute_message_reviewer_confirmation_body',
                    'data-setting-key' => 'contribute_message_reviewer_confirmation_body',
                    'rows' => 5,
                ],
            ])
        ;
        return $this;
    }
}
