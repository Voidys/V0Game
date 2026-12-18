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
use V0Game\CodeStyle\ParameterAlignmentFixer;

require_once dirname(__DIR__, 3) . '/tools/cs/ParameterAlignmentFixer.php';

/**
 * Verifies vertical column alignment across regular parameters and PHP 8 constructor-promoted properties.
 */
final class ParameterAlignmentFixerTest extends TestCase
{
    private ParameterAlignmentFixer $fixer;

    protected function setUp(): void
    {
        $this->fixer = new ParameterAlignmentFixer();
    }

    public function testAlignsRegularParametersAndDefaults(): void
    {
        $input = <<<'PHP'
<?php
class Demo
{
    public function run(
        string $area,
        int $id,
        string $mode = 'show',
        array $requirements = [],
        int $priority = 10,
    ): void {}
}
PHP;

        $expected = <<<'PHP'
<?php
class Demo
{
    public function run(
        string $area,
        int    $id,
        string $mode         = 'show',
        array  $requirements = [],
        int    $priority     = 10,
    ): void {}
}
PHP;

        $this->assertFixerOutput($expected, $input);
    }

    public function testAlignsPromotedPropertiesWithUniformAndMixedModifiers(): void
    {
        $input = <<<'PHP'
<?php
class Service
{
    public function __construct(
        private readonly Database $db,
        protected ConfigRegistry $configs,
        private Singleton $state,
    ) {}
}
PHP;

        $expected = <<<'PHP'
<?php
class Service
{
    public function __construct(
        private readonly Database       $db,
        protected        ConfigRegistry $configs,
        private          Singleton      $state,
    ) {}
}
PHP;

        $this->assertFixerOutput($expected, $input);
    }

    public function testAlignsMixedPromotedAndRegularParameters(): void
    {
        $input = <<<'PHP'
<?php
class MixedService
{
    public function __construct(
        private readonly Database $db,
        private ConfigRegistry $configs,
        string $mode = 'show',
        ?int $timeout = null,
    ) {}
}
PHP;

        $expected = <<<'PHP'
<?php
class MixedService
{
    public function __construct(
        private readonly Database $db,
        private ConfigRegistry    $configs,
        string                    $mode    = 'show',
        ?int                      $timeout = null,
    ) {}
}
PHP;

        $this->assertFixerOutput($expected, $input);
    }

    public function testPreservesAttributesVariadicAndReferences(): void
    {
        $input = <<<'PHP'
<?php
class AttrService
{
    public function __construct(
        #[Autowire(param: 'kernel.debug')]
        private readonly bool $debug,
        private readonly string $env = 'prod',
        array &$out = [],
        string ...$tags,
    ) {}
}
PHP;

        $expected = <<<'PHP'
<?php
class AttrService
{
    public function __construct(
        #[Autowire(param: 'kernel.debug')]
        private readonly bool   $debug,
        private readonly string $env  = 'prod',
        array                   &$out = [],
        string                  ...$tags,
    ) {}
}
PHP;

        $this->assertFixerOutput($expected, $input);
    }

    public function testLeavesSingleLineParameterListsUntouched(): void
    {
        $input = <<<'PHP'
<?php
function add(int $a, int $b = 1): int { return $a + $b; }
PHP;

        $this->assertFixerOutput($input, $input);
    }

    private function assertFixerOutput(string $expected, string $input): void
    {
        $tokens = Tokens::fromCode($input);
        $this->fixer->fix(new \SplFileInfo(__FILE__), $tokens);
        self::assertSame($expected, $tokens->generateCode());

        // Idempotency check: running a second time produces identical output.
        $tokensSecond = Tokens::fromCode($tokens->generateCode());
        $this->fixer->fix(new \SplFileInfo(__FILE__), $tokensSecond);
        self::assertSame($expected, $tokensSecond->generateCode());
    }
}
