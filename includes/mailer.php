<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

// Loaded here and not by the caller, because during an update the code of the former version is still running. It knows only
// this file.
require_once __DIR__ . '/relay-state.php';
require_once __DIR__ . '/connection-failover.php';

if (class_exists('WP_PHPMailer', false)) {
    /**
     * The mailer for versions of WordPress that bring their own class on top of PHPMailer.
     */
    final class Mailer extends \WP_PHPMailer
    {
        use ConnectionFailover;
    }
} else {
    /**
     * The mailer for versions of WordPress that use PHPMailer directly.
     */
    final class Mailer extends \PHPMailer\PHPMailer\PHPMailer
    {
        use ConnectionFailover;
    }
}
