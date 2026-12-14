<?php

namespace GoogleShoppingXml\Form;

use GoogleShoppingXml\GoogleShoppingXml;
use GoogleShoppingXml\Model\GoogleshoppingxmlFeedQuery;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Thelia\Core\Translation\Translator;
use Thelia\Form\BaseForm;

class FeedManagementForm extends BaseForm
{
    public const COUNTRY_CODE_PATTERN = '/^[A-Z]{2}$/';

    public const TARGET_COUNTRIES_LENGTH = 255;

    /**
     * Trims, upper-cases, splits on commas and drops empty items and duplicates; returns the codes joined by a comma.
     */
    public static function normalizeCountryCodes(string $list): string
    {
        $codes = [];
        foreach (explode(',', $list) as $code) {
            $code = strtoupper(trim($code));
            if ('' !== $code && !\in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return implode(',', $codes);
    }

    protected function buildForm()
    {
        $this->formBuilder
            ->add('id', NumberType::class, array(
                'required' => false
            ))
            ->add('feed_label', TextType::class, array(
                'required' => true,
                'label' => Translator::getInstance()->trans('Feed label', array(), GoogleShoppingXml::DOMAIN_NAME),
                'label_attr' => array(
                    'for' => 'title'
                ),
            ))
            ->add('lang_id', TextType::class, array(
                'required' => true,
                'label' => Translator::getInstance()->trans('Lang', array(), GoogleShoppingXml::DOMAIN_NAME),
                'label_attr' => array(
                    'for' => 'lang_id'
                )
            ))
            ->add('country_id', TextType::class, array(
                'required' => true,
                'label' => Translator::getInstance()->trans('Country', array(), GoogleShoppingXml::DOMAIN_NAME),
                'label_attr' => array(
                    'for' => 'country_id'
                )
            ))
            ->add("currency_id", TextType::class, array(
                'required' => true,
                'label' => Translator::getInstance()->trans('Currency', array(), GoogleShoppingXml::DOMAIN_NAME),
                'label_attr' => array(
                    'for' => 'currency_id'
                )
            ))
            ->add('openai_enabled', CheckboxType::class, array(
                'required' => false,
                'label' => Translator::getInstance()->trans('OpenAI feed', array(), GoogleShoppingXml::DOMAIN_NAME),
                'label_attr' => array(
                    'for' => 'openai_enabled'
                )
            ))
            ->add('openai_target_countries', TextType::class, array(
                'required' => true,
                'label' => Translator::getInstance()->trans('OpenAI target countries', array(), GoogleShoppingXml::DOMAIN_NAME),
                'label_attr' => array(
                    'for' => 'openai_target_countries'
                ),
                'constraints' => array(
                    new Callback(array($this, 'checkTargetCountries')),
                ),
            ))
            ->add('openai_store_country', TextType::class, array(
                'required' => true,
                'label' => Translator::getInstance()->trans('OpenAI store country', array(), GoogleShoppingXml::DOMAIN_NAME),
                'label_attr' => array(
                    'for' => 'openai_store_country'
                ),
                'constraints' => array(
                    new Callback(array($this, 'checkStoreCountry')),
                ),
            ))
            ->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
                $data = $event->getData();
                if (!\is_array($data)) {
                    return;
                }
                if (!\array_key_exists('openai_target_countries', $data) && !\array_key_exists('openai_store_country', $data)) {
                    $data = self::withStoredOpenAiSettings($data);
                }
                if (isset($data['openai_target_countries']) && \is_string($data['openai_target_countries'])) {
                    $data['openai_target_countries'] = self::normalizeCountryCodes($data['openai_target_countries']);
                }
                if (isset($data['openai_store_country']) && \is_string($data['openai_store_country'])) {
                    $data['openai_store_country'] = strtoupper(trim($data['openai_store_country']));
                }
                $event->setData($data);
            });
    }

    /**
     * A screen that knows nothing of the OpenAI format (the Smarty one) posts none of its fields: the feed keeps
     * the settings it has, a new feed gets the defaults. An empty value that is posted is still refused.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function withStoredOpenAiSettings(array $data): array
    {
        $feed = isset($data['id']) && is_numeric($data['id']) ? GoogleshoppingxmlFeedQuery::create()->findPk((int) $data['id']) : null;

        $data['openai_target_countries'] = $feed?->getOpenaiTargetCountries() ?? 'US';
        $data['openai_store_country'] = $feed?->getOpenaiStoreCountry() ?? 'US';
        if ($feed?->getOpenaiEnabled()) {
            $data['openai_enabled'] = '1';
        }

        return $data;
    }

    public function checkTargetCountries(?string $value, ExecutionContextInterface $context): void
    {
        if (null === $value || '' === $value) {
            $context->addViolation(Translator::getInstance()->trans('At least one target country is required.', array(), GoogleShoppingXml::DOMAIN_NAME));

            return;
        }

        if (\strlen($value) > self::TARGET_COUNTRIES_LENGTH) {
            $context->addViolation(Translator::getInstance()->trans('Target countries cannot exceed %count% characters.', array('%count%' => self::TARGET_COUNTRIES_LENGTH), GoogleShoppingXml::DOMAIN_NAME));

            return;
        }

        foreach (explode(',', $value) as $code) {
            if (!self::isCountryCode($code)) {
                $context->addViolation(Translator::getInstance()->trans('Target countries must be two-letter ISO country codes separated by commas, for example "US,CA".', array(), GoogleShoppingXml::DOMAIN_NAME));

                return;
            }
        }
    }

    public function checkStoreCountry(?string $value, ExecutionContextInterface $context): void
    {
        if (null === $value || !self::isCountryCode($value)) {
            $context->addViolation(Translator::getInstance()->trans('The store country must be a two-letter ISO country code, for example "US".', array(), GoogleShoppingXml::DOMAIN_NAME));
        }
    }

    /** A two-letter ISO 3166-1 code of a country that exists: `UK` or `ZZ` has the shape but names none. */
    private static function isCountryCode(string $code): bool
    {
        return 1 === preg_match(self::COUNTRY_CODE_PATTERN, $code) && Countries::exists($code);
    }
}
