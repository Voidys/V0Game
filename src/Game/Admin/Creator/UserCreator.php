<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Admin\Creator;

use App\Game\Enum\AuthLevel;
use Symfony\Component\HttpFoundation\Response;

/** Creator tab "user": creates a player (with home planet) for an existing account. */
class UserCreator extends CreatorTab
{
    /** Shows the creation form, or creates the object from the posted form and shows the result. */
    public function handle(): Response
    {
        $LNG = $this->state->LNG;
        $LNG->includeData(['PUBLIC']);
        if ($this->state->requestPost) {
            $this->createFromPost();
        }

        return $this->showForm();
    }

    /**
     * Validates the posted form (name, account, position) and creates the player with its home planet; always ends
     * the request with a message (errors, or the new user and planet id).
     */
    private function createFromPost(): void
    {
        $LNG = $this->state->LNG;
        $UserName = $this->input()->string('name', '', UTF8_SUPPORT);
        $UserAuth = $this->input()->int('authlevel');
        // nobody can hand out a level above their own (the form only offers the allowed ones)
        $UserAuth = max(AuthLevel::User->value, min((int) $UserAuth, (int) $this->state->USER['authlevel']));
        $Galaxy = $this->input()->int('galaxy');
        $System = $this->input()->int('system');
        $Planet = $this->input()->int('planet');
        $Language = $this->input()->string('lang');
        $accountID = $this->input()->int('accountID');

        $config = $this->configs->get($this->universe()->getEmulated());
        $errors = $this->validationErrors($UserName, $accountID, $Galaxy, $System, $Planet, $config);

        if (!empty($errors)) {
            $this->responder->message(new \Twig\Markup($errors, 'UTF-8'), 'admin/creator/user', 10, true);
        }

        $this->requireMayActOnAccount((int) $accountID);

        $Language = array_key_exists($Language, $LNG->getAllowedLangs(false)) ? $Language : $config->lang;

        $player = $this->playerRegistration()->createPlayer(
            $accountID,
            $this->universe()->getEmulated(),
            $UserName,
            $Language,
            $Galaxy,
            $System,
            $Planet,
            $LNG['fcm_planet'],
            $UserAuth,
        );

        $this->adminAudit()->record(\App\Game\Admin\AdminAudit::CREATE_USER, (int) $player[0], [
            'name'      => $UserName,
            'planet'    => (int) $player[1],
            'authlevel' => (int) $UserAuth,
        ]);
        $this->responder->message($LNG->format('new_user_success', $player[0], $player[1]), 'admin/creator/user', 5, true);
    }

    /**
     * Rank boundary for the target account (as AbstractAdminController::mayActOn): it must exist, never the root account
     * and, for non-root actors, only the own account or a strictly lower-ranked one, and so must each of its players.
     */
    private function requireMayActOnAccount(int $accountId): void
    {
        $USER = $this->state->USER;
        $level = $this->db->selectSingle('SELECT `authlevel` FROM %%ACCOUNTS%% WHERE `id` = :id;', [':id' => $accountId], 'authlevel');
        if ($level === null || $level === false) {
            $this->denyAccess();
        }
        $players = array_map('intval', array_column(
            $this->db->select('SELECT `user_id` FROM %%ACCOUNTS_TO_USERS%% WHERE `account_id` = :id;', [':id' => $accountId]),
            'user_id',
        ));
        if ((int) $USER['id'] !== ROOT_USER) {
            $own = in_array((int) $USER['id'], $players, true);
            if ($accountId === ROOT_USER || (!$own && (int) $level >= (int) $USER['authlevel'])) {
                $this->denyAccess();
            }
        }
        foreach ($players as $userId) {
            $this->requireMayActOn($userId);
        }
    }

    /**
     * Checks the form values: account given, name not empty/valid/taken in the universe, account without a player in
     * the universe, position free and inside the universe size.
     *
     * @param \App\Game\Core\Config $config config of the emulated universe
     * @return string the translated messages, each followed by "<br>" (empty when everything is valid)
     */
    private function validationErrors(string $UserName, $accountID, $Galaxy, $System, $Planet, $config): string
    {
        $LNG = $this->state->LNG;
        [$existsUser, $accountHasUser] = $this->existingUserChecks($UserName, $accountID);

        $errors = "";

        if (empty($accountID)) {
            $errors .= $LNG['empty_account_field'];
            $errors .= "<br>";
        }

        if (empty($UserName)) {
            $errors .= $LNG['registerErrorUsernameEmpty'];
            $errors .= "<br>";
        }

        if (!$this->playerRegistration()->isNameValid($UserName)) {
            $errors .= $LNG['registerErrorUsernameChar'];
            $errors .= "<br>";
        }

        if ($existsUser) {
            $errors .= $LNG['registerErrorUsernameExist'];
            $errors .= "<br>";
        }

        if ($accountHasUser) {
            $errors .= $LNG['account_already_has_user'];
            $errors .= "<br>";
        }

        if (!$this->planetPositions()->isPositionFree($this->universe()->getEmulated(), $Galaxy, $System, $Planet)) {
            $errors .= $LNG['po_complete_all'];
            $errors .= "<br>";
        }

        if ($Galaxy > $config->max_galaxy || $System > $config->max_system || $Planet > $config->max_planets) {
            $errors .= $LNG['po_complete_all2'];
            $errors .= "<br>";
        }

        return $errors;
    }

    /**
     * Checks whether the username is already taken or the account already has a player in the emulated universe.
     *
     * @param int|string $accountID
     * @return array{0: bool, 1: bool}
     */
    private function existingUserChecks(string $UserName, $accountID): array
    {
        $universe = $this->universe()->getEmulated();
        $existsUser = $this->db->selectSingle(
            'SELECT COUNT(*) as count FROM %%USERS%% WHERE universe = :universe AND username = :username;',
            [
                ':universe' => $universe,
                ':username' => $UserName,
            ],
            'count',
        );
        $accountHasUser = $this->db->selectSingle(
            'SELECT COUNT(*) as count FROM %%USERS%% u INNER JOIN %%ACCOUNTS_TO_USERS%% atu on atu.user_id = u.id WHERE u.universe = :universe AND atu.account_id = :accountId;',
            [
                ':universe'  => $universe,
                ':accountId' => $accountID,
            ],
            'count',
        );

        return [$existsUser != 0, $accountHasUser != 0];
    }

    /** Renders the creation form with the auth level choices the acting admin may hand out. */
    private function showForm(): Response
    {
        $LNG = $this->state->LNG;
        $USER = $this->state->USER;

        $AUTH = [];
        $AUTH[AuthLevel::User->value] = $LNG['user_level_' . AuthLevel::User->value];

        if ($USER['authlevel'] >= AuthLevel::Operator->value) {
            $AUTH[AuthLevel::Operator->value] = $LNG['user_level_' . AuthLevel::Operator->value];
        }

        if ($USER['authlevel'] >= AuthLevel::Moderator->value) {
            $AUTH[AuthLevel::Moderator->value] = $LNG['user_level_' . AuthLevel::Moderator->value];
        }

        if ($USER['authlevel'] >= AuthLevel::Admin->value) {
            $AUTH[AuthLevel::Admin->value] = $LNG['user_level_' . AuthLevel::Admin->value];
        }

        $this->responder->assign([
            'admin_auth'          => $USER['authlevel'],
            'accountID'           => $LNG['accountID'],
            'new_add_user'        => $LNG['new_add_user'],
            'new_creator_refresh' => $LNG['new_creator_refresh'],
            'new_creator_go_back' => $LNG['new_creator_go_back'],
            'universe'            => $LNG['mu_universe'],
            'user_reg'            => $LNG['user_reg'],
            'new_coord'           => $LNG['new_coord'],
            'new_range'           => $LNG['new_range'],
            'lang_reg'            => $LNG['lang_reg'],
            'new_title'           => $LNG['new_title'],
            'Selector'            => ['auth' => $AUTH, 'lang' => $LNG->getAllowedLangs(false)],
        ]);
        return $this->responder->render('admin/CreatePageUser.html.twig');
    }
}
