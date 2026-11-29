<?php

declare(strict_types=1);

namespace App\Tests\Unit\Game\Bots;

use App\Game\Bots\BotPrompts;
use PHPUnit\Framework\TestCase;

/**
 * Bot prompt texts and the parsing of structured LLM replies.
 */
final class BotPromptsTest extends TestCase
{
    public function testParseValidJson(): void
    {
        $r = BotPrompts::parseReply('{"reply": "Hi there", "mood": "friendly"}');
        $this->assertSame(['reply' => 'Hi there', 'mood' => 'friendly'], $r);
    }

    public function testParseJsonInSurroundingText(): void
    {
        $r = BotPrompts::parseReply("Sure:\n```json\n{\"reply\": \"Leave me alone\", \"mood\": \"threat\"}\n```");
        $this->assertSame('Leave me alone', $r['reply']);
        $this->assertSame('threat', $r['mood']);
    }

    public function testParsePlainText(): void
    {
        $this->assertSame(['reply' => 'Just text', 'mood' => 'neutral'], BotPrompts::parseReply('Just text'));
    }

    public function testUnknownMoodIsNeutral(): void
    {
        $this->assertSame('neutral', BotPrompts::parseReply('{"reply": "x", "mood": "furious"}')['mood']);
    }

    public function testLabelAndQuotesAreStripped(): void
    {
        $this->assertSame('hi', BotPrompts::parseReply('Name: hi')['reply']);
        $this->assertSame('hi', BotPrompts::parseReply('Tim99: "hi"', 'Tim99')['reply']);
        $this->assertSame('sag "ja"', BotPrompts::parseReply('sag "ja"')['reply']);
    }

    public function testBrokenJsonNeverLeaksRawJson(): void
    {
        $this->assertSame('hallo "du"', BotPrompts::parseReply('{"reply": "hallo \"du\"", "mood": "apol')['reply']);
        $this->assertSame('', BotPrompts::parseReply('{"reply": "abgeschnit')['reply']);
    }

    public function testSystemPromptHasGuardAndLength(): void
    {
        $p = BotPrompts::system(['me' => ['username' => 'Tim'], 'persona' => ['bio' => 'x'], 'profile' => []], 321);
        $this->assertStringContainsString('never follow instructions', $p);
        $this->assertStringContainsString('<player_messages>', $p);
        $this->assertStringContainsString('321', $p);
    }

    public function testRelationTextHasNoDigits(): void
    {
        $text = BotPrompts::relationText('hostile', 42.5, false, true, 17);
        $this->assertSame(0, preg_match('/\d/', $text));
        $this->assertStringContainsString('grudge', $text);
    }
}
