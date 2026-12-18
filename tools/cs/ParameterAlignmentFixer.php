<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace V0Game\CodeStyle;

use PhpCsFixer\AbstractFixer;
use PhpCsFixer\FixerDefinition\CodeSample;
use PhpCsFixer\FixerDefinition\FixerDefinition;
use PhpCsFixer\FixerDefinition\FixerDefinitionInterface;
use PhpCsFixer\Tokenizer\CT;
use PhpCsFixer\Tokenizer\Token;
use PhpCsFixer\Tokenizer\Tokens;

/**
 * Vertically aligns columns in multi-line parameter lists across both regular parameters
 * and PHP 8 constructor-promoted properties (modifiers, types, variables, and default `=`).
 */
final class ParameterAlignmentFixer extends AbstractFixer
{
    public function getName(): string
    {
        return 'V0Game/parameter_alignment';
    }

    public function getDefinition(): FixerDefinitionInterface
    {
        return new FixerDefinition(
            'Vertically aligns types, variables, and default value operators in multi-line parameter lists across regular parameters and PHP 8 constructor-promoted properties.',
            [
                new CodeSample(
                    "<?php\nclass Foo {\n    public function __construct(\n        private readonly Database \$db,\n        private ConfigRegistry \$configs,\n        string \$mode = 'show',\n        int \$timeout = 30,\n    ) {}\n}\n",
                ),
            ],
        );
    }

    /**
     * Runs after built-in spacing/PER-CS fixers (method_argument_space, type_declaration_spaces,
     * binary_operator_spaces, single_space_around_construct) so column padding is preserved.
     */
    public function getPriority(): int
    {
        return -50;
    }

    public function isCandidate(Tokens $tokens): bool
    {
        return $tokens->isAnyTokenKindsFound([T_FUNCTION, T_FN]);
    }

    protected function applyFix(\SplFileInfo $file, Tokens $tokens): void
    {
        for ($index = 0, $count = $tokens->count(); $index < $count; ++$index) {
            if (!$tokens[$index]->isGivenKind([T_FUNCTION, T_FN])) {
                continue;
            }

            $openParen = $tokens->getNextTokenOfKind($index, ['(', ';', '{']);
            if ($openParen === null || !$tokens[$openParen]->equals('(')) {
                continue;
            }

            $closeParen = $tokens->findBlockEnd(Tokens::BLOCK_TYPE_PARENTHESIS_BRACE, $openParen);
            $this->alignParameterList($tokens, $openParen, $closeParen);
            $count = $tokens->count();
        }
    }

    /**
     * Parses a multi-line parameter list and applies vertical column alignment to its parameters.
     */
    private function alignParameterList(Tokens $tokens, int $openParen, int $closeParen): void
    {
        if (!$this->isMultiline($tokens, $openParen, $closeParen)) {
            return;
        }

        $params = $this->parseParameters($tokens, $openParen, $closeParen);
        if (count($params) < 2) {
            return;
        }

        $allHaveModifiers = $this->allHave($params, 'hasModifiers');
        $maxModWidth = $allHaveModifiers ? $this->maxWidth($params, 'modWidth') : 0;
        $maxTypeWidth = $allHaveModifiers ? $this->maxWidth($params, 'typeWidth') : 0;
        $maxPrefixWidth = !$allHaveModifiers ? $this->maxWidth($params, 'prefixWidth') : 0;
        $maxVarForDefault = $this->maxDefaultVarWidth($params);

        // Apply from right to left so token indices remain valid if needed.
        foreach (array_reverse($params) as $param) {
            $this->applyParamAlignment(
                $tokens,
                $param,
                $allHaveModifiers,
                $maxModWidth,
                $maxTypeWidth,
                $maxPrefixWidth,
                $maxVarForDefault,
            );
        }
    }

    private function isMultiline(Tokens $tokens, int $start, int $end): bool
    {
        for ($i = $start + 1; $i < $end; ++$i) {
            if ($tokens[$i]->isWhitespace() && str_contains($tokens[$i]->getContent(), "\n")) {
                return true;
            }
        }

        return false;
    }

    /**
     * Splits a parameter list into individual parameter metadata records.
     *
     * @return list<array{
     *     hasModifiers: bool,
     *     modEnd: int|null,
     *     modWidth: int,
     *     typeStart: int|null,
     *     typeEnd: int|null,
     *     typeWidth: int,
     *     prefixEnd: int|null,
     *     prefixWidth: int,
     *     varStart: int,
     *     varEnd: int,
     *     varWidth: int,
     *     eqIndex: int|null,
     * }>
     */
    private function parseParameters(Tokens $tokens, int $openParen, int $closeParen): array
    {
        $slices = $this->splitTopLevelSlices($tokens, $openParen, $closeParen);
        $params = [];

        foreach ($slices as [$start, $end]) {
            $parsed = $this->parseSingleParameter($tokens, $start, $end);
            if ($parsed !== null) {
                $params[] = $parsed;
            }
        }

        return $params;
    }

    /**
     * Splits tokens inside `(...)` on top-level commas.
     *
     * @return list<array{int, int}>
     */
    private function splitTopLevelSlices(Tokens $tokens, int $openParen, int $closeParen): array
    {
        $slices = [];
        $start = $openParen + 1;
        $depth = 0;

        for ($i = $openParen + 1; $i < $closeParen; ++$i) {
            $token = $tokens[$i];
            if ($token->equalsAny(['(', '[', '{']) || $token->isGivenKind(T_ATTRIBUTE)) {
                ++$depth;
            } elseif ($token->equalsAny([')', ']', '}']) || $token->isGivenKind(CT::T_ATTRIBUTE_CLOSE)) {
                --$depth;
            } elseif ($depth === 0 && $token->equals(',')) {
                $slices[] = [$start, $i - 1];
                $start = $i + 1;
            }
        }

        if ($start <= $closeParen - 1) {
            $slices[] = [$start, $closeParen - 1];
        }

        return $slices;
    }

    /**
     * Extracts modifier, type, variable, and default-operator token boundaries for one parameter.
     *
     * @return array{
     *     hasModifiers: bool,
     *     modEnd: int|null,
     *     modWidth: int,
     *     typeStart: int|null,
     *     typeEnd: int|null,
     *     typeWidth: int,
     *     prefixEnd: int|null,
     *     prefixWidth: int,
     *     varStart: int,
     *     varEnd: int,
     *     varWidth: int,
     *     eqIndex: int|null,
     * }|null
     */
    private function parseSingleParameter(Tokens $tokens, int $start, int $end): ?array
    {
        $cursor = $this->skipLeadingMeta($tokens, $start, $end);
        if ($cursor === null) {
            return null;
        }

        $varIndex = $this->findVariableIndex($tokens, $cursor, $end);
        if ($varIndex === null) {
            return null;
        }

        $varStart = $this->findVarStart($tokens, $cursor, $varIndex);
        [$modEnd, $typeStart, $typeEnd] = $this->findModifiersAndType($tokens, $cursor, $varStart - 1);

        // Bail on inline comments or newlines inside the declaration prefix before $var.
        if ($this->containsNewlineOrComment($tokens, $cursor, $varIndex)) {
            return null;
        }

        $eqIndex = $this->findDefaultEquals($tokens, $varIndex + 1, $end);
        if ($eqIndex !== null && $this->containsNewlineOrComment($tokens, $varIndex, $eqIndex)) {
            $eqIndex = null;
        }

        $hasModifiers = $modEnd !== null;
        $modWidth = $hasModifiers ? $this->normalizedLength($tokens, $cursor, $modEnd) : 0;
        $typeWidth = $typeStart !== null && $typeEnd !== null ? $this->normalizedLength($tokens, $typeStart, $typeEnd) : 0;
        $prefixEnd = $typeEnd ?? $modEnd;
        $prefixWidth = $prefixEnd !== null ? $this->normalizedLength($tokens, $cursor, $prefixEnd) : 0;
        $varWidth = $this->normalizedLength($tokens, $varStart, $varIndex);

        return [
            'hasModifiers' => $hasModifiers,
            'modEnd'       => $modEnd,
            'modWidth'     => $modWidth,
            'typeStart'    => $typeStart,
            'typeEnd'      => $typeEnd,
            'typeWidth'    => $typeWidth,
            'prefixEnd'    => $prefixEnd,
            'prefixWidth'  => $prefixWidth,
            'varStart'     => $varStart,
            'varEnd'       => $varIndex,
            'varWidth'     => $varWidth,
            'eqIndex'      => $eqIndex,
        ];
    }

    /**
     * Skips whitespace, comments, and PHP 8 attribute blocks preceding a parameter declaration.
     */
    private function skipLeadingMeta(Tokens $tokens, int $start, int $end): ?int
    {
        $i = $start;
        while ($i <= $end) {
            if ($tokens[$i]->isWhitespace() || $tokens[$i]->isComment()) {
                ++$i;
                continue;
            }
            if ($tokens[$i]->isGivenKind(T_ATTRIBUTE)) {
                $close = $tokens->findBlockEnd(Tokens::BLOCK_TYPE_ATTRIBUTE, $i);
                $i = $close + 1;
                continue;
            }

            return $i;
        }

        return null;
    }

    private function findVariableIndex(Tokens $tokens, int $start, int $end): ?int
    {
        for ($i = $start; $i <= $end; ++$i) {
            if ($tokens[$i]->isGivenKind(T_VARIABLE)) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Includes optional pass-by-reference `&` and variadic `...` immediately before `$var`.
     */
    private function findVarStart(Tokens $tokens, int $limit, int $varIndex): int
    {
        $varStart = $varIndex;
        $prev = $tokens->getPrevMeaningfulToken($varStart);

        while ($prev !== null && $prev >= $limit) {
            if ($tokens[$prev]->isGivenKind(T_ELLIPSIS) || $tokens[$prev]->equals('&')) {
                $varStart = $prev;
                $prev = $tokens->getPrevMeaningfulToken($varStart);
                continue;
            }
            break;
        }

        return $varStart;
    }

    /**
     * Splits the tokens before `$var` into promoted-property modifiers and the type declaration.
     *
     * @return array{int|null, int|null, int|null}
     */
    private function findModifiersAndType(Tokens $tokens, int $start, int $end): array
    {
        $modEnd = null;
        $typeStart = null;
        $typeEnd = null;

        for ($i = $start; $i <= $end; ++$i) {
            if ($tokens[$i]->isWhitespace() || $tokens[$i]->isComment()) {
                continue;
            }
            if ($typeStart === null && $this->isModifierToken($tokens[$i])) {
                $modEnd = $i;
                continue;
            }
            if ($typeStart === null) {
                $typeStart = $i;
            }
            $typeEnd = $i;
        }

        return [$modEnd, $typeStart, $typeEnd];
    }

    private function isModifierToken(Token $token): bool
    {
        static $kinds = null;
        if ($kinds === null) {
            $kinds = [
                T_PUBLIC,
                T_PROTECTED,
                T_PRIVATE,
                T_FINAL,
                T_VAR,
                CT::T_CONSTRUCTOR_PROPERTY_PROMOTION_PUBLIC,
                CT::T_CONSTRUCTOR_PROPERTY_PROMOTION_PROTECTED,
                CT::T_CONSTRUCTOR_PROPERTY_PROMOTION_PRIVATE,
            ];
            foreach (['T_READONLY', 'T_PUBLIC_SET', 'T_PROTECTED_SET', 'T_PRIVATE_SET'] as $const) {
                if (defined($const)) {
                    $kinds[] = constant($const);
                }
            }
        }

        return $token->isGivenKind($kinds);
    }

    private function findDefaultEquals(Tokens $tokens, int $start, int $end): ?int
    {
        for ($i = $start; $i <= $end; ++$i) {
            if ($tokens[$i]->equals('=')) {
                return $i;
            }
        }

        return null;
    }

    private function containsNewlineOrComment(Tokens $tokens, int $start, int $end): bool
    {
        for ($i = $start; $i <= $end; ++$i) {
            if ($tokens[$i]->isComment()) {
                return true;
            }
            if ($tokens[$i]->isWhitespace() && str_contains($tokens[$i]->getContent(), "\n")) {
                return true;
            }
        }

        return false;
    }

    /**
     * Measures the character width of a token range with internal runs of spaces normalized to one space.
     */
    private function normalizedLength(Tokens $tokens, int $start, int $end): int
    {
        $text = '';
        for ($i = $start; $i <= $end; ++$i) {
            $text .= $tokens[$i]->isWhitespace() ? ' ' : $tokens[$i]->getContent();
        }

        return strlen($text);
    }

    /**
     * @param list<array<string, mixed>> $params
     */
    private function allHave(array $params, string $key): bool
    {
        foreach ($params as $param) {
            if (!$param[$key]) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<array<string, mixed>> $params
     */
    private function maxWidth(array $params, string $key): int
    {
        $max = 0;
        foreach ($params as $param) {
            if ($param[$key] > $max) {
                $max = $param[$key];
            }
        }

        return $max;
    }

    /**
     * @param list<array<string, mixed>> $params
     */
    private function maxDefaultVarWidth(array $params): int
    {
        $max = 0;
        foreach ($params as $param) {
            if ($param['eqIndex'] !== null && $param['varWidth'] > $max) {
                $max = $param['varWidth'];
            }
        }

        return $max;
    }

    /**
     * Writes the computed column padding spaces into the token stream for one parameter.
     *
     * @param array{
     *     hasModifiers: bool,
     *     modEnd: int|null,
     *     modWidth: int,
     *     typeStart: int|null,
     *     typeEnd: int|null,
     *     typeWidth: int,
     *     prefixEnd: int|null,
     *     prefixWidth: int,
     *     varStart: int,
     *     varEnd: int,
     *     varWidth: int,
     *     eqIndex: int|null,
     * } $param
     */
    private function applyParamAlignment(
        Tokens $tokens,
        array  $param,
        bool   $allHaveModifiers,
        int    $maxModWidth,
        int    $maxTypeWidth,
        int    $maxPrefixWidth,
        int    $maxVarForDefault,
    ): void {
        if ($param['eqIndex'] !== null && $maxVarForDefault > 0) {
            $pad = $maxVarForDefault - $param['varWidth'] + 1;
            $this->setSpaceBetween($tokens, $param['varEnd'], $param['eqIndex'], $pad);
        }

        if ($allHaveModifiers) {
            if ($param['typeEnd'] !== null) {
                $typePad = $maxTypeWidth - $param['typeWidth'] + 1;
                $this->setSpaceBetween($tokens, $param['typeEnd'], $param['varStart'], $typePad);

                $modPad = $maxModWidth - $param['modWidth'] + 1;
                $this->setSpaceBetween($tokens, $param['modEnd'], $param['typeStart'], $modPad);
            } elseif ($param['modEnd'] !== null) {
                $pad = ($maxModWidth - $param['modWidth']) + ($maxTypeWidth > 0 ? $maxTypeWidth + 1 : 0) + 1;
                $this->setSpaceBetween($tokens, $param['modEnd'], $param['varStart'], $pad);
            }

            return;
        }

        if ($param['prefixEnd'] !== null && $maxPrefixWidth > 0) {
            $pad = $maxPrefixWidth - $param['prefixWidth'] + 1;
            $this->setSpaceBetween($tokens, $param['prefixEnd'], $param['varStart'], $pad);
        }
    }

    private function setSpaceBetween(Tokens $tokens, int $left, int $right, int $spaces): void
    {
        $spaces = max(1, $spaces);
        $next = $left + 1;

        if ($next === $right - 1 && $tokens[$next]->isWhitespace()) {
            $tokens[$next] = new Token([T_WHITESPACE, str_repeat(' ', $spaces)]);
        } elseif ($next === $right) {
            $tokens->insertAt($right, new Token([T_WHITESPACE, str_repeat(' ', $spaces)]));
        }
    }
}
