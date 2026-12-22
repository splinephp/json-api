<?php

declare(strict_types=1);

namespace Spline\JsonApi\Query;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\Mapping\ClassMetadata;

/**
 * Fetches to-many related rows for a set of parent ids with one batched
 * IN-query per relationship, after the main query has run.
 *
 * Every OneToMany and ManyToMany the resource exposes is queried for its ids,
 * so relationship linkage appears whether or not it was included; only the
 * relationships named in `?include=` have their full fields read. A second
 * path segment (`comments.author`) is followed by {@see ToOneIncludeLoader}.
 *
 * @internal Part of {@see \Spline\JsonApi\JsonApiQueryBuilder}'s implementation.
 *
 * @author    Maarten Thiebou
 * @copyright SplinePhp
 * @license   https://opensource.org/licenses/MIT
 */
final class ToManyIncludeLoader
{
    public function __construct(
        private readonly Connection $conn,
        private readonly SchemaRegistry $schemas,
        private readonly ResourceSchema $root,
        private readonly IncludedColumns $columns,
        private readonly RowTransformer $transformer,
    ) {
    }

    /**
     * @param array<array-key, int|string|null> $parentIds
     * @param array<string, array<string, mixed>> $tree      See {@see IncludeTree::parse()}
     * @param array<string, list<string>>       $sparseFields
     */
    public function load(array $parentIds, array $tree, array $sparseFields): ToManyIncludes
    {
        if (empty($parentIds)) {
            return ToManyIncludes::none();
        }

        $rootMeta = $this->root->metadata();
        $linkage = [];
        $included = [];

        foreach ($this->root->allowedRelationships() as $segment) {
            if (!$rootMeta->hasAssociation($segment)) {
                continue;
            }

            $mapping = $rootMeta->getAssociationMapping($segment);

            // A to-one's linkage is on the row; ToOneIncludeLoader fetches it.
            if ($mapping['type'] & ClassMetadata::TO_ONE) {
                continue;
            }

            $manyToMany = $this->manyToManyJoin($mapping);

            // OneToMany needs the inverse side to know its foreign key;
            // ManyToMany carries its join table instead.
            $mappedBy = $mapping['mappedBy'] ?? null;

            if ($manyToMany === null && !$mappedBy) {
                continue;
            }

            $target = $this->schemas->of($mapping['targetEntity']);
            $targetMeta = $target->metadata();
            $targetKey = $target->resourceKey();

            if ($manyToMany === null) {
                $inverseMapping = $targetMeta->getAssociationMapping($mappedBy);
                $fkColumn = $inverseMapping['joinColumns'][0]['name'] ?? $mappedBy . '_id';
            } else {
                $fkColumn = $manyToMany['parentColumn'];
            }

            // Always need id; only fetch full fields when this rel is in ?include
            $isIncluded = isset($tree[$segment]);

            $selectParts = $isIncluded
                ? $this->columns->of($target, $sparseFields, array_keys($tree[$segment]))
                : [$this->conn->quoteIdentifier('id')];

            $sql = $this->sql($target->tableName(), $fkColumn, $manyToMany, $selectParts, count($parentIds));

            $bindings = [];
            foreach (array_values($parentIds) as $i => $pid) {
                $bindings['tm_' . $i] = $pid;
            }

            $rows = $this->conn->executeQuery($sql, $bindings)->fetchAllAssociative();

            foreach ($rows as $row) {
                $parentId = $row['__parent_id'];
                unset($row['__parent_id']);
                $linkage[$segment][$parentId][] = ['type' => $targetKey, 'id' => (string) $row['id']];
                if ($isIncluded) {
                    $included[$segment][$parentId][] = $this->transformer->included($row, $target);
                }
            }
        }

        return new ToManyIncludes($linkage, $included);
    }

    /**
     * @param array{joinTable: string, parentColumn: string, targetColumn: string}|null $manyToMany
     * @param list<string> $selectParts
     */
    private function sql(
        string $targetTable,
        string $fkColumn,
        ?array $manyToMany,
        array $selectParts,
        int $parentCount,
    ): string {
        $quotedFk = $this->conn->quoteIdentifier($fkColumn);
        $quotedTarget = $this->conn->quoteIdentifier($targetTable);

        // Qualify the target's own columns in every case: the ManyToMany join
        // table can otherwise make `id` ambiguous.
        // Each part is either `"col"` or `"col" AS alias`, and the table
        // prefix is correct for both since the alias trails the column.
        $qualified = array_map(
            static fn (string $part): string => $quotedTarget . '.' . $part,
            $selectParts
        );

        $placeholders = [];
        for ($i = 0; $i < $parentCount; $i++) {
            $placeholders[] = ':tm_' . $i;
        }

        if ($manyToMany === null) {
            // OneToMany: the foreign key lives on the target row itself.
            return sprintf(
                'SELECT %s, %s.%s AS __parent_id FROM %s WHERE %s.%s IN (%s)',
                implode(', ', $qualified),
                $quotedTarget,
                $quotedFk,
                $quotedTarget,
                $quotedTarget,
                $quotedFk,
                implode(', ', $placeholders)
            );
        }

        // ManyToMany: the owning row is reached through the join table,
        // which supplies the parent id.
        $joinTable = $this->conn->quoteIdentifier($manyToMany['joinTable']);
        $quotedTargetColumn = $this->conn->quoteIdentifier($manyToMany['targetColumn']);

        return sprintf(
            'SELECT %s, %s.%s AS __parent_id FROM %s INNER JOIN %s ON %s.%s = %s.id WHERE %s.%s IN (%s)',
            implode(', ', $qualified),
            $joinTable,
            $quotedFk,
            $quotedTarget,
            $joinTable,
            $joinTable,
            $quotedTargetColumn,
            $quotedTarget,
            $joinTable,
            $quotedFk,
            implode(', ', $placeholders)
        );
    }

    /**
     * Join-table coordinates for a ManyToMany association, or null when the
     * mapping is not ManyToMany.
     *
     * The join table is declared on the owning side only, so an inverse-side
     * mapping is resolved by reading it back off the target entity — and its
     * two columns then swap roles, because "parent" and "target" are relative
     * to the side being queried.
     *
     * Accepts whatever getAssociationMapping() returns — an array on older
     * Doctrine, an ArrayAccess mapping object on ORM 3 — and only ever reads
     * it by key, as the rest of this namespace does.
     *
     * @param array<string, mixed>|\ArrayAccess<string, mixed> $mapping
     *
     * @return array{joinTable: string, parentColumn: string, targetColumn: string}|null
     */
    private function manyToManyJoin(array|\ArrayAccess $mapping): ?array
    {
        if (!($mapping['type'] & ClassMetadata::MANY_TO_MANY)) {
            return null;
        }

        if (isset($mapping['joinTable'])) {
            $joinTable = $mapping['joinTable'];

            return [
                'joinTable'    => $joinTable['name'],
                'parentColumn' => $joinTable['joinColumns'][0]['name'],
                'targetColumn' => $joinTable['inverseJoinColumns'][0]['name'],
            ];
        }

        $mappedBy = $mapping['mappedBy'] ?? null;

        if ($mappedBy === null) {
            return null;
        }

        $targetMeta = $this->schemas->of($mapping['targetEntity'])->metadata();

        if (!$targetMeta->hasAssociation($mappedBy)) {
            return null;
        }

        $owning = $targetMeta->getAssociationMapping($mappedBy);

        if (!isset($owning['joinTable'])) {
            return null;
        }

        $joinTable = $owning['joinTable'];

        return [
            'joinTable'    => $joinTable['name'],
            // Mirrored: from this side, the owning side's inverse column is
            // the one holding our parent ids.
            'parentColumn' => $joinTable['inverseJoinColumns'][0]['name'],
            'targetColumn' => $joinTable['joinColumns'][0]['name'],
        ];
    }
}
