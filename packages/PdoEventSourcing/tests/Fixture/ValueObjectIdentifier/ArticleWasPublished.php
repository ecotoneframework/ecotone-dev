<?php

namespace Test\Ecotone\EventSourcing\Fixture\ValueObjectIdentifier;

use Symfony\Component\Uid\Uuid;

/**
 * licence Apache-2.0
 */
class ArticleWasPublished
{
    public function __construct(public Uuid $articleId, public string $content)
    {
    }
}
