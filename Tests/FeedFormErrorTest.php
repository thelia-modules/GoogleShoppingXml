<?php

declare(strict_types=1);

namespace GoogleShoppingXml\Tests;

use GoogleShoppingXml\Model\GoogleshoppingxmlFeedQuery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/*
 * A feed the form refuses is not saved, and the configuration page says why.
 * Separate processes: the stubs the other unit tests of the module declare would shadow the real Propel classes.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FeedFormErrorTest extends WebIntegrationTestCase
{
    private const CONFIGURATION_URL = '/admin/module/GoogleShoppingXml?current_tab=feeds';

    private AdminSessionInjector $injector;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = (new FixtureFactory($this->getPropelConnection()))->admin();
        $admin->eraseCredentials();
        $this->injector = new AdminSessionInjector();
        $this->injector->setAdmin($admin);
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
    }

    protected function tearDown(): void
    {
        $this->injector->clear();

        parent::tearDown();
    }

    public function testARefusedFeedShowsWhyOnTheConfigurationPage(): void
    {
        $this->assertPageRenders(self::CONFIGURATION_URL);

        $token = $this->client->getCrawler()->filter('form[action$="/feed/add"] input[name$="[_token]"]');
        self::assertCount(1, $token);
        $formName = str_replace('[_token]', '', (string) $token->attr('name'));

        $this->client->request('POST', '/admin/module/googleshoppingxml/feed/add', [
            $formName => [
                '_token' => (string) $token->attr('value'),
                'feed_label' => 'gsx-refused-feed',
                'lang_id' => '1',
                'currency_id' => '1',
                'country_id' => '64',
                'openai_target_countries' => 'ZZ',
                'openai_store_country' => 'US',
            ],
        ]);
        self::assertTrue($this->client->getResponse()->isRedirect());
        $this->client->followRedirect();

        self::assertSame(0, GoogleshoppingxmlFeedQuery::create()->filterByLabel('gsx-refused-feed')->count());
        self::assertStringContainsString('ISO', $this->client->getCrawler()->filter('[data-testid="bo-flash-danger"]')->text(''));
    }
}
