<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Account;

use App\Game\Core\Database;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Collects all personal data of one account into a single structured document (Art. 15 access, Art. 20 portability):
 * the account sections at the top level, and for every player of the account (one per universe) the player sections.
 * The sections come from the tagged DataExportSection services (AccountSections, PlayerSections and whatever later
 * packages add); this class only assembles the document.
 */
final class DataExport
{
    public const SCHEMA_VERSION = 1;

    /** @param iterable<DataExportSection> $sections */
    public function __construct(
        private readonly Database $db,
        #[AutowireIterator('app.data_export_section')]
        private readonly iterable $sections,
    ) {}

    /**
     * The export document of an account.
     *
     * @return array<string, mixed>
     */
    public function build(int $accountId, ?int $now = null): array
    {
        $document = [
            'schema_version' => self::SCHEMA_VERSION,
            'generated_at'   => gmdate('c', $now ?? time()),
        ];
        foreach ($this->sections as $section) {
            if ($section->scope() === 'account') {
                $document += $section->collect($accountId);
            }
        }

        $players = [];
        $rows = $this->db->select('SELECT `user_id` FROM %%ACCOUNTS_TO_USERS%% WHERE `account_id` = :a ORDER BY `user_id`;', [':a' => $accountId]);
        foreach ($rows as $row) {
            $player = [];
            foreach ($this->sections as $section) {
                if ($section->scope() === 'player') {
                    $player += $section->collect((int) $row['user_id']);
                }
            }
            $players[] = $player;
        }
        $document['players'] = $players;

        return $document;
    }
}
