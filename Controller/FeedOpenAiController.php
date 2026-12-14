<?php

declare(strict_types=1);

namespace GoogleShoppingXml\Controller;

use GoogleShoppingXml\Feed\FeedGenerator;
use GoogleShoppingXml\Model\GoogleshoppingxmlFeedQuery;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Thelia\Controller\Front\BaseFrontController;

/**
 * Serves the OpenAI product file of a feed, streamed from the disk. The path comes from the id of the feed only.
 */
class FeedOpenAiController extends BaseFrontController
{
    public function getFeedOpenAiAction(int|string $feedId): BinaryFileResponse
    {
        $feedId = (int) $feedId;
        $feed = GoogleshoppingxmlFeedQuery::create()->findOneById($feedId);

        if (null === $feed || !$feed->getOpenaiEnabled()) {
            $this->pageNotFound();
        }

        $path = FeedGenerator::openAiPathOf($feedId);
        if (!is_file($path)) {
            $this->pageNotFound();
        }

        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', 'application/jsonl; charset=utf-8');

        return $response;
    }
}
