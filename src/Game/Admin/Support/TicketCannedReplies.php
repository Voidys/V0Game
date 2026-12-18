<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Admin\Support;

use App\Game\Core\Database;

/**
 * Canned replies of the support desk (table ticket_canned): reusable answer texts per universe (0 = every universe) and
 * language ('' = any language).
 */
final class TicketCannedReplies
{
    public const MAX_TITLE = 100;

    public function __construct(private readonly Database $db) {}

    /**
     * Replies usable in a universe: its own and the global ones. With a language the replies in that language and the
     * language-neutral ones come first.
     *
     * @return list<array<string, mixed>>
     */
    public function forUniverse(int $universe, string $lang = ''): array
    {
        $rows = $this->db->select(
            'SELECT * FROM %%TICKETS_CANNED%% WHERE `universe` IN (0, :universe) ORDER BY `title`, `id`;',
            [':universe' => $universe],
        );

        usort($rows, static function (array $a, array $b) use ($lang): int {
            $rank = static fn(array $r): int => $r['lang'] === $lang && $lang !== '' ? 0 : ($r['lang'] === '' ? 1 : 2);

            return $rank($a) <=> $rank($b);
        });

        return $rows;
    }

    /**
     * Creates (id 0) or updates a reply. Returns false when the title or body is empty or the reply to update does not exist.
     */
    public function save(int $id, int $universe, string $lang, string $title, string $body, ?int $actingUniverse = null, bool $mayEditGlobal = true): bool
    {
        if ($actingUniverse !== null) {
            // staff may only touch replies of their universe; global ones (universe 0) only admins
            $global = $universe === 0;
            if ($global ? !$mayEditGlobal : $universe !== $actingUniverse) {
                return false;
            }
            if ($id !== 0 && !$this->mayChange($id, $actingUniverse, $mayEditGlobal)) {
                return false;
            }
        }

        $title = mb_substr(trim($title), 0, self::MAX_TITLE);
        $lang = preg_replace('/[^a-z_A-Z-]/', '', $lang) ?? '';

        if ($title === '' || trim($body) === '') {
            return false;
        }

        $params = [
            ':universe' => $universe,
            ':lang'     => mb_substr($lang, 0, 8),
            ':title'    => $title,
            ':body'     => $body,
        ];

        if ($id === 0) {
            $this->db->insert('INSERT INTO %%TICKETS_CANNED%% SET `universe` = :universe, `lang` = :lang, `title` = :title, `body` = :body;', $params);

            return true;
        }
        if (!$this->exists($id)) {
            return false;
        }

        $this->db->update(
            'UPDATE %%TICKETS_CANNED%% SET `universe` = :universe, `lang` = :lang, `title` = :title, `body` = :body WHERE `id` = :id;',
            $params + [':id' => $id],
        );

        return true;
    }

    /** Deletes a reply (within the acting universe, global ones only if allowed); true when it existed. */
    public function delete(int $id, ?int $actingUniverse = null, bool $mayEditGlobal = true): bool
    {
        if (!$this->exists($id) || ($actingUniverse !== null && !$this->mayChange($id, $actingUniverse, $mayEditGlobal))) {
            return false;
        }

        $this->db->delete('DELETE FROM %%TICKETS_CANNED%% WHERE `id` = :id;', [':id' => $id]);

        return true;
    }

    /**
     * One reply or null.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $row = $this->db->selectSingle('SELECT * FROM %%TICKETS_CANNED%% WHERE `id` = :id;', [':id' => $id]);

        return $row ?: null;
    }

    private function mayChange(int $id, int $actingUniverse, bool $mayEditGlobal): bool
    {
        $row = $this->find($id);
        if ($row === null) {
            return false;
        }

        return (int) $row['universe'] === 0 ? $mayEditGlobal : (int) $row['universe'] === $actingUniverse;
    }

    private function exists(int $id): bool
    {
        return $this->find($id) !== null;
    }
}
