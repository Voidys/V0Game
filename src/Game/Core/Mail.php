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

namespace App\Game\Core;

use PHPMailer\PHPMailer\PHPMailer;
use Exception;

/**
 * Sends e-mail through PHPMailer using the settings mail_use (0 = PHP mail(), 2 = SMTP), SMTP host/port/ssl/user/password, sender address and game name.
 */
class Mail
{
    use \App\Game\Core\GameUtilities;

    public function __construct(
        protected \App\Game\Core\Database       $db,
        protected \App\Game\Core\ConfigRegistry $configs,
        protected \App\Game\Core\Singleton      $state,
    ) {}

    /**
     * Sends one mail (UTF-8). Transport errors are logged with error_log, not thrown.
     */
    public function send(string $mailTarget, string $mailTargetName, string $mailSubject, string $mailContent): void
    {
        $mail = $this->getMailObject();

        $mail->CharSet = 'UTF-8';
        $mail->Subject = $mailSubject;
        $mail->Body = $mailContent;
        $mail->AddAddress($mailTarget, $mailTargetName);
        try {
            $mail->Send();
        } catch (Exception $e) {
            error_log($mail->ErrorInfo);
        }
    }

    /**
     * Sends the same subject to several addresses, one message each (HTML), with an own body per target when given.
     * @param array<string, array{username: string, body?: string}> $mailTargets address => data.
     * @param string|null $mailContent default body.
     */
    public function multiSend(array $mailTargets, string $mailSubject, ?string $mailContent = null): void
    {
        $mail = $this->getMailObject();

        $mail->Subject = $mailSubject;

        foreach ($mailTargets as $address => $data) {
            $content = isset($data['body']) ? $data['body'] : $mailContent;

            $mail->AddAddress($address, $data['username']);
            $mail->MsgHTML($content);
            $mail->Send();
            $mail->ClearAddresses();
        }
    }

    /**
     * True if an SMTP connection can be opened with the current settings (admin setup check).
     */
    public function testConnection(): bool
    {
        $mail = $this->getMailObject();
        try {
            return $mail->SmtpConnect();
        } catch (Exception $error) {
            return false;
        }
    }

    /**
     * Configured PHPMailer instance (transport, sender).
     */
    private function getMailObject(): PHPMailer
    {
        $mail = new PHPMailer(true);

        $config = $this->configs->get();

        if ($config->mail_use == 2) {
            $mail->IsSMTP();
            $mail->SMTPSecure = $config->smtp_ssl;
            $mail->Host = $config->smtp_host;
            $mail->Port = $config->smtp_port;

            if ($config->smtp_user != '') {
                $mail->SMTPAuth = true;
                $mail->Username = $config->smtp_user;
                $mail->Password = $config->smtp_pass;
            }
        } else {
            $mail->IsMail();
        }

        $mailFromAddress = $config->smtp_sendmail;
        $mailFromName = $config->game_name;

        $mail->CharSet = 'UTF-8';
        $mail->SetFrom($mailFromAddress, $mailFromName);

        return $mail;
    }
}
