<?php declare(strict_types=1);

namespace ContributeTest\Controller\Site;

use CommonTest\AbstractHttpControllerTestCase;
use ContributeTest\ContributeTestTrait;

/**
 * Name and email of a contributor without account nor token.
 *
 * @group controller
 */
class ContributorTest extends AbstractHttpControllerTestCase
{
    use ContributeTestTrait;

    protected $site;

    protected $mainSettings = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
        $this->site = $this->getTestSite();
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        foreach (['contribute_modes', 'contribute_anonymous_name', 'contribute_anonymous_email'] as $key) {
            $this->mainSettings[$key] = $settings->get($key);
        }
    }

    public function tearDown(): void
    {
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        foreach ($this->mainSettings as $key => $value) {
            $settings->set($key, $value);
        }
        $this->cleanupResources();
        parent::tearDown();
    }

    protected function controllerMethod(string $name, array $args)
    {
        $controller = $this->getApplication()->getServiceManager()
            ->get('ControllerManager')->get('Contribute\Controller\Site\Contribution');
        $method = new \ReflectionMethod($controller, $name);
        $method->setAccessible(true);
        return $method->invokeArgs($controller, $args);
    }

    protected function createOpenTemplate(): int
    {
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        $settings->set('contribute_modes', ['open']);
        $propertyId = $this->getServiceLocator()->get('Common\EasyMeta')->propertyId('dcterms:title');
        $template = $this->api()->create('resource_templates', [
            'o:label' => 'Contributor Template ' . uniqid(),
            'o:data' => ['contribute_template_contributable' => 'global'],
            'o:resource_template_property' => [[
                'o:property' => ['o:id' => $propertyId],
                'o:data' => [['editable' => true, 'fillable' => true]],
            ]],
        ])->getContent();
        $this->createdTemplates[] = $template->id();
        return $template->id();
    }

    public function testFormAsksNameAndEmailToAnonymous(): void
    {
        $templateId = $this->createOpenTemplate();
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        $settings->set('contribute_anonymous_name', 'optional');
        $settings->set('contribute_anonymous_email', 'required');

        $url = '/s/' . $this->site->slug() . '/item/add?template=' . $templateId;
        $this->dispatchUnauthenticated($url);
        $this->assertResponseStatusCode(200);
        $body = $this->getResponse()->getBody();
        $this->assertMatchesRegularExpression('~<input type="text" id="contributor-name" name="contributor\[name\]"[^>]*value=""/>~', $body);
        $this->assertMatchesRegularExpression('~<input type="email" id="contributor-email" name="contributor\[email\]"[^>]*required="required"/>~', $body);

        $settings->set('contribute_anonymous_name', 'hidden');
        $settings->set('contribute_anonymous_email', 'hidden');
        $this->dispatchUnauthenticated($url);
        $this->assertResponseStatusCode(200);
        $this->assertStringNotContainsString('name="contributor[', $this->getResponse()->getBody());
    }

    /**
     * When the contribution requires an account, an anonymous visitor is sent
     * to the login page, then back to the form.
     */
    public function testAnonymousIsRedirectedToLoginWhenAccountIsRequired(): void
    {
        $templateId = $this->createOpenTemplate();
        $this->getServiceLocator()->get('Omeka\Settings')->set('contribute_modes', ['user']);

        $url = '/s/' . $this->site->slug() . '/item/add?template=' . $templateId;
        $this->dispatchUnauthenticated($url);
        $this->assertResponseStatusCode(302);
        $location = $this->getResponse()->getHeaders()->get('Location')->getUri();
        $this->assertMatchesRegularExpression('~/(guest/)?login\?~', $location);
        $this->assertStringContainsString('redirect_url=', $location);
        $this->assertStringContainsString('/item/add?template', urldecode($location));
    }

    public function testFormDoesNotAskIdentifiedUser(): void
    {
        $templateId = $this->createOpenTemplate();
        $this->dispatch('/s/' . $this->site->slug() . '/item/add?template=' . $templateId);
        $this->assertResponseStatusCode(200);
        $this->assertStringNotContainsString('name="contributor[', $this->getResponse()->getBody());
    }

    public function testContributorValidation(): void
    {
        $fields = ['name' => 'required', 'email' => 'optional'];
        $values = $this->controllerMethod('contributorValues', [$fields, ['contributor' => ['name' => ' <b>Ada</b> ', 'email' => '']]]);
        $this->assertSame(['name' => 'Ada', 'email' => null], $values);
        $this->assertTrue($this->controllerMethod('contributorIsValid', [$fields, $values]));

        $this->assertFalse($this->controllerMethod('contributorIsValid', [$fields, ['name' => null, 'email' => null]]));
        $this->assertFalse($this->controllerMethod('contributorIsValid', [$fields, ['name' => 'Ada', 'email' => 'not an email']]));

        $fields = ['email' => 'required'];
        $this->assertFalse($this->controllerMethod('contributorIsValid', [$fields, ['email' => null]]));
        $this->assertTrue($this->controllerMethod('contributorIsValid', [$fields, ['email' => 'ada@example.org']]));

        // The fields are not asked to an identified user.
        $this->assertSame([], $this->controllerMethod('contributorFields', [null, new \stdClass(), null]));
    }
}
