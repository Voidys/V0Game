<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Account;

use App\Game\Core\Database;

/**
 * Sanction records of a player for the data export: type, category, public reason, start, end and the time it was
 * lifted. Left out on purpose: the internal staff note and the name of the staff member who issued it.
 */
final class SanctionSections implements DataExportSection
{
    public function __construct(private readonly Database $db) {}

    public function scope(): string
    {
        return 'player';
    }

    /** @return array<string, mixed> */
    public function collect(int $id): array
    {
        return [
            'sanction_records' => $this->db->select(
                'SELECT `type`, `category`, `public_reason`, `created`, `ends`, `lifted_at` FROM %%SANCTIONS%% WHERE `user_id` = :u ORDER BY `created`, `id`;',
                [':u' => $id],
            ),
        ];
    }
}
