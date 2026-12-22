# Reference: Request → Query

Namespace: `Spline\JsonApi`

## JsonApiUrlParser

Turns a PSR-7 request into a validated `JsonApiQueryParams`, using the resource config's `fields` / `relationships` as allow-lists.

```php
public function __construct(array $config, bool $rejectUnknownQueryParams = true, array $customQueryParams = self::CUSTOM_QUERY_PARAMS, int $maxPageSize = 100)
public function parse(ServerRequestInterface $request, string $entityClass): JsonApiQueryParams
```

`parse()` reads `fields[type]`, `filter`, `include`, `sort`, `page[number]` / `page[size]`, `groupBy`, and the route attribute `id`. It throws `InvalidArgumentException` if `$entityClass` is not in the config.

What a client sends is checked as the specification requires:

- An `include` whose first segment is not in `relationships` throws `InclusionUnrecognized` (400). The query builder checks the rest of a dotted path.
- A `sort` or `groupBy` field outside `fields` throws `QueryParamMalformed` (400). A sort field may be snake_case (`?sort=published_at` matches `publishedAt`); a `groupBy` field may not.
- Any other parameter throws `QueryParamMalformed` (400), `having` among them, since that would be SQL text from the client. Pass `rejectUnknownQueryParams: false` to tolerate them, or name your own in `$customQueryParams`.
- A `page[size]` above `$maxPageSize` is reduced to it.

The specification leaves filtering to the server. Filter keys outside `fields` are dropped, and only known operators survive: the standard set (`eq`, `neq`, `not`, `gt`, `gte`, `lt`, `lte`, `like`, `in`, `null`, `not_null`) plus the `DateFilter` range operators (`after`, `before`, `strictly_after`, `strictly_before`).

## JsonApiQueryParams

A plain value object; every property is public and writable.

```php
public function __construct(
    public array $fields = [],
    public array $filter = [],
    public array $include = [],
    public array $sort = [],
    public array $page = ['number' => 1, 'size' => 10],
    public array $group = [],
    public array $having = ['query' => '', 'bindings' => []],
    public ?string $id = null,
)
```

You can mutate it after parsing, e.g. `$params->id = '123';` before a `show`.

## JsonApiQueryBuilder

`final class`. Built per request for a single resource class; runs queries through Doctrine DBAL.

```php
public function __construct(
    array $config,
    EntityManagerInterface $em,
    Connection $conn,
    string $resourceClass,                 // readonly
    ?FilterRegistry $filterRegistry = null,
)

public ?string $id = null;
```

### Building the query

```php
public function applyParams(JsonApiQueryParams $params): self
public function fields(array $fields): self                          // ['type' => ['col', ...]]; narrows included resources too
public function filter(array $filters): self
public function sort(array $sort): self                              // ['field' => 'ASC'] or ['-field']
public function include(array $includes): self                       // 'rel' or 'rel.toOneRel'
public function page(int $number, int $size): self
public function withoutPagination(): self                            // emit no LIMIT at all
public function group(string $field): self
public function having(string $condition, array $bindings = []): self
```

### Operation & data

```php
public function operation(string $operation): self   // index|show|create|update|delete
public function withId(string $id): self
public function withData(array $data): self
public function withTotalCount(): self
public function scope(array $scope): self              // row-level containment, enforced on every operation
public function debug(): self                          // return query + bindings instead of executing
```

`scope()` restricts every operation to the rows matching its constraints — keys are field or to-one relationship names, values a scalar, `null`, or a non-empty list. It survives `get()`'s internal reset. See [Query builder › Row-level scoping](../query-builder.md#row-level-scoping).

### Execution

```php
public function get(): array
```

Return shape depends on the operation:

| Operation | Shape |
|-----------|-------|
| `index` | `['data' => [...rows...], 'included' => [...]]`, plus `'total' => int` when `withTotalCount()` was called |
| `show` | `['data' => row, 'included' => [...]]`; `['data' => null]` when the id matched nothing (or the scope excluded it) |
| `delete` | `['status' => 'deleted', 'id' => ...]`; `['data' => null]` when nothing matched — a missing id and an out-of-scope one are deliberately indistinguishable |
| any, after `debug()` | `['query' => string, 'bindings' => array]` |

`included` is always present on `index` and `show` (empty when nothing was included); a response should carry it only when the request had an `include`. Each row is `['id' => ..., 'attributes' => [...], 'relationships' => [...]]`; `relationships` carries linkage for every configured to-many whether or not it was included, and for any to-one whose foreign key was selected.

**Pagination is unconditional.** Without `page()` the builder uses its own default of size 25 — note `JsonApiQueryParams` defaults to 10 instead, so a query built from a parsed request and one built by hand paginate differently. `withoutPagination()` is the only way to get every row.

**Includes** are fetched after the main query, one batched `WHERE … IN (…)` per path segment, so they never multiply rows or distort `LIMIT`. Every related record is a resource object under `included`, once per `type` and `id`. Paths continue through to-one relationships, one level at most below a to-many; anything else throws `InclusionUnrecognized` (400) before a query runs.

`withTotalCount()` counts with `COUNT(DISTINCT id)`, so a join you added yourself cannot inflate the total.

### Aggregates

```php
public function count(): int
public function max(string $column): float
public function min(string $column): float
public function sum(string $column): float
public function avg(string $column): float
```

Aggregates ignore pagination — they run the built query with its limit and offset stripped. All four of `max`/`min`/`sum`/`avg` cast to `float`, so they are meaningful only over numeric columns: a `max()` over a date or string column returns `0.0` rather than the value.

### Inspection

```php
public function toSql(): string                       // throws on an invalid field/relationship/operation
public function getQueryBuilder(): QueryBuilder        // Doctrine\DBAL\Query\QueryBuilder
public function expr(): ExpressionBuilder
public function buildUri(): string
```

`buildUri()` reconstructs the JSON:API query string. It omits pagination when the query is on page 1 at the builder's default size, and after `withoutPagination()` — there is no JSON:API parameter meaning "no limit", so the round-trip is lossy in that one case.

### Example

```php
$result = (new JsonApiQueryBuilder($config, $em, $em->getConnection(), Article::class, $registry))
    ->applyParams($parser->parse($request, Article::class))
    ->operation('index')
    ->withTotalCount()
    ->get();
```
