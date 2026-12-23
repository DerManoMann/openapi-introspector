<?php declare(strict_types=1);

namespace Radebatz\OpenApi\Introspector\Tests;

use OpenApi\Builder;
use OpenApi\Builder\Mode;
use OpenApi\Spec as OA;
use OpenApi\Specification;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\RequiresMethod;
use Psr\Log\AbstractLogger;
use Radebatz\OpenApi\Introspector\EloquentPlugin;
use Radebatz\OpenApi\Introspector\Schemas\Eloquent\ModelResolver;
use Radebatz\OpenApi\Introspector\Tests\Fixtures\Eloquent\Bare;
use Radebatz\OpenApi\Introspector\Tests\Fixtures\Eloquent\Broken;
use Radebatz\OpenApi\Introspector\Tests\Fixtures\Eloquent\ModelController;
use Radebatz\OpenApi\Introspector\Tests\Fixtures\Eloquent\Unmakeable;

/**
 * Eloquent models in a booted Laravel application, as an artisan command sees them.
 */
#[RequiresMethod(OA\Property::class, 'setTypeExpression')]
final class EloquentPluginTest extends TestCase
{
    /**
     * The warnings and errors of the last build.
     *
     * @var list<string>
     */
    private array $problems = [];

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

        $this->problems = array_values(array_column(array_filter($result->log(), fn (array $entry): bool => $entry['level'] !== 'debug' && $entry['level'] !== 'info'), 'message'));

        return $result->toArray();
    }

    public function testAModelIsDescribedFromItsTagsAndCasts(): void
    {
        $schema = $this->document()['components']['schemas']['Member'];

        $this->assertSame(['id', 'name', 'email', 'is_admin', 'status', 'settings', 'created_at', 'joined_on', 'legacy_id', 'rank', 'initials', 'plain_password', 'score', 'display_name', 'code'], array_keys($schema['properties']));
        $this->assertSame(['type' => 'integer', 'description' => "The member's key"], $schema['properties']['id']);
        $this->assertSame(['type' => ['string', 'null']], $schema['properties']['email']);
        $this->assertSame(['type' => 'boolean'], $schema['properties']['is_admin'], 'the cast wins over the tag');
        $this->assertSame(['$ref' => '#/components/schemas/Status'], $schema['properties']['status'], 'an enum cast, as a component');
        $this->assertSame(['type' => ['string', 'null'], 'format' => 'date-time'], $schema['properties']['created_at'], "a cast keeps the tag's null");
        $this->assertSame(['type' => ['string', 'null'], 'format' => 'date-time'], $schema['properties']['joined_on'], 'a date is serialised as a date-time');
        $this->assertSame(['type' => 'string'], $schema['properties']['rank'], 'the accessor wins over the cast');
        $this->assertSame(['type' => 'number', 'format' => 'float'], $schema['properties']['score'], 'a cast without a tag');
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
        $this->assertArrayNotHasKey('drafts', $properties, 'a collection or a list of models');
        $this->assertArrayNotHasKey('owner', $properties, 'a union of models');
    }

    public function testReadAndWriteTagsAndAppendedAttributes(): void
    {
        $properties = $this->document()['components']['schemas']['Member']['properties'];

        $this->assertSame(['type' => 'string', 'readOnly' => true], $properties['initials'], 'an untyped accessor keeps its tag');
        $this->assertSame(['type' => 'string', 'writeOnly' => true], $properties['plain_password']);
        $this->assertSame(['type' => 'string', 'readOnly' => true], $properties['display_name'], 'typed by the accessor closure');
        $this->assertSame(['type' => ['integer', 'string'], 'readOnly' => true], $properties['code'], 'a union return type');
    }

    public function testVisibleInheritedTagsAndAnOldStyleAccessor(): void
    {
        $schema = $this->document()['components']['schemas']['Article'];

        $this->assertSame(['id', 'title', 'body', 'word_count', 'summary'], array_keys($schema['properties']));
        $this->assertSame(['type' => ['string', 'null']], $schema['properties']['title'], 'the child tag replaces the parent one');
        $this->assertSame(['type' => 'integer', 'readOnly' => true], $schema['properties']['word_count']);
        $this->assertSame(['type' => 'string', 'readOnly' => true], $schema['properties']['summary'], 'typed by its @return');
    }

    public function testWhatCannotBeReadIsReported(): void
    {
        $schemas = $this->document()['components']['schemas'];

        $this->assertSame(['label', 'id', 'note', 'secret'], array_keys($schemas['Broken']['properties']), 'a throwing accessor leaves its tag');
        $this->assertSame(['readOnly' => true], $schemas['Broken']['properties']['note'], 'a method that is no accessor');
        $this->assertSame(['readOnly' => true], $schemas['Broken']['properties']['secret'], 'an accessor with no getter');
        $this->assertSame(['type' => 'string'], $schemas['Broken']['properties']['label']);
        $this->assertSame(['id'], array_keys($schemas['Bare']['properties']), 'the key cast');
        $this->assertSame([
            Bare::class . ' has no @property tags, described by its casts and appended attributes only',
            Broken::class . ' has an unsupported type "Missing\\Thing" for $unknown, left out',
            Broken::class . ' has a @property tag that cannot be read, left out',
            Broken::class . '::label() throws, $label typed without it: no label',
        ], $this->problems);
    }

    public function testAModelThatCannotBeMadeIsReported(): void
    {
        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $resolver = new ModelResolver();
        $resolver->setLogger($logger);

        $this->assertNull($resolver->describe(Unmakeable::class));
        $this->assertCount(1, $logger->messages);
        $this->assertStringStartsWith('Cannot describe ' . Unmakeable::class . ': the model cannot be made: ', $logger->messages[0]);
    }

    public function testThrowsForSettings(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(EloquentPlugin::class . ' takes no settings, got "models".');

        (new Builder())->withPlugins([EloquentPlugin::class => ['models' => []]]);
    }

    public function testAModelWithAttributesIsDescribedByThem(): void
    {
        $schema = $this->document()['components']['schemas']['Described'];

        $this->assertSame(['id'], array_keys($schema['properties']));
    }
}
