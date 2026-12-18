<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Controller\Account;

use App\Routing\GameRoute;
use App\Security\PasswordSupport;
use App\Security\Social\SocialAccounts;
use App\Security\Social\SocialFlowState;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

/** Disconnects a social login provider from the account (the connect side is the social login flow with intent=link). */
class SocialConnectionsController extends AbstractAccountController
{
    private SocialAccounts $social;
    private SocialFlowState $flow;

    /** Container (setter) injection of the social login links. */
    #[Required]
    public function setSocialAccounts(SocialAccounts $social, SocialFlowState $flow): void
    {
        $this->social = $social;
        $this->flow = $flow;
    }

    /**
     * Start of connecting a provider (POST, CSRF protected, request: password). An account with a password has to confirm it
     * (limited per account like the other password checks of the settings page); the confirmation is kept in the session for
     * 10 minutes, for one link start. Then on to the provider (login/{provider}?intent=link); a wrong password goes back to the
     * settings page (`social=reauth`).
     */
    #[GameRoute('account', 'account/social/{provider}/connect', 'social', 'connect', ['POST'], ['provider' => 'discord|facebook|github|google'])]
    public function connect(): Response
    {
        $accountId = (int) $this->state->ACCOUNT['id'];
        $provider = $this->input()->rawString('provider');
        $denied = $this->reauthenticate($accountId);
        if ($denied !== null) {
            return $denied;
        }
        if ($this->social->hasUsablePassword($accountId)) {
            $this->flow->markReauthenticated($this->state->request->getSession(), $this->state->runtime->timestamp);
        }

        return $this->redirectToRoute('login_social_start', [
            'provider' => $provider,
            'intent'   => 'link',
        ]);
    }

    /**
     * Removes the link of the path's provider from the logged-in account (POST, CSRF protected). Refused when it is the last
     * login method of an account that has no usable password (it would lock the player out). Back to the settings page with the
     * result in the query `social` (unlinked | last).
     */
    #[GameRoute('account', 'account/social/{provider}/disconnect', 'social', 'disconnect', ['POST'], ['provider' => 'discord|facebook|github|google'])]
    public function disconnect(): Response
    {
        $accountId = (int) $this->state->ACCOUNT['id'];
        $provider = $this->input()->rawString('provider');
        $links = $this->social->linksOf($accountId);

        if (isset($links[$provider]) && count($links) <= 1 && !$this->social->hasUsablePassword($accountId)) {
            return $this->redirectToRoute('account_account_settings_show', ['social' => 'last']);
        }
        $denied = $this->reauthenticate($accountId);
        if ($denied !== null) {
            return $denied;
        }
        $result = $this->social->unlink($accountId, $provider) ? 'unlinked' : null;

        return $this->redirectToRoute('account_account_settings_show', $result === null ? [] : ['social' => $result]);
    }

    /**
     * Proof that the person at the keyboard owns the account before its login methods change (a stolen session alone must
     * not do it): the current password (limited per account) for an account with one, a login within the last 15 minutes
     * for a social-only account. Null when fine, else the redirect to the settings page (`social=reauth` | `recent`).
     */
    private function reauthenticate(int $accountId): ?Response
    {
        if ($this->social->hasUsablePassword($accountId)) {
            if (!$this->rateLimits->allowAccountSettingsPassword($accountId)
                || !PasswordSupport::verifyAny($this->input()->rawString('password'), $this->state->ACCOUNT['password'])) {
                return $this->redirectToRoute('account_account_settings_show', ['social' => 'reauth']);
            }

            return null;
        }
        if (!$this->social->loggedInRecently($this->sessions()->id(), $this->state->runtime->timestamp)) {
            return $this->redirectToRoute('account_account_settings_show', ['social' => 'recent']);
        }

        return null;
    }
}
