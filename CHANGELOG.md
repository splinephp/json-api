# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
While the project is in the `0.x` series the public API is not considered stable:
behaviour may change in any minor release.

## [Unreleased]

## [0.1.0] - 2026-12-23

Initial public release. Requires PHP 8.4 and Doctrine ORM 3. Follows
[JSON:API 1.1](https://jsonapi.org/format/1.1/).

### Added

- **Resources configured in PHP.** `JsonApiConfigurator` declares which fields,
  relationships and operations of a Doctrine entity are exposed, and to which
  roles.

- **`JsonApiQueryBuilder`** runs the index, show, create, update and delete
  operations, with filters, sorting, pagination, sparse fieldsets and
  aggregates.

- **Compound documents.** To-one and to-many includes, nested ones too, are
  resources under `included`.

- **Strict query parameters.** `JsonApiUrlParser` answers an unknown include,
  sort field or parameter with a 400, and reduces `page[size]` to 100 at most.
  Both are constructor options.

- **Row-level scoping.** `scope()` limits every operation to the rows a caller
  may touch. A resource declared with `scopeBy()` refuses to run without one.

- **Filters.** The standard operators, text search and date ranges, and
  `FilterInterface` for your own.

- **The Atomic Operations extension:** several creates, updates and removals in
  one transaction, with `lid` resolution and errors that point at the operation.

- **Content negotiation** for `ext` and `profile`, and PSR-7 responses through
  `ResponseFactory`.

- **Exceptions that know their own status, code and source**, all implementing
  `JsonApiExceptionInterface`.

- **Tested against** SQLite, MySQL 8.4, PostgreSQL 16 and SQL Server 2022.

The `/relationships/…` endpoints, which the specification makes optional, are
not included.

[Unreleased]: https://github.com/splinephp/json-api/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/splinephp/json-api/releases/tag/v0.1.0
