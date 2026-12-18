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
 * Expands dense single-line associative arrays (3+ key-value pairs, or 2+ entries with nested arrays)
 * into multi-line arrays so array_indentation, trailing_comma_in_multiline, and binary_operator_spaces
 * can format and align them consistently. Attributes (#[...]) are left untouched.
 */
final class MultilineArrayFixer extends AbstractFixer
{
    public function getName(): string
    {
        return 'V0Game/multiline_array_formatting';
    }

    public function getDefinition(): FixerDefinitionInterface
    {
        return new FixerDefinition(
            'Expands multi-entry single-line associative arrays (3+ key-value entries, or 2+ entries with nested arrays) into multi-line arrays.',
            [
                new CodeSample(
                    "<?php\n\$modes = ['index' => 'LOGIN', 'game' => 'INGAME', 'admin' => 'ADMIN'];\n",
                ),
            ],
        );
    }

    /**
     * Runs before array_indentation, trailing_comma_in_multiline, and binary_operator_spaces
     * so built-in fixers handle final indentation, trailing commas, and `=>` alignment.
     */
    public function getPriority(): int
    {
        return 40;
    }

    public function isCandidate(Tokens $tokens): bool
    {
        return $tokens->isTokenKindFound(CT::T_ARRAY_SQUARE_BRACE_OPEN)
            && $tokens->isTokenKindFound(T_DOUBLE_ARROW);
    }

    protected function applyFix(\SplFileInfo $file, Tokens $tokens): void
    {
        // Iterate from end to start so inner arrays are expanded cleanly without shifting outer indices.
        for ($index = $tokens->count() - 1; $index >= 0; --$index) {
            if (!$tokens[$index]->isGivenKind(CT::T_ARRAY_SQUARE_BRACE_OPEN)) {
                continue;
            }

            if ($this->isInsideAttribute($tokens, $index)) {
                continue;
            }

            $closeIndex = $tokens->findBlockEnd(Tokens::BLOCK_TYPE_ARRAY_SQUARE_BRACE, $index);
            if ($this->isMultiline($tokens, $index, $closeIndex)) {
                continue;
            }

            $commas = $this->findTopLevelCommasAndStats($tokens, $index, $closeIndex);
            $lineLen = $this->measureLineLength($tokens, $index, $closeIndex);
            if (!$this->shouldExpand($commas['arrows'], $commas['hasNestedArray'], $lineLen)) {
                continue;
            }

            $this->expandArray($tokens, $index, $closeIndex, $commas['commas']);
        }
    }

    private function shouldExpand(int $arrowCount, bool $hasNestedArray, int $lineLength): bool
    {
        return $arrowCount >= 4
            || ($arrowCount >= 2 && $hasNestedArray)
            || ($arrowCount >= 2 && $lineLength > 100);
    }

    private function measureLineLength(Tokens $tokens, int $open, int $close): int
    {
        $len = strlen($this->detectLineIndent($tokens, $open));
        for ($i = $open - 1; $i >= 0; --$i) {
            if ($tokens[$i]->isWhitespace() && str_contains($tokens[$i]->getContent(), "\n")) {
                break;
            }
            $len += strlen($tokens[$i]->getContent());
        }
        for ($i = $open; $i <= $close; ++$i) {
            $len += strlen($tokens[$i]->getContent());
        }

        return $len;
    }

    private function isMultiline(Tokens $tokens, int $open, int $close): bool
    {
        for ($i = $open + 1; $i < $close; ++$i) {
            if ($tokens[$i]->isWhitespace() && str_contains($tokens[$i]->getContent(), "\n")) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks whether a token sits inside a PHP 8 attribute (`#[...]`).
     */
    private function isInsideAttribute(Tokens $tokens, int $index): bool
    {
        $attrDepth = 0;
        for ($i = $index - 1; $i >= 0; --$i) {
            if ($tokens[$i]->isGivenKind(CT::T_ATTRIBUTE_CLOSE)) {
                ++$attrDepth;
            } elseif ($tokens[$i]->isGivenKind(T_ATTRIBUTE)) {
                if ($attrDepth === 0) {
                    return true;
                }
                --$attrDepth;
            } elseif ($tokens[$i]->equalsAny([';', '{', '}']) && $attrDepth === 0) {
                return false;
            }
        }

        return false;
    }

    /**
     * Collects top-level comma positions, `=>` count, and nested-array presence inside `[...]`.
     *
     * @return array{commas: list<int>, arrows: int, hasNestedArray: bool}
     */
    private function findTopLevelCommasAndStats(Tokens $tokens, int $open, int $close): array
    {
        $commas = [];
        $arrows = 0;
        $hasNestedArray = false;
        $depth = 0;

        for ($i = $open + 1; $i < $close; ++$i) {
            $token = $tokens[$i];
            if ($token->isGivenKind(CT::T_ARRAY_SQUARE_BRACE_OPEN) || $token->equalsAny(['(', '[', '{'])) {
                if ($token->isGivenKind(CT::T_ARRAY_SQUARE_BRACE_OPEN)) {
                    $hasNestedArray = true;
                }
                ++$depth;
            } elseif ($token->isGivenKind(CT::T_ARRAY_SQUARE_BRACE_CLOSE) || $token->equalsAny([')', ']', '}'])) {
                --$depth;
            } elseif ($depth === 0) {
                if ($token->equals(',')) {
                    $commas[] = $i;
                } elseif ($token->isGivenKind(T_DOUBLE_ARROW)) {
                    ++$arrows;
                }
            }
        }

        return [
            'commas'         => $commas,
            'arrows'         => $arrows,
            'hasNestedArray' => $hasNestedArray,
        ];
    }

    /**
     * Inserts line breaks after `[`, after each top-level comma, and before `]`.
     *
     * @param list<int> $commas
     */
    private function expandArray(Tokens $tokens, int $open, int $close, array $commas): void
    {
        $baseIndent = $this->detectLineIndent($tokens, $open);
        $itemIndent = $baseIndent . '    ';

        // Insert newline before closing `]`.
        $prevBeforeClose = $close - 1;
        if ($tokens[$prevBeforeClose]->isWhitespace()) {
            $tokens[$prevBeforeClose] = new Token([T_WHITESPACE, "\n" . $baseIndent]);
        } else {
            $tokens->insertAt($close, new Token([T_WHITESPACE, "\n" . $baseIndent]));
        }

        // Replace whitespace after each top-level comma (right to left).
        foreach (array_reverse($commas) as $commaIndex) {
            $next = $commaIndex + 1;
            if ($tokens[$next]->isWhitespace()) {
                $tokens[$next] = new Token([T_WHITESPACE, "\n" . $itemIndent]);
            } else {
                $tokens->insertAt($next, new Token([T_WHITESPACE, "\n" . $itemIndent]));
            }
        }

        // Insert newline after opening `[`.
        $afterOpen = $open + 1;
        if ($tokens[$afterOpen]->isWhitespace()) {
            $tokens[$afterOpen] = new Token([T_WHITESPACE, "\n" . $itemIndent]);
        } else {
            $tokens->insertAt($afterOpen, new Token([T_WHITESPACE, "\n" . $itemIndent]));
        }
    }

    private function detectLineIndent(Tokens $tokens, int $index): string
    {
        for ($i = $index - 1; $i >= 0; --$i) {
            if (!$tokens[$i]->isWhitespace()) {
                continue;
            }
            $content = $tokens[$i]->getContent();
            $nlPos = strrpos($content, "\n");
            if ($nlPos !== false) {
                return substr($content, $nlPos + 1);
            }
        }

        return '';
    }
}
