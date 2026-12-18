<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Game\Faq;

use App\Game\Faq\FaqGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** `requires`: a config flag, `module:MODULE_X`, or a list of both. */
final class FaqGateTest extends TestCase
{
    /** @return iterable<string, array{mixed, bool}> */
    public static function cases(): iterable
    {
        yield 'none' => [null, true];
        yield 'empty string' => ['', true];
        yield 'flag on' => ['l0ra_enabled', true];
        yield 'flag off' => ['relics_enabled', false];
        yield 'flag zero string' => ['zero_flag', false];
        yield 'flag unknown' => ['nope_enabled', false];
        yield 'module on' => ['module:MODULE_CHAT', true];
        yield 'module off' => ['module:MODULE_VOTING', false];
        yield 'module unknown' => ['module:MODULE_NOPE', false];
        yield 'list all hold' => [['l0ra_enabled', 'module:MODULE_CHAT'], true];
        yield 'list one fails' => [['l0ra_enabled', 'relics_enabled'], false];
        yield 'odd type' => [12, false];
    }

    #[DataProvider('cases')]
    public function testAllows(mixed $requires, bool $expected): void
    {
        $gate = new FaqGate(
            static fn(string $key): mixed => [
                'l0ra_enabled'   => '1',
                'relics_enabled' => 0,
                'zero_flag'      => '0',
            ][$key] ?? null,
            static fn(string $name): ?int => ['MODULE_CHAT' => 1, 'MODULE_VOTING' => 2][$name] ?? null,
            static fn(int $id): bool => $id === 1,
        );
        $this->assertSame($expected, $gate->allows($requires));
    }
}
