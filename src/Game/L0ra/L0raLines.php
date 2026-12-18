<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\L0ra;

/**
 * L0RA's lines (language domain L0RA, `l0ra_<topic>` => entries '1', '2', ...): picks the next line of a topic from the
 * player's deck and fills the sprintf placeholders (%1$s planet, %2$s resource). Counts the entries at runtime.
 */
final class L0raLines
{
    private readonly L0raDeck $deck;

    /** @param \ArrayAccess<string, mixed> $lng the language with the L0RA domain loaded */
    public function __construct(private readonly \ArrayAccess $lng, private readonly L0raState $memory)
    {
        $this->deck = new L0raDeck($memory->deck);
    }

    /**
     * @return list<string> the lines of a topic, empty when it has none
     */
    public function pool(string $topic): array
    {
        $lines = $this->lng['l0ra_' . $topic];

        return is_array($lines) ? array_values(array_filter($lines, is_string(...))) : [];
    }

    /**
     * The next line of a topic.
     *
     * @param list<string> $params placeholder values
     * @return array{topic: string, text: string, face: string}|null null when the topic has no lines
     */
    public function line(string $topic, array $params = []): ?array
    {
        $pool = $this->pool($topic);
        if ($pool === []) {
            return null;
        }

        $text = $pool[$this->deck->next($topic, count($pool))];
        $this->remember();

        return $this->result($topic, $text, $params);
    }

    /**
     * One random line of all that are left in the topics together (see L0raDeck::draw()).
     *
     * @param list<string> $topics
     * @return array{topic: string, text: string, face: string}|null
     */
    public function random(array $topics): ?array
    {
        $pools = [];
        foreach ($topics as $topic) {
            $pools[$topic] = $this->pool($topic);
        }
        $groups = array_filter(array_map(count(...), $pools));
        if ($groups === []) {
            return null;
        }
        [$topic, $index] = $this->deck->draw($groups);
        $this->remember();

        return $this->result($topic, $pools[$topic][$index], []);
    }

    /** Hands the deck back to her memory (written with it). */
    private function remember(): void
    {
        $this->memory->deck = $this->deck->toArray();
        $this->memory->dirty = true;
    }

    /**
     * @param list<string> $params
     * @return array{topic: string, text: string, face: string}
     */
    private function result(string $topic, string $text, array $params): array
    {
        try {
            $text = $params === [] ? $text : vsprintf($text, $params);
        } catch (\ValueError) {
            // a line with a placeholder the engine does not pass: say it as written
        }

        return ['topic' => $topic, 'text' => $text, 'face' => L0raTopics::face($topic)];
    }
}
