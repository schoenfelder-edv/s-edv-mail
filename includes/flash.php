<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Keeps messages for a user until the next settings screen is shown.
 */
final class Flash
{
    private const PREFIX = 's_edv_mail_flash_';

    /**
     * Keeps a message for a user for five minutes, at most the newest 60. The optional help carries an explanation with steps, as built by the Guidance class.
     */
    public static function add(int $user, string $type, string $message, array $help = []): void
    {
        $messages = self::read($user);
        $messages[] = ['type' => $type, 'message' => $message, 'help' => $help];
        set_transient(self::PREFIX . $user, array_slice($messages, -60), 5 * MINUTE_IN_SECONDS);
    }

    /**
     * Returns the messages for a user and deletes them.
     */
    public static function take(int $user): array
    {
        $messages = self::read($user);
        if ($messages) {
            delete_transient(self::PREFIX . $user);
        }
        return $messages;
    }

    /**
     * Returns the messages for a user and keeps them.
     */
    private static function read(int $user): array
    {
        $messages = get_transient(self::PREFIX . $user);
        return is_array($messages) ? $messages : [];
    }
}
