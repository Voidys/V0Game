<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\CodeStyle;

use PhpCsFixer\Tokenizer\Tokens;
use PHPUnit\Framework\TestCase;
use V0Game\CodeStyle\MultilineArrayFixer;

require_once dirname(__DIR__, 3) . '/tools/cs/MultilineArrayFixer.php';

/**
 * Verifies expansion of dense single-line associative arrays into multi-line arrays.
 */
final class MultilineArrayFixerTest extends TestCase
{
    private MultilineArrayFixer $fixer;

    protected function setUp(): void
    {
        $this->fixer = new MultilineArrayFixer();
    }

    public function testExpandsAssociativeArrayWithFourOrMoreEntries(): void
    {
        $input = <<<'PHP'
<?php
$modes = ['index' => 'LOGIN', 'game' => 'INGAME', 'admin' => 'ADMIN', 'account' => 'ACCOUNT'];
PHP;

        $expected = <<<'PHP'
<?php
$modes = [
    'index' => 'LOGIN',
    'game' => 'INGAME',
    'admin' => 'ADMIN',
    'account' => 'ACCOUNT'
];
PHP;

        $this->assertFixerOutput($expected, $input);
    }

    public function testKeepsShortTwoEntryAndAttributeArraysInline(): void
    {
        $input = <<<'PHP'
<?php
#[Route('/x', defaults: ['a' => 1, 'b' => 2, 'c' => 3])]
class Demo
{
    public const PAIR = ['a' => 1, 'b' => 2];
}
PHP;

        $this->assertFixerOutput($input, $input);
    }

    private function assertFixerOutput(string $expected, string $input): void
    {
        $tokens = Tokens::fromCode($input);
        $this->fixer->fix(new \SplFileInfo(__FILE__), $tokens);
        self::assertSame($expected, $tokens->generateCode());

        // Idempotency check.
        $tokensSecond = Tokens::fromCode($tokens->generateCode());
        $this->fixer->fix(new \SplFileInfo(__FILE__), $tokensSecond);
        self::assertSame($expected, $tokensSecond->generateCode());
    }
}
