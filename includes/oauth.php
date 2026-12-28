<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Hands the access token of a connected Google or Microsoft account to the mailer.
 */
final class OAuth implements \PHPMailer\PHPMailer\OAuthTokenProvider
{
    private string $user;
    private array $config;

    /**
     * $user is the mailbox that sends, $config the account data from Settings::oauth().
     */
    public function __construct(string $user, array $config)
    {
        $this->user = $user;
        $this->config = $config;
    }

    /**
     * Returns the sign-in details for SMTP in the XOAUTH2 form. Throws an exception if there is no valid access token.
     */
    public function getOauth64()
    {
        $token = OAuthFlow::access_token($this->config);
        if ($token === '') {
            throw new \PHPMailer\PHPMailer\Exception(esc_html(OAuthFlow::FAILURE));
        }
        return base64_encode('user=' . $this->user . "\x01auth=Bearer " . $token . "\x01\x01");
    }
}
