<?php declare(strict_types=1);

namespace Radebatz\OpenApi\Introspector\Tests;

use OpenApi\Builder;
use OpenApi\Builder\Mode;
use OpenApi\Spec as OA;
use OpenApi\Specification;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\RequiresMethod;
use Radebatz\OpenApi\Introspector\EloquentPlugin;
use Radebatz\OpenApi\Introspector\Tests\Fixtures\Eloquent\ModelController;

/**
 * Eloquent models in a booted Laravel application, as an artisan command sees them.
 */
#[RequiresMethod(OA\Property::class, 'setTypeExpression')]
final class EloquentPluginTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function document(): array
    {
        $result = (new Builder())
            ->setMode(Mode::SPEC)
            ->addSource(new \ReflectionClass(ModelController::class))
            ->withSpecification(fn (Specification $specification): Specification => $specification->add(new OA\Info(title: 'Models', version: '1.0.0')))
            ->withPlugins([EloquentPlugin::class])
            ->build();

        $this->assertSame([], array_column(array_filter($result->log(), fn (array $entry): bool => $entry['level'] !== 'debug' && $entry['level'] !== 'info'), 'message'));

        return $result->toArray();
    }

    public function testAModelIsDescribedFromItsTagsAndCasts(): void
    {
        $schema = $this->document()['components']['schemas']['Member'];

        $this->assertSame(['id', 'name', 'email', 'is_admin', 'status', 'settings', 'created_at', 'joined_on', 'legacy_id', 'initials', 'plain_password', 'display_name'], array_keys($schema['properties']));
        $this->assertSame(['type' => 'integer'], $schema['properties']['id']);
        $this->assertSame(['type' => ['string', 'null']], $schema['properties']['email']);
        $this->assertSame(['type' => 'boolean'], $schema['properties']['is_admin'], 'the cast wins over the tag');
        $this->assertSame(['$ref' => '#/components/schemas/Status'], $schema['properties']['status'], 'an enum cast, as a component');
        $this->assertSame(['type' => ['string', 'null'], 'format' => 'date-time'], $schema['properties']['created_at'], "a cast keeps the tag's null");
        $this->assertSame(['type' => ['string', 'null'], 'format' => 'date'], $schema['properties']['joined_on']);
        $this->assertEquals(['type' => 'object', 'additionalProperties' => new \stdClass()], $schema['properties']['settings']);
        $this->assertSame('object', $schema['type']);
        $this->assertSame(['type' => ['integer', 'string']], $schema['properties']['legacy_id']);
    }

    public function testAnEnumCastIsAComponent(): void
    {
        $this->assertSame(['type' => 'string', 'enum' => ['active', 'banned']], $this->document()['components']['schemas']['Status']);
    }

    public function testHiddenAttributesAndRelationsAreLeftOut(): void
    {
        $properties = $this->document()['components']['schemas']['Member']['properties'];

        $this->assertArrayNotHasKey('password', $properties);
        $this->assertArrayNotHasKey('articles', $properties);
        $this->assertArrayNotHasKey('team', $properties);
    }

    public function testReadAndWriteTagsAndAppendedAttributes(): void
    {
        $properties = $this->document()['components']['schemas']['Member']['properties'];

        $this->assertSame(['type' => 'string', 'readOnly' => true], $properties['initials'], 'an untyped accessor keeps its tag');
        $this->assertSame(['type' => 'string', 'writeOnly' => true], $properties['plain_password']);
        $this->assertSame(['type' => 'string', 'readOnly' => true], $properties['display_name'], 'typed by the accessor closure');
    }

    public function testVisibleInheritedTagsAndAnOldStyleAccessor(): void
    {
        $schema = $this->document()['components']['schemas']['Article'];

        $this->assertSame(['id', 'title', 'body', 'word_count'], array_keys($schema['properties']));
        $this->assertSame(['type' => ['string', 'null']], $schema['properties']['title'], 'the child tag replaces the parent one');
        $this->assertSame(['type' => 'integer', 'readOnly' => true], $schema['properties']['word_count']);
    }

    public function testAModelWithAttributesIsDescribedByThem(): void
    {
        $schema = $this->document()['components']['schemas']['Described'];

        $this->assertSame(['id'], array_keys($schema['properties']));
    }
}
