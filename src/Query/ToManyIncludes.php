<?php

declare(strict_types=1);

namespace Spline\JsonApi\Query;

/**
 * What {@see ToManyIncludeLoader} found for a set of parent rows.
 *
 * `linkage` covers every to-many the resource exposes, so relationship
 * identifiers appear in every response regardless of `?include`. `included`
 * holds full resource objects only for the relationships that were asked for.
 *
 * @internal Part of {@see \Spline\JsonApi\JsonApiQueryBuilder}'s implementation.
 *
 * @author    Maarten Thiebou
 * @copyright SplinePhp
 * @license   https://opensource.org/licenses/MIT
 */
final class ToManyIncludes
{
    /**
     * @param array<string, array<array-key, list<array{type: string, id: string}>>> $linkage  relName => parentId => identifiers
     * @param array<string, array<array-key, list<array<string, mixed>>>>            $included relName => parentId => resource objects
     */
    public function __construct(
        private readonly array $linkage,
        private readonly array $included,
    ) {
    }

    public static function none(): self
    {
        return new self([], []);
    }

    /**
     * Add each item's to-many linkage under its `relationships`, keyed by the
     * item's own id. An item with no related rows gets an empty list, which
     * is how JSON:API says "none" for a to-many.
     *
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    public function attachTo(array $items): array
    {
        foreach ($items as &$item) {
            foreach ($this->linkage as $relName => $byParent) {
                $item['relationships'][$relName] = ['data' => $byParent[$item['id']] ?? []];
            }
        }
        unset($item);

        return $items;
    }

    /**
     * The included resource objects per relationship. The same record can
     * appear more than once, under several parents or relationships.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function resources(): array
    {
        return array_map(
            static fn (array $byParent): array => array_merge(...array_values($byParent)),
            $this->included,
        );
    }
}
