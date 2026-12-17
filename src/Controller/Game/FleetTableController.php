<?php

/**
 *  2Moons
 *   by Jan-Otto Kröpke 2009-2016
 *
 * For the full copyright and license information, please view the LICENSE
 *
 * @package 2Moons
 * @author Jan-Otto Kröpke <slaver7@gmail.com>
 * @copyright 2009 Lucky
 * @copyright 2016 Jan-Otto Kröpke <slaver7@gmail.com>
 * @licence MIT
 * @version 1.8.0
 * @link https://github.com/jkroepke/2Moons
 */

namespace App\Controller\Game;

use App\Game\Enum\PlanetType;
use App\Game\Enum\MessageType;
use App\Game\Enum\Mission;
use App\Game\Engagement\MapContent\NpcTargets;
use App\Fleet\FleetTemplateStore;
use App\Fleet\ShipPreset;
use Doctrine\DBAL\ArrayParameterType;
use Symfony\Component\HttpFoundation\Response;
use App\Game\Core\Universe;
use App\Game\Core\FleetActivityLedger;
use App\Routing\GameRoute;
use App\Controller\Shared\CargoShortfall;

/**
 * Fleet movements: flying fleets, fleet selection for dispatch, recall and alliance combat groups (modes: show,
 * recall, acs).
 */
#[\App\Controller\RequireModule('MODULE_FLEET_TABLE')]
class FleetTableController extends AbstractGameController
{
    use CargoShortfall;

    /** Most players that can be invited to one combat group (the creator not counted). */
    public const MAX_ACS_INVITEES = 15;

    /**
     * Creates an alliance combat group (AKS) led by the player's outgoing attack fleet $fleetID: inserts the group with a random name (`AG<number>`), a
     * public id, the fleet's arrival time and target, adds the player as first participant and sets `group` on the fleet and its LOG_FLEETS row.
     *
     * @param array{arrival_time: int, end_id: int} $fleetData row of the fleet
     * @return array{name: string, id: int, publicID: string}
     */
    public function createACS($fleetID, $fleetData)
    {
        $USER = $this->state->USER;

        $rand = random_int(100000, 999999999);
        $acsName = 'AG' . $rand;
        $acsCreator = $USER['id'];

        $db = $this->db;
        $publicId = bin2hex(random_bytes(16));

        $sql = "INSERT INTO %%AKS%% SET public_id = :publicID, name = :acsName, ankunft = :time, target = :target;";
        $db->insert($sql, [
            ':publicID' => $publicId,
            ':acsName'  => $acsName,
            ':time'     => $fleetData['arrival_time'],
            // a group on the pirate mothership (map content) is marked by the offset, so no planet row matches it
            ':target' => $fleetData['end_id'] + (($fleetData['mission'] ?? 0) == Mission::PiratebaseAttack->value ? NpcTargets::ACS_OFFSET : 0),
        ]);

        $acsID = $db->lastInsertId();

        $sql = "INSERT INTO %%USERS_TO_ACS%% SET acsID = :acsID, userID = :userID;";
        $db->insert($sql, [
            ':acsID'  => $acsID,
            ':userID' => $acsCreator,
        ]);

        $sql = "UPDATE %%FLEETS%% SET `group` = :acsID WHERE id = :fleetID AND owner = :userID;";
        $db->update($sql, [
            ':acsID'   => $acsID,
            ':fleetID' => $fleetID,
            ':userID'  => $USER['id'],
        ]);

        $sql = "UPDATE %%LOG_FLEETS%% SET `group` = :acsID WHERE id = :fleetID AND owner = :userID;";
        $db->update($sql, [
            ':acsID'   => $acsID,
            ':fleetID' => $fleetID,
            ':userID'  => $USER['id'],
        ]);

        return [
            'name'     => $acsName,
            'id'       => $acsID,
            'publicID' => $publicId,
        ];
    }

    /**
     * The combat group of $fleetData['group'] (id, public_id, name) if the player takes part in it, otherwise empty.
     */
    /**
     * Whether an outgoing fleet may open a combat group: attack fleets, and the pirate base attack of a pirate mothership (the
     * group is the only way to attack it).
     *
     * @param array<string, mixed> $fleetData fleet row with mission and end_id
     */
    private function mayLeadAcs(array $fleetData): bool
    {
        if ($fleetData['mission'] == Mission::Attack->value) {
            return true;
        }

        $target = (new NpcTargets($this->db, $this->configs, $this->state))->byId($this->universe()->current(), (int) $fleetData['end_id']);

        return $fleetData['mission'] == Mission::PiratebaseAttack->value && ($target['npc_kind'] ?? 0) === NpcTargets::KIND_MOTHERSHIP;
    }

    /**
     * Whether the user created the ACS group: the group's first (lowest id) fleet is the one that opened it, joiners fly later.
     */
    private function isAcsCreator(int $acsID, int $userID): bool
    {
        $owner = $this->db->selectSingle(
            'SELECT `owner` FROM %%FLEETS%% WHERE `group` = :acsID ORDER BY `id` ASC LIMIT 1;',
            [':acsID' => $acsID],
            'owner',
        );

        return (int) $owner === $userID;
    }

    /**
     * The ACS group of `$fleetData['group']` the current player belongs to (id, public_id, name), or an empty result when he
     * is not a member of it.
     *
     * @param array<string, mixed> $fleetData fleet row with the `group` id
     * @return array<string, mixed>|false|null
     */
    public function loadACS($fleetData)
    {
        $USER = $this->state->USER;

        $db = $this->db;
        $sql = "SELECT `id`, `public_id`, `name` FROM %%USERS_TO_ACS%% 
            INNER JOIN %%AKS%% ON `acsID` = `id`
            WHERE `userID` = :userID AND `acsID` = :acsID;";
        $acsResult = $db->selectSingle($sql, [
            ':userID' => $USER['id'],
            ':acsID'  => $fleetData['group'],
        ]);

        return $acsResult;
    }

    /**
     * Combat group dialog for the player's fleet $fleetID (action=acs). Returns [] unless the fleet is outgoing and has not arrived yet, and is either
     * already in a group or an attack fleet (which then gets a new group through createACS()). Request acsName renames the group (valid names only) and
     * answers with the JSON Response (`false`, or the error text); username invites a player of the universe unless unknown, already invited or blocking messages (insert into
     * USERS_TO_ACS and an invitation message in the invitee's language). Returns the invited users, group name, leading fleet id and a status message.
     *
     * @return array<string, mixed>|Response
     */
    public function getACSPageData($fleetID): array|Response
    {
        $acsData = $this->resolveAcsForFleet($fleetID);

        if (empty($acsData)) {
            return [];
        }

        if ($renamed = $this->renameAcs($acsData['id'])) {
            return $renamed;
        }

        $invitedUsers = $this->loadInvitedUsers($acsData['id']);

        $newUser = $this->input()->string('username', '', UTF8_SUPPORT);
        $statusMessage = "";
        if (!empty($newUser)) {
            $statusMessage = $this->inviteToAcs($acsData['id'], $newUser, $invitedUsers);
        }

        return [
            'invitedUsers'  => $invitedUsers,
            'acsName'       => $acsData['name'],
            'mainFleetID'   => $fleetID,
            'statusMessage' => $statusMessage,
        ];
    }

    /**
     * Finds the combat group the player's fleet leads or belongs to (creating one for a fresh attack fleet). Returns null when the fleet
     * is not eligible (missing, returning, arrived, not the group creator).
     *
     * @param int|string $fleetID fleet id
     * @return array<string, mixed>|null
     */
    private function resolveAcsForFleet($fleetID): ?array
    {
        $USER = $this->state->USER;
        $db = $this->db;

        $sql = "SELECT `arrival_time`, `end_id`, `group`, `status`, `mission`
            FROM %%FLEETS%%
            WHERE `id` = :fleetID AND `owner` = :userID;";
        $fleetData = $db->selectSingle($sql, [
            ':fleetID' => $fleetID,
            ':userID'  => $USER['id'],
        ]);

        if ($db->rowCount() != 1) {
            return null;
        }

        if ($fleetData['status'] == FLEET_RETURN || $fleetData['arrival_time'] <= $this->state->runtime->timestamp) {
            return null;
        }

        // Only outgoing attack fleets can lead an ACS
        if ($fleetData['group'] == 0 && (!$this->mayLeadAcs($fleetData) || $fleetData['status'] != FLEET_OUTWARD)) {
            return null;
        }

        if ($fleetData['group'] == 0) {
            return $this->createACS($fleetID, $fleetData);
        }

        // only the creator (owner of the leading fleet of the group) manages the group: invite, rename
        if (!$this->isAcsCreator((int) $fleetData['group'], (int) $USER['id'])) {
            return null;
        }

        return $this->loadACS($fleetData);
    }

    /**
     * Why the player cannot be invited (unknown, already invited, blocking messages, group full, sender rate limited), or null.
     *
     * @param array<int, string> $invitedUsers user id => name of the participants
     */
    private function inviteRefusal(int $newUserID, string $newUser, array $invitedUsers): ?string
    {
        $USER = $this->state->USER;
        $LNG = $this->state->LNG;
        $blocked = $this->playerLookup()->get_block_status($USER['id'], $newUserID);
        $blockedInverted = $this->playerLookup()->get_block_status($newUserID, $USER['id']);

        if (empty($newUserID)) {
            return $LNG['fl_player'] . " " . $newUser . " " . $LNG['fl_dont_exist'];
        }
        if (isset($invitedUsers[$newUserID])) {
            return $LNG['fl_player'] . " " . $newUser . " " . $LNG['fl_already_invited'];
        }
        if ($blocked['block_dm'] == 1 || $blockedInverted['block_dm'] == 1 || $this->blocksPrivateMessages((int) $newUserID)) {
            return $LNG['fl_player'] . " " . $newUser . " " . $LNG['fl_blocked'];
        }
        if (count($invitedUsers) > self::MAX_ACS_INVITEES) {
            return $LNG['fl_acs_full'];
        }
        if ($this->state->sitting !== null || $this->sittings()->interactionBlocked((int) $USER['id'], $newUserID, $this->state->runtime->timestamp)) {
            return $LNG['sit_blocked_message'];
        }
        if (($restricted = $this->sanctionGuard()->refusal((int) $USER['id'], \App\Game\Sanctions\Sanction::RESTRICT_MESSAGES)) !== null) {
            return $restricted;
        }
        if (!$this->rateLimits->allowPrivateMessage((int) $USER['id'])) {
            return $LNG['mg_rate_limited'];
        }

        return null;
    }

    /** Whether the player switched off private messages (settings_blockPM); invitations are messages too. */
    private function blocksPrivateMessages(int $userId): bool
    {
        return (int) $this->db->selectSingle(
            'SELECT `settings_blockPM` FROM %%USERS_SETTINGS%% WHERE `user_id` = :id;',
            [':id' => $userId],
            'settings_blockPM',
        ) === 1;
    }

    /**
     * The players invited to a combat group (user id => name).
     *
     * @return array<int|string, string>
     */
    private function loadInvitedUsers(int|string $acsID): array
    {
        $db = $this->db;
        $invitedUsers = [];

        $sql = "SELECT `id`, `username` FROM %%USERS_TO_ACS%% 
            INNER JOIN %%USERS%% ON `userID` = `id` 
            WHERE `acsID` = :acsID;";
        $userResult = $db->select($sql, [':acsID' => $acsID]);

        foreach ($userResult as $userRow) {
            $invitedUsers[$userRow['id']] = $userRow['username'];
        }

        return $invitedUsers;
    }

    /**
     * Renames the combat group when the request carries `acsName`: invalid names answer with the error text as JSON,
     * valid ones are saved and answered with JSON `false`. Returns null (nothing done) without `acsName`.
     */
    private function renameAcs(int|string $acsID): ?Response
    {
        $LNG = $this->state->LNG;
        $acsName = $this->input()->string('acsName', '', UTF8_SUPPORT);
        if (empty($acsName)) {
            return null;
        }

        if (!$this->playerRegistration()->isNameValid($acsName)) {
            return $this->jsonResponse($LNG['fl_acs_newname_alphanum']);
        }

        $sql = "UPDATE %%AKS%% SET `name` = :acsName WHERE `id` = :acsID;";
        $this->db->update($sql, [
            ':acsName' => $acsName,
            ':acsID'   => $acsID,
        ]);

        return $this->jsonResponse(false);
    }

    /**
     * Loads the ACS public id, arrival time and leading fleet target coordinates for invitation messages.
     *
     * @return array{public_id: string, ankunft: int, end_galaxy: int, end_system: int, end_planet: int, end_type: int}|null
     */
    private function loadAcsInviteContext(int|string $acsID): ?array
    {
        $row = $this->db->selectSingle(
            'SELECT a.`public_id`, a.`ankunft`, f.`end_galaxy`, f.`end_system`, f.`end_planet`, f.`end_type`
                FROM %%AKS%% a
                INNER JOIN %%FLEETS%% f ON f.`group` = a.`id`
                WHERE a.`id` = :acsID
                ORDER BY f.`id` ASC
                LIMIT 1;',
            [':acsID' => $acsID],
        );

        if (empty($row)) {
            return null;
        }

        return [
            'public_id'  => (string) $row['public_id'],
            'ankunft'    => (int) $row['ankunft'],
            'end_galaxy' => (int) $row['end_galaxy'],
            'end_system' => (int) $row['end_system'],
            'end_planet' => (int) $row['end_planet'],
            'end_type'   => (int) $row['end_type'],
        ];
    }

    /**
     * Builds the ACS invitation PM body in the invitee's language with target coordinates, arrival time and Join ACS link.
     *
     * @param array{public_id: string, ankunft: int, end_galaxy: int, end_system: int, end_planet: int, end_type: int}|null $context
     */
    private function buildAcsInviteMessage(
        object $targetLang,
        string $senderName,
        string $targetTimezone,
        ?array $context,
    ): string {
        $message = $targetLang['fl_player'] . $senderName . $targetLang['fl_acs_invitation_message'];
        if ($context === null) {
            return $message;
        }

        $coords = sprintf('[%d:%d:%d]', $context['end_galaxy'], $context['end_system'], $context['end_planet']);
        $arrival = $this->viewHelpers()->formatDate($targetLang['php_tdformat'], $context['ankunft'], $targetTimezone);
        $joinParams = [
            'galaxy'         => $context['end_galaxy'],
            'system'         => $context['end_system'],
            'planet'         => $context['end_planet'],
            'planettype'     => $context['end_type'],
            'target_mission' => Mission::Acs->value,
            'group'          => $context['public_id'],
        ];
        $joinUrl = isset($this->router)
            ? $this->routeUrl('game_fleet_table_show', $joinParams)
            : './game/fleet?' . http_build_query($joinParams);
        $joinLabel = $targetLang['type_mission_2'] ?? 'Join ACS';

        return $message
            . '<br>' . $coords . ' · ' . $arrival
            . '<br><a href="' . htmlspecialchars($joinUrl, ENT_QUOTES, 'UTF-8') . '">'
            . htmlspecialchars((string) $joinLabel, ENT_QUOTES, 'UTF-8') . '</a>';
    }

    /**
     * Invites the player named $newUser to the combat group: refused when unknown, already invited or when either side
     * blocks direct messages; otherwise inserts the participant (USERS_TO_ACS), adds him to $invitedUsers and sends the
     * invitation message in his language.
     *
     * @param array<int, string> $invitedUsers user id => name of the participants, extended in place
     * @return string status text shown on the dialog
     */
    private function inviteToAcs(int|string $acsID, string $newUser, array &$invitedUsers): string
    {
        $USER = $this->state->USER;
        $LNG = $this->state->LNG;
        $db = $this->db;

        $sql = "SELECT `id` FROM %%USERS%% WHERE `universe` = :universe AND `username` = :username;";
        $newUserID = (int) $db->selectSingle($sql, [
            ':universe' => $this->universe()->current(),
            ':username' => $newUser,
        ], 'id');
        $refusal = $this->inviteRefusal($newUserID, $newUser, $invitedUsers);
        if ($refusal !== null) {
            return $refusal;
        }

        $statusMessage = $LNG['fl_player'] . " " . $newUser . " " . $LNG['fl_add_to_attack'];

        $sql = "INSERT INTO %%USERS_TO_ACS%% SET `acsID` = :acsID, `userID` = :newUserID;";
        $db->insert($sql, [
            ':acsID'     => $acsID,
            ':newUserID' => $newUserID,
        ]);

        $invitedUsers[$newUserID] = $newUser;

        // get target player language while sending ACS invite instead of attack owner.
        $GetTargetLang = $this->playerLookup()->getLanguage(null, $newUserID);
        $targetTimezone = (string) ($USER['timezone'] ?? $this->configs->get()->timezone);
        $inviteTitle = $GetTargetLang['fl_acs_invitation_title'];
        $inviteMessage = $this->buildAcsInviteMessage(
            $GetTargetLang,
            $USER['username'],
            $targetTimezone,
            $this->loadAcsInviteContext($acsID),
        );
        $this->playerMessenger()->sendMessage(
            $newUserID,
            $USER['id'],
            $USER['username'],
            MessageType::User->value,
            $inviteTitle,
            $inviteMessage,
            $this->state->runtime->timestamp,
        );

        return $statusMessage;
    }

    /**
     * Fleet movements page. Request: galaxy, system, planet, planettype and target_mission are passed on as preselection for the dispatch form. Lists the
     * player's fleets (missiles excluded) with the next event time, route, cargo and ships, the fleet and expedition slots in use, the ships on the
     * current planet with their speed, the planet count, the research bonuses and the "cargo calculator" (resources and needed small/large cargos for the
     * current planet and for the element each planet watches).
     */
    #[GameRoute('game', 'game/fleet', 'fleetTable')]
    public function show(): Response
    {
        return $this->fleetTablePage([]);
    }

    /**
     * Recalls the player's fleet (request fleetID; ignored in vacation mode, back=overview returns to the overview) and shows the fleet page.
     */
    #[GameRoute('game', 'game/fleet/recall', 'fleetTable', 'recall', ['GET', 'POST'])]
    public function recall(): Response
    {
        if ($redirect = $this->redirectUnlessPost('game_fleet_table_show')) {
            return $redirect;
        }

        $fleetID = $this->input()->int('fleetID');
        if (!empty($fleetID) && !IsVacationMode($this->state->USER)) {
            $this->fleetFunctions()->sendFleetBack($this->state->USER, $fleetID);
        }
        // recalled from the overview event list: back to the overview
        if ($this->input()->string('back') === 'overview') {
            return $this->redirectToRoute('game_overview_show');
        }

        return $this->fleetTablePage([]);
    }

    /**
     * Combat group dialog of the fleet (request fleetID, see getACSPageData; ignored in vacation mode) on top of the fleet page; with acsName
     * (rename) the answer is JSON.
     */
    #[GameRoute('game', 'game/fleet/acs', 'fleetTable', 'acs', ['GET', 'POST'])]
    public function acs(): Response
    {
        if ($redirect = $this->redirectUnlessPost('game_fleet_table_show')) {
            return $redirect;
        }

        $acsData = [];
        $fleetID = $this->input()->int('fleetID');
        if (!empty($fleetID) && !IsVacationMode($this->state->USER)) {
            $acsData = $this->getACSPageData($fleetID);
            if ($acsData instanceof Response) {
                return $acsData;
            }
        }

        return $this->fleetTablePage($acsData);
    }

    /**
     * Saves the ship selection posted from the fleet table as a DB-backed fleet template (request: name, ships).
     * Answers JSON `{ok, templates}` or `{ok: false, error}`.
     */
    #[GameRoute('game', 'game/fleet/template-save', 'fleetTable', 'templateSave', ['POST'])]
    public function templateSave(): Response
    {
        $LNG = $this->state->LNG;
        $LNG->includeData(['FLEET']);
        $store = new FleetTemplateStore($this->db);
        $userId = (int) $this->state->USER['id'];
        $name = FleetTemplateStore::cleanName($this->input()->rawString('name'));
        $ships = ShipPreset::parse($this->input()->rawString('ships'), ShipPreset::flyable($this->elements()->ids('fleet')));
        if ($name === null || $ships === null) {
            return $this->jsonResponse(['ok' => false, 'error' => $LNG['fl_tpl_invalid']]);
        }
        if ($store->create($userId, $name, ShipPreset::format($ships), $this->state->runtime->timestamp) === 0) {
            return $this->jsonResponse([
                'ok'    => false,
                'error' => $LNG->format('fl_tpl_limit', FleetTemplateStore::MAX_PER_USER),
            ]);
        }

        return $this->jsonResponse(['ok' => true, 'templates' => $store->all($userId)]);
    }

    /**
     * The fleet page, with the combat group dialog data when $acsData is set.
     *
     * @param array<string, mixed> $acsData
     */
    private function fleetTablePage(array $acsData): Response
    {
        $USER = $this->state->USER;
        $LNG = $this->state->LNG;
        $LNG->includeData(['FLEET']);

        $this->addScript('flotten.js');

        [$activeExpedition, $maxExpedition] = $this->expeditionSlots();

        $currentPlanetCount = $this->planetPositions()->currentPlanetCount($USER);
        $maxPlanetCount = $this->planetPositions()->maxPlanetCount($USER);

        $maxFleetSlots = $this->fleetFunctions()->getMaxFleetSlots($USER);

        $targetMission = $this->input()->int('target_mission', -1);
        $targetGroup = $this->input()->string('group');

        [$FlyingFleetList, $activeFleetSlots] = $this->flyingFleets();
        [$FleetsOnPlanet, $shipinfos] = $this->shipsOnPlanet();
        $watchList = $this->cargoWatchList($shipinfos);

        return $this->render('game/page.fleetTable.default.html.twig', [
            'FleetsOnPlanet'     => $FleetsOnPlanet,
            'FlyingFleetList'    => $FlyingFleetList,
            'colors'             => $USER['colors'],
            'activeExpedition'   => $activeExpedition,
            'maxExpedition'      => $maxExpedition,
            'currentPlanetCount' => $currentPlanetCount,
            'maxPlanetCount'     => $maxPlanetCount,
            'activeFleetSlots'   => $activeFleetSlots,
            'maxFleetSlots'      => $maxFleetSlots,
            ...$this->presetTarget(),
            'targetMission' => $targetMission,
            'targetGroup'   => $targetGroup,
            // target and mission came with the link (galaxy, spy report, message): the dispatch skips the target step
            'directTarget' => $targetMission > 0 && $this->input()->int('galaxy') > 0,
            'acsData'      => $acsData,
            // ?code=1: the dispatch step found no ship chosen; ?code=0: the prepared fleet is gone (expired, released or already sent)
            'notice'     => $this->dispatchNotice(),
            'isVacation' => IsVacationMode($USER),
            ...$this->techBonuses(),
            'maxExpo'        => $this->fleetFunctions()->calculateMaxFactorRes($this->universe()->current()),
            'shiptypes'      => $shipinfos,
            'watchList'      => $watchList,
            'fleetTemplates' => (new FleetTemplateStore($this->db))->all((int) $USER['id']),
            'fleetLedger'    => (new FleetActivityLedger($this->db))->summary((int) $USER['id'], (int) $this->universe()->current(), $this->state->runtime->timestamp),
        ]);
    }

    /** The notice for the fleet page when the dispatch step sent the player back (?code=1: no ship chosen, ?code=0: prepared fleet gone). */
    private function dispatchNotice(): string
    {
        $LNG = $this->state->LNG;

        return match ($this->input()->int('code', -1)) {
            1       => $LNG['fl_no_ship_selected'],
            0       => $LNG['fl_prepared_gone'],
            default => '',
        };
    }

    /**
     * The preset target coordinates of the dispatch form (from the request, else the current planet).
     *
     * @return array<string, int>
     */
    private function presetTarget(): array
    {
        $PLANET = $this->state->PLANET;

        return [
            'targetGalaxy' => $this->input()->int('galaxy', (int) $PLANET['galaxy']),
            'targetSystem' => $this->input()->int('system', (int) $PLANET['system']),
            'targetPlanet' => $this->input()->int('planet', (int) $PLANET['planet']),
            'targetType'   => $this->input()->int('planettype', (int) $PLANET['planet_type']),
        ];
    }

    /**
     * Active expedition fleets and the maximum number of expeditions allowed by the expedition technology.
     *
     * @return array{0: int|float, 1: int|float} active, max
     */
    private function expeditionSlots(): array
    {
        $USER = $this->state->USER;
        $e = $this->elements();
        $techExpedition = $USER[$e->column(124)];

        if ($techExpedition >= 1) {
            $activeExpedition = $this->fleetFunctions()->getCurrentFleets($USER['id'], 15, true);
            $maxExpedition = floor(sqrt($techExpedition));
        } else {
            $activeExpedition = 0;
            $maxExpedition = 0;
        }

        return [$activeExpedition, $maxExpedition];
    }

    /**
     * The combat technology bonuses (in percent) shown on the fleet page.
     *
     * @return array<string, int|float>
     */
    private function techBonuses(): array
    {
        $USER = $this->state->USER;
        $e = $this->elements();

        return [
            'bonusAttack'     => $USER[$e->column(109)] * 10,
            'bonusShield'     => $USER[$e->column(110)] * 10,
            'bonusDefensive'  => $USER[$e->column(111)] * 10,
            'bonusCombustion' => $USER[$e->column(115)] * 10,
            'bonusImpulse'    => $USER[$e->column(117)] * 20,
            'bonusHyperspace' => $USER[$e->column(118)] * 30,
        ];
    }

    /**
     * The player's fleets (missiles excluded) as template rows, sorted by their next event (arrival, end of the hold, or return).
     *
     * @return array{0: array<string, array<string, mixed>>, 1: int} rows keyed by "<event time><fleet id>", and the number of used fleet slots
     */
    private function flyingFleets(): array
    {
        $USER = $this->state->USER;
        $db = $this->db;

        $sql = "SELECT * FROM %%FLEETS%%
            WHERE `owner` = :userID AND `mission` <> :missile
            ORDER BY `return_time` ASC;";
        $fleetResult = $db->select($sql, [
            ':userID'  => $USER['id'],
            ':missile' => Mission::Missile->value,
        ]);

        $activeFleetSlots = $db->rowCount();

        $FlyingFleetList = [];

        foreach ($fleetResult as $fleetsRow) {
            $FlyingFleetList[$this->nextEventTime($fleetsRow) . sprintf('%010d', $fleetsRow['id'])] = $this->flyingFleetRow($fleetsRow);
        }

        ksort($FlyingFleetList);

        return [$FlyingFleetList, $activeFleetSlots];
    }

    /**
     * The timestamp of a fleet's next event (arrival, end of the hold, or return).
     *
     * @param array<string, mixed> $fleetsRow fleet row
     */
    private function nextEventTime(array $fleetsRow): int|string
    {
        if ($fleetsRow['arrival_time'] > $this->state->runtime->timestamp && $fleetsRow['status'] == FLEET_OUTWARD) {
            return $fleetsRow['arrival_time'];
        }
        if ($fleetsRow['stay_time'] > $this->state->runtime->timestamp && $fleetsRow['mission'] == Mission::Hold->value) {
            return $fleetsRow['stay_time'];
        }

        return $fleetsRow['return_time'];
    }

    /**
     * Builds the template row of one fleet of the flying fleets list.
     *
     * @param array<string, mixed> $fleetsRow fleet row
     * @return array<string, mixed>
     */
    private function flyingFleetRow(array $fleetsRow): array
    {
        $USER = $this->state->USER;
        $LNG = $this->state->LNG;

        $FleetList = $this->fleetFunctions()->unserialize($fleetsRow['ships']);

        if ($fleetsRow['mission'] == Mission::Station->value && $fleetsRow['status'] == FLEET_OUTWARD) {
            $returnTime = $fleetsRow['arrival_time'];
        } else {
            $returnTime = $fleetsRow['return_time'];
        }

        // FleetLauncher::sendFleetBack(): a holding Hold/Trade fleet comes home after the outward duration only
        $holding = ($fleetsRow['mission'] == Mission::Hold->value || $fleetsRow['mission'] == Mission::Trade->value)
            && $fleetsRow['status'] == FLEET_HOLD;
        $recallTimestamp = $holding
            ? ($fleetsRow['arrival_time'] - $fleetsRow['start_time']) + $this->state->runtime->timestamp
            : 2 * $this->state->runtime->timestamp - $fleetsRow['start_time'];

        return [
            'id'             => $fleetsRow['id'],
            'mission'        => $fleetsRow['mission'],
            'state'          => $fleetsRow['status'],
            'no_returnable'  => $fleetsRow['cannotCancel'],
            'startGalaxy'    => $fleetsRow['start_galaxy'],
            'startSystem'    => $fleetsRow['start_system'],
            'startPlanet'    => $fleetsRow['start_planet'],
            'startType'      => $fleetsRow['start_type'],
            'startTime'      => $this->viewHelpers()->formatDate($LNG['php_tdformat'], $fleetsRow['arrival_time'], $USER['timezone']),
            'endGalaxy'      => $fleetsRow['end_galaxy'],
            'endSystem'      => $fleetsRow['end_system'],
            'endPlanet'      => $fleetsRow['end_planet'],
            'endType'        => $fleetsRow['end_type'],
            'metal'          => $fleetsRow['resource_metal'],
            'crystal'        => $fleetsRow['resource_crystal'],
            'deuterium'      => $fleetsRow['resource_deuterium'],
            'endTime'        => $this->viewHelpers()->formatDate($LNG['php_tdformat'], $fleetsRow['return_time'], $USER['timezone']),
            'amount'         => $this->viewHelpers()->prettyNumber($fleetsRow['ship_amount']),
            'returntime'     => $returnTime,
            'targetRest'     => $fleetsRow['arrival_time'] - $this->state->runtime->timestamp,
            'resttime'       => $returnTime - $this->state->runtime->timestamp,
            'startTimestamp' => $fleetsRow['start_time'],
            // when a recall now would bring the fleet home (the same rule as FleetLauncher::sendFleetBack())
            'recallTime'  => $this->viewHelpers()->formatDate($LNG['php_tdformat'], $recallTimestamp, $USER['timezone']),
            'FleetList'   => $FleetList,
            'cssClass'    => $this->missionColorClass((int) $fleetsRow['mission'], (int) $fleetsRow['status']),
            'repeatQuery' => $this->repeatQuery($fleetsRow, $FleetList),
        ];
    }

    /**
     * The player's own mission colour class of a fleet (the same classes the overview event list uses): the mission colour
     * on the way out, the return colour when coming home or holding.
     */
    private function missionColorClass(int $mission, int $status): string
    {
        if ($status !== FLEET_OUTWARD) {
            return $mission === Mission::Colonisation->value ? 'colorMission7OwnReturn' : 'colorMissionReturnOwn';
        }
        $number = match ($mission) {
            Mission::PiratebaseAttack->value    => Mission::Attack->value,
            Mission::PiratebaseSpy->value       => Mission::Spy->value,
            Mission::PiratebaseRecycling->value => Mission::Recycling->value,
            default                             => $mission,
        };

        return in_array($number, [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 15, 16, 17], true) ? 'colorMission' . $number . 'Own' : '';
    }

    /**
     * Step-1 query that prefills a new dispatch like the given fleet (same ships, target and mission), or null for missions
     * that make no sense to repeat (ACS join, colonisation, missiles). Step 1 caps the ships by what the planet holds.
     *
     * @param array<string, mixed> $fleetsRow fleet row
     * @param array<int, int|float> $ships ship id => count
     * @return array<string, int|string>|null
     */
    private function repeatQuery(array $fleetsRow, array $ships): ?array
    {
        $mission = (int) $fleetsRow['mission'];
        if (in_array($mission, [Mission::Acs->value, Mission::Colonisation->value, Mission::Missile->value], true)) {
            return null;
        }
        $preset = ShipPreset::format(array_filter($ships, static fn($count, $id): bool => (int) $id !== 212 && $count > 0, ARRAY_FILTER_USE_BOTH));
        if ($preset === '') {
            return null;
        }

        return [
            'ships'          => $preset,
            'galaxy'         => (int) $fleetsRow['end_galaxy'],
            'system'         => (int) $fleetsRow['end_system'],
            'planet'         => (int) $fleetsRow['end_planet'],
            'planettype'     => (int) $fleetsRow['end_type'],
            'target_mission' => $mission,
        ];
    }

    /**
     * Ship data for the dispatch form: the ships standing on the current planet with their top speed, and the static
     * ship info (expedition points and cargo capacity) of every ship type.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>} FleetsOnPlanet, shipinfos (ship id => data)
     */
    private function shipsOnPlanet(): array
    {
        $USER = $this->state->USER;
        $PLANET = $this->state->PLANET;
        $e = $this->elements();

        $FleetsOnPlanet = [];
        $shipinfos = [];
        foreach ($e->ids('fleet') as $FleetID) {
            $shipinfos[$FleetID] = [
                'id'       => $FleetID,
                'expo'     => $e->cost($FleetID)->metalCrystal() * 5 / 1000,
                'capacity' => $e->capacity($FleetID),
            ];


            if ($PLANET[$e->column($FleetID)] == 0) {
                continue;
            }

            $FleetsOnPlanet[$FleetID] = [
                'id'    => $FleetID,
                'speed' => $this->fleetFunctions()->getFleetMaxSpeed($FleetID, $USER),
                'count' => $PLANET[$e->column($FleetID)],
            ];
        }

        return [$FleetsOnPlanet, $shipinfos];
    }

    /**
     * The columns and planet ids of the elements the player's planets watch (building columns of the planet, research columns of the user)
     * for the cargo calculator.
     *
     * @return array{0: list<string>, 1: list<int|string>} "p.<column>" / "u.<column>" selectors and the planet ids, in parallel
     */
    private function watchedColumns(): array
    {
        $e = $this->elements();
        $keys = [];
        $ids = [];

        foreach ($this->state->USER['PLANETS'] as $planet) {
            $watchKey = $e->find((int) $planet['watch_id'])?->column;

            if ($watchKey === null) {
                continue;
            }
            if ($planet['watch_id'] > 0 && $planet['watch_id'] < 100) {
                $keys[] = 'p.' . $watchKey;
                $ids[] = $planet['id'];

            } elseif ($planet['watch_id'] >= 100 && $planet['watch_id'] < 200) {
                $keys[] = 'u.' . $watchKey;
                $ids[] = $planet['id'];
            }
        }

        return [$keys, $ids];
    }

    /**
     * The "cargo calculator" rows: resources of the current planet (plus 1000 reserve) with the small/large cargos
     * needed to carry them, and for every planet that watches a building or research the resources still missing for
     * its next level with the cargos needed.
     *
     * @param array<int, array<string, mixed>> $shipinfos from shipsOnPlanet() (the cargo capacities)
     * @return array<int, array<string, mixed>> rows keyed 0 (current planet) and by planet id
     */
    private function cargoWatchList(array $shipinfos): array
    {
        $PLANET = $this->state->PLANET;
        $db = $this->db;

        [$keys, $ids] = $this->watchedColumns();

        $watchList = [$this->currentPlanetWatchRow()];

        $watchList[0] = $this->cargoNeeds($PLANET['metal'], $PLANET['crystal'], $PLANET['deuterium']) + $watchList[0];

        if (!empty($keys) && !empty($ids)) {

            // the watched building/research columns come from the game's resource table ($keys), the planet ids are the player's own
            $watchLevels = $db->fetchAll(
                $db->qb()
                    ->select('p.id', 'p.watch_id', 'p.metal', 'p.crystal', 'p.deuterium', 'p.galaxy', 'p.`system`', 'p.planet', 'p.planet_type', ...$keys)
                    ->from($db->table('PLANETS'), 'p')
                    ->leftJoin('p', $db->table('USERS'), 'u', 'u.id = p.id_owner')
                    ->where('p.id IN (:ids)')
                    ->setParameter('ids', array_map('intval', $ids), ArrayParameterType::INTEGER),
            );

            foreach ($watchLevels as $levelRow) {
                $restCost = $this->watchedElementRow($levelRow);

                $restCost = $this->cargoNeeds($restCost['metal'], $restCost['crystal'], $restCost['deuterium']) + $restCost;

                $watchList[$levelRow['id']] = $restCost;
            }
        }

        return $watchList;
    }

    /**
     * The cargo calculator row of the current planet (its resources plus 1000 reserve).
     *
     * @return array<string, mixed>
     */
    private function currentPlanetWatchRow(): array
    {
        $PLANET = $this->state->PLANET;
        $LNG = $this->state->LNG;

        return [
            'elementId'   => 0,
            'name'        => $LNG['fl_cargo_current_planet'],
            'coords'      => $PLANET['galaxy'] . ':' . $PLANET['system'] . ':' . $PLANET['planet'] . ($PLANET['planet_type'] == PlanetType::Moon->value ? ' (M)' : ''),
            'galaxy'      => $PLANET['galaxy'],
            'system'      => $PLANET['system'],
            'planet'      => $PLANET['planet'],
            'planet_type' => $PLANET['planet_type'],
            'level'       => 0,
            'metal'       => floor($PLANET['metal']),
            'crystal'     => floor($PLANET['crystal']),
            'deuterium'   => floor($PLANET['deuterium']),
            'total'       => $PLANET['metal'] + $PLANET['crystal'] + $PLANET['deuterium'] + 1000,
        ];
    }

    /**
     * The cargo calculator row of a watched planet: the resources still missing for the next level of the watched element.
     *
     * @param array<string, mixed> $levelRow planet row with the watched element's column
     * @return array<string, mixed>
     */
    private function watchedElementRow(array $levelRow): array
    {
        $USER = $this->state->USER;
        $PLANET = $this->state->PLANET;
        $e = $this->elements();
        $LNG = $this->state->LNG;

        $cost = $this->buildFunctions()->getElementPrice($USER, $PLANET, $levelRow['watch_id'], false, $levelRow[$e->column($levelRow['watch_id'])] + 1);

        return [
            'elementId'   => $levelRow['watch_id'],
            'name'        => $LNG['tech'][$levelRow['watch_id']],
            'coords'      => $levelRow['galaxy'] . ':' . $levelRow['system'] . ':' . $levelRow['planet'] . ($levelRow['planet_type'] == PlanetType::Moon->value ? ' (M)' : ''),
            'galaxy'      => $levelRow['galaxy'],
            'system'      => $levelRow['system'],
            'planet'      => $levelRow['planet'],
            'planet_type' => $levelRow['planet_type'],
            'level'       => $levelRow[$e->column($levelRow['watch_id'])] + 1,
            'metal'       => ceil(max(0, $cost[901] - $levelRow['metal']) / 10) * 10,
            'crystal'     => ceil(max(0, $cost[902] - $levelRow['crystal']) / 10) * 10,
            'deuterium'   => ceil(max(0, $cost[903] - $levelRow['deuterium']) / 10) * 10,
        ];
    }
}
