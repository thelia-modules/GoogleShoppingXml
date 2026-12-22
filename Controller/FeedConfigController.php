<?php

namespace GoogleShoppingXml\Controller;

use GoogleShoppingXml\Form\FeedManagementForm;
use GoogleShoppingXml\GoogleShoppingXml;
use GoogleShoppingXml\Model\GoogleshoppingxmlFeedQuery;
use GoogleShoppingXml\Exception\FeedGenerationException;
use GoogleShoppingXml\Feed\FeedGenerator;
use Thelia\Controller\Admin\BaseAdminController;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Exception\TokenAuthenticationException;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Translation\Translator;
use Thelia\Tools\TokenProvider;
use Symfony\Component\HttpFoundation\Response;

class FeedConfigController extends BaseAdminController
{
    public function addFeedAction()
    {
        if (null !== $response = $this->checkAuth(array(AdminResources::MODULE), array('GoogleShoppingXml'), AccessManager::CREATE)) {
            return $response;
        }

        return $this->addOrUpdateFeed();
    }

    public function updateFeedAction()
    {
        if (null !== $response = $this->checkAuth(array(AdminResources::MODULE), array('GoogleShoppingXml'), AccessManager::UPDATE)) {
            return $response;
        }

        return $this->addOrUpdateFeed();
    }

    protected function addOrUpdateFeed()
    {
        $form = $this->createForm(FeedManagementForm::class);

        try {
            $formData = $this->validateForm($form)->getData();

            $feed = GoogleshoppingxmlFeedQuery::create()
                ->filterById($formData['id'])
                ->findOneOrCreate();

            $feed->setLabel($formData['feed_label'])
                ->setLangId($formData['lang_id'])
                ->setCurrencyId($formData['currency_id'])
                ->setCountryId($formData['country_id'])
                ->setOpenaiEnabled($formData['openai_enabled'] ? 1 : 0)
                ->setOpenaiTargetCountries($formData['openai_target_countries'])
                ->setOpenaiStoreCountry($formData['openai_store_country'])
                ->save();

            // A format turned off must not serve its last file again, with stale prices, once turned back on.
            $openAiPath = FeedGenerator::openAiPathOf((int) $feed->getId());
            if (!$formData['openai_enabled'] && is_file($openAiPath)) {
                @unlink($openAiPath);
            }

        } catch (\Exception $e) {
            $message = $e->getMessage();
            $this->setupFormErrorContext(
                Translator::getInstance()->trans("GoogleShoppingXml configuration", [], GoogleShoppingXml::DOMAIN_NAME),
                $message,
                $form,
                $e
            );
            // The redirection below loses the form context: the message travels as a flash.
            $this->addFlash('danger', $message);
        }

        return $this->generateRedirectFromRoute(
            "admin.module.configure",
            array(),
            array(
                'module_code' => 'GoogleShoppingXml',
                'current_tab' => 'feeds'
            )
        );
    }

    public function deleteFeedAction(Request $request, TokenProvider $tokenProvider)
    {
        if (null !== $response = $this->checkAuth(array(AdminResources::MODULE), array('GoogleShoppingXml'), AccessManager::DELETE)) {
            return $response;
        }

        try {
            $tokenProvider->checkRequestToken($request);
        } catch (TokenAuthenticationException $exception) {
            return $this->errorPage($exception, Response::HTTP_FORBIDDEN);
        }

        $feedId = $request->request->get('id_feed_to_delete');

        $feed = GoogleshoppingxmlFeedQuery::create()->findOneById($feedId);
        if ($feed != null) {
            $openAiPath = FeedGenerator::openAiPathOf((int) $feed->getId());
            $feed->delete();

            if (is_file($openAiPath)) {
                @unlink($openAiPath);
            }
        }

        return $this->generateRedirectFromRoute(
            "admin.module.configure",
            array(),
            array(
                'module_code' => 'GoogleShoppingXml',
                'current_tab' => 'feeds'
            )
        );
    }



    /**
     * Generates a feed from the back office, with the same generator as the command. Reserved to an
     * administrator who may update the module, with the token of the session: a generation reads the
     * whole catalogue.
     */
    public function generateFeedXmlAction($feedId, Request $httpRequest, TokenProvider $tokenProvider, FeedGenerator $feedGenerator)
    {
        if (null !== $response = $this->checkAuth(array(AdminResources::MODULE), array('GoogleShoppingXml'), AccessManager::UPDATE)) {
            return $response;
        }

        try {
            $tokenProvider->checkRequestToken($httpRequest);
        } catch (TokenAuthenticationException $exception) {
            return $this->errorPage($exception, Response::HTTP_FORBIDDEN);
        }

        $feed = GoogleshoppingxmlFeedQuery::create()->findOneById($feedId);

        if ($feed == null) {
            $this->pageNotFound();
        }

        try {
            $feedGenerator->generate($feed);
        } catch (FeedGenerationException) {
            // Already in the feed log, shown in the Log tab; the previous file is still served.
        }

        return $this->generateRedirectFromRoute(
            "admin.module.configure",
            array(),
            array(
                'module_code' => 'GoogleShoppingXml',
                'current_tab' => 'feeds'
            )
        );
    }
}
