<?php

declare(strict_types=1);

namespace Spline\JsonApi\Tests\Integration;

use Doctrine\ORM\EntityManager;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Spline\JsonApi\Http\ResponseFactory;
use Spline\JsonApi\Tests\Fixtures\Controller\JsonApiController;
use Spline\JsonApi\Tests\Fixtures\Entity\Account;
use Spline\JsonApi\Tests\Fixtures\Entity\Contact;
use Spline\JsonApi\Tests\Fixtures\Entity\Organization;
use Spline\JsonApi\Tests\Fixtures\TestDatabaseSetup;
use Symfony\Component\Validator\Validation;

/**
 * What JSON:API 1.1 requires of a server, asked over HTTP of the example
 * controller. Quoted requirements are from https://jsonapi.org/format/1.1/.
 */
final class SpecRequirementsTest extends TestCase
{
    private EntityManager $em;
    private JsonApiController $controller;
    private Account $account;
    private Contact $contact;

    protected function setUp(): void
    {
        $this->em = TestDatabaseSetup::createEntityManager();

        $this->account = new Account();
        $this->account->setName('Acme');
        $this->em->persist($this->account);

        $organization = new Organization();
        $organization->setName('Acme Labs');
        $organization->setEmail('labs@acme.test');
        $organization->setAccount($this->account);
        $this->em->persist($organization);

        foreach (['Jo', 'Al'] as $name) {
            $this->contact = new Contact();
            $this->contact->setFirstName($name);
            $this->contact->setLastName('Doe');
            $this->contact->setEmail(strtolower($name) . '@acme.test');
            $this->contact->setAccount($this->account);
            $this->contact->setOrganization($organization);
            $this->em->persist($this->contact);
        }

        $this->em->flush();

        $factory = new Psr17Factory();
        $this->controller = new JsonApiController(
            $this->em,
            Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
            new ResponseFactory($factory, $factory),
            dirname(__DIR__) . '/Fixtures/config/json_api.php',
        );
    }

    protected function tearDown(): void
    {
        TestDatabaseSetup::reset();
    }

    /**
     * @param class-string $class
     */
    private function get(string $query, string $operation = 'index', ?int $id = null, string $class = Contact::class): ResponseInterface
    {
        parse_str($query, $params);

        return $this->controller->handle(
            (new ServerRequest('GET', "http://api.test/api/contact?$query"))->withQueryParams($params),
            $class,
            $operation,
            $id,
            $operation === 'related' ? 'account' : null,
        );
    }

    /**
     * @param array<string, mixed> $resource
     */
    private function send(string $method, array $resource, ?int $id = null): ResponseInterface
    {
        return $this->controller->handle(
            new ServerRequest(
                $method,
                'http://api.test/api/contact',
                ['Content-Type' => 'application/vnd.api+json'],
                (string) json_encode(['data' => $resource]),
            ),
            Contact::class,
            $method === 'POST' ? 'create' : 'update',
            $id,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function body(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function newContact(): array
    {
        return [
            'type' => 'contact',
            'attributes' => ['firstName' => 'New', 'lastName' => 'Doe', 'email' => 'new@acme.test'],
            'relationships' => ['account' => ['data' => ['type' => 'account', 'id' => (string) $this->account->getId()]]],
        ];
    }

    // ── Compound documents ───────────────────────────────────────────────

    /** "all included resources MUST be represented as an array of resource objects in a top-level included member" */
    public function testAnIncludedToOneIsAResourceOfItsOwn(): void
    {
        $body = $this->body($this->get('include=account'));

        $this->assertCount(2, $body['data']);
        $this->assertCount(1, $body['included'], '"MUST NOT include more than one resource object for each type and id pair"');
        $this->assertSame('account', $body['included'][0]['type']);
        $this->assertSame('Acme', $body['included'][0]['attributes']['name']);

        foreach ($body['data'] as $contact) {
            // "Every included resource object MUST be identified via a chain of relationships"
            $this->assertSame($body['included'][0]['id'], $contact['relationships']['account']['data']['id']);
            $this->assertArrayNotHasKey('account_name', $contact['attributes']);
        }
    }

    public function testANestedPathIsFollowedFromAToManyAndFromAToOne(): void
    {
        $types = static fn (array $body): array => array_count_values(array_column($body['included'], 'type'));

        $this->assertSame(
            ['contact' => 2, 'organization' => 1],
            $types($this->body($this->get('include=contacts.organization', class: Account::class))),
        );
        $this->assertSame(
            ['organization' => 1, 'account' => 1],
            $types($this->body($this->get('include=organization.account'))),
        );
    }

    /** A primary resource reached again through an include stays in `data` only. */
    public function testAPrimaryResourceIsNotIncludedAsWell(): void
    {
        $body = $this->body($this->get('include=contacts.account', class: Account::class));

        $this->assertNotContains('account', array_column($body['included'], 'type'));
    }

    /** "The server's response MUST be a compound document with an included key — even if [...] an empty array" */
    public function testIncludedIsPresentWhenAskedForAndOnlyThen(): void
    {
        $this->contact->setOrganization(null);
        $this->em->flush();

        $id = $this->contact->getId();
        $this->assertSame([], $this->body($this->get('include=organization', 'show', $id))['included']);
        $this->assertArrayNotHasKey('included', $this->body($this->get('', 'show', $id)));
    }

    // ── Query parameters ─────────────────────────────────────────────────

    /** Every one of these "MUST respond with 400 Bad Request". */
    #[DataProvider('badRequests')]
    public function testARequestTheServerCannotProcessIsA400(string $query, string $operation = 'index'): void
    {
        $response = $this->get($query, $operation, $operation === 'index' ? null : $this->contact->getId());

        $this->assertSame(400, $response->getStatusCode());
        $this->assertArrayHasKey('parameter', $this->body($response)['errors'][0]['source']);
    }

    /**
     * @return iterable<string, list<string>>
     */
    public static function badRequests(): iterable
    {
        yield 'unknown include' => ['include=nope'];
        yield 'unknown nested include' => ['include=account.nope'];
        yield 'include that nests through a to-many' => ['include=organization.contacts'];
        yield 'include on an endpoint without it' => ['include=account', 'related'];
        yield 'unknown sort' => ['sort=nope'];
        yield 'unknown parameter' => ['foo=1'];
    }

    /** "an endpoint MUST NOT include additional fields in resource objects of that type" — fields being attributes and relationships. */
    public function testASparseFieldsetCoversRelationships(): void
    {
        $contact = fn (string $query): array => $this->body($this->get($query, 'show', $this->contact->getId()))['data'];

        $named = $contact('fields[contact]=firstName,account');
        $this->assertSame(['first_name' => 'Al'], $named['attributes']);
        $this->assertSame(['account'], array_keys($named['relationships']));

        $attributesOnly = $contact('fields[contact]=firstName');
        $this->assertArrayNotHasKey('relationships', $attributesOnly);
        $this->assertSame((string) $this->contact->getId(), $attributesOnly['id'], 'The id is not a field and always there');

        $none = $contact('fields[contact]=');
        $this->assertSame([], array_diff(array_keys($none), ['type', 'id', 'links']));
    }

    /** Excluding the linkage by a fieldset does not break the include that follows it. */
    public function testAnIncludeWorksWithoutItsRelationshipInTheFieldset(): void
    {
        $body = $this->body($this->get('include=account&fields[contact]=firstName'));

        $this->assertSame('account', $body['included'][0]['type']);
        $this->assertArrayNotHasKey('relationships', $body['data'][0]);
    }

    public function testPaginationLinksRepeatTheRequest(): void
    {
        $links = $this->body($this->get('page[size]=1&sort=-firstName&fields[contact]=firstName'))['links'];

        parse_str((string) parse_url($links['next'], PHP_URL_QUERY), $next);
        $this->assertSame(['number' => '2', 'size' => '1'], $next['page']);
        $this->assertSame('-firstName', $next['sort']);
        $this->assertSame(['contact' => 'firstName'], $next['fields']);
    }

    // ── Creating and updating ────────────────────────────────────────────

    /** "the value of the self member MUST match the value of the Location header" */
    public function testACreatedResourceNamesItsLocation(): void
    {
        $response = $this->send('POST', $this->newContact());

        $this->assertSame(201, $response->getStatusCode());
        $data = $this->body($response)['data'];
        $this->assertSame($data['links']['self'], $response->getHeaderLine('Location'));
        $this->assertArrayNotHasKey('id', $data['attributes']);
    }

    /** "A server MUST return 403 Forbidden in response to an unsupported request to create a resource with a client-generated ID." */
    public function testAClientGeneratedIdIsA403(): void
    {
        $this->assertSame(403, $this->send('POST', ['id' => '9e8f4a3c-1d2b-4c5d-8e6f-7a8b9c0d1e2f'] + $this->newContact())->getStatusCode());
    }

    /** "A server MUST return 404 Not Found when processing a request that references a related resource that does not exist." */
    public function testAMissingRelatedResourceIsA404(): void
    {
        $resource = $this->newContact();
        $resource['relationships']['account']['data']['id'] = '9999';

        $this->assertSame(404, $this->send('POST', $resource)->getStatusCode());
    }

    /** "The resource object MUST contain type and id members"; 409 when they "do not match the server's endpoint" */
    public function testAnUpdateMustNameTheResourceItUpdates(): void
    {
        $id = (int) $this->contact->getId();
        $change = ['type' => 'contact', 'attributes' => ['firstName' => 'Changed']];

        $this->assertSame(409, $this->send('PATCH', $change, $id)->getStatusCode());
        $this->assertSame(409, $this->send('PATCH', $change + ['id' => '777'], $id)->getStatusCode());
        $this->assertSame(409, $this->send('PATCH', ['type' => 'user', 'id' => (string) $id], $id)->getStatusCode());
        $this->assertSame('Al', $this->contact->getFirstName());

        $this->assertSame(200, $this->send('PATCH', $change + ['id' => (string) $id], $id)->getStatusCode());
        $this->assertSame('Changed', $this->contact->getFirstName());
    }

    /** An empty list would claim nothing is related; a `self` link would promise an endpoint there is none of. */
    public function testRelationshipsSayNoMoreThanTheServerKnows(): void
    {
        $tags = $this->body($this->controller->handle(
            new ServerRequest('GET', 'http://api.test/api/contact/1/account'),
            Contact::class,
            'related',
            $this->contact->getId(),
            'account',
        ))['data']['relationships']['contacts'];

        $this->assertArrayNotHasKey('data', $tags);
        $this->assertSame(['related'], array_keys($tags['links']));
    }
}
