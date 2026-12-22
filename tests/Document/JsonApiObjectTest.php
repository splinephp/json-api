<?php

declare(strict_types=1);

namespace Spline\JsonApi\Tests\Document;

use Spline\JsonApi\Atomic\AtomicExtension;
use Spline\JsonApi\Document\ErrorObject;
use Spline\JsonApi\Document\JsonApiDocument;
use Spline\JsonApi\Http\MediaType;
use PHPUnit\Framework\TestCase;

/**
 * The `jsonapi` object's 1.1 members — ext, profile, meta — and the error
 * object's `source.header`.
 */
class JsonApiObjectTest extends TestCase
{
    public function testExtensionsAndProfilesAreListedBesideTheVersion(): void
    {
        $document = (new JsonApiDocument())
            ->setExtensions([AtomicExtension::URI])
            ->setProfiles(['https://example.com/p'])
            ->setJsonApiMeta(['implementation' => 'spline/json-api']);

        $this->assertSame([
            'version' => '1.1',
            'ext' => [AtomicExtension::URI],
            'profile' => ['https://example.com/p'],
            'meta' => ['implementation' => 'spline/json-api'],
        ], $document->getJsonApi());
    }

    public function testEmptyListsRemoveTheMember(): void
    {
        $document = (new JsonApiDocument())->setExtensions([AtomicExtension::URI])->setExtensions([]);

        $this->assertSame(['version' => '1.1'], $document->getJsonApi());
    }

    public function testMediaTypeFillsBothLists(): void
    {
        $document = (new JsonApiDocument())->setMediaType(
            MediaType::jsonApi([AtomicExtension::URI], ['https://example.com/p'])
        );

        $this->assertSame([AtomicExtension::URI], $document->getJsonApi()['ext']);
        $this->assertSame(['https://example.com/p'], $document->getJsonApi()['profile']);
    }

    public function testErrorSourceHelpersSetExactlyOneMember(): void
    {
        $error = (new ErrorObject())->setSourcePointer('/data/attributes/title')->setSourceHeader('Accept');

        $this->assertSame(['header' => 'Accept'], $error->jsonSerialize()['source']);

        $this->assertSame(
            ['parameter' => 'filter[author]'],
            (new ErrorObject())->setSourceParameter('filter[author]')->jsonSerialize()['source'],
        );
    }
}
