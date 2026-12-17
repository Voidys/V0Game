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

namespace App\Controller\Admin;

use App\Game\Enum\AuthLevel;
use App\Game\Enum\MessageType;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;
use App\Game\Core\Discord;
use App\Game\Admin\Support\TicketCannedReplies;
use App\Game\Core\LanguageCatalog;
use App\Game\Core\SupportTickets;
use App\Game\Core\Universe;

/**
 * Support ticket overview and ticket view/answer for admins.
 */
class SupportController extends AbstractAdminController
{
    private $ticketObj;

    private TicketCannedReplies $canned;

    /**
     * Creates the SupportTickets helper after the permission check.
     */
    protected function construct(): void
    {
        parent::construct();

        $this->ticketObj = new SupportTickets($this->db, $this->configs, $this->state);
        $this->canned = new TicketCannedReplies($this->db);
    }

    /**
     * Ticket overview of the emulated universe with answer counts.
     */
    #[GameRoute('admin', 'admin/support', 'support')]
    public function show(): Response
    {
        $LNG = $this->state->LNG;

        $status = $this->input()->string('status', 'open');
        $status = in_array($status, ['open', 'closed', 'all'], true) ? $status : 'open';
        $categoryID = $this->input()->int('category');
        $assigneeFilter = $this->input()->string('assignee', 'any');
        $assignee = match (true) {
            $assigneeFilter === 'me'                                  => (int) $this->state->USER['id'],
            $assigneeFilter === 'none'                                => 0,
            ctype_digit($assigneeFilter) && (int) $assigneeFilter > 0 => (int) $assigneeFilter,
            default                                                   => null,
        };

        $ticketResult = $this->ticketObj->adminList($this->universe()->getEmulated(), $status, $categoryID, $assignee);
        $now = $this->state->runtime->timestamp;
        $ticketList = [];

        foreach ($ticketResult as $ticketRow) {
            $ticketRow['age'] = $ticketRow['status'] < 2 ? max(0, $now - (int) $ticketRow['waiting_since']) : null;
            $ticketRow['time'] = $this->viewHelpers()->formatDate($LNG['php_tdformat'], $ticketRow['time'], $this->state->USER['timezone']);
            $ticketList[$ticketRow['ticketID']] = $ticketRow;
        }

        return $this->render('admin/page.ticket.default.html.twig', [
            'ticketList' => $ticketList,
            'categories' => $this->ticketObj->getCategoryList(),
            'staff'      => $this->ticketObj->staffList(),
            'filter'     => [
                'status'   => $status,
                'category' => $categoryID,
                'assignee' => $assigneeFilter,
            ],
            'tab' => 'tickets',
        ]);
    }

    /**
     * Assigns a ticket: request id and assignee (`me` = claim, `none` = release, otherwise a staff user id). Redirects back
     * to the ticket.
     */
    #[GameRoute('admin', 'admin/support/assign', 'support', 'assign', ['POST'])]
    public function assignTicket(): Response
    {
        $ticketID = $this->input()->int('id');
        $target = $this->input()->string('assignee', 'none');
        $adminID = match (true) {
            $target === 'me'                                                            => (int) $this->state->USER['id'],
            ctype_digit($target) && isset($this->ticketObj->staffList()[(int) $target]) => (int) $target,
            default                                                                     => null,
        };

        if ($this->ticketObj->assign($ticketID, $this->universe()->getEmulated(), $adminID)) {
            return $this->redirectToRoute('admin_support_view', ['id' => $ticketID]);
        }

        return $this->redirectToRoute('admin_support_show');
    }

    /** Canned replies tab: the replies of the emulated universe plus the global ones, with the edit form (request: edit = id). */
    #[GameRoute('admin', 'admin/support/canned', 'support', 'canned')]
    public function canned(): Response
    {
        $editID = $this->input()->int('edit');

        return $this->render('admin/page.ticket.canned.html.twig', [
            'replies'  => $this->canned->forUniverse($this->universe()->getEmulated()),
            'edit'     => $editID > 0 ? $this->canned->find($editID) : null,
            'langs'    => (new LanguageCatalog())->getAllowedLangs(false),
            'universe' => $this->universe()->getEmulated(),
            'tab'      => 'canned',
        ]);
    }

    /** Creates or updates a canned reply: request id (0 = new), global (1 = every universe), lang, title, body. */
    #[GameRoute('admin', 'admin/support/canned/save', 'support', 'canned_save', ['POST'])]
    public function cannedSave(): Response
    {
        $global = $this->input()->bool('global');
        $this->canned->save(
            $this->input()->int('id'),
            $global ? 0 : $this->universe()->getEmulated(),
            $this->input()->string('lang'),
            $this->input()->string('title', '', true),
            $this->input()->string('body', '', true),
            (int) $this->universe()->getEmulated(),
            $this->state->USER['authlevel'] == AuthLevel::Admin->value,
        );

        return $this->redirectToRoute('admin_support_canned');
    }

    /** Deletes a canned reply (request: id). */
    #[GameRoute('admin', 'admin/support/canned/delete', 'support', 'canned_delete', ['POST'])]
    public function cannedDelete(): Response
    {
        $this->canned->delete(
            $this->input()->int('id'),
            (int) $this->universe()->getEmulated(),
            $this->state->USER['authlevel'] == AuthLevel::Admin->value,
        );

        return $this->redirectToRoute('admin_support_canned');
    }

    /**
     * Answers a ticket: request id, message and change_status. change_status toggles open (1) and closed (2); an answer and/or
     * the status change is stored through SupportTickets::createAnswer, the Discord ticket hook is notified and the ticket owner gets an
     * in-game message. Redirects to the ticket, or to the overview after closing.
     */
    #[GameRoute('admin', 'admin/support/reply', 'support', 'send', ['POST'])]
    public function send(): Response
    {
        $USER = $this->state->USER;
        $db = $this->db;
        $ticketID = $this->input()->int('id');
        $message = $this->input()->string('message', '', true);
        $change = $this->input()->int('change_status');

        $sql = 'SELECT `ownerID`, `subject`, `status` 
            FROM %%TICKETS%% 
            WHERE `ticketID` = :ticketID AND `universe` = :universe;';
        $ticketDetail = $db->selectSingle($sql, [
            ':ticketID' => $ticketID,
            ':universe' => $this->universe()->getEmulated(),
        ]);
        if (empty($ticketDetail)) {
            return $this->redirectToRoute('admin_support_show');
        }

        // staff-only note: stored hidden from the player, no status change, no player message, no Discord ping
        if ($this->input()->bool('internal') && !empty($message)) {
            $this->ticketObj->createAnswer($ticketID, $USER['id'], $USER['username'], 'RE: ' . $ticketDetail['subject'], $message, $ticketDetail['status'], true);

            return $this->redirectToRoute('admin_support_view', ['id' => $ticketID]);
        }

        $status = ($change ? ($ticketDetail['status'] <= 1 ? 2 : 1) : 1);

        if (!$change && empty($message)) {
            return $this->redirectToRoute('admin_support_view', ['id' => $ticketID]);
        }

        $subject = "RE: " . $ticketDetail['subject'];
        $this->storeAnswers($ticketID, $subject, $message, (bool) $change, $status);

        $this->adminAudit()->record($change && $status == 2 ? \App\Game\Admin\AdminAudit::TICKET_CLOSE : \App\Game\Admin\AdminAudit::TICKET_REPLY, (int) $ticketDetail['ownerID'], [
            'ticket'  => $ticketID,
            'status'  => $status,
            'replied' => !empty($message),
        ]);
        $this->notifyTicketOwner($ticketDetail['ownerID'], $ticketID);

        return $this->redirectToRoute('admin_support_show');
    }

    /**
     * Stores the admin reply and/or the open/close marker answers (status 1 = open, 2 = closed) and pings the Discord ticket hook.
     */
    private function storeAnswers(int $ticketID, string $subject, string $message, bool $change, int $status): void
    {
        $USER = $this->state->USER;
        $LNG = $this->state->LNG;
        $config = $this->configs->get();

        if ($change && $status == 1) {
            $this->ticketObj->createAnswer($ticketID, $USER['id'], $USER['username'], $subject, $LNG['ti_admin_open'], $status);
        }

        if (!empty($message)) {
            $this->ticketObj->createAnswer($ticketID, $USER['id'], $USER['username'], $subject, $message, $status);

            $this->notifyDiscord($config, 'Admin answer', $ticketID, $subject, ['Message' => $message]);
        }

        if ($change && $status == 2) {
            $this->ticketObj->createAnswer($ticketID, $USER['id'], $USER['username'], $subject, $LNG['ti_admin_close'], $status);

            $this->notifyDiscord($config, 'Ticket Closed', $ticketID, $subject);
        }
    }

    /**
     * Posts the ticket event to the Discord ticket hook, when one is configured.
     *
     * @param array<string, mixed> $extra additional message fields
     */
    private function notifyDiscord(object $config, string $title, int $ticketID, string $subject, array $extra = []): void
    {
        $USER = $this->state->USER;

        if (isset($config->discord_tickets_hook) && !empty($config->discord_tickets_hook)) {
            $this->discord()->sendMessage($config->discord_tickets_hook, $title, [
                'Universe'  => $this->universe()->current(),
                'Ticket-ID' => '[' . $ticketID . '](' . $this->routeUrl('admin_support_view', ['id' => $ticketID]) . ')',
                'User'      => $USER['username'] . ' (' . $USER['id'] . ')',
                'Subject'   => $subject,
            ] + $extra);
        }
    }

    /** Tells the ticket owner in-game that the ticket has an answer. */
    private function notifyTicketOwner(mixed $ownerID, int $ticketID): void
    {
        $USER = $this->state->USER;
        $LNG = $this->state->LNG;
        $subject = $LNG->format('sp_answer_message_title', $ticketID);
        $text = $LNG->format('sp_answer_message', $ticketID);

        $this->playerMessenger()->sendMessage(
            $ownerID,
            $USER['id'],
            $USER['username'],
            MessageType::System->value,
            $subject,
            $text,
            $this->state->runtime->timestamp,
            1,
            $this->universe()->getEmulated(),
        );
    }

    /**
     * One ticket (request: id) with the conversation (TICKETS_ANSWER).
     */
    #[GameRoute('admin', 'admin/support/{id}', 'support', 'view', requirements: ['id' => '\d+'])]
    public function view(): Response
    {
        $USER = $this->state->USER;
        $LNG = $this->state->LNG;

        $ticketID = $this->input()->int('id');

        $answerResult = $this->ticketObj->adminThread($ticketID, $this->universe()->getEmulated());
        if (empty($answerResult)) {
            return $this->redirectToRoute('admin_support_show');
        }
        $answerList = [];

        $ticket_status = 0;

        foreach ($answerResult as $answerRow) {
            if (empty($ticket_status)) {
                $ticket_status = $answerRow['status'];
            }

            $answerRow['time'] = $this->viewHelpers()->formatDate($LNG['php_tdformat'], $answerRow['time'], $USER['timezone']);

            $answerList[$answerRow['answerID']] = $answerRow;
        }

        $categoryList = $this->ticketObj->getCategoryList();

        return $this->render('admin/page.ticket.view.html.twig', [
            'ticketID'      => $ticketID,
            'ticket_status' => $ticket_status,
            'categoryList'  => $categoryList,
            'answerList'    => $answerList,
            'ticketOwner'   => (int) $answerResult[0]['ticketOwner'],
            'assignedTo'    => $answerResult[0]['assigned_to'] === null ? null : (int) $answerResult[0]['assigned_to'],
            'assigneeName'  => $answerResult[0]['assignee_name'],
            'assignedMine'  => (int) $answerResult[0]['assigned_to'] === (int) $USER['id'],
            'staff'         => $this->ticketObj->staffList(),
            'canned'        => $this->canned->forUniverse($this->universe()->getEmulated()),
        ]);
    }
}
