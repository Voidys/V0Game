<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Account;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * One group of sections of the personal data export (Art. 15/20 GDPR). Implementations are picked up automatically
 * (tag `app.data_export_section`): a later package adds its data by adding a class, DataExport itself stays unchanged.
 * Never return password hashes, tokens, push keys, other players' e-mails or IPs, or staff-internal notes.
 */
#[AutoconfigureTag('app.data_export_section')]
interface DataExportSection
{
    /** Where the sections go: "account" (top level of the document) or "player" (inside every player of the account). */
    public function scope(): string;

    /**
     * Collects the sections of one account or player.
     *
     * @param int $id the account id (scope account) or the player id (scope player)
     * @return array<string, mixed> section name => data
     */
    public function collect(int $id): array;
}
