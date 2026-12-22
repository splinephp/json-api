<?php

declare(strict_types=1);

namespace Spline\JsonApi\Query;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\Mapping\ClassMetadata;

/**
 * The columns to read off the row of an included resource: its id, its
 * selectable fields, and the foreign keys its to-one linkage is made of.
 *
 * @internal Part of {@see \Spline\JsonApi\JsonApiQueryBuilder}'s implementation.
 *
 * @author    Maarten Thiebou
 * @copyright SplinePhp
 * @license   https://opensource.org/licenses/MIT
 */
final class IncludedColumns
{
    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * @param array<string, list<string>> $sparseFields
     * @param list<string>                $followed Relationships an include path continues through; their
     *                                              linkage is what connects the next resource
     *
     * @return list<string> Quoted column expressions, unqualified.
     */
    public function of(ResourceSchema $target, array $sparseFields, array $followed = []): array
    {
        $meta = $target->metadata();
        $parts = [$this->conn->quoteIdentifier('id')];

        foreach ($target->selectableFields($sparseFields) as $field) {
            $column = $target->columnName($field);
            if ($column !== 'id') {
                $parts[] = $this->conn->quoteIdentifier($column);
            }
        }

        foreach (array_unique([...$target->allowedRelationships(), ...$followed]) as $relationship) {
            if (!$meta->hasAssociation($relationship)) {
                continue;
            }

            $mapping = $meta->getAssociationMapping($relationship);

            if (($mapping['type'] & ClassMetadata::TO_ONE) && isset($mapping['joinColumns'])) {
                $foreignKey = $mapping['joinColumns'][0]['name'] ?? $relationship . '_id';
                $parts[] = $this->conn->quoteIdentifier($foreignKey)
                    . ' AS ' . $this->conn->quoteIdentifier("_rel_{$relationship}_id");
            }
        }

        return $parts;
    }
}
