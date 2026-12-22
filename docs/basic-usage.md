# Basic Usage

This guide demonstrates the fundamental usage patterns of the Spline JSON:API library through practical examples.

## How a request flows

There is no single "do everything" call. A request flows through four steps:

1. **Parse** the request into `JsonApiQueryParams` with `JsonApiUrlParser::parse()`.
2. **Build and run** the query with `JsonApiQueryBuilder` — `applyParams()`, then `operation()`, then `get()`.
3. **Assemble** a `JsonApiDocument` from `ResourceObject`s.
4. **Emit** the document as JSON.

The [`JsonApiController`](https://github.com/splinephp/json-api) test fixture wires all four together for every operation; the snippets below show each step on its own.

## Quick start

```php
<?php

use App\Entity\Article;
use Spline\JsonApi\Document\JsonApiDocument;
use Spline\JsonApi\Document\ResourceObject;
use Spline\JsonApi\Exception\JsonApiExceptionInterface;
use Spline\JsonApi\Filter\FilterRegistry;
use Spline\JsonApi\Filter\JsonApiFilterHandler;
use Spline\JsonApi\JsonApiConfigurator;
use Spline\JsonApi\JsonApiQueryBuilder;
use Spline\JsonApi\JsonApiUrlParser;
use Nyholm\Psr7\ServerRequestFactory;

// Your Doctrine EntityManager
$entityManager = /* your entity manager */;

// 1. Build the config
$configurator = new JsonApiConfigurator();
$configurator->resource(Article::class)
    ->key('articles')
    ->fields(['id', 'title', 'content', 'publishedAt'])
    ->relationships(['author', 'comments'])
    ->operations([
        'index'  => true, 'show'   => true, 'create' => true,
        'update' => true, 'delete' => true,
    ]);
$config = $configurator->buildConfig();

// A filter registry (here, the default handler for every entity)
$registry = new FilterRegistry();
foreach (array_keys($config) as $entityClass) {
    $registry->register($entityClass, new JsonApiFilterHandler());
}

// 2. Parse the request
$request = ServerRequestFactory::fromGlobals();
$params  = (new JsonApiUrlParser($config))->parse($request, Article::class);

// 3. Build and run the query
try {
    $result = (new JsonApiQueryBuilder(
        $config,
        $entityManager,
        $entityManager->getConnection(),
        Article::class,
        $registry,
    ))
        ->applyParams($params)
        ->operation('index')
        ->withTotalCount()
        ->get();

    // 4. Assemble and emit the document
    $toResource = fn (string $type, array $row) => (new ResourceObject($type, (string) $row['id']))
        ->setAttributes($row['attributes'] ?? [])
        // Every configured to-many carries linkage whether or not it was
        // included, so dropping this loses the article's author and comments.
        ->setRelationships($row['relationships'] ?? []);

    $document = new JsonApiDocument();
    $document->setData(array_map(
        fn (array $row) => $toResource('articles', $row),
        $result['data'],
    ));

    // Included resources sit beside `data`, each carrying its own `type`.
    // A request with `include` gets the member even when it is empty.
    // setIncluded() requires setData() to have run first.
    if ($params->include !== []) {
        $document->setIncluded(array_map(
            fn (array $row) => $toResource($row['type'], $row),
            $result['included'],
        ));
    }

    $document->setMeta(['total' => $result['total'] ?? 0]);

    header('Content-Type: application/vnd.api+json');
    echo json_encode($document->toArray());
} catch (JsonApiExceptionInterface $e) {
    // Every failure knows its own status, code and source.
    http_response_code($e->getStatus());
    header('Content-Type: application/vnd.api+json');
    echo json_encode((new JsonApiDocument())->setErrors([$e->toErrorObject()])->toArray());
}
```

## Core operations

Each operation differs only in the `operation()` you set, the id/data you supply, and how you build the response document. The query builder constructor is the same five arguments every time — abbreviated as `$builder = new JsonApiQueryBuilder($config, $em, $em->getConnection(), Article::class, $registry)` below.

### Index — `GET /articles`

```php
$params = $parser->parse($request, Article::class);

$result = $builder
    ->applyParams($params)   // filter, sort, include, page, sparse fields
    ->operation('index')
    ->withTotalCount()
    ->get();
// $result = ['total' => int, 'data' => [...rows...], 'included' => [...]]
// `included` is always present (empty without ?include=); `total` only with
// withTotalCount(). Each row is ['id' => .., 'attributes' => [..],
// 'relationships' => [..]] — relationships appear for every configured
// to-many even when nothing was included.
```

### Show — `GET /articles/123`

```php
$params = $parser->parse($request, Article::class);
$params->id = '123';   // or arrives via the route attribute "id"

$result = $builder
    ->applyParams($params)
    ->operation('show')
    ->get();
// $result = ['data' => {row}, 'included' => [...]]
// `data` is the resource itself, not a one-item list. A missing record gives
// ['data' => null], which the caller answers with a 404.
```

### Create — `POST /articles`

Mutations go through `InputNormalizer`, which accepts both JSON:API and plain-JSON bodies. You then populate and persist the entity yourself (validate with Symfony Validator):

```php
use Spline\JsonApi\InputNormalizer;

$payload    = json_decode((string) $request->getBody(), true);
$normalizer = new InputNormalizer();
// allowClientId: false answers a client-generated id with the 403 JSON:API asks for.
$normalized = $normalizer->normalize($payload, $request->getHeaderLine('Content-Type'), 'articles', allowClientId: false);
$data       = $normalizer->mergeData($normalized);   // flat [field => value]

$article = new Article();
// ... set fields from $data, persist, flush ...
```

### Update — `PATCH /articles/123`

Load the entity, normalize the body with `expectedId: '123'` — a JSON:API body must repeat the id, and another one is a 409 — apply the changed fields, then `flush()`.

### Delete — `DELETE /articles/123`

Load the entity and `remove()` it (or call your own `softDelete()`), then return an empty `204` via `ResponseFactory::empty(204)`.

> The library deliberately does **not** hide persistence behind a magic `buildFromRequest()` call. Reads go through the query builder; writes are ordinary Doctrine `persist`/`flush` after normalizing the payload. See the `JsonApiController` fixture for a complete, copy-pasteable implementation of all five operations plus `related`.

## Working with query parameters

`JsonApiUrlParser::parse()` reads these parameters from the request and validates them against the resource's `fields` / `relationships` allow-lists. A sort field or include outside them, or a parameter it does not know, is a 400.

### Filtering

```php
// Simple equality — GET /articles?filter[status]=published
['filter' => ['status' => 'published']]

// Multiple fields — GET /articles?filter[status]=published&filter[author]=john
['filter' => ['status' => 'published', 'author' => 'john']]

// Operators — GET /articles?filter[publishedAt][gte]=2023-01-01&filter[publishedAt][lt]=2024-01-01
['filter' => ['publishedAt' => ['gte' => '2023-01-01', 'lt' => '2024-01-01']]]

// IN — GET /articles?filter[status][in]=published,draft  (or repeated filter[status][]=)
['filter' => ['status' => ['published', 'draft']]]   // a list array is normalized to ['in' => [...]]
```

Supported operators: `eq`, `neq`/`not`, `gt`, `gte`, `lt`, `lte`, `like`, `in`, `null`, `not_null`. Filters on fields not in the `fields` allow-list are dropped.

### Sorting

```php
['sort' => 'title']                    // GET /articles?sort=title          (ascending)
['sort' => '-publishedAt']             // GET /articles?sort=-publishedAt   (descending)
['sort' => 'status,-publishedAt,title']// multiple fields, left to right
```

Each sort field must appear in the resource's `fields` list (snake_case in the URL is matched against the camelCase field name). Sorting across a relationship (e.g. `author.name`) is **not** supported — only the resource's own fields.

### Pagination

```php
// Page-based — GET /articles?page[number]=2&page[size]=20
['page' => ['number' => '2', 'size' => '20']]
```

Only `page[number]` and `page[size]` are recognised, and a size above 100 is reduced to 100 (`maxPageSize` on `JsonApiUrlParser`). There is no offset/limit form.

Pagination always applies, and the two entry points have **different defaults**: a request parsed into `JsonApiQueryParams` defaults to page 1 size 10, while a builder driven by hand and never given `page()` uses its own default of size 25. Either way a `LIMIT` is emitted, so a caller that never mentioned pagination still gets one page. To return every row, say so explicitly with [`withoutPagination()`](query-builder.md#pagination).

### Sparse fieldsets

```php
// GET /articles?fields[articles]=id,title,publishedAt
['fields' => ['articles' => 'id,title,publishedAt']]

// With an include — GET /articles?include=author&fields[articles]=title&fields[authors]=name
['include' => 'author', 'fields' => ['articles' => 'title', 'authors' => 'name']]
```

Fields are attributes *and* relationships: a type with a fieldset returns only what it names, and `fields[articles]=` returns neither. Names outside the resource's `fields` and `relationships` are ignored, for the primary resource and for any included one. The `id` is always returned.

### Including relationships

```php
['include' => 'author']                 // single
['include' => 'author,comments']        // multiple
['include' => 'author,comments.author'] // nested
```

Each include must be in the resource's `relationships` allow-list.

A path may continue through to-one relationships, one level at most below a
to-many: `comments.author` includes the comments and their authors. A path that
cannot be followed is a 400 (`InclusionUnrecognized`). See
[Includes](query-builder.md#includes) for how each cardinality is resolved.

## Next steps

- [Query Builder](query-builder.md) — the full query building API
- [Filtering](filtering.md) — advanced filtering and custom filters
- [Configuration](configuration.md) — complete configuration reference
- [API Reference](reference/index.md) — every public class and method
