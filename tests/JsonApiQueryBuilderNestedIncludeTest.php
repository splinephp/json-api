<?php

declare(strict_types=1);

namespace Spline\JsonApi\Tests;

use Doctrine\ORM\EntityManager;
use InvalidArgumentException;
use Spline\JsonApi\JsonApiQueryBuilder;
use Spline\JsonApi\Tests\Fixtures\Entity\Account;
use Spline\JsonApi\Tests\Fixtures\Entity\Contact;
use Spline\JsonApi\Tests\Fixtures\Entity\Organization;
use Spline\JsonApi\Tests\Fixtures\Entity\Tag;
use Spline\JsonApi\Tests\Fixtures\TestDatabaseSetup;
use PHPUnit\Framework\TestCase;

/**
 * Nested includes of the documented `comments.author` shape.
 *
 * These used to be a silent no-op: buildJoins() stopped at the first to-many
 * segment and fetchToManyIncludes() collapsed the path with
 * `explode('.', $path)[0]`, so the second segment was dropped without warning
 * even though the docs advertised it. A to-one second segment is now included
 * as a resource of its own, and anything deeper or non-to-one is rejected rather
 * than quietly ignored.
 */
class JsonApiQueryBuilderNestedIncludeTest extends TestCase
{
    private EntityManager $em;
    /** @var array<string, mixed> */
    private array $config;

    protected function setUp(): void
    {
        $this->em = TestDatabaseSetup::createEntityManager();
        TestDatabaseSetup::reset();

        $this->config = [
            Account::class => [
                'resource_key'  => 'account',
                'fields'        => ['id', 'name'],
                'relationships' => ['contacts'],
                'operations'    => ['index' => true, 'show' => true],
            ],
            Contact::class => [
                'resource_key'  => 'contact',
                'fields'        => ['id', 'firstName', 'lastName', 'email'],
                'relationships' => ['account', 'organization', 'tags'],
                'operations'    => ['index' => true, 'show' => true],
            ],
            Organization::class => [
                'resource_key'  => 'organization',
                'fields'        => ['id', 'name', 'email'],
                'relationships' => ['account'],
                'operations'    => ['index' => true, 'show' => true],
            ],
            Tag::class => [
                'resource_key'  => 'tag',
                'fields'        => ['id', 'label', 'color'],
                'relationships' => ['contacts'],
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

        foreach (['John', 'Jane'] as $first) {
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
        TestDatabaseSetup::reset();
    }

    /**
     * @param class-string $resourceClass
     */
    private function builder(string $resourceClass = Account::class): JsonApiQueryBuilder
    {
        return new JsonApiQueryBuilder(
            $this->config,
            $this->em,
            $this->em->getConnection(),
            $resourceClass
        );
    }

    /**
     * The whole point: the record behind an included to-many row comes along
     * too, not merely its foreign key.
     */
    public function testToOneNestedUnderToManyIsResolved(): void
    {
        $result = $this->builder()
            ->include(['contacts.organization'])
            ->operation('index')
            ->get();

        self::assertSame(['contact', 'contact', 'organization'], array_column($result['included'], 'type'));

        $organization = $result['included'][2];
        self::assertSame(['name' => 'Acme Labs', 'email' => 'labs@acme.com'], $organization['attributes']);

        // Full linkage: the contacts are what connects it to the account.
        foreach ([0, 1] as $i) {
            self::assertSame(
                ['type' => 'organization', 'id' => $organization['id']],
                $result['included'][$i]['relationships']['organization']['data'],
            );
        }
    }

    public function testNestedIncludeDoesNotMultiplyParentRows(): void
    {
        $result = $this->builder()
            ->include(['contacts.organization'])
            ->operation('index')
            ->get();

        self::assertCount(1, $result['data'], 'One account.');
        self::assertCount(3, $result['included'], 'Two contacts and the organization they share, each once.');
    }

    public function testNestedIncludeStillCarriesLinkage(): void
    {
        $result = $this->builder()
            ->include(['contacts.organization'])
            ->operation('index')
            ->get();

        self::assertCount(2, $result['data'][0]['relationships']['contacts']['data']);
    }

    public function testUnknownNestedSegmentIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/nope/');

        $this->builder()->include(['contacts.nope'])->operation('index')->get();
    }

    /**
     * A to-many under a to-many would need its own batched query per parent
     * set; failing is better than returning nothing and looking successful.
     */
    public function testToManyNestedUnderToManyIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/to-one/');

        $this->builder()->include(['contacts.tags'])->operation('index')->get();
    }

    public function testPathDeeperThanOneNestingLevelIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/too deeply/');

        $this->builder()->include(['contacts.organization.account'])->operation('index')->get();
    }

    /**
     * Sparse fieldsets reach the nested resource too, so a caller can pull one
     * column off it rather than the whole allow-list.
     */
    public function testSparseFieldsetNarrowsTheNestedResource(): void
    {
        $result = $this->builder()
            ->include(['contacts.organization'])
            ->fields(['organization' => ['name']])
            ->operation('index')
            ->get();

        self::assertSame(['name' => 'Acme Labs'], $result['included'][2]['attributes']);
    }
}
