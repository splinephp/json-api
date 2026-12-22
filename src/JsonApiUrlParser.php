<?php

declare(strict_types = 1);

namespace Spline\JsonApi;

use InvalidArgumentException;
use Spline\JsonApi\Exception\InclusionUnrecognized;
use Spline\JsonApi\Exception\QueryParamMalformed;
use Psr\Http\Message\ServerRequestInterface;

/**
 * @author    Maarten Thiebou
 * @copyright SplinePhp
 * @license   https://opensource.org/licenses/MIT
 */
class JsonApiUrlParser
{
    /**
     * The query parameter families the specification defines.
     */
    public const SPEC_QUERY_PARAMS = ['fields', 'filter', 'include', 'page', 'sort'];

    /**
     * The parameters this library adds beyond the specification.
     *
     * `having` is deliberately not one of them. A HAVING condition is SQL
     * text, so taking it from a URL would let a client write part of the
     * query: a subselect there reads any table, past every scope.
     *
     * The capital in `groupBy` is required: the specification keeps names of
     * only `a-z` for itself.
     */
    public const CUSTOM_QUERY_PARAMS = ['groupBy'];

    /** @var list<string> */
    private readonly array $knownQueryParams;

    /**
     * @param array<string, mixed> $config
     * @param bool                 $rejectUnknownQueryParams Throw a 400 for a query parameter the
     *                                                       server does not process, as JSON:API
     *                                                       requires. Turn it off to tolerate
     *                                                       analytics or cache-busting parameters.
     * @param list<string>         $customQueryParams        Parameters to accept besides the
     *                                                       specification's, when rejecting unknown
     *                                                       ones. Defaults to this library's own.
     * @param int                  $maxPageSize              The largest `page[size]` a client gets; a
     *                                                       larger one is reduced to it.
     */
    public function __construct(
        private readonly array $config,
        private readonly bool $rejectUnknownQueryParams = true,
        array $customQueryParams = self::CUSTOM_QUERY_PARAMS,
        private readonly int $maxPageSize = 100,
    ) {
        $this->knownQueryParams = [...self::SPEC_QUERY_PARAMS, ...$customQueryParams];
    }

    public function parse(ServerRequestInterface $request, string $entityClass): JsonApiQueryParams
    {
        if (!isset($this->config[$entityClass])) {
            throw new InvalidArgumentException("Entity class $entityClass not found in configuration");
        }

        $queryParams = $request->getQueryParams();

        if ($this->rejectUnknownQueryParams) {
            $this->rejectUnknown($queryParams);
        }
        $resourceKey = $this->config[$entityClass]['resource_key'];
        $allowedFields = $this->config[$entityClass]['fields'] ?? [];
        $allowedRelationships = $this->relationshipNames($this->config[$entityClass]);

        // Parse fields — one sparse fieldset per resource type, each narrowed
        // by that type's own allow-list. Types no resource is configured for
        // are ignored; a fieldset that is not a string is a client error.
        $sparseFields = [];
        if (isset($queryParams['fields'])) {
            if (!is_array($queryParams['fields'])) {
                throw new QueryParamMalformed('fields', 'fields must be keyed by resource type, as fields[type]=a,b');
            }
            foreach ($queryParams['fields'] as $type => $list) {
                $typeConfig = $this->configFor((string) $type);
                if ($typeConfig === null) {
                    continue;
                }
                // Fields are attributes and relationships. The list is kept
                // when empty: `fields[posts]=` asks for no fields at all.
                $typeFields = [...($typeConfig['fields'] ?? []), ...$this->relationshipNames($typeConfig)];
                $sparseFields[(string) $type] = array_values(array_intersect(
                    $this->scalarList("fields[$type]", $list),
                    $typeFields,
                ));
            }
        }
        $fields = $sparseFields[$resourceKey] ?? [];

        // Parse filter with improved validation
        $filter = [];
        if (isset($queryParams['filter']) && is_array($queryParams['filter'])) {
            $filter = $this->parseFilters($queryParams['filter'], $allowedFields);
        }

        // Parse include
        $include = [];
        if (isset($queryParams['include'])) {
            foreach ($this->scalarList('include', $queryParams['include']) as $path) {
                if ($path === '') {
                    continue;
                }
                // The query builder checks the rest of a dotted path, against
                // the resources it passes through.
                if (!in_array(explode('.', $path)[0], $allowedRelationships, true)) {
                    throw new InclusionUnrecognized($path, "Unknown include: $path");
                }
                $include[] = $path;
            }
        }

        // Parse sort
        $sort = [];
        if (isset($queryParams['sort'])) {
            $sortFields = $this->scalarList('sort', $queryParams['sort']);
            foreach ($sortFields as $field) {
                if (empty($field)) {
                    continue;
                }
                $hasDescPrefix = str_starts_with($field, '-');
                $fieldName = ltrim($field, '-');
                // Convert snake_case to camelCase for validation
                $camelFieldName = $this->snakeToCamel($fieldName);
                if (!in_array($camelFieldName, $allowedFields, true)) {
                    throw new QueryParamMalformed('sort', "Sorting by '$fieldName' is not supported.");
                }
                // Store the camelCase version with prefix if needed
                $sort[] = $hasDescPrefix ? '-' . $camelFieldName : $camelFieldName;
            }
        }

        // Parse page
        $page = ['number' => 1, 'size' => 10];
        if (isset($queryParams['page']['number']) && is_numeric($queryParams['page']['number'])) {
            $page['number'] = max(1, (int)$queryParams['page']['number']);
        }
        if (isset($queryParams['page']['size']) && is_numeric($queryParams['page']['size'])) {
            $page['size'] = min($this->maxPageSize, max(1, (int)$queryParams['page']['size']));
        }

        // Parse groupBy (custom)
        $group = [];
        if (isset($queryParams['groupBy'])) {
            foreach ($this->scalarList('groupBy', $queryParams['groupBy']) as $field) {
                if (!in_array($field, $allowedFields, true)) {
                    throw new QueryParamMalformed('groupBy', "Grouping by '$field' is not supported.");
                }
                $group[] = $field;
            }
        }

        // Parse id from route parameters (if available)
        $id = $request->getAttribute('id');

        return new JsonApiQueryParams(
            fields: $fields,
            filter: $filter,
            include: $include,
            sort: $sort,
            page: $page,
            group: $group,
            id: $id,
            sparseFields: $sparseFields,
        );
    }

    /**
     * Refuse a query parameter this server does not process.
     *
     * JSON:API 1.1: "If a server encounters a query parameter that does not
     * follow the naming conventions above, or the server does not know how
     * to process it as a query parameter from this specification, it MUST
     * return 400 Bad Request." The naming convention — an implementation's
     * own parameter must contain a character outside `a-z` — exists so that
     * such parameters can never collide with a future specification family;
     * a server that processes none of them has nothing to distinguish and
     * rejects them all.
     *
     * @param array<array-key, mixed> $queryParams
     */
    private function rejectUnknown(array $queryParams): void
    {
        foreach (array_keys($queryParams) as $name) {
            $name = (string) $name;
            if (!in_array($name, $this->knownQueryParams, true)) {
                throw new QueryParamMalformed(
                    $name,
                    "'$name' is not a query parameter this endpoint processes.",
                );
            }
        }
    }

    /**
     * Split a comma-separated query value into trimmed members.
     *
     * `include[]=author` or `fields[posts][]=title` arrives as an array, which
     * `explode()` would reject with a TypeError. That is a malformed request,
     * so it is reported as one — with the parameter named — rather than as a
     * server error.
     *
     * @return list<string>
     */
    private function scalarList(string $param, mixed $value): array
    {
        if (!is_string($value)) {
            throw new QueryParamMalformed($param, "$param must be a comma-separated string");
        }

        return array_map('trim', explode(',', $value));
    }

    /**
     * The relationships a resource exposes, from either accepted shape:
     * `['author']` or `['author' => [...]]`.
     *
     * @param array<string, mixed> $config
     *
     * @return list<string>
     */
    private function relationshipNames(array $config): array
    {
        $relationships = $config['relationships'] ?? [];

        return array_map(strval(...), array_is_list($relationships) ? $relationships : array_keys($relationships));
    }

    /**
     * The configuration of the resource served under a JSON:API type.
     *
     * @return array<string, mixed>|null
     */
    private function configFor(string $resourceKey): ?array
    {
        foreach ($this->config as $entityConfig) {
            if (($entityConfig['resource_key'] ?? null) === $resourceKey) {
                return $entityConfig;
            }
        }

        return null;
    }

    /**
     * Parse and validate filters
     *
     * Handles both simple and complex filter formats:
     * - filter[field]=value
     * - filter[field][operator]=value
     * - filter[field]=value1&filter[field]=value2 (converted to 'in' operator)
     *
     * @param array<array-key, mixed> $filters Raw filter array from query params
     * @param list<string> $allowedFields List of allowed field names
     * @return array<string, mixed> Validated filter array
     */
    private function parseFilters(array $filters, array $allowedFields): array
    {
        $validatedFilters = [];

        foreach ($filters as $key => $value) {
            // Skip non-string keys (malformed filters)
            if (!is_string($key)) {
                continue;
            }

            // Skip fields that are not in the allowed list
            if (!in_array($key, $allowedFields, true)) {
                continue;
            }

            // Handle array values
            if (is_array($value)) {
                // Check if this is an indexed array (numeric keys) - typical for GET_MANY requests
                // e.g., filter[id]=1&filter[id]=2&filter[id]=3 becomes ['id' => [0 => '1', 1 => '2', 2 => '3']]
                if (array_is_list($value)) {
                    // Convert to 'in' operator format for compatibility with ra-jsonapi-client
                    $validatedFilters[$key] = ['in' => $value];
                } else {
                    // Array with string keys (operators like gte, lte, in, etc.)
                    $validOperators = $this->validateOperators($value);
                    if (!empty($validOperators)) {
                        $validatedFilters[$key] = $validOperators;
                    }
                }
            } else {
                // Simple equality filter
                $validatedFilters[$key] = $value;
            }
        }

        return $validatedFilters;
    }

    /**
     * Validate and clean operator arrays
     *
     * @param array<array-key, mixed> $operators Array of operators and values
     * @return array<string, mixed> Validated operators
     */
    private function validateOperators(array $operators): array
    {
        $validOperators = [];
        $allowedOperators = [
            'eq', 'neq', 'not', 'gt', 'gte', 'lt', 'lte', 'like', 'in', 'null', 'not_null',
            // DateFilter range operators — kept so filter[field][after]=… survives parsing
            // and reaches DateFilter (which only understands these, not gte/lte).
            'after', 'before', 'strictly_after', 'strictly_before',
            // RangeFilter and ExistsFilter. Without these the filters work when
            // a builder is driven by hand but silently do nothing behind a
            // parsed request, which is the failure that is hardest to notice.
            'between', 'exists',
        ];

        foreach ($operators as $operator => $value) {
            // Skip non-string operator keys
            if (!is_string($operator)) {
                continue;
            }

            // Only allow known operators
            if (!in_array($operator, $allowedOperators, true)) {
                continue;
            }

            // Special handling for 'in' operator - ensure it's an array
            if ($operator === 'in') {
                if (is_string($value)) {
                    // Convert comma-separated string to array
                    $validOperators[$operator] = array_map('trim', explode(',', $value));
                } elseif (is_array($value)) {
                    $validOperators[$operator] = array_values($value);
                } else {
                    $validOperators[$operator] = [$value];
                }
            } else {
                $validOperators[$operator] = $value;
            }
        }

        return $validOperators;
    }

    /**
     * Convert snake_case to camelCase
     */
    private function snakeToCamel(string $string): string
    {
        return lcfirst(str_replace('_', '', ucwords($string, '_')));
    }
}