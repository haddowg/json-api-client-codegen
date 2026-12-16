<?php

declare(strict_types=1);

namespace haddowg\JsonApiCodegen\Tests\Emit;

use haddowg\JsonApiClient\Support\Identifier;
use haddowg\JsonApiCodegen\Descriptor\ApiDescriptor;
use haddowg\JsonApiCodegen\Descriptor\DescriptorBuilder;
use haddowg\JsonApiCodegen\Descriptor\ErrorSourceKind;
use haddowg\JsonApiCodegen\Descriptor\LinkageNarrowing;
use haddowg\JsonApiCodegen\Descriptor\OperationKind;
use haddowg\JsonApiCodegen\Descriptor\RelationDescriptor;
use haddowg\JsonApiCodegen\Descriptor\RelationVerb;
use haddowg\JsonApiCodegen\Descriptor\ResourceDescriptor;
use haddowg\JsonApiCodegen\Emit\Generator;
use haddowg\JsonApiCodegen\Emit\GeneratorConfig;
use haddowg\JsonApiCodegen\Emit\PhpTarget;
use haddowg\JsonApiCodegen\Emit\Surface\RelationSource;
use haddowg\JsonApiCodegen\Emit\Writes\WriteModel;
use haddowg\JsonApiCodegen\Spec\SpecDocument;
use haddowg\JsonApiCodegen\Tests\Support\Fixtures;
use haddowg\JsonApiCodegen\Tests\Support\GeneratedOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A document drops every schema component nothing references, and narrows a to-one's linkage per
 * write, read here from core's own witnesses.
 *
 * The witness gives `people` four to-ones. An update may clear `mentor` and `sponsor` but never
 * point them at another person, so the update request and their relationship `PATCH` narrow
 * their linkage to `null`. An update may re-point `manager` but never clear it, and `company` is
 * required, so neither takes `null` there. `takedowns` is only the document input of an action
 * on `videos`, and `companies` is only a linkage target, so neither has a resource schema.
 */
#[CoversClass(DescriptorBuilder::class)]
#[CoversClass(RelationDescriptor::class)]
#[CoversClass(ResourceDescriptor::class)]
#[CoversClass(WriteModel::class)]
#[CoversClass(RelationSource::class)]
final class ContractFiftyFourTest extends TestCase
{
    private const string GENERATED = 'haddowg\\JsonApiCodegen\\Tests\\Golden\\Unions\\';

    /** @return iterable<string, array{string}> */
    public static function witnesses(): iterable
    {
        yield 'the witness' => [Fixtures::witnessPath()];
        yield 'the baseline witness' => [Fixtures::witnessBaselinePath()];
    }

    #[DataProvider('witnesses')]
    public function testEveryDocumentCarriesTheContract(string $path): void
    {
        self::assertSame(54, SpecDocument::fromFile($path)->contract());
    }

    #[DataProvider('witnesses')]
    public function testATypeOnlyAnActionTakesIsReadFromItsCreateRequest(string $path): void
    {
        $document = SpecDocument::fromFile($path);
        self::assertNull($document->findSchema('TakedownsResource'));
        self::assertNull($document->findSchema('TakedownsAttributes'));
        self::assertNotNull($document->findSchema('TakedownsCreateRequest'));

        $api = DescriptorBuilder::build($document);
        $takedowns = $api->resource('takedowns');
        self::assertNotNull($takedowns);
        self::assertFalse($takedowns->rendered);
        self::assertSame([], $takedowns->attributes);
        self::assertSame([], $takedowns->operations);
        self::assertSame(['reason'], \array_keys($takedowns->createAttributes));
        self::assertTrue($takedowns->createAttributes['reason']->required);
        self::assertTrue($takedowns->creatable());
        self::assertNull($takedowns->operation(OperationKind::Create));

        self::assertSame('takedowns', $api->resource('videos')?->actions['takedown']->inputType);
    }

    #[DataProvider('witnesses')]
    public function testATypeThatIsOnlyLinkageIsNotATypeOfTheClient(string $path): void
    {
        $document = SpecDocument::fromFile($path);
        self::assertNull($document->findSchema('CompaniesResource'));
        self::assertNotNull($document->findSchema('CompaniesResourceIdentifier'));

        $api = DescriptorBuilder::build($document);
        self::assertNull($api->resource('companies'));
        self::assertSame(['companies'], $api->resource('people')?->relation('company')?->types);
    }

    public function testADocumentDeclaringEveryResourceSchemaHasNoSuchType(): void
    {
        $unrendered = \array_filter(
            Fixtures::musicCatalogDescriptor()->resources,
            static fn(ResourceDescriptor $resource): bool => !$resource->rendered || $resource->createdByActionOnly,
        );

        self::assertSame([], \array_keys($unrendered));
    }

    public function testATypeOnlyItsWritesNameIsFoundByEachWriteComponent(): void
    {
        $typed = static fn(string $type): array => ['type' => 'object', 'properties' => ['type' => ['type' => 'string', 'const' => $type]]];
        $api = self::build(self::patched([
            'components.schemas.GhostsUpdateRequest' => ['type' => 'object', 'properties' => ['data' => $typed('ghosts')]],
            'components.schemas.PhantomsAtomicAdd' => $typed('phantoms'),
            'components.schemas.WraithsAtomicUpdate' => $typed('wraiths'),
            // A resource schema names the type first, so its write components are never consulted.
            'components.schemas.VideosAtomicAdd' => $typed('videos'),
        ]));

        foreach (['ghosts', 'phantoms', 'wraiths'] as $type) {
            self::assertFalse($api->resource($type)?->rendered, $type);
        }
        self::assertTrue($api->resource('videos')?->rendered);
    }

    public function testTheActionTakesTheTypesCreateForms(): void
    {
        $files = self::generate(Fixtures::witnessJson());

        self::assertStringContainsString("final class TakedownCreate implements CreateInput\n", $files['resource-takedowns.php']);
        self::assertStringContainsString("final class TakedownCreateBuilder implements CreateInput\n", $files['resource-takedowns.php']);
        self::assertStringNotContainsString('class TakedownUpdate', $files['resource-takedowns.php']);
        self::assertStringNotContainsString('class Takedowns', $files['resource-takedowns.php'], 'a type with no endpoint has no accessor');
        self::assertStringNotContainsString('$takedowns', $files['client.php']);
        self::assertStringContainsString('public function takedown(TakedownCreate|TakedownCreateBuilder|array $input): void', $files['resource-videos.php']);
    }

    public function testEachWriteIsNarrowedOnItsOwn(): void
    {
        $people = DescriptorBuilder::build(SpecDocument::fromFile(Fixtures::witnessPath()))->resource('people');
        self::assertNotNull($people);

        foreach (['mentor', 'sponsor'] as $name) {
            $relation = $people->relation($name);
            self::assertNotNull($relation);
            self::assertSame(LinkageNarrowing::None, $relation->createLinkage, $name);
            self::assertSame(LinkageNarrowing::NullOnly, $relation->updateLinkage, $name);
            self::assertSame(LinkageNarrowing::NullOnly, $relation->setLinkage, $name);
            self::assertTrue($relation->permits(RelationVerb::Set), $name);
        }

        $manager = $people->relation('manager');
        self::assertNotNull($manager);
        self::assertSame(LinkageNarrowing::None, $manager->createLinkage);
        self::assertSame(LinkageNarrowing::NonNull, $manager->updateLinkage);
        self::assertSame(LinkageNarrowing::NonNull, $manager->setLinkage);

        $company = $people->relation('company');
        self::assertNotNull($company);
        self::assertSame(LinkageNarrowing::NonNull, $company->createLinkage);
        self::assertSame(LinkageNarrowing::NonNull, $company->updateLinkage);
        self::assertSame(LinkageNarrowing::NonNull, $company->setLinkage);

        self::assertSame(['company', 'mentor', 'sponsor', 'manager'], $people->createRelations);
        self::assertSame(['company', 'mentor', 'sponsor', 'manager'], $people->updateRelations);
    }

    public function testADocumentWithNoClearOnlyToOneNarrowsNothingToNull(): void
    {
        $api = DescriptorBuilder::build(SpecDocument::fromFile(Fixtures::witnessBaselinePath()));

        foreach ($api->resources as $resource) {
            foreach ([...$resource->relations, ...$resource->writeOnlyRelations] as $relation) {
                self::assertNotSame(LinkageNarrowing::NullOnly, $relation->updateLinkage, $resource->type . '.' . $relation->name);
                self::assertNotSame(LinkageNarrowing::NullOnly, $relation->setLinkage, $resource->type . '.' . $relation->name);
            }
        }
        foreach (Fixtures::musicCatalogDescriptor()->resources as $resource) {
            foreach ([...$resource->relations, ...$resource->writeOnlyRelations] as $relation) {
                self::assertSame(LinkageNarrowing::None, $relation->updateLinkage, $resource->type . '.' . $relation->name);
                self::assertSame(LinkageNarrowing::None, $relation->createLinkage, $resource->type . '.' . $relation->name);
                self::assertSame(LinkageNarrowing::None, $relation->setLinkage, $resource->type . '.' . $relation->name);
            }
        }
    }

    public function testTheInputsAreTypedPerWrite(): void
    {
        $people = self::generate(Fixtures::witnessJson())['resource-people.php'];

        // A create takes a person or null for the three, and the alias it names still admits null.
        self::assertStringContainsString(' * @phpstan-type PeopleMentorInput Created<PeopleBase>|Identifier|People|null' . "\n", $people);
        self::assertStringContainsString('company?: Identifier, mentor?: PeopleMentorInput, sponsor?: PeopleSponsorInput, manager?: PeopleManagerInput}', $people);
        // An update takes null alone for the two it may only clear, and no null for the others.
        self::assertStringContainsString('company?: Identifier, mentor?: null, sponsor?: null, manager?: Created<PeopleBase>|Identifier|People}', $people);
        self::assertStringContainsString('        public readonly Missing|null $mentor = Missing::Value,' . "\n", $people);
        self::assertStringContainsString('        public readonly Created|Identifier|People|Missing $manager = Missing::Value,' . "\n", $people);
        self::assertStringContainsString("    public function mentor(null \$mentor): self\n", $people);
        self::assertStringContainsString("    public function manager(Created|Identifier|People \$manager): self\n", $people);
        // The create builder's setter still takes a person.
        self::assertStringContainsString("    public function mentor(Created|Identifier|People|null \$mentor): self\n", $people);
    }

    public function testSetFollowsTheRelationshipPatch(): void
    {
        $people = self::generate(Fixtures::witnessJson())['resource-people.php'];

        self::assertSame('public function set(null $target): void', self::set($people, 'PeopleMentorRelation'));
        self::assertSame('public function set(null $target): void', self::set($people, 'PeopleSponsorRelation'));
        self::assertSame('public function set(Identifier|People $target): void', self::set($people, 'PeopleManagerRelation'));
        self::assertSame('public function set(Identifier $target): void', self::set($people, 'PeopleCompanyRelation'));

        $articles = self::generate(Fixtures::witnessJson())['resource-articles.php'];
        self::assertSame('public function set(Identifier|People|null $target): void', self::set($articles, 'ArticleEditorRelation'), 'a to-one nothing narrows takes either');
    }

    public function testAClearedToOneIsSentAsNull(): void
    {
        GeneratedOutput::load('unions');

        $update = self::GENERATED . 'PeopleUpdate';
        $cleared = (new $update())->mentor(null);
        self::assertSame(
            ['data' => ['type' => 'people', 'id' => '7', 'relationships' => ['mentor' => ['data' => null]]]],
            $cleared->toDocument('7'),
        );

        $fromArray = $update::from(['sponsor' => null, 'manager' => Identifier::of('people', '2')]);
        self::assertSame(
            ['data' => ['type' => 'people', 'id' => '7', 'relationships' => [
                'sponsor' => ['data' => null],
                'manager' => ['data' => ['type' => 'people', 'id' => '2']],
            ]]],
            $fromArray->toDocument('7'),
        );
    }

    public function testACodeAServerCataloguesGetsItsClass(): void
    {
        $patches = [];
        foreach ([
            'RELATIONSHIP_WRITE_PROHIBITED' => ['RelationshipWriteProhibited', 'Writing a relationship is prohibited', '/data/relationships/author'],
            'MEMBER_MOVE_PROHIBITED' => ['MemberMoveProhibited', 'Moving a member is prohibited', '/data/relationships/comments/data/0'],
        ] as $code => [$name, $title, $pointer]) {
            $shape = 'Error403Pointer' . $name;
            $patches['components.schemas.' . $shape] = [
                'title' => $title,
                'allOf' => [
                    ['$ref' => '#/components/schemas/Error'],
                    ['type' => 'object', 'properties' => [
                        'code' => ['anyOf' => [['type' => 'string', 'title' => $title, 'description' => 'What the code means.', 'const' => $code]]],
                        'status' => ['type' => 'string', 'const' => '403'],
                        'source' => ['type' => 'object', 'required' => ['pointer']],
                    ], 'required' => ['code', 'status', 'source']],
                ],
            ];
            $patches['components.schemas.ErrorDocument.properties.errors.items.anyOf.' . $shape] = ['$ref' => '#/components/schemas/' . $shape];
            $patches['components.examples.' . $code] = ['summary' => $title, 'value' => ['errors' => [[
                'status' => '403',
                'code' => $code,
                'title' => $title,
                'detail' => 'It is prohibited!',
                'source' => ['pointer' => $pointer],
            ]]]];
        }

        $json = self::patched($patches);
        $api = self::build($json);
        foreach (['RELATIONSHIP_WRITE_PROHIBITED' => 'RelationshipWriteProhibitedError', 'MEMBER_MOVE_PROHIBITED' => 'MemberMoveProhibitedError'] as $code => $class) {
            $error = $api->error($code);
            self::assertNotNull($error, $code);
            self::assertSame(403, $error->status);
            self::assertSame(ErrorSourceKind::Pointer, $error->source);
            self::assertSame($class, $error->class);
        }

        $errors = self::generate($json)['errors.php'];
        self::assertStringContainsString("final class RelationshipWriteProhibitedError extends Forbidden implements CodedErrorResponse\n", $errors);
        self::assertStringContainsString("final class MemberMoveProhibitedError extends Forbidden implements CodedErrorResponse\n", $errors);
        self::assertStringContainsString("'MEMBER_MOVE_PROHIBITED' => MemberMoveProhibitedError::class,", $errors);
        self::assertStringContainsString("'RELATIONSHIP_WRITE_PROHIBITED' => RelationshipWriteProhibitedError::class,", $errors);
    }

    /** The signature of `set()` on a relationship handle. */
    private static function set(string $source, string $class): string
    {
        $start = \strpos($source, "final class {$class}\n");
        self::assertNotFalse($start, $class);
        self::assertSame(1, \preg_match('/^    (public function set\(.*\): void)$/m', \substr($source, $start), $matches), $class);

        return $matches[1] ?? '';
    }

    /**
     * The witness with a value set at each dotted path, a list taking it as a new item.
     *
     * @param array<string, mixed> $values
     */
    private static function patched(array $values): string
    {
        $document = \json_decode(Fixtures::witnessJson(), true, flags: \JSON_THROW_ON_ERROR);
        foreach ($values as $path => $value) {
            $node = &$document;
            foreach (\explode('.', $path) as $key) {
                self::assertIsArray($node);
                if (\array_is_list($node) && $node !== []) {
                    $key = \count($node);
                }
                $node = &$node[$key];
            }
            $node = $value;
            unset($node);
        }

        return \json_encode($document, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }

    private static function build(string $json): ApiDescriptor
    {
        return DescriptorBuilder::build(SpecDocument::fromJson($json, 'the witness'));
    }

    /** @return array<string, string> */
    private static function generate(string $json): array
    {
        return Generator::default()->generate(
            DescriptorBuilder::build(SpecDocument::fromJson($json, 'the witness')),
            new GeneratorConfig(ContractWitnessTest::NAMESPACE, 'Witness', PhpTarget::Php84),
            'x',
        );
    }
}
