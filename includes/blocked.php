<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the blocked addresses live in their own table.

/**
 * Addresses a mail service has reported as undeliverable. They get no more emails until somebody releases them.
 */
final class Blocked
{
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
     * Blocks the address a bounce belongs to. The report may name it, but only a recipient of that email counts.
     * Without a name the address is only known if the email had a single recipient. The addresses of the operator stay free:
     * a visitor could get them blocked with a form text that a mail server refuses.
     */
    public static function bounce(int $entry, string $recipient, string $reason): void
    {
        $row = Log::entry($entry);
        if ($row === null) {
            return;
        }
        $details = map_deep(array_intersect_key(Log::details($row), array_flip(['to', 'cc', 'bcc'])), [self::class, 'ascii']);
        $addresses = array_unique(array_map('strtolower', array_merge(
            Log::addresses($details['to'] ?? []), Log::addresses($details['cc'] ?? []), Log::addresses($details['bcc'] ?? [])
        )));
        if ($recipient !== '') {
            $addresses = array_intersect($addresses, [strtolower($recipient)]);
        }
        $address = (string) current($addresses);
        $own = array_map('strtolower', [(string) get_option('admin_email'), (string) (Alerts::stored()['email']['to'] ?? ''), (string) Settings::get()['summary_to']]);
        if (count($addresses) !== 1 || strlen($address) > self::MAX_LENGTH || in_array($address, $own, true)) {
            return;
        }
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO %i (created_at, address, reason) VALUES (%s, %s, %s)',
            self::table(), gmdate('Y-m-d H:i:s'), $address, Settings::utf8(sanitize_text_field($reason), self::MAX_REASON)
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
        return $wpdb->get_row($wpdb->prepare('SELECT id, created_at, address, reason FROM %i WHERE address = %s', self::table(), strtolower($address)), ARRAY_A);
    }

    /**
     * Releases an address. False if the database refused it.
     */
    public static function release(int $id): bool
    {
        global $wpdb;
        return $wpdb->delete(self::table(), ['id' => $id], ['%d']) !== false;
    }
}
