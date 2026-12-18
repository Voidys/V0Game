<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Sanctions;

/**
 * Vocabulary of the `sanctions` table: the sanction types, the case categories and the "permanent" end marker.
 * Warnings carry no end (they count as strikes); every other type runs until `ends` (PERMANENT = never).
 */
final class Sanction
{
    public const WARNING = 'warning';
    public const BAN = 'ban';
    public const RESTRICT_TRADE = 'restrict_trade';
    public const RESTRICT_TRANSPORT = 'restrict_transport';
    public const RESTRICT_MESSAGES = 'restrict_messages';
    public const MUTE_CHAT = 'mute_chat';

    public const TYPES = [
        self::WARNING, self::BAN, self::RESTRICT_TRADE, self::RESTRICT_TRANSPORT, self::RESTRICT_MESSAGES, self::MUTE_CHAT,
    ];

    /** the types that restrict one activity for a while (checked by SanctionGuard) */
    public const RESTRICTIONS = [
        self::RESTRICT_TRADE, self::RESTRICT_TRANSPORT, self::RESTRICT_MESSAGES, self::MUTE_CHAT,
    ];

    public const CATEGORIES = ['pushing', 'multi', 'bashing', 'bug_abuse', 'insult', 'cheating', 'other'];

    /** end timestamp of a permanent sanction (same value as a permanent ban in users.banaday) */
    public const PERMANENT = 2147483647;

    private function __construct() {}
}
