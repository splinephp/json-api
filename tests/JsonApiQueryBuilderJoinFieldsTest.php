<?php

declare(strict_types=1);

namespace Spline\JsonApi\Tests;

use Doctrine\ORM\EntityManager;
use Spline\JsonApi\JsonApiQueryBuilder;
use Spline\JsonApi\JsonApiUrlParser;
use Spline\JsonApi\Tests\Fixtures\Entity\Account;
use Spline\JsonApi\Tests\Fixtures\Entity\Contact;
use Spline\JsonApi\Tests\Fixtures\Entity\Organization;
use Spline\JsonApi\Tests\Fixtures\TestDatabaseSetup;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

/**
 * Columns selected from a joined to-one, and the pagination escape hatch.
 *
 * An included to-one is a resource of its own under `included`, with every
 * allowed field, narrowed by a sparse fieldset when one is given.
 */
class JsonApiQueryBuilderJoinFieldsTest extends TestCase
{
    private EntityManager $em;
    /** @var array<string, mixed> */
    private array $config;

    protected function setUp(): void
    {
        $this->em = TestDatabaseSetup::createEntityManager();
        TestDatabaseSetup::reset();

        $this->config = [
            Contact::class => [
                'resource_key'  => 'contact',
                'fields'        => ['id', 'firstName', 'lastName', 'email'],
                'relationships' => ['account', 'organization'],
                'operations'    => ['index' => true, 'show' => true],
            ],
            Account::class => [
                'resource_key'  => 'account',
                'fields'        => ['id', 'name'],
                'relationships' => ['contacts'],
                'operations'    => ['index' => true, 'show' => true],
            ],
            Organization::class => [
                'resource_key'  => 'organization',
                'fields'        => ['id', 'name', 'email'],
                'relationships' => ['account'],
                'operations'    => ['index' => true, 'show' => true],
            ],
        ];

        $account = new Account();
        $account->setName('Acme Corp');
        $this->em->persist($account);

        $organization = new Organization();
        $organization->setName('Acme Labs');
        $organization->setEmail('labs@acme.com');
        $organization->setAccount($account);
        $this->em->persist($organization);

        foreach (['John', 'Jane', 'Alice'] as $first) {
            $contact = new Contact();
            $contact->setFirstName($first);
            $contact->setLastName('Doe');
            $contact->setEmail(strtolower($first) . '@acme.com');
            $contact->setAccount($account);
            $contact->setOrganization($organization);
            $this->em->persist($contact);
        }

        $this->em->flush();
        $this->em->clear();
    }

    protected function tearDown(): void
    {
        // Leave a clean database for the next class: the entity manager is
        // shared and the older suites assume they start empty.
        TestDatabaseSetup::reset();
    }

    private function builder(): JsonApiQueryBuilder
    {
        return new JsonApiQueryBuilder(
            $this->config,
            $this->em,
            $this->em->getConnection(),
            Contact::class
        );
    }

    public function testEveryAllowedFieldOfAJoinedToOneIsSelected(): void
    {
        $result = $this->builder()->include(['organization'])->operation('index')->get();

        // Organization exposes id, name and email — not just the first of them.
        self::assertSame(['name' => 'Acme Labs', 'email' => 'labs@acme.com'], $result['included'][0]['attributes']);
        self::assertSame(['first_name', 'last_name', 'email'], array_keys($result['data'][0]['attributes']));
    }

    public function testSparseFieldsetNarrowsAJoinedToOne(): void
    {
        $result = $this->builder()
            ->include(['organization'])
            ->fields(['organization' => ['name']])
            ->operation('index')
            ->get();

        self::assertSame(['name' => 'Acme Labs'], $result['included'][0]['attributes']);
    }

    /**
     * A fieldset naming only fields the resource does not expose must not
     * widen access, and must not bring fields the client did not ask for.
     */
    public function testSparseFieldsetCannotReachUnexposedFields(): void
    {
        $result = $this->builder()
            ->include(['organization'])
            ->fields(['organization' => ['secretColumn']])
            ->operation('index')
            ->get();

        self::assertSame([], $result['included'][0]['attributes']);
    }

    public function testJoinedToOneStillDoesNotMultiplyRows(): void
    {
        $result = $this->builder()->include(['organization', 'account'])->operation('index')->get();

        self::assertCount(3, $result['data']);
    }

    public function testWithoutPaginationReturnsEveryRow(): void
    {
        $result = $this->builder()->page(1, 2)->withoutPagination()->operation('index')->get();

        self::assertCount(3, $result['data'], 'withoutPagination() overrides an earlier page().');
    }

    public function testDefaultPaginationStillApplies(): void
    {
        $result = $this->builder()->page(1, 2)->operation('index')->get();

        self::assertCount(2, $result['data']);
    }

    public function testWithoutPaginationDoesNotEmitALimit(): void
    {
        $sql = $this->builder()->withoutPagination()->operation('index')->toSql();

        self::assertStringNotContainsStringIgnoringCase('LIMIT', $sql);
    }

    /**
     * There is no JSON:API parameter meaning "no limit", so the URI must omit
     * pagination entirely rather than emit an empty `page[size]=`, which would
     * parse back as a different query.
     */
    public function testWithoutPaginationOmitsPageParamsFromTheUri(): void
    {
        $uri = $this->builder()->withoutPagination()->operation('index')->buildUri();

        self::assertStringNotContainsString('page[size]', $uri);
        self::assertStringNotContainsString('page[number]', $uri);
    }

    public function testExplicitPageStillAppearsInTheUri(): void
    {
        $uri = $this->builder()->page(2, 5)->operation('index')->buildUri();

        self::assertStringContainsString('page[number]=2', $uri);
        self::assertStringContainsString('page[size]=5', $uri);
    }


    /**
     * The URL form of the same request. The parser used to hand the builder
     * only the primary resource's fieldset, so `fields[organization]=name`
     * never reached the join and every organization column came back.
     */
    public function testSparseFieldsetFromTheUrlNarrowsAJoinedToOne(): void
    {
        $request = (new ServerRequest('GET', '/contact'))->withQueryParams([
            'include' => 'organization',
            'fields'  => ['contact' => 'firstName', 'organization' => 'name'],
        ]);
        $params = (new JsonApiUrlParser($this->config))->parse($request, Contact::class);

        $result = $this->builder()->applyParams($params)->operation('index')->get();

        self::assertSame(['first_name' => 'John'], $result['data'][0]['attributes']);
        self::assertSame(['name' => 'Acme Labs'], $result['included'][0]['attributes']);
    }
}
