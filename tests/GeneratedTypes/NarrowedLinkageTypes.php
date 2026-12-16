<?php

declare(strict_types=1);

namespace haddowg\JsonApiCodegen\Tests\GeneratedTypes;

use haddowg\JsonApiCodegen\Tests\Golden\Witness\People;
use haddowg\JsonApiCodegen\Tests\Golden\Witness\WitnessClient;

/**
 * What each write of the `witness` generated output takes for a to-one the server narrows: an
 * update may clear `mentor` but never point it at another person, and may re-point `manager` but
 * never clear it, while a create takes a person or `null` for both.
 *
 * Analysed by `composer phpstan-generated` and never executed. Each ignored line is an input
 * PHPStan must reject: an ignore that matches no error fails the analysis.
 */
final class NarrowedLinkageTypes
{
    public function aCreateTakesAPersonOrNull(): void
    {
        People::create(['name' => 'Ada', 'mentor' => People::ref('2'), 'manager' => null]);
        People::create(['name' => 'Ada', 'mentor' => null, 'manager' => People::ref('2')]);
        People::create()->name('Ada')->mentor(People::ref('2'))->manager(null);
    }

    public function anUpdateClearsWhatItMayNotRePoint(): void
    {
        People::update(['mentor' => null, 'sponsor' => null]);
        People::update()->mentor(null)->sponsor(null);

        // @phpstan-ignore argument.type
        People::update(['mentor' => People::ref('2')]);
        // @phpstan-ignore argument.type
        People::update()->mentor(People::ref('2'));
    }

    public function anUpdateRePointsWhatItMayNotClear(): void
    {
        People::update(['manager' => People::ref('2')]);
        People::update()->manager(People::ref('2'));

        // @phpstan-ignore argument.type
        People::update(['manager' => null]);
        // @phpstan-ignore argument.type
        People::update()->manager(null);
    }

    public function setFollowsTheRelationshipPatch(WitnessClient $client): void
    {
        $person = $client->people->id('1');

        $person->mentor()->set(null);
        $person->manager()->set(People::ref('2'));

        // @phpstan-ignore argument.type
        $person->mentor()->set(People::ref('2'));
        // @phpstan-ignore argument.type
        $person->manager()->set(null);
    }
}
