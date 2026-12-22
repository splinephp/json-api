<?php

declare(strict_types=1);

namespace Spline\JsonApi\Query;

use Doctrine\DBAL\Connection;

/**
 * Fetches the to-one resources named in `?include=`, after the resources that
 * point at them, with one batched IN-query per path segment.
 *
 * They come back as resources of their own rather than as columns on the
 * parent: JSON:API puts every included resource under `included`, once,
 * however many parents share it.
 *
 * @internal Part of {@see \Spline\JsonApi\JsonApiQueryBuilder}'s implementation.
 *
 * @author    Maarten Thiebou
 * @copyright SplinePhp
 * @license   https://opensource.org/licenses/MIT
 */
final class ToOneIncludeLoader
{
    public function __construct(
        private readonly Connection $conn,
        private readonly SchemaRegistry $schemas,
        private readonly IncludedColumns $columns,
        private readonly RowTransformer $transformer,
    ) {
    }

    /**
     * Follow the to-one branches of an include tree from a set of resources.
     *
     * @param list<array<string, mixed>>          $resources    Resource objects of $schema, with linkage
     * @param array<string, array<string, mixed>> $tree         See {@see IncludeTree::parse()}
     * @param array<string, list<string>>         $sparseFields
     *
     * @return list<array<string, mixed>> Resource objects; the same one can appear more than once
     */
    public function load(array $resources, ResourceSchema $schema, array $tree, array $sparseFields): array
    {
        $found = [];

        foreach ($tree as $relationship => $branch) {
            $mapping = $schema->metadata()->getAssociationMapping($relationship);

            // To-many branches belong to ToManyIncludeLoader.
            if (!isset($mapping['joinColumns'][0])) {
                continue;
            }

            $ids = [];
            foreach ($resources as $resource) {
                $id = $resource['relationships'][$relationship]['data']['id'] ?? null;
                if ($id !== null) {
                    $ids[$id] = $id;
                }
            }

            if ($ids === []) {
                continue;
            }

            $target = $this->schemas->of($mapping['targetEntity']);
            $rows = $this->conn->createQueryBuilder()
                ->select(...$this->columns->of($target, $sparseFields, array_keys($branch)))
                ->from($this->conn->quoteIdentifier($target->tableName()));

            $placeholders = [];
            foreach (array_values($ids) as $i => $id) {
                $placeholders[] = ":to_$i";
                $rows->setParameter("to_$i", $id);
            }

            $referenced = $mapping['joinColumns'][0]['referencedColumnName'] ?? 'id';
            $rows->where($this->conn->quoteIdentifier($referenced) . ' IN (' . implode(', ', $placeholders) . ')');

            $related = array_map(
                fn (array $row): array => $this->transformer->included($row, $target),
                $rows->executeQuery()->fetchAllAssociative(),
            );

            $found = [...$found, ...$related, ...$this->load($related, $target, $branch, $sparseFields)];
        }

        return $found;
    }
}
