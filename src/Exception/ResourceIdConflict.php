<?php

declare(strict_types=1);

namespace Spline\JsonApi\Exception;

/**
 * The body of an update names another `id` than the endpoint's, or none.
 *
 * JSON:API requires the member on every `PATCH` and reserves `409 Conflict`
 * for one that does not match: the body addresses a different resource than
 * the URL.
 *
 * @author    Maarten Thiebou
 * @copyright SplinePhp
 * @license   https://opensource.org/licenses/MIT
 */
class ResourceIdConflict extends AbstractJsonApiException
{
    public function __construct(
        private readonly string $expectedId,
        private readonly ?string $actualId,
    ) {
        parent::__construct(
            $actualId === null
                ? 'The resource object of an update must have an "id" member'
                : sprintf('Expected resource id "%s", got "%s"', $expectedId, $actualId),
            409,
            'RESOURCE_ID_CONFLICT',
            // A pointer has to name something the document contains.
            ['pointer' => $actualId === null ? '/data' : '/data/id'],
        );
    }

    public function getExpectedId(): string
    {
        return $this->expectedId;
    }

    public function getActualId(): ?string
    {
        return $this->actualId;
    }

    protected function title(): string
    {
        return 'The resource id conflicts with the endpoint';
    }
}
