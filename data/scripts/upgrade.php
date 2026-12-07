<?php declare(strict_types=1);

namespace Contribute;

use Common\Stdlib\PsrMessage;
use Omeka\Module\Exception\ModuleCannotInstallException;

/**
 * @var Module $this
 * @var \Laminas\ServiceManager\ServiceLocatorInterface $services
 * @var string $newVersion
 * @var string $oldVersion
 *
 * @var \Omeka\Api\Manager $api
 * @var \Omeka\View\Helper\Url $url
 * @var \Laminas\Log\Logger $logger
 * @var \Omeka\Settings\Settings $settings
 * @var \Laminas\I18n\View\Helper\Translate $translate
 * @var \Doctrine\DBAL\Connection $connection
 * @var \Laminas\Mvc\I18n\Translator $translator
 * @var \Doctrine\ORM\EntityManager $entityManager
 * @var \Omeka\Settings\SiteSettings $siteSettings
 * @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger
 */
$plugins = $services->get('ControllerPluginManager');
$helpers = $services->get('ViewHelperManager');
$url = $helpers->get('url');
$api = $plugins->get('api');
$logger = $services->get('Omeka\Logger');
$settings = $services->get('Omeka\Settings');
$translate = $plugins->get('translate');
$translator = $services->get('MvcTranslator');
$connection = $services->get('Omeka\Connection');
$messenger = $plugins->get('messenger');
$siteSettings = $services->get('Omeka\Settings\Site');
$entityManager = $services->get('Omeka\EntityManager');

if (!method_exists($this, 'checkModuleActiveVersion') || !$this->checkModuleActiveVersion('Common', '3.4.98')) {
    $message = new \Omeka\Stdlib\Message(
        $translate('The module %1$s should be upgraded to version %2$s or later.'), // @translate
        'Common', '3.4.98'
    );
    $messenger->addError($message);
    throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $translate('Missing requirement. Unable to upgrade.')); // @translate
}

$upgradeJobDispatch = $services->get('Common\UpgradeJobDispatch');
$jobDir = dirname(__DIR__, 2) . '/src/Job/';
$dispatchJobDuringUpgrade = fn (string $jobClass, array $args = []): \Omeka\Entity\Job =>
    $upgradeJobDispatch($jobClass, $args, [
        $jobDir . substr(strrchr('\\' . $jobClass, '\\'), 1) . '.php',
    ]);

$hasError = false;

if (!method_exists($this, 'checkModuleActiveVersion') || !$this->checkModuleActiveVersion('AdvancedResourceTemplate', '3.4.54')) {
    $message = new PsrMessage(
        'The module {module} should be upgraded to version {version} or later.', // @translate
        ['module' => 'AdvancedResourceTemplate', 'version' => '3.4.54']
    );
    $messenger->addError($message);
    $hasError = true;
}

if ($hasError) {
    throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $translate('Missing requirement. Unable to upgrade.')); // @translate
}

if (version_compare($oldVersion, '3.0.13', '<')) {
    $sqls = '';
    $keys = [
        'FK_EA351E1589329D25',
    ];
    $sm = $connection->getSchemaManager();
    $foreignKeys = $sm->listTableForeignKeys('contribution');
    foreach ($foreignKeys as $foreignKey) {
        if ($foreignKey && in_array(strtoupper($foreignKey->getName()), $keys)) {
            $sqls .= "ALTER TABLE `contribution` DROP FOREIGN KEY {$foreignKey->getName()};\n";
        }
    }

    $sqls .= <<<'SQL'
        ALTER TABLE `contribution`
        CHANGE `resource_id` `resource_id` int(11) NULL AFTER `id`,
        ADD `owner_id` int(11) NULL AFTER `resource_id`
        ;
        ALTER TABLE `contribution`
        ADD FOREIGN KEY (`FK_EA351E1589329D25`) REFERENCES `resource` (`id`) ON DELETE SET NULL
        ;
        ALTER TABLE `contribution`
        ADD CONSTRAINT `FK_EA351E157E3C61F9` FOREIGN KEY (`owner_id`) REFERENCES `user` (`id`) ON DELETE SET NULL
        ;
        SQL;
    // Use single statements for execution.
    // See core commit #2689ce92f.
    foreach (array_filter(array_map('trim', explode(";\n", $sqls))) as $sql) {
        $connection->executeStatement($sql);
    }
}

if (version_compare($oldVersion, '3.3.0.13', '<')) {
    $module = $services->get('Omeka\ModuleManager')->getModule('Generic');
    if ($module && version_compare($module->getIni('version') ?? '', '3.3.28', '<')) {
        $translator = $services->get('MvcTranslator');
        $message = new PsrMessage(
            'This module requires the module "{module}", version {version} or above.', // @translate
            ['module' => 'Generic', 'version' => '3.3.28']
        );
        throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $message->setTranslator($translator));
    }

    $this->checkDependencies();

    // @link https://www.doctrine-project.org/projects/doctrine-dbal/en/2.6/reference/types.html#array-types
    $sql = <<<'SQL'
        ALTER TABLE `contribution`
        CHANGE `proposal` `proposal` LONGTEXT NOT NULL COMMENT '(DC2Type:json)';
        SQL;
    $connection->executeStatement($sql);

    $contributeTemplateData = $settings->get('contribute_resource_template_data', []);
    $byTemplate = [];
    foreach ($contributeTemplateData as $action => $templateData) {
        if (!in_array($action, ['editable', 'fillable'])) {
            continue;
        }
        foreach ($templateData as $templateId => $terms) {
            if (!empty($terms)) {
                foreach ($terms as $term) {
                    $byTemplate[$templateId][$term][$action] = true;
                }
            }
        }
    }

    /** @var \Common\Stdlib\EasyMeta $easyMeta */
    $easyMeta = $services->get('Common\EasyMeta');
    $propertyTerms = $easyMeta->propertyTerms();
    foreach ($byTemplate as $templateId => $data) {
        try {
            $template = $api->read('resource_templates', ['id' => $templateId])->getContent();
        } catch (\Throwable $e) {
            continue;
        }
        // Force full json serialization.
        // TODO Don't use json_decode(json_encode()).
        $json = json_decode(json_encode($template), true);
        $isUpdated = false;
        foreach ($json['o:resource_template_property'] ?? [] as $key => $rtp) {
            $term = $propertyTerms[$rtp['o:property']['o:id']] ?? null;
            if (isset($data[$term])) {
                if (empty($rtp['o:data'][0])) {
                    $json['o:resource_template_property'][$key]['o:data'][0] = $data[$term];
                } else {
                    $json['o:resource_template_property'][$key]['o:data'][0] += $data[$term];
                }
                $isUpdated = true;
            }
        }
        if ($isUpdated) {
            $api->update('resource_templates', $templateId, $json);
        }
    }

    $settings->delete('contribute_resource_template_data');

    $settings->set('contribute_template_default', $settings->get('contribute_template_editable'));
    $settings->delete('contribute_template_editable');
}

if (version_compare($oldVersion, '3.3.0.14', '<')) {
    $settings->set('contribute_mode', $settings->get('contribute_without_token') ? 'user' : 'user_token');
    $settings->delete('contribute_without_token');
}

if (version_compare($oldVersion, '3.3.0.16', '<')) {
    $removed = [
        'Editable mode' => $settings->get('contribute_properties_editable_mode'),
        'Editable properties' => $settings->get('contribute_properties_editable'),
        'Fillable mode' => $settings->get('contribute_properties_fillable_mode'),
        'Fillable properties' => $settings->get('contribute_properties_fillable'),
        'Data types' => $settings->get('contribute_properties_datatype'),
        'Property queries' => $settings->get('contribute_property_queries'),
    ];

    $messenger = $services->get('ControllerPluginManager')->get('messenger');
    $message = new PsrMessage(
        'At least one configured template is required to contribute. Default options were removed. Edit the resource template directly.' // @translate
    );
    $messenger->addWarning($message);
    $message = new PsrMessage(
        'For information, the removed options to reuse in a template, eventually with module Advanced Resource Template, are: {json}.', // @translate
        ['json' => json_encode($removed, 448)]
    );
    $messenger->addWarning($message);
    $services->get('Omeka\Logger')->warn($message);

    $templateId = (int) $settings->get('contribute_template_default');
    if (!$templateId) {
        try {
            $templateId = $api->read('resource_templates', ['label' => 'Contribution'])->getContent()->id();
        } catch (\Throwable $e) {
            $templateId = null;
        }
    }
    $settings->set('contribute_templates', $templateId ? [$templateId] : []);
    $settings->delete('contribute_template_default');

    $settings->delete('contribute_properties_editable_mode');
    $settings->delete('contribute_properties_editable');
    $settings->delete('contribute_properties_fillable_mode');
    $settings->delete('contribute_properties_fillable');
    $settings->delete('contribute_properties_datatype');
    $settings->delete('contribute_property_queries');
}

if (version_compare($oldVersion, '3.3.0.17', '<')) {
    $settings->set('contribute_templates_media', []);

    $config = $services->get('Config');
    $basePath = $config['file_store']['local']['base_path'] ?: (OMEKA_PATH . '/files');
    if (!$this->checkDestinationDir($basePath . '/contribution', true)) {
        $message = new PsrMessage(
            'The directory "{directory}" is not writeable.', // @translate
            ['directory' => $basePath . '/contribution']
        );
        throw new ModuleCannotInstallException((string) $message->setTranslator($translator));
    }

    $sqls = <<<'SQL'
        ALTER TABLE `contribution`
        ADD `patch` TINYINT(1) NOT NULL AFTER `email`,
        ADD `submitted` TINYINT(1) NOT NULL AFTER `patch`,
        CHANGE `resource_id` `resource_id` INT DEFAULT NULL,
        CHANGE `owner_id` `owner_id` INT DEFAULT NULL,
        CHANGE `token_id` `token_id` INT DEFAULT NULL,
        CHANGE `email` `email` VARCHAR(190) DEFAULT NULL,
        CHANGE `modified` `modified` DATETIME DEFAULT NULL
        ;
        ALTER TABLE `contribution_token`
        CHANGE `email` `email` VARCHAR(190) DEFAULT NULL,
        CHANGE `expire` `expire` DATETIME DEFAULT NULL,
        CHANGE `accessed` `accessed` DATETIME DEFAULT NULL
        ;
        UPDATE `contribution`
        SET `patch` = 1
        WHERE `resource_id` IS NOT NULL
        ;
        UPDATE `contribution`
        SET `submitted` = 1;
        SQL;
    // Use single statements for execution.
    // See core commit #2689ce92f.
    foreach (array_filter(array_map('trim', explode(";\n", $sqls))) as $sql) {
        $connection->executeStatement($sql);
    }

    $settings->set('contribute_notify_recipients', $settings->get('contribute_notify'));
    $settings->delete('contribute_notify');

    $message = new PsrMessage(
        'It’s now possible for the user to select a resource template.' // @translate
    );
    $messenger->addSuccess($message);
    $message = new PsrMessage(
        'It’s now possible to create a template with a sub-template for one or more media.' // @translate
    );
    $messenger->addSuccess($message);
    $message = new PsrMessage(
        'It’s now possible to create a template with file, custom vocab, value suggest or numeric fields.' // @translate
    );
    $messenger->addSuccess($message);
    $message = new PsrMessage(
        'It’s now possible to edit a contribution until it is submitted.' // @translate
    );
    $messenger->addSuccess($message);
    $message = new PsrMessage(
        'This version does not allow to correct resources. The feature will be reincluded in version 3.3.0.18.' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare($oldVersion, '3.3.0.17.3', '<')) {
    $message = new PsrMessage(
        'It’s now possible for admin to search contributions.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.3.0.18', '<')) {
    $settings->set('contribute_allow_update', 'undertaking');

    $message = new PsrMessage(
        'It’s now possible to correct and fill existing resources.' // @translate
    );
    $messenger->addSuccess($message);
    $message = new PsrMessage(
        'A new option was added to allow to update a contribution until validation.' // @translate
    );
    $messenger->addSuccess($message);
    $message = new PsrMessage(
        'The events "view.add.before/after" are used in place of "view.edit.before/after" in template contribution/add.' // @translate
    );
    $messenger->addWarning($message);
    $message = new PsrMessage(
        'Warning: the variable "$resource" is now the edited resource in the theme and no more the contribution. Check your theme if you edited templates, mainly "show" and "edit".' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare($oldVersion, '3.4.0.20', '<')) {
    $message = new PsrMessage(
        'It’s now possible to submit a contribution in one step.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.25', '<')) {
    $message = new PsrMessage(
        'It’s now possible to allow contribution only for selected authenticated users or via a regex on email.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.29', '<')) {
    $qb = $connection->createQueryBuilder()
        ->select('id', 'data')
        ->from('resource_template_data', 'resource_template_data')
        ->orderBy('id', 'asc');
    $templateDatas = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
    foreach ($templateDatas as $id => $templateData) {
        $templateData = json_decode($templateData, true) ?: [];
        if (array_key_exists('contribute_template_media', $templateData)
            && !array_key_exists('contribute_templates_media', $templateData)
        ) {
            $templateData['contribute_templates_media'] = $templateData['contribute_template_media']
                ? [$templateData['contribute_template_media']]
                : [];
            unset($templateData['contribute_template_media']);
        }
        $sql = 'UPDATE `resource_template_data` SET `data` = ? WHERE `id` = ?;';
        $connection->executeStatement($sql, [json_encode($templateData, 320), $id]);
    }

    $message = new PsrMessage(
        'It’s now possible to set a minimum number of files.' // @translate
    );
    $messenger->addSuccess($message);

    /*
    $message = new PsrMessage(
        'It’s now possible to allow a contribution with multiple media templates.' // @translate
    );
    $messenger->addSuccess($message);
    */
}

if (version_compare($oldVersion, '3.4.31', '<')) {
    $emails = $settings->get('contribute_notify_recipients', []);
    if ($emails) {
        $result = [];
        foreach ($emails as $emailQuery) {
            [$email, $query] = explode(' ', $emailQuery . ' ', 2);
            $result[$email] = trim($query);
        }
        $settings->set('contribute_notify_recipients', $result);
    }

    $contributeModes = $settings->get('contribute_modes');
    if (!$contributeModes) {
        $contributeMode = $settings->get('contribute_mode') ?: 'user';
        $settings->set('contribute_modes', [$contributeMode]);
    }
    $settings->delete('contribute_mode');

    $message = new PsrMessage(
        'It’s now possible to allow contribution based on a user setting, for example an attribute set by an IdP.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'It’s now possible to allow contribution based on different modes.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'New navigation links are available to add resources and to list them.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.32', '<')) {
    $contributeModes = $settings->get('contribute_modes') ?: [];
    if (in_array('role', $contributeModes)) {
        $contributeModes[] = 'user_role';
        unset($contributeModes[array_search('role', $contributeModes)]);
    }
    if (in_array('filter_user_settings', $contributeModes)) {
        $contributeModes[] = 'user_settings';
        unset($contributeModes[array_search('filter_user_settings', $contributeModes)]);
    }
    if (in_array('email_regex', $contributeModes)) {
        $contributeModes[] = 'user_email';
        unset($contributeModes[array_search('email_regex', $contributeModes)]);
    }
    $settings->set('contribute_modes', $contributeModes);

    $userRoles = $settings->get('contribute_filter_user_roles');
    if (!$userRoles) {
        $userRoles = $settings->get('contribute_roles') ?: [];
        $settings->set('contribute_filter_user_roles', $userRoles);
    }
    $settings->delete('contribute_roles');

    $emailRegexes = $settings->get('contribute_filter_user_emails');
    if (!$emailRegexes) {
        $emailRegex = $settings->get('contribute_email_regex');
        $settings->set('contribute_filter_user_emails', $emailRegex ? [$emailRegex] : []);
    }
    $settings->delete('contribute_email_regex');

    $message = new PsrMessage(
        'It’s now possible to define multiple emails to check.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.33', '<')) {
    $sql = <<<'SQL'
        ALTER TABLE `contribution`
        ADD `undertaken` tinyint(1) NOT NULL DEFAULT '0' AFTER `submitted`,
        CHANGE `reviewed` `validated` tinyint(1) DEFAULT NULL AFTER `undertaken`;
        SQL;
    try {
        $connection->executeStatement($sql);
    } catch (\Throwable $e) {
        // Already done.
    }

    $message = new PsrMessage(
        'There is now a flag to indicate that a contribution is taken in charge. Furthermore, the flag "reviewed" was renamed "validated" and its value can be undetermined.' // @translate
    );
    $messenger->addSuccess($message);

    $settings->set('contribute_send_message_recipient_myself', ['bcc', 'reply']);
    $settings->set('contribute_send_message_recipients_cc', []);
    $settings->set('contribute_send_message_recipients_bcc', []);
    $settings->set('contribute_send_message_recipients_reply', []);

    $message = new PsrMessage(
        'New options were added to send email to contributors.' // @translate
    );
    $messenger->addSuccess($message);

    /** @var \AdvancedResourceTemplate\Api\Representation\ResourceTemplateRepresentation $template */

    // Move the setting "contribute_templates" to template data.
    $contributeTemplates = $settings->get('contribute_templates') ?: [];
    foreach ($contributeTemplates as $id) {
        try {
            $template = $api->read('resource_templates', ['id' => $id])->getContent();
        } catch (\Throwable $e) {
            continue;
        }
        $templateId = $template->id();
        $data = $template->data() ?: [];
        $data['contribute_template_contributable'] = 'global';
        $sql = <<<'SQL'
            INSERT INTO `resource_template_data` (`resource_template_id`, `data`)
            VALUES (:template_id, :data)
            ON DUPLICATE KEY UPDATE `data` = VALUES(`data`)
            SQL;
        $connection->executeStatement($sql, [
            'data' => json_encode($data, 320),
            'template_id' => $templateId,
        ]);
    }
    $settings->delete('contribute_templates');

    // Move the setting "contribute_templates_media" to template data.
    $templatesMedias = $settings->get('contribute_templates_media') ?: [];
    if ($templatesMedias) {
        $templates = $api->search('resource_templates', ['id' => $contributeTemplates])->getContent();
        foreach ($templates as $template) {
            if ($template instanceof \AdvancedResourceTemplate\Api\Representation\ResourceTemplateRepresentation) {
                $resourceTemplateMediaIds = $template->dataValue('contribute_templates_media') ?: [];
                if (!$resourceTemplateMediaIds) {
                    $templateId = $template->id();
                    $data = $template->data() ?: [];
                    $data['contribute_templates_media'] = $templatesMedias;
                    $sql = <<<'SQL'
                        INSERT INTO `resource_template_data`
                            (`resource_template_id`, `data`)
                        VALUES (:template_id, :data)
                        ON DUPLICATE KEY UPDATE `data` = VALUES(`data`)
                        SQL;
                    $connection->executeStatement($sql, [
                        'data' => json_encode($data, 320),
                        'template_id' => $templateId,
                    ]);
                }
            }
        }
        $message = new PsrMessage(
            'The option to specify the media template was removed. Only the options in templates will be used. You should check the options in the templates used for contribution: {template_ids}.', // @translate
            ['template_ids' => implode(', ', $contributeTemplates)]
        );
        $messenger->addWarning($message);
    }
    $settings->delete('contribute_templates_media');

    // Rename some settings.
    $renameds = [
        'contribute_allow_update' => 'contribute_allow_edit_until',
        'contribute_author_confirmation_subject' => 'contribute_message_author_confirmation_subject',
        'contribute_author_confirmation_body' => 'contribute_message_author_confirmation_body',
        'contribute_reviewer_confirmation_subject' => 'contribute_message_reviewer_confirmation_subject',
        'contribute_reviewer_confirmation_body' => 'contribute_message_reviewer_confirmation_body',
        'contribute_author_message_subject' => 'contribute_message_author_mail_subject',
        'contribute_author_message_body' => 'contribute_message_author_mail_body',
    ];
    foreach ($renameds as $old => $new) {
        $v = $settings->get($old);
        $settings->set($new, $v);
        $settings->delete($old);
    }

    // Store the template settings in a quick setting.
    $this->mergeMainAndTemplateSettings();

    $message = new PsrMessage(
        'It is now possible to define contribute settings by template and not globally. It allows to limit contribution to one template to some users, for example a template "Thesis" for student authenticated by some sso rules or for some mails and a template "Master" for other students.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.35', '<')) {
    // Fix templates that lost their "contributable" flag during upgrade to
    // 3.4.33: templates without an existing resource_template_data row were
    // silently skipped. Detect them by checking which templates have properties
    // with editable/fillable set but no contributable flag.
    // Exclude media-only templates (use_for_resources without "items").
    $sql = <<<'SQL'
        SELECT DISTINCT rtpd.resource_template_id
        FROM resource_template_property_data rtpd
        LEFT JOIN resource_template_data rtd
            ON rtpd.resource_template_id = rtd.resource_template_id
        WHERE (
            JSON_EXTRACT(rtpd.data, "$.editable") = "1"
            OR JSON_EXTRACT(rtpd.data, "$.fillable") = "1"
        )
        AND (
            rtd.id IS NULL
            OR JSON_EXTRACT(rtd.data, "$.contribute_template_contributable") IS NULL
            OR JSON_EXTRACT(rtd.data, "$.contribute_template_contributable") = ""
        )
        SQL;
    $templateIds = $connection->executeQuery($sql)->fetchFirstColumn();
    if ($templateIds) {
        foreach ($templateIds as $templateId) {
            try {
                $template = $api->read('resource_templates', ['id' => $templateId])->getContent();
            } catch (\Throwable $e) {
                continue;
            }
            $data = $template->data() ?: [];
            // Skip media-only templates.
            $useForResources = $data['use_for_resources'] ?? [];
            if ($useForResources && !in_array('items', $useForResources)) {
                continue;
            }
            $data['contribute_template_contributable'] = 'global';
            $sql = <<<'SQL'
                INSERT INTO `resource_template_data` (`resource_template_id`, `data`)
                VALUES (:template_id, :data)
                ON DUPLICATE KEY UPDATE `data` = VALUES(`data`)
                SQL;
            $connection->executeStatement($sql, [
                'data' => json_encode($data, 320),
                'template_id' => $templateId,
            ]);
        }
        $this->mergeMainAndTemplateSettings();
        $message = new PsrMessage(
            '{count} resource templates were re-enabled for contribution.', // @translate
            ['count' => count($templateIds)]
        );
        $messenger->addSuccess($message);
    }
}

if (version_compare($oldVersion, '3.4.36', '<')) {
    // Remove the contributable flag from media-only templates
    // that were incorrectly marked during previous upgrades.
    $sql = <<<'SQL'
        SELECT rtd.resource_template_id, rtd.data
        FROM resource_template_data rtd
        WHERE JSON_EXTRACT(rtd.data, "$.contribute_template_contributable") IS NOT NULL
            AND JSON_EXTRACT(rtd.data, "$.contribute_template_contributable") != ""
        SQL;
    $rows = $connection->executeQuery($sql)->fetchAllAssociative();
    $fixed = 0;
    foreach ($rows as $row) {
        $data = json_decode($row['data'], true) ?: [];
        $useForResources = $data['use_for_resources'] ?? [];
        if (!$useForResources || in_array('items', $useForResources)) {
            continue;
        }
        unset($data['contribute_template_contributable']);
        $connection->executeStatement(
            'UPDATE `resource_template_data` SET `data` = :data WHERE `resource_template_id` = :id',
            ['data' => json_encode($data, 320), 'id' => $row['resource_template_id']]
        );
        ++$fixed;
    }
    if ($fixed) {
        $this->mergeMainAndTemplateSettings();
        $message = new PsrMessage(
            '{count} media-only templates were removed from contributable templates.', // @translate
            ['count' => $fixed]
        );
        $messenger->addNotice($message);
    }

    $settings->set('contribute_message_accept', $translate('By checking this box, you accept the conditions of deposit and reuse of your work.'));

    $message = new PsrMessage(
        'An option allows to set a specific message for acceptation, at start or end of contribution.' // @translate
    );
    $messenger->addNotice($message);
}

// The table indexing the files of the proposals is created in 3.4.39, and
// again in 3.4.42 when missing.
$sqlContributionFile = <<<'SQL'
    CREATE TABLE IF NOT EXISTS `contribution_file` (
        `id` INT AUTO_INCREMENT NOT NULL,
        `contribution_id` INT NOT NULL,
        `store` VARCHAR(190) NOT NULL,
        `source_name` VARCHAR(1000) DEFAULT NULL,
        `size` BIGINT DEFAULT NULL,
        `sha256` CHAR(64) DEFAULT NULL,
        `created` DATETIME NOT NULL,
        `removed` DATETIME DEFAULT NULL,
        INDEX `IDX_contribution_file_contribution` (`contribution_id`),
        INDEX `contribution_file_store_idx` (`store`),
        PRIMARY KEY(`id`),
        CONSTRAINT `FK_contribution_file_contribution` FOREIGN KEY (`contribution_id`) REFERENCES `contribution` (`id`) ON DELETE CASCADE
    ) DEFAULT CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci` ENGINE = `InnoDB`;
    SQL;

if (version_compare($oldVersion, '3.4.39', '<')) {
    // Add a table to index the files referenced by the proposals, so the
    // cleaning of the directory files/contribution no longer needs to parse the
    // json proposals. It is filled at the end of this upgrade, after the
    // recovery of the missing files.
    $connection->executeStatement($sqlContributionFile);

    // The check of the files and the fill of the index are done by the job
    // dispatched in the upgrade to 3.4.43.
}

if (version_compare($oldVersion, '3.4.41', '<')) {
    // Check the column first, so the block can be replayed.
    $columns = $connection->executeQuery('SHOW COLUMNS FROM `contribution` LIKE "name"')->fetchFirstColumn();
    if (!$columns) {
        $connection->executeStatement('ALTER TABLE `contribution` ADD `name` VARCHAR(190) DEFAULT NULL AFTER `email`');
    }

    $settings->set('contribute_anonymous_name', 'optional');
    $settings->set('contribute_anonymous_email', 'required');

    $message = new PsrMessage(
        'It is now possible to store the name of the contributor. The contributors without account nor token are now asked for their email (required) and their name (optional): check the main settings and the specific templates.' // @translate
    );
    $messenger->addWarning($message);
}

// Re-assert the protection of the contribution directory on each upgrade.
// An existing .htaccess is never overwritten.
$contributionDir = ($services->get('Config')['file_store']['local']['base_path'] ?: (OMEKA_PATH . '/files')) . '/contribution';
if (!$this->checkDestinationDir($contributionDir, true)) {
    $messenger->addWarning(new PsrMessage(
        'The directory "{directory}" is not writeable: contribution files cannot be protected against direct web access.', // @translate
        ['directory' => $contributionDir]
    ));
}

// Recommend SpamGuard on each upgrade: Contribute has no built-in spam engine,
// so anonymous contributions are unprotected without it.
$this->recommendSpamGuard();

// Recommend to convert the data of the module Collecting when it is active.
$this->recommendCollectingConversion();

if (version_compare($oldVersion, '3.4.42', '<')) {
    // The table may be missing when the upgrade to 3.4.39 was skipped.
    $connection->executeStatement($sqlContributionFile);

    // Keep the files removed or replaced by the contributors in the index.
    $columns = $connection->executeQuery('SHOW COLUMNS FROM `contribution_file` LIKE "removed"')->fetchFirstColumn();
    if (!$columns) {
        $connection->executeStatement('ALTER TABLE `contribution_file` ADD `removed` DATETIME DEFAULT NULL AFTER `created`');
    }

    // The module is no more displayed via the events in the resource pages
    // when the theme manages the resource page blocks, so check if the blocks
    // of the module are placed in each site where the module was displayed,
    // according to its placement and to the module BlocksDisposition.
    $placementSettings = [];
    $isBlocksDispositionActive = (bool) $connection->fetchOne('SELECT `is_active` FROM `module` WHERE `id` = "BlocksDisposition"');
    $siteSetting = fn (int $siteId, string $name) => json_decode((string) $connection->fetchOne(
        'SELECT `value` FROM `site_setting` WHERE `site_id` = ? AND `id` = ?',
        [$siteId, $name]
    ), true);
    $moduleConfig = $this->getConfig()['resource_page_block_layouts'] ?? [];
    $blockNames = array_keys(($moduleConfig['invokables'] ?? []) + ($moduleConfig['factories'] ?? []));
    $themeManager = $services->get('Omeka\Site\ThemeManager');
    $listBlocks = function ($blocks) use (&$listBlocks): array {
        if (!is_array($blocks)) {
            return is_string($blocks) ? [$blocks] : [];
        }
        $result = [];
        foreach ($blocks as $value) {
            $result = array_merge($result, $listBlocks($value));
        }
        return $result;
    };
    $sitesWithoutBlocks = [];
    foreach ($connection->executeQuery('SELECT `id`, `slug`, `theme` FROM `site`')->fetchAllAssociative() as $site) {
        $theme = $themeManager->getTheme($site['theme']);
        if (!$theme
            || !method_exists($theme, 'isConfigurableResourcePageBlocks')
            || !$theme->isConfigurableResourcePageBlocks()
        ) {
            continue;
        }
        if ($placementSettings
            && !array_filter(array_map(fn ($name) => $siteSetting((int) $site['id'], $name), $placementSettings))
        ) {
            continue;
        }
        if ($isBlocksDispositionActive
            && !in_array(__NAMESPACE__, (array) $siteSetting((int) $site['id'], 'blocksdisposition_item_show'), true)
        ) {
            continue;
        }
        $themeSettings = $siteSetting((int) $site['id'], 'theme_settings_' . $site['theme']) ?: [];
        $siteBlocks = $themeSettings['resource_page_blocks'] ?? $theme->getConfigSpec()['resource_page_blocks'] ?? [];
        if (!array_intersect($blockNames, $listBlocks($siteBlocks))) {
            $sitesWithoutBlocks[] = $site['slug'];
        }
    }
    if ($sitesWithoutBlocks) {
        $message = new \Common\Stdlib\PsrMessage(
            'The theme of these sites manages the resource page blocks, so the module is no more displayed via the events in the resource pages, but its blocks are not placed: {sites}. Add the blocks of the module in the resource pages of these sites, if needed.', // @translate
            ['sites' => implode(', ', $sitesWithoutBlocks)]
        );
        $messenger->addError($message);
    }
}

if (version_compare($oldVersion, '3.4.43', '<')) {
    // The previous jobs of recovery could assign a file to the wrong
    // contribution and remove the orphan files. So the files are only checked
    // and indexed: the administrator reads the report, then confirms the
    // repair from the page of the contributions.
    // The upgrade may be submitted twice, so the job is dispatched once.
    require_once dirname(__DIR__, 2) . '/src/Job/RecoverContributionFiles.php';
    $runningJobId = \Contribute\Job\RecoverContributionFiles::runningJobId($connection);
    $job = $runningJobId
        ? $entityManager->find(\Omeka\Entity\Job::class, $runningJobId)
        : $dispatchJobDuringUpgrade(\Contribute\Job\RecoverContributionFiles::class, ['mode' => 'check', 'check_content' => true, 'sync_index' => true]);
    $message = new PsrMessage(
        'A background job was dispatched to check the files of the contributions and to fill the index of the files ({link}job #{job_id}{link_end}, {link_log}logs{link_end}). Nothing is modified. Read the report linked in the logs: when some files can be repaired, a button is displayed in the page of the contributions.', // @translate
        [
            'link' => sprintf('<a href="%s">', htmlspecialchars($url('admin/id', ['controller' => 'job', 'id' => $job->getId()]))),
            'job_id' => $job->getId(),
            'link_end' => '</a>',
            'link_log' => class_exists('Log\Module', false)
                ? sprintf('<a href="%1$s">', htmlspecialchars($url('admin/default', ['controller' => 'log'], ['query' => ['job_id' => $job->getId()]])))
                : sprintf('<a href="%1$s" target="_blank" rel="noopener noreferrer">', htmlspecialchars($url('admin/id', ['controller' => 'job', 'action' => 'log', 'id' => $job->getId()]))),
        ]
    );
    $message->setEscapeHtml(false);
    $messenger->addSuccess($message);
}
