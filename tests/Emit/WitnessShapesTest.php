<?php

declare(strict_types=1);

namespace haddowg\JsonApiCodegen\Tests\Emit;

use haddowg\JsonApiCodegen\Descriptor\ActionInput;
use haddowg\JsonApiCodegen\Descriptor\ActionOutput;
use haddowg\JsonApiCodegen\Descriptor\ApiDescriptor;
use haddowg\JsonApiCodegen\Descriptor\DescriptorBuilder;
use haddowg\JsonApiCodegen\Descriptor\OperationKind;
use haddowg\JsonApiCodegen\Emit\Generator;
use haddowg\JsonApiCodegen\Emit\GeneratorConfig;
use haddowg\JsonApiCodegen\Emit\PhpTarget;
use haddowg\JsonApiCodegen\Emit\ReadModel\Guard;
use haddowg\JsonApiCodegen\Emit\Writes\CreateSource;
use haddowg\JsonApiCodegen\Spec\SpecDocument;
use haddowg\JsonApiCodegen\Tests\Support\Fixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Shapes core's witness carries that the descriptor reads through to what it already generates:
 * a document narrowed by its declared `meta`, a linkage union carrying identifier `meta`, a list
 * filter beside its delimited form, a singleton's paths, and writes that take no member.
 */
#[CoversClass(DescriptorBuilder::class)]
#[CoversClass(Guard::class)]
#[CoversClass(CreateSource::class)]
final class WitnessShapesTest extends TestCase
{
    private static ?ApiDescriptor $api = null;

    /** @var array<string, string>|null */
    private static ?array $files = null;

    public function testARequestDeclaringItsMetaIsReadAsTheDocumentItNarrows(): void
    {
        $bookings = self::api()->resource('bookings');
        self::assertNotNull($bookings);

        self::assertNotNull($bookings->operation(OperationKind::Create));
        self::assertSame(['title'], \array_keys($bookings->createAttributes));
        self::assertSame(ActionInput::Document, $bookings->actions['quote']->input);
        self::assertSame('bookings', $bookings->actions['quote']->inputType);
    }

    public function testAnActionTakingOnlyMetaIsCalledWithNoBody(): void
    {
        $confirm = self::api()->resource('bookings')?->actions['confirm'];
        self::assertNotNull($confirm);

        self::assertSame(ActionInput::None, $confirm->input);
        self::assertSame([], \array_values(\array_filter(self::api()->warnings, static fn(string $warning): bool => \str_contains($warning, 'top-level `meta`'))), 'its meta has no required member');
    }

    public function testAnActionRequiringAMetaMemberIsReported(): void
    {
        $document = \json_decode(Fixtures::witnessJson(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertIsArray($document['components']);
        self::assertIsArray($document['components']['schemas']);
        self::assertIsArray($document['components']['schemas']['BookingsConfirmActionPostRequestDocument']);
        $document['components']['schemas']['BookingsConfirmActionPostRequestDocument']['required'] = ['meta'];

        $api = DescriptorBuilder::build(SpecDocument::fromJson(\json_encode($document, \JSON_THROW_ON_ERROR), 'the witness'));

        self::assertSame(ActionInput::None, $api->resource('bookings')?->actions['confirm']->input);
        self::assertContains('`POST /bookings/{id}/-actions/confirm` requires a top-level `meta` in its request, which this codegen does not generate, so the server will refuse the generated call.', $api->warnings);
    }

    public function testAResponseDeclaringItsMetaIsReadAsTheDocumentItNarrows(): void
    {
        $actions = self::api()->resource('notices')->actions ?? [];

        self::assertSame(ActionOutput::Document, $actions['mark-read']->output);
        self::assertSame('notices', $actions['mark-read']->outputType);
        self::assertSame(ActionOutput::Meta, $actions['snapshot']->output, 'a meta document narrowed by its declared members');
    }

    public function testALinkageUnionCarryingMetaIsStillPolymorphic(): void
    {
        $articles = self::api()->resource('articles');
        self::assertNotNull($articles);

        $attachments = $articles->relation('attachments');
        self::assertNotNull($attachments);
        self::assertTrue($attachments->polymorphic);
        self::assertSame(['images', 'videos'], $attachments->types);
        self::assertFalse($attachments->pivot, 'identifier meta with no pivot is not a pivot');

        $sponsors = $articles->relation('sponsors');
        self::assertNotNull($sponsors);
        self::assertTrue($sponsors->polymorphic);
        self::assertTrue($sponsors->pivot);
        self::assertSame(['rank', 'since'], \array_keys($sponsors->pivotFields));

        $tags = $articles->relation('tags');
        self::assertNotNull($tags);
        self::assertTrue($tags->pivot, 'a pivot listed in a named identifier meta component');
        self::assertSame(['position', 'primary', 'taggedAt', 'taggedBy'], \array_keys($tags->pivotFields));
        self::assertSame(['position', 'primary', 'reason'], \array_keys($tags->writePivotFields));
    }

    public function testAListFilterIsReadThroughItsDelimitedParameter(): void
    {
        $articles = self::api()->resource('articles');
        self::assertNotNull($articles);

        self::assertArrayHasKey('categories', $articles->filterable);
        self::assertSame([], \array_values(\array_filter(\array_keys($articles->filterable), static fn(string $key): bool => \str_contains($key, ']'))));
        self::assertArrayNotHasKey('columns', $articles->filterable);
        self::assertContains('`GET /articles` takes the `columns` filter only as a `filter[columns][]` list, which this codegen does not generate, so the filter is left out.', self::api()->warnings);
    }

    public function testAFieldsetAcceptingNestedKeysKeepsItsMembers(): void
    {
        $fieldsets = self::api()->resource('articles')?->operation(OperationKind::FetchMany)?->projection->fieldsets ?? [];

        self::assertContains('title', $fieldsets['articles'] ?? []);
        self::assertSame([], \array_values(\array_filter($fieldsets['articles'] ?? [], static fn(string $member): bool => \str_contains($member, '.'))), 'a nested key is matched by a pattern, not listed');
    }

    public function testASingletonsRelationshipPathIsNotAnotherTypesCollection(): void
    {
        $document = \json_decode(Fixtures::witnessJson(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertIsArray($document['paths']);
        // The shape a singleton's to-many relationship endpoint has: a POST of the related type's identifiers.
        $document['paths']['/inbox/relationships/tags'] = ['post' => [
            'requestBody' => ['content' => ['application/vnd.api+json' => ['schema' => [
                'type' => 'object',
                'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/TagsResourceIdentifier']]],
            ]]]],
            'responses' => ['204' => ['description' => 'Added.']],
        ]];

        $api = DescriptorBuilder::build(SpecDocument::fromJson(\json_encode($document, \JSON_THROW_ON_ERROR), 'the witness'));

        self::assertSame('/tags', $api->resource('tags')?->operation(OperationKind::Create)?->path);
    }

    public function testAWriteTakingNoMemberChecksNoKey(): void
    {
        $rooms = self::files()['resource-rooms.php'];

        self::assertStringContainsString("    public static function from(array \$input): self\n    {\n        return new self();\n    }\n", $rooms);
        self::assertStringNotContainsString('Room::WRITABLE, true)', $rooms);
    }

    public function testANumberArmAfterAnIntegerArmChecksOnlyFloats(): void
    {
        $articles = self::files()['resource-articles.php'];

        self::assertStringContainsString("            } elseif (\\is_int(\$raw)) {\n                /** @var int<0, max> \$raw */\n                \$value = \$raw;\n            } elseif (\\is_float(\$raw)) {\n", $articles);
    }

    private static function api(): ApiDescriptor
    {
        return self::$api ??= DescriptorBuilder::build(SpecDocument::fromFile(Fixtures::witnessPath()));
    }

    /** @return array<string, string> */
    private static function files(): array
    {
        return self::$files ??= Generator::default()->generate(
            self::api(),
            new GeneratorConfig(ContractWitnessTest::NAMESPACE, 'Witness', PhpTarget::Php84),
            'x',
        );
    }
}
