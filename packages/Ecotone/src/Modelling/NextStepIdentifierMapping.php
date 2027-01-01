<?php

declare(strict_types=1);

namespace Ecotone\Modelling;

use function count;

use Ecotone\Api\ErrorCode\ModellingErrorCode;

use function implode;
use function sprintf;

/**
 * licence Apache-2.0
 */
final readonly class NextStepIdentifierMapping
{
    public function __construct(
        private string $handler,
        private string $mappingName,
        private string $aggregateClassName,
    ) {
    }

    /**
     * @param string[] $missingIdentifiers
     */
    public function missingIdentifiers(string $aggregateCalledBefore, array $missingIdentifiers): NoCorrectIdentifierDefinedException
    {
        return NoCorrectIdentifierDefinedException::create(sprintf(
            'Handler %s declares %s, and for this message `%s` %s no value. The step before called aggregate %s, and its identifier is not taken for %s. '
            . 'Let %2$s give a value, for example from a header, or remove it from the handler to take the identifier of %5$s on purpose.',
            $this->handler,
            $this->mappingName,
            implode('`, `', $missingIdentifiers),
            count($missingIdentifiers) === 1 ? 'has' : 'have',
            $aggregateCalledBefore,
            $this->aggregateClassName,
        ), ModellingErrorCode::NextStepMappingGivesNoIdentifier);
    }
}
