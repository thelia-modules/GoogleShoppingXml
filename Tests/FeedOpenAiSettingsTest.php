<?php

declare(strict_types=1);

namespace GoogleShoppingXml\Tests;

use GoogleShoppingXml\Form\FeedManagementForm;
use GoogleShoppingXml\Model\GoogleshoppingxmlFeed;
use GoogleShoppingXml\Model\GoogleshoppingxmlFeedQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormInterface;
use Thelia\Core\Form\TheliaFormFactory;
use Thelia\Model\CountryQuery;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\LangQuery;
use Thelia\Test\IntegrationTestCase;

/*
 * Separate processes: the stubs the other unit tests of the module declare would shadow the real Propel classes.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FeedOpenAiSettingsTest extends IntegrationTestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function normalizedLists(): iterable
    {
        yield 'plain' => ['US,CA', 'US,CA'];
        yield 'spaces and case' => [' us , ca ', 'US,CA'];
        yield 'duplicates' => ['US,ca,US', 'US,CA'];
        yield 'empty items' => [',US,,', 'US'];
        yield 'empty' => ['  ', ''];
    }

    #[DataProvider('normalizedLists')]
    public function testCountryCodesAreNormalized(string $list, string $expected): void
    {
        self::assertSame($expected, FeedManagementForm::normalizeCountryCodes($list));
    }

    public function testTheFormNormalizesWhatIsSubmitted(): void
    {
        $form = $this->submit(['openai_target_countries' => ' us, ca ,US', 'openai_store_country' => ' fr ']);

        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertSame('US,CA', $form->get('openai_target_countries')->getData());
        self::assertSame('FR', $form->get('openai_store_country')->getData());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidTargetCountries(): iterable
    {
        yield 'three letters' => ['USA'];
        yield 'one letter' => ['US,C'];
        yield 'digits' => ['US,1A'];
        yield 'not a country' => ['US,UK'];
        yield 'empty' => [''];
        yield 'only separators' => [' , '];
        yield 'longer than the column' => [implode(',', array_map(static fn (int $index): string => \chr(65 + intdiv($index, 26)).\chr(65 + $index % 26), range(0, 85)))];
    }

    #[DataProvider('invalidTargetCountries')]
    public function testAnInvalidOrEmptyTargetCountryListIsRefused(string $list): void
    {
        $form = $this->submit(['openai_target_countries' => $list]);

        self::assertFalse($form->isValid());
        self::assertGreaterThan(0, $form->get('openai_target_countries')->getErrors()->count());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidStoreCountries(): iterable
    {
        yield 'three letters' => ['USA'];
        yield 'one letter' => ['U'];
        yield 'digits' => ['12'];
        yield 'not a country' => ['ZZ'];
        yield 'empty' => [''];
    }

    #[DataProvider('invalidStoreCountries')]
    public function testAnInvalidStoreCountryIsRefused(string $country): void
    {
        $form = $this->submit(['openai_store_country' => $country]);

        self::assertFalse($form->isValid());
        self::assertGreaterThan(0, $form->get('openai_store_country')->getErrors()->count());
    }

    public function testAFormPostedWithoutTheOpenAiFieldsKeepsTheFormatOffAndUnitedStates(): void
    {
        $form = $this->submit([], ['openai_target_countries', 'openai_store_country']);

        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertFalse($form->get('openai_enabled')->getData());
        self::assertSame('US', $form->get('openai_target_countries')->getData());
        self::assertSame('US', $form->get('openai_store_country')->getData());
    }

    public function testAFormPostedWithoutTheOpenAiFieldsKeepsTheSettingsOfTheFeed(): void
    {
        $feed = $this->saveFeed();
        $feed->setOpenaiEnabled(1)->setOpenaiTargetCountries('US,CA')->setOpenaiStoreCountry('FR')->save();

        $form = $this->submit(['id' => (string) $feed->getId()], ['openai_target_countries', 'openai_store_country']);

        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertTrue($form->get('openai_enabled')->getData());
        self::assertSame('US,CA', $form->get('openai_target_countries')->getData());
        self::assertSame('FR', $form->get('openai_store_country')->getData());
    }

    public function testTheCheckboxIsOffUnlessSubmitted(): void
    {
        self::assertFalse($this->submit([])->get('openai_enabled')->getData());
        self::assertTrue($this->submit(['openai_enabled' => '1'])->get('openai_enabled')->getData());
    }

    public function testANewFeedHasTheFormatOffAndUnitedStatesByDefault(): void
    {
        $feed = $this->saveFeed();

        $stored = GoogleshoppingxmlFeedQuery::create()->findPk($feed->getId());
        self::assertNotNull($stored);
        self::assertFalse((bool) $stored->getOpenaiEnabled());
        self::assertSame('US', $stored->getOpenaiTargetCountries());
        self::assertSame('US', $stored->getOpenaiStoreCountry());
    }

    public function testTheSettingsAreWrittenAndReadBack(): void
    {
        $feed = $this->saveFeed();
        $feed->setOpenaiEnabled(1)->setOpenaiTargetCountries('US,CA')->setOpenaiStoreCountry('FR')->save();

        $stored = GoogleshoppingxmlFeedQuery::create()->findPk($feed->getId());
        self::assertNotNull($stored);
        self::assertTrue((bool) $stored->getOpenaiEnabled());
        self::assertSame('US,CA', $stored->getOpenaiTargetCountries());
        self::assertSame('FR', $stored->getOpenaiStoreCountry());
    }

    /**
     * @param array<string, string> $overrides
     * @param list<string>          $omitted   fields left out of the post, like a screen that does not know them
     */
    private function submit(array $overrides, array $omitted = []): FormInterface
    {
        $form = $this->getService(TheliaFormFactory::class)
            ->createForm(FeedManagementForm::class, FormType::class, [], ['csrf_protection' => false])
            ->getForm();

        $form->submit(array_diff_key(array_merge([
            'feed_label' => 'OpenAI test',
            'lang_id' => (string) $this->firstId(LangQuery::create()->findOne()),
            'currency_id' => (string) $this->firstId(CurrencyQuery::create()->findOne()),
            'country_id' => (string) $this->firstId(CountryQuery::create()->findOne()),
            'openai_target_countries' => 'US',
            'openai_store_country' => 'US',
        ], $overrides), array_flip($omitted)));

        return $form;
    }

    private function saveFeed(): GoogleshoppingxmlFeed
    {
        $feed = (new GoogleshoppingxmlFeed())
            ->setLabel('OpenAI test')
            ->setLangId($this->firstId(LangQuery::create()->findOne()))
            ->setCurrencyId($this->firstId(CurrencyQuery::create()->findOne()))
            ->setCountryId($this->firstId(CountryQuery::create()->findOne()));
        $feed->save();

        return $feed;
    }

    private function firstId(?object $row): int
    {
        self::assertNotNull($row);

        return (int) $row->getId();
    }
}
