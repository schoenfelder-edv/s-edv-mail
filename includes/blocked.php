<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the blocked addresses live in their own table.

/**
 * Addresses that do not exist according to a mail service. They get no more emails until somebody releases them.
 */
final class Blocked
{
    /**
     * When addresses were released, by a hash of the address. Reports about emails from before do not block them again.
     */
    public const RELEASED = 's_edv_mail_released';

    private const MAX_LENGTH = 190;
    private const MAX_REASON = 300;

    /**
     * Name of the table on the current website.
     */
    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 's_edv_mail_blocked';
    }

    /**
     * Creates the table or brings it up to date.
     */
    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            address varchar(190) NOT NULL,
            reason text NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY address (address)
        ) $charset;");
    }

    /**
     * The recipients of a logged email in lower case, including Cc and Bcc. Empty if the entry does not exist any more.
     */
    public static function recipients(int $entry): array
    {
        $row = Log::entry($entry);
        if ($row === null) {
            return [];
        }
        $details = map_deep(array_intersect_key(Log::details($row), array_flip(['to', 'cc', 'bcc'])), [self::class, 'ascii']);
        return array_values(array_unique(array_map('strtolower', array_merge(
            Log::addresses($details['to'] ?? []), Log::addresses($details['cc'] ?? []), Log::addresses($details['bcc'] ?? [])
        ))));
    }

    /**
     * True if the reported reason says that the address itself does not exist. A full mailbox, a limit, a refusal as spam
     * or of the sender, or a missing reason is not enough for a lasting block.
     */
    private static function permanent(string $reason): bool
    {
        // A server that checks the sender repeats the answer about the sender, with its code.
        if (preg_match('/\bsender verif|\bverification failed\b|\bcallback\b|\bcallout\b/i', $reason) === 1) {
            return false;
        }
        if (preg_match('/(?<![\d.])[45]\.\d{1,3}\.\d{1,3}(?![\d.])/', $reason, $code) === 1) {
            return preg_match('/^5\.1\.(?:1|3|6|10)$/D', $code[0]) === 1;
        }
        return preg_match('/(?<!\d)4\d\d(?!\d)|\b(?:full|quota|spam|policy|blocked|limit|temporar\w*|sender|return[ -]path|mail from)\b/i', $reason) !== 1
            && preg_match('/\b(?:user|recipient|mailbox|address|account)\b.{0,40}\b(?:unknown|not found|does not exist|doesn\'t exist)\b|\b(?:unknown|no such|invalid) (?:user|recipient|mailbox|address)\b/i', $reason) === 1;
    }

    /**
     * Blocks the address a bounce belongs to, if the reason says that it does not exist. The report may name the address, but
     * only a recipient of that email counts. Without a name the address is only known if the email had a single recipient.
     * A late or repeated report about an email from before the release of the address changes nothing.
     * The addresses of the operator stay free: a visitor could get them blocked with a form text that a mail server refuses.
     */
    public static function bounce(int $entry, string $recipient, string $reason): void
    {
        if (!self::permanent(sanitize_text_field($reason))) {
            return;
        }
        $reason = Settings::utf8(sanitize_text_field($reason), self::MAX_REASON);
        $addresses = self::recipients($entry);
        if ($recipient !== '') {
            $addresses = array_intersect($addresses, [strtolower((string) self::ascii($recipient))]);
        }
        $address = (string) current($addresses);
        $own = array_map('strtolower', [(string) get_option('admin_email'), (string) (Alerts::stored()['email']['to'] ?? ''), (string) Settings::get()['summary_to']]);
        if (count($addresses) !== 1 || strlen($address) > self::MAX_LENGTH || in_array($address, $own, true)) {
            return;
        }
        $released = (string) (self::released()[self::key($address)] ?? '');
        if ($released !== '' && Log::sent_time((array) Log::entry($entry)) <= $released) {
            return;
        }
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO %i (created_at, address, reason) VALUES (%s, %s, %s)',
            self::table(), gmdate('Y-m-d H:i:s'), $address, Settings::mask($reason)
        ));
    }

    /**
     * Those of the given addresses that are blocked, in lower case.
     */
    public static function among(array $addresses): array
    {
        if ($addresses === []) {
            return [];
        }
        global $wpdb;
        $addresses = array_values(array_unique(array_map('strtolower', $addresses)));
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared -- one placeholder for each address of the list.
        $found = (array) $wpdb->get_col($wpdb->prepare('SELECT address FROM %i WHERE address IN (' . implode(',', array_fill(0, count($addresses), '%s')) . ')', self::table(), ...$addresses));
        // Some collations also find an address that differs in an accent.
        return array_values(array_intersect($addresses, $found));
    }

    /**
     * Brings domains with umlauts into the form in which addresses are stored and sent.
     */
    public static function ascii($text)
    {
        if (!is_string($text) || !function_exists('idn_to_ascii')) {
            return $text;
        }
        return preg_replace_callback('/@([^\s,;<>"]*[^\x00-\x7F][^\s,;<>"]*)/u', static fn(array $found): string => '@' . (idn_to_ascii($found[1], IDNA_NONTRANSITIONAL_TO_ASCII) ?: $found[1]), $text) ?? $text;
    }

    /**
     * True if an email has recipients and every one of them is blocked. WordPress reads some spellings this plugin does not
     * read here. Such an email goes on to the mailer, which leaves out the blocked addresses one by one.
     */
    public static function all(array $mail): bool
    {
        $mail = map_deep(['to' => $mail['to'] ?? [], 'headers' => $mail['headers'] ?? []], [self::class, 'ascii']);
        $addresses = array_merge(Log::addresses($mail['to']), Log::header_addresses($mail, 'Cc'), Log::header_addresses($mail, 'Bcc'));
        $written = implode(',', array_filter((array) $mail['to'], 'is_string'));
        foreach (Payload::header_lines($mail['headers']) as $name => $line) {
            $line = is_string($line) ? (is_string($name) ? $name . ':' : '') . $line : '';
            $written .= preg_match('/^\s*b?cc\s*:/i', $line) === 1 ? ',' . $line : '';
        }
        if (substr_count($written, '@') !== count($addresses)) {
            return false;
        }
        $addresses = array_unique(array_map('strtolower', $addresses));
        return $addresses !== [] && count(self::among($addresses)) === count($addresses);
    }

    /**
     * One page of the blocked addresses, newest first.
     */
    public static function rows(int $page): array
    {
        global $wpdb;
        return (array) $wpdb->get_results($wpdb->prepare(
            'SELECT id, created_at, address, reason FROM %i ORDER BY id DESC LIMIT %d OFFSET %d',
            self::table(), Log::PER_PAGE, (max(1, $page) - 1) * Log::PER_PAGE
        ), ARRAY_A);
    }

    /**
     * Number of blocked addresses.
     */
    public static function total(): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', self::table()));
    }

    /**
     * The entry of one address, or null if it is not blocked.
     */
    public static function find(string $address): ?array
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT id, created_at, address, reason FROM %i WHERE address = %s', self::table(), strtolower((string) self::ascii($address))), ARRAY_A);
    }

    /**
     * Releases an address and notes when. False if the database refused it.
     */
    public static function release(int $id): bool
    {
        global $wpdb;
        $address = (string) $wpdb->get_var($wpdb->prepare('SELECT address FROM %i WHERE id = %d', self::table(), $id));
        if ($address !== '') {
            update_option(self::RELEASED, [self::key($address) => gmdate('Y-m-d H:i:s')] + self::released(), false);
        }
        return $wpdb->delete(self::table(), ['id' => $id], ['%d']) !== false;
    }

    /**
     * Deletes the block of an address for a request about personal data. Returns the number of deleted entries, or false if the
     * database refused it.
     */
    public static function erase(string $address)
    {
        global $wpdb;
        return $wpdb->delete(self::table(), ['address' => strtolower((string) self::ascii($address))], ['%s']);
    }

    /**
     * Deletes the note about the release of an address. Returns the number of deleted notes, or false if the database refused it.
     */
    public static function forget(string $address)
    {
        $noted = self::released();
        $key = self::key(strtolower((string) self::ascii($address)));
        if (!isset($noted[$key])) {
            return 0;
        }
        unset($noted[$key]);
        $done = $noted === [] ? delete_option(self::RELEASED) : update_option(self::RELEASED, $noted, false);
        return $done ? 1 : false;
    }

    /**
     * Forgets releases once the log has no email from before any more.
     */
    public static function purge(): void
    {
        $noted = self::released();
        $kept = array_filter($noted, static fn($time): bool => $time > Log::cutoff());
        if ($kept === []) {
            delete_option(self::RELEASED);
        } elseif ($kept !== $noted) {
            update_option(self::RELEASED, $kept, false);
        }
    }

    /**
     * Times of the releases by the key of the address.
     */
    private static function released(): array
    {
        $noted = get_option(self::RELEASED);
        return is_array($noted) ? $noted : [];
    }

    /**
     * Key under which the release of an address is noted, so the address itself is not stored any longer.
     */
    private static function key(string $address): string
    {
        return wp_hash($address);
    }
}
