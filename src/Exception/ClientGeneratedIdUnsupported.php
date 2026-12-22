<?php

declare(strict_types=1);

namespace Spline\JsonApi\Exception;

/**
 * A create request chose its own `id` on an endpoint that assigns them.
 *
 * Ignoring the id would leave the client holding one that names nothing, so
 * JSON:API requires a `403 Forbidden`.
 *
 * @author    Maarten Thiebou
 * @copyright SplinePhp
 * @license   https://opensource.org/licenses/MIT
 */
class ClientGeneratedIdUnsupported extends AbstractJsonApiException
{
    public function __construct(private readonly string $id)
    {
        parent::__construct(
            'This endpoint assigns ids itself; send the resource without one.',
            403,
            'CLIENT_GENERATED_ID_UNSUPPORTED',
            ['pointer' => '/data/id'],
        );
    }

    public function getId(): string
    {
        return $this->id;
    }

    protected function title(): string
    {
        return 'Client-generated ids are not supported';
    }
}
