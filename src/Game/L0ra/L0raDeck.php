<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\L0ra;

/**
 * Which of L0RA's lines a player has heard. Each group plays every line, in random order, before one comes
 * back; a new round opens with the half played longest ago. Lines added to a group later come up early.
 */
final class L0raDeck
{
    public const NEW_CHANCE = 33;

    /** @var array<string, list<int>> group => lines heard this round, oldest first */
    private array $heard = [];
    /** @var array<string, int> group => how many lines it had when the player last heard one */
    private array $known = [];
    /** @var array<string, list<int>> group => lines added since, not heard yet */
    private array $new = [];

    /** @param mixed $stored what toArray() returned, or anything else for an empty deck */
    public function __construct(mixed $stored = null)
    {
        $lists = static fn(mixed $value): array => array_map(static fn(mixed $lines): array => array_values(array_filter((array) $lines, is_int(...))), is_array($value) ? $value : []);
        if (is_array($stored)) {
            $this->heard = $lists($stored['heard'] ?? null);
            $this->known = array_filter((array) ($stored['known'] ?? []), is_int(...));
            $this->new = $lists($stored['new'] ?? null);
        }
    }

    /** @return array{heard: array<string, list<int>>, known: array<string, int>, new: array<string, list<int>>} */
    public function toArray(): array
    {
        return ['heard' => $this->heard, 'known' => $this->known, 'new' => array_filter($this->new)];
    }

    /**
     * One line of all that are left in $groups together, so a group gets turns in proportion to what it
     * still has to say; a line added lately gets a third of the turns until it was heard.
     *
     * @param array<string, int> $groups group => number of lines
     *
     * @return array{0: string, 1: int} group and line
     */
    public function draw(array $groups): array
    {
        $left = $this->left($groups);
        if ($left === []) {
            $this->refill($groups);
            $left = $this->left($groups);
        }
        $fresh = array_values(array_filter($left, fn(array $line): bool => $this->isNew(...$line)));
        $pool = $fresh !== [] && random_int(1, 100) <= self::NEW_CHANCE ? $fresh : $left;
        [$group, $line] = $pool[random_int(0, count($pool) - 1)];
        $this->hear($group, $line);

        return [$group, $line];
    }

    /**
     * The lines of $groups still to play before any of them comes back.
     *
     * @param array<string, int> $groups
     *
     * @return list<array{0: string, 1: int}>
     */
    public function left(array $groups): array
    {
        $left = [];
        foreach ($groups as $group => $count) {
            $this->notice($group, $count);
            foreach (array_diff(range(0, $count - 1), $this->heard[$group] ?? []) as $line) {
                $left[] = [$group, $line];
            }
        }

        return $left;
    }

    public function isNew(string $group, int $line): bool
    {
        return in_array($line, $this->new[$group] ?? [], true);
    }

    /** The next line of one group. */
    public function next(string $group, int $count): int
    {
        return $this->draw([$group => $count])[1];
    }

    public function hear(string $group, int $line): void
    {
        $this->heard[$group] = [...array_values(array_diff($this->heard[$group] ?? [], [$line])), $line];
        $this->new[$group] = array_values(array_diff($this->new[$group] ?? [], [$line]));
    }

    /**
     * Opens a new round: the half played longest ago is free again, the later half waits for it.
     *
     * @param array<string, int> $groups
     */
    public function refill(array $groups): void
    {
        foreach ($groups as $group => $count) {
            $heard = array_values(array_filter($this->heard[$group] ?? [], static fn(int $line): bool => $line < $count));
            $keep = intdiv($count, 2);
            $this->heard[$group] = $keep > 0 ? array_slice($heard, -$keep) : [];
        }
    }

    private function notice(string $group, int $count): void
    {
        $known = $this->known[$group] ?? $count;
        if ($known < $count) {
            $this->new[$group] = array_values(array_unique([...($this->new[$group] ?? []), ...range($known, $count - 1)]));
        }
        $this->known[$group] = $count;
    }
}
