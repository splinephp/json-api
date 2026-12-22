<?php

declare(strict_types=1);

namespace Spline\JsonApi\Query;

use Doctrine\ORM\Mapping\ClassMetadata;
use Spline\JsonApi\Exception\InclusionUnrecognized;

/**
 * Checks `?include=` paths and turns them into a tree of relationship names.
 *
 * `['author', 'comments.author']` becomes
 * `['author' => [], 'comments' => ['author' => []]]`.
 *
 * The specification wants a 400 for a path the server cannot follow, so every
 * path is checked before anything is queried, whether or not there are rows.
 *
 * @internal Part of {@see \Spline\JsonApi\JsonApiQueryBuilder}'s implementation.
 *
 * @author    Maarten Thiebou
 * @copyright SplinePhp
 * @license   https://opensource.org/licenses/MIT
 */
final class IncludeTree
{
    /**
     * @param list<string> $paths
     *
     * @return array<string, array<string, mixed>>
     *
     * @throws InclusionUnrecognized
     */
    public static function parse(array $paths, ResourceSchema $root, SchemaRegistry $schemas): array
    {
        /** @var array<string, array<string, mixed>> $tree */
        $tree = [];

        foreach ($paths as $path) {
            $schema = $root;
            $branch = &$tree;
            $belowToMany = 0;

            foreach (explode('.', $path) as $depth => $segment) {
                if ($belowToMany > 1) {
                    throw new InclusionUnrecognized(
                        $path,
                        "Include path $path nests too deeply; only one level "
                        . 'of nesting (rel.toOneRel) is supported below a to-many.',
                    );
                }

                if (!$schema->exposesRelationship($segment)) {
                    throw new InclusionUnrecognized($path, "Unknown include: $segment in path $path");
                }

                $mapping = $schema->metadata()->getAssociationMapping($segment);
                $toOne = (bool) ($mapping['type'] & ClassMetadata::TO_ONE);

                // A to-many below another resource would need its own batched
                // query per parent set; refusing beats returning nothing.
                if (!$toOne && $depth > 0) {
                    throw new InclusionUnrecognized(
                        $path,
                        "$segment in include path $path is not a to-one relationship; "
                        . 'only to-one nesting is supported.',
                    );
                }

                if ($toOne && !isset($mapping['joinColumns'][0])) {
                    throw new InclusionUnrecognized(
                        $path,
                        "$segment in include path $path is the inverse side of a one-to-one, which cannot be included.",
                    );
                }

                if (!$toOne || $belowToMany > 0) {
                    $belowToMany++;
                }

                $branch[$segment] ??= [];
                $branch = &$branch[$segment];
                $schema = $schemas->of($mapping['targetEntity']);
            }

            unset($branch);
        }

        return $tree;
    }
}
