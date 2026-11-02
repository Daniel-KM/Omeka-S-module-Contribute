<?php declare(strict_types=1);

namespace ContributeTest\Job;

use CommonTest\AbstractHttpControllerTestCase;
use Contribute\Job\ConvertCollecting;
use ContributeTest\ContributeTestTrait;

/**
 * Conversion of the forms and the submissions of the module Collecting.
 *
 * The tables of Collecting are created with the schema of version 1.13.0, so
 * the module itself is not required.
 *
 * @group job
 */
class ConvertCollectingTest extends AbstractHttpControllerTestCase
{
    use ContributeTestTrait {
        runJob as runJobWithoutStatus;
    }

    protected $connection;

    protected $mainSettings = [];

    protected $settingKeys = [
        'contribute_modes',
        'contribute_filter_user_roles',
        'contribute_notify_recipients',
        'contribute_message_add',
    ];

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
        $this->connection = $this->getServiceLocator()->get('Omeka\Connection');
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        foreach ($this->settingKeys as $key) {
            $this->mainSettings[$key] = $settings->get($key);
        }
        $this->dropCollectingTables();
        foreach ([
            'CREATE TABLE collecting_form (id INT AUTO_INCREMENT NOT NULL, item_set_id INT DEFAULT NULL, site_id INT NOT NULL, owner_id INT DEFAULT NULL, `label` VARCHAR(255) NOT NULL, anon_type VARCHAR(255) NOT NULL, success_text LONGTEXT DEFAULT NULL, email_text LONGTEXT DEFAULT NULL, default_site_assign TINYINT(1) DEFAULT NULL, PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'CREATE TABLE collecting_item (id INT AUTO_INCREMENT NOT NULL, item_id INT NOT NULL, form_id INT NOT NULL, collecting_user_id INT NOT NULL, reviewer_id INT DEFAULT NULL, user_name VARCHAR(255) DEFAULT NULL, user_email VARCHAR(255) DEFAULT NULL, anon TINYINT(1) DEFAULT NULL, reviewed TINYINT(1) NOT NULL, created DATETIME NOT NULL, modified DATETIME DEFAULT NULL, UNIQUE INDEX UNIQ_D414538C126F525E (item_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'CREATE TABLE collecting_user (id INT AUTO_INCREMENT NOT NULL, user_id INT DEFAULT NULL, PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'CREATE TABLE collecting_input (id INT AUTO_INCREMENT NOT NULL, prompt_id INT NOT NULL, collecting_item_id INT NOT NULL, text LONGTEXT NOT NULL, PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'CREATE TABLE collecting_prompt (id INT AUTO_INCREMENT NOT NULL, form_id INT NOT NULL, property_id INT DEFAULT NULL, position INT NOT NULL, type VARCHAR(255) NOT NULL, text LONGTEXT DEFAULT NULL, input_type VARCHAR(255) DEFAULT NULL, select_options LONGTEXT DEFAULT NULL, resource_query LONGTEXT DEFAULT NULL, custom_vocab INT DEFAULT NULL, media_type VARCHAR(255) DEFAULT NULL, required TINYINT(1) NOT NULL, PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
        ] as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    public function tearDown(): void
    {
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        foreach ($this->mainSettings as $key => $value) {
            $settings->set($key, $value);
        }
        $this->dropCollectingTables();
        $this->connection->executeStatement('DELETE FROM `contribution` WHERE `email` LIKE "collecting-%@example.org"');
        $this->createdTemplates = array_merge($this->createdTemplates, array_unique(array_values($this->templateIdsByForm())));
        $this->cleanupResources();
        parent::tearDown();
    }

    protected function dropCollectingTables(): void
    {
        foreach (['collecting_input', 'collecting_item', 'collecting_prompt', 'collecting_user', 'collecting_form'] as $table) {
            $this->connection->executeStatement("DROP TABLE IF EXISTS `$table`");
        }
    }

    protected function addForm(int $id, string $label, bool $withDescription, int $siteId = 1, ?string $successText = null): void
    {
        $easyMeta = $this->getServiceLocator()->get('Common\EasyMeta');
        $this->connection->insert('collecting_form', ['id' => $id, 'site_id' => $siteId, 'label' => $label, 'anon_type' => 'public', 'success_text' => $successText]);
        $prompts = [
            ['property', $easyMeta->propertyId('dcterms:title'), 'Titre du document', 'text', 1],
            ['property', $easyMeta->propertyId('dcterms:creator'), 'Auteur', 'text', 1],
            ['media', null, 'Votre fichier', null, 1],
            ['user_email', null, 'Votre email', null, 1],
        ];
        if ($withDescription) {
            $prompts[] = ['property', $easyMeta->propertyId('dcterms:description'), 'Description', 'textarea', 0];
        }
        foreach ($prompts as $position => [$type, $propertyId, $text, $inputType, $required]) {
            $this->connection->insert('collecting_prompt', [
                'form_id' => $id,
                'property_id' => $propertyId,
                'position' => $position + 1,
                'type' => $type,
                'text' => $text,
                'input_type' => $inputType,
                'required' => $required,
            ]);
        }
    }

    protected function addSubmission(int $formId, bool $isPublic, bool $reviewed, string $email, string $created): int
    {
        $item = $this->createItem([
            'dcterms:title' => [['type' => 'literal', 'property_id' => 'auto', '@value' => 'Collected ' . $email]],
            'dcterms:creator' => [['type' => 'literal', 'property_id' => 'auto', '@value' => 'Author ' . $email]],
        ]);
        $this->api()->update('items', $item->id(), ['o:is_public' => $isPublic], [], ['isPartial' => true]);
        $this->connection->insert('collecting_user', ['user_id' => null]);
        $this->connection->insert('collecting_item', [
            'item_id' => $item->id(),
            'form_id' => $formId,
            'collecting_user_id' => (int) $this->connection->lastInsertId(),
            'user_email' => $email,
            'user_name' => 'Name ' . $email,
            'reviewed' => (int) $reviewed,
            'created' => $created,
        ]);
        return $item->id();
    }

    /**
     * The job clears the entity manager, so the helper cannot save its status:
     * set it, else the next run is skipped as a concurrent one.
     */
    protected function runJob(string $jobClass, array $args, bool $expectError = false): \Omeka\Entity\Job
    {
        $job = $this->runJobWithoutStatus($jobClass, $args, $expectError);
        $this->connection->executeStatement(
            'UPDATE `job` SET `status` = "completed" WHERE `class` = ? AND `status` = "in_progress" AND `id` = ?',
            [$jobClass, $job->getId()]
        );
        return $job;
    }

    /**
     * The representation caches the data of the templates, so read the table.
     */
    protected function templateIdsByForm(): array
    {
        $result = [];
        $datas = $this->connection
            ->executeQuery('SELECT `resource_template_id`, `data` FROM `resource_template_data`')
            ->fetchAllKeyValue();
        foreach ($datas as $templateId => $data) {
            foreach (json_decode((string) $data, true)['contribute_collecting_forms'] ?? [] as $formId) {
                $result[(int) $formId] = (int) $templateId;
            }
        }
        ksort($result);
        return $result;
    }

    protected function contributionByItem(int $itemId): ?array
    {
        return $this->connection
            ->executeQuery('SELECT * FROM `contribution` WHERE `resource_id` = ?', [$itemId])
            ->fetchAssociative() ?: null;
    }

    public function testConvertFormsAndSubmissions(): void
    {
        // Two identical forms and a distinct one.
        $this->addForm(1, 'Collecting Test Form', false);
        $this->addForm(2, 'Collecting Test Form', false);
        $this->addForm(3, 'Collecting Test Other', true);

        $privateId = $this->addSubmission(1, false, false, 'collecting-private@example.org', '2020-01-02 03:04:05');
        $publicId = $this->addSubmission(2, true, false, 'collecting-public@example.org', '2021-01-02 03:04:05');
        $reviewedId = $this->addSubmission(3, false, true, 'collecting-reviewed@example.org', '2022-01-02 03:04:05');

        $this->assertSame([$privateId], ConvertCollecting::privateItemIdsNotReviewed($this->connection));

        $this->runJob(ConvertCollecting::class, []);

        $templateIdsByForm = $this->templateIdsByForm();
        $this->assertCount(3, $templateIdsByForm);
        $this->assertSame($templateIdsByForm[1], $templateIdsByForm[2], 'Identical forms should share one template');
        $this->assertNotSame($templateIdsByForm[1], $templateIdsByForm[3]);

        $template = $this->api()->read('resource_templates', $templateIdsByForm[3])->getContent();
        $data = json_decode((string) $this->connection
            ->executeQuery('SELECT `data` FROM `resource_template_data` WHERE `resource_template_id` = ?', [$templateIdsByForm[3]])
            ->fetchOne(), true);
        $this->assertSame('global', $data['contribute_template_contributable']);
        $this->assertNotEmpty($data['contribute_templates_media'], 'The forms with a file should allow to contribute a file');
        $this->assertCount(3, $template->resourceTemplateProperties());
        $this->assertSame('Titre du document', $template->resourceTemplateProperty($this->getServiceLocator()->get('Common\EasyMeta')->propertyId('dcterms:title'))->alternateLabel());

        $contribution = $this->contributionByItem($privateId);
        $this->assertNotNull($contribution);
        $this->assertSame('collecting-private@example.org', $contribution['email']);
        $this->assertSame('Name collecting-private@example.org', $contribution['name']);
        $this->assertSame('2020-01-02 03:04:05', $contribution['created']);
        $this->assertSame(1, (int) $contribution['submitted']);
        $this->assertSame(1, (int) $contribution['undertaken']);
        $this->assertSame(1, (int) $contribution['validated']);
        $this->assertSame(0, (int) $contribution['patch']);
        $proposal = json_decode($contribution['proposal'], true);
        $this->assertSame($templateIdsByForm[1], $proposal['template']);
        $this->assertSame('Collected collecting-private@example.org', $proposal['dcterms:title'][0]['proposed']['@value']);

        $this->assertNotNull($this->contributionByItem($publicId));
        $this->assertNotNull($this->contributionByItem($reviewedId));

        // The visibility of the items is kept.
        $this->assertFalse($this->api()->read('items', $privateId)->getContent()->isPublic());
        $this->assertTrue($this->api()->read('items', $publicId)->getContent()->isPublic());
        $this->assertFalse($this->api()->read('items', $reviewedId)->getContent()->isPublic());

        // A second run creates nothing. The job clears the entity manager, so
        // the identity is detached.
        $this->getServiceLocator()->get('Omeka\AuthenticationService')->clearIdentity();
        $this->loginAdmin();
        $this->runJob(ConvertCollecting::class, []);
        $count = (int) $this->connection
            ->executeQuery('SELECT COUNT(*) FROM `contribution` WHERE `resource_id` IN (?, ?, ?)', [$privateId, $publicId, $reviewedId])
            ->fetchOne();
        $this->assertSame(3, $count);
        $this->assertSame($templateIdsByForm, $this->templateIdsByForm());
        $this->assertCount(2, array_unique($templateIdsByForm));
    }

    public function testConvertSettingsAndPageBlocks(): void
    {
        $site = $this->getTestSite();
        $siteId = $site->id();
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        $settings->set('contribute_modes', []);
        $settings->set('contribute_filter_user_roles', []);
        $settings->set('contribute_notify_recipients', []);
        $settings->set('contribute_message_add', 'Existing message');

        $this->addForm(1, 'Collecting Test Form', false, $siteId, '<p>Merci&nbsp;!</p> <p>Votre contribution a &eacute;t&eacute; envoy&eacute;e.</p>');
        $siteSettings = $this->getServiceLocator()->get('Omeka\Settings\Site');
        $siteSettings->setTargetId($siteId);
        $siteSettings->set('collecting_roles', ['guest', 'researcher']);
        $siteSettings->set('collecting_notify', '1');
        $siteSettings->set('collecting_notify_recipients', ['contact@example.org', 'not an email']);

        // The block layout of Collecting is not registered, so the block is
        // created as html, then converted in the database.
        $page = $this->api()->create('site_pages', [
            'o:site' => ['o:id' => $siteId],
            'o:title' => 'Collecting Test Page',
            'o:slug' => 'collecting-test-' . uniqid(),
            'o:block' => [['o:layout' => 'html', 'o:data' => ['html' => 'Test']]],
        ])->getContent();
        $blockId = $page->blocks()[0]->id();
        $this->connection->update('site_page_block', ['layout' => 'collecting', 'data' => '{"forms":["1"]}'], ['id' => $blockId]);

        try {
            $this->runJob(ConvertCollecting::class, []);

            $settings = $this->getServiceLocator()->get('Omeka\Settings');
            $this->assertSame(['user_role'], $settings->get('contribute_modes'));
            $this->assertSame(['guest', 'researcher'], $settings->get('contribute_filter_user_roles'));
            $this->assertSame(['contact@example.org' => ''], $settings->get('contribute_notify_recipients'));
            $this->assertSame('Existing message', $settings->get('contribute_message_add'), 'An existing setting should be kept');

            $block = $this->connection
                ->executeQuery('SELECT `layout`, `data` FROM `site_page_block` WHERE `id` = ?', [$blockId])
                ->fetchAssociative();
            $this->assertSame('contribute', $block['layout']);
            $this->assertSame($this->templateIdsByForm()[1], json_decode($block['data'], true)['template']);

            // The page is rendered with the link to the form, here for any
            // visitor, since the admin has not the converted roles.
            $settings->set('contribute_modes', ['open']);
            $this->dispatchUnauthenticated('/s/' . $site->slug() . '/page/' . $page->slug());
            $this->assertResponseStatusCode(200);
            $this->assertStringContainsString('template&#x3D;' . $this->templateIdsByForm()[1], $this->getResponse()->getBody());
        } finally {
            $this->connection->delete('site_page_block', ['page_id' => $page->id()]);
            $this->connection->delete('site_page', ['id' => $page->id()]);
            $siteSettings = $this->getServiceLocator()->get('Omeka\Settings\Site');
            $siteSettings->setTargetId($siteId);
            foreach (['collecting_roles', 'collecting_notify', 'collecting_notify_recipients'] as $key) {
                $siteSettings->delete($key);
            }
        }
    }

    public function testConvertSuccessMessageAndOpenMode(): void
    {
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        $settings->set('contribute_modes', []);
        $settings->set('contribute_message_add', '');
        $this->addForm(1, 'Collecting Test Form', false, $this->getTestSite()->id(), '<p>Merci&nbsp;!</p> <p>Votre contribution a &eacute;t&eacute; envoy&eacute;e.</p>');

        $this->runJob(ConvertCollecting::class, []);

        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        $this->assertSame(['open'], $settings->get('contribute_modes'), 'A collecting without roles is public');
        $this->assertSame("Merci\u{a0}! Votre contribution a été envoyée.", $settings->get('contribute_message_add'));
    }

    public function testCheckboxInMainSettingsOnlyWithCollectingTables(): void
    {
        $this->dispatch('/admin/setting');
        $this->assertResponseStatusCode(200);
        $this->assertStringContainsString('name="contribute_convert_collecting"', $this->getResponse()->getBody());

        $this->dropCollectingTables();
        $this->dispatch('/admin/setting');
        $this->assertResponseStatusCode(200);
        $this->assertStringNotContainsString('name="contribute_convert_collecting"', $this->getResponse()->getBody());
    }

    public function testRecommendConversionWhenCollectingIsActive(): void
    {
        $services = $this->getServiceLocator();
        $messenger = $services->get('ControllerPluginManager')->get('messenger');
        $module = new \Contribute\Module();
        $module->setServiceLocator($services);

        // Collecting is not installed in the test environment.
        $messenger->clear();
        $module->recommendCollectingConversion();
        $this->assertEmpty($messenger->get());

        $collecting = $services->get('Omeka\ModuleManager')->registerModule('Collecting');
        $collecting->setState(\Omeka\Module\Manager::STATE_ACTIVE);

        // Nothing to convert.
        $module->recommendCollectingConversion();
        $this->assertEmpty($messenger->get());

        $this->addForm(1, 'Collecting Test Form', false);
        $this->addSubmission(1, true, false, 'collecting-notice@example.org', '2020-01-02 03:04:05');
        $module->recommendCollectingConversion();
        $messages = $messenger->get();
        $messenger->clear();
        $this->assertCount(1, $messages[\Omeka\Mvc\Controller\Plugin\Messenger::NOTICE] ?? []);
    }

    public function testConversionIsSkippedWhenAnotherIsRunning(): void
    {
        $this->addForm(1, 'Collecting Test Form', false);
        $this->connection->insert('job', [
            'owner_id' => 1,
            'pid' => null,
            'status' => \Omeka\Entity\Job::STATUS_IN_PROGRESS,
            'class' => ConvertCollecting::class,
            'args' => '[]',
            'started' => (new \DateTime())->format('Y-m-d H:i:s'),
        ]);
        $runningJobId = (int) $this->connection->lastInsertId();
        try {
            $this->runJob(ConvertCollecting::class, []);
            $this->assertSame([], $this->templateIdsByForm());
        } finally {
            $this->connection->delete('job', ['id' => $runningJobId]);
        }
    }

    public function testNoCollectingTables(): void
    {
        $this->dropCollectingTables();
        $this->assertFalse(ConvertCollecting::hasCollectingTables($this->connection));
        $this->assertSame([], ConvertCollecting::privateItemIdsNotReviewed($this->connection));
        $job = $this->runJob(ConvertCollecting::class, []);
        $this->assertNotSame(\Omeka\Entity\Job::STATUS_ERROR, $job->getStatus());
    }
}
