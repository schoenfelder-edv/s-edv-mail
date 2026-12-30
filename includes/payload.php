<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Captures complete messages for the queue and the archive and sends them again.
 */
final class Payload
{
    public const MAX_BODY = 262144;

    private const MAX_FILES = 1572864;
    private const MAX_FILE_COUNT = 30;
    private const HEADER = 'X-S-EDV-Mail-Transfer';
    private const FALLBACK_NAME = 'attachment.bin';

    /**
     * Headers that are stored in a form of their own or belong to one single send.
     */
    private const OWN_HEADERS = [
        'from',
        'to',
        'cc',
        'bcc',
        'reply-to',
        'subject',
        'content-type',
        'mime-version',
        'message-id',
        'date',
    ];

    private static array $in_flight = [];

    /**
     * The headers of an email as a list. wp_mail() takes them as a text or a list of lines. It ignores the keys of a list, but
     * they stay here for the search for private links.
     */
    public static function header_lines($headers): array
    {
        return is_string($headers) ? preg_split('/\r?\n/', $headers) : (array) $headers;
    }

    /**
     * Value of the first line with this header, or an empty string. Headers named by key are not read.
     */
    public static function header(array $mail, string $name): string
    {
        foreach (self::header_lines($mail['headers'] ?? []) as $line) {
            if (is_string($line) && strncasecmp($line, $name . ':', strlen($name) + 1) === 0) {
                return trim(substr($line, strlen($name) + 1));
            }
        }
        return '';
    }

    /**
     * Returns the transfer number in the headers of a message sent by send(), or an empty string.
     */
    private static function transfer(array $mail): string
    {
        return self::header($mail, self::HEADER);
    }

    /**
     * What a message sent by send() brings along: its origin, the addresses of the email it is a copy of, the numbers of
     * the failed log entries it repeats, whether other plugins have already finished its content, whether it is to get a plain
     * text part, whether it skips queue and send limit, whether it is a test email and which connection a test checks.
     */
    public static function carried(array $mail): array
    {
        $entry = self::$in_flight[self::transfer($mail)] ?? [];
        return [
            'source' => (string) ($entry['source'] ?? ''),
            'former' => (array) ($entry['former'] ?? []),
            'raised' => (array) ($entry['raised'] ?? []),
            'repeats' => (array) ($entry['repeats'] ?? []),
            'finished' => !empty($entry['finished']),
            'plain_part' => !empty($entry['plain_part']),
            'direct' => !empty($entry['direct']),
            'test' => !empty($entry['test']),
            'queued' => !empty($entry['queued']),
            'via' => (string) ($entry['via'] ?? ''),
        ];
    }

    /**
     * Builds a storable copy of the wp_mail() arguments including the attachment files.
     * The origin is stored with it, because the later send starts inside this plugin. Files that are missing or
     * not readable are left out and noted in missing. Returns null if the text is too large or the files are too many or too large.
     */
    public static function capture(array $mail, array $message = []): ?array
    {
        $text = (string) ($mail['message'] ?? '');
        if (strlen($text) > self::MAX_BODY) {
            return null;
        }
        $files = array_intersect_key(self::$in_flight[self::transfer($mail)] ?? [], [
            'attachments' => [],
            'embeds' => [],
        ]) + ['attachments' => [], 'embeds' => []];
        $missing = false;
        $remaining = self::MAX_FILES;
        // An email that is held back gets here before anything else has loaded the mailer.
        Connections::load_mailer();
        foreach (array_keys($files) as $group) {
            foreach (self::paths($mail[$group] ?? []) as $label => $path) {
                $file = [
                    'path' => $path,
                    'cid' => (string) $label,
                    'name' => is_string($label) && $group === 'attachments' ? $label : wp_basename($path),
                    'type' => '',
                ];
                if ($group === 'embeds') {
                    // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filter of WordPress core.
                    $file =
                        (array) apply_filters('wp_mail_embed_args', [
                            'path' => $path,
                            'cid' => (string) $label,
                            'name' => basename($path),
                            'encoding' => 'base64',
                            'type' => '',
                            'disposition' => 'inline',
                        ]) + $file;
                    // phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                }
                $path = (string) $file['path'];
                // WordPress also sends an email without a file that does not exist.
                if (!self::readable_file($path)) {
                    $missing = true;
                    continue;
                }
                if (count($files[$group]) >= self::MAX_FILE_COUNT) {
                    return null;
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local attachment with a size limit.
                $bytes = file_get_contents($path, false, null, 0, $remaining + 1);
                if ($bytes === false || strlen($bytes) > $remaining) {
                    return null;
                }
                $remaining -= strlen($bytes);
                $files[$group][] = [
                    'name' => self::file_name((string) $file['name']),
                    'key' => (string) $file['cid'],
                    'type' => (string) $file['type'] !== '' ? (string) $file['type'] : Mailer::filenameToType($path),
                    'data' => base64_encode($bytes),
                ];
            }
        }

        $resolved = self::resolve($mail);
        $copy = [
            'to' => $mail['to'] ?? [],
            'subject' => (string) ($mail['subject'] ?? ''),
            'message' => $text,
            'headers' => $resolved['headers'],
        ];
        // Text in another character set is kept byte by byte, the stored copy itself only takes UTF-8.
        $readable = true;
        array_walk_recursive($copy, static function ($value) use (&$readable): void {
            $readable = $readable && (!is_string($value) || preg_match('//u', $value) === 1);
        });
        if (!$readable) {
            $copy =
                ['encoded' => true] +
                map_deep($copy, static fn($value) => is_string($value) ? base64_encode($value) : $value);
        }
        return $copy + [
                'source' => (string) ($message['source'] ?? ''),
                'former' => $message['former'] ?? [],
                'raised' => $message['raised'] ?? [],
                'repeats' => $message['repeats'] ?? [],
                'finished' => self::carried($mail)['finished'],
                'missing' => $missing,
                'plain_part' => $resolved['plain_part'],
                'header_text' => !empty($message['header_text']),
            ] +
            $files;
    }

    /**
     * Attachment paths in the forms wp_mail() accepts, without empty entries.
     */
    public static function paths($paths): array
    {
        if (is_string($paths)) {
            $paths = explode("\n", str_replace("\r\n", "\n", $paths));
        }
        return array_filter((array) $paths, static fn($path): bool => is_string($path) && $path !== '');
    }

    /**
     * Names of all files a message brings along, also those that travel in memory.
     */
    public static function file_names(array $mail): array
    {
        $carried = self::$in_flight[self::transfer($mail)] ?? [];
        return array_merge(
            array_map('wp_basename', array_values(self::paths($mail['attachments'] ?? []))),
            array_map('wp_basename', array_values(self::paths($mail['embeds'] ?? []))),
            array_column($carried['attachments'] ?? [], 'name'),
            array_column($carried['embeds'] ?? [], 'name'),
        );
    }

    /**
     * The name only labels the file in the email and is never used as a path. A slash becomes an underscore, because PHPMailer
     * cuts off what stands before it.
     */
    private static function file_name(string $name): string
    {
        $name = (string) preg_replace('/[\x00-\x1f\x7f]/', '', strtr($name, '/\\', '__'));
        return (preg_match('//u', $name) === 1 ? $name : sanitize_file_name($name)) ?: self::FALLBACK_NAME;
    }

    /**
     * Reads sender and content type the way wp_mail() does, while the filters of the sending plugin are still active.
     * A plugin often sets them only for its own call, so they have to be written into the headers of a stored email.
     * Returns the headers, whether the email is HTML or a calendar, whether it was to get a plain text part, its sender as one
     * line if it is a valid one and not the standard one, its character set and whether it is a finished text of several parts.
     */
    public static function resolve(array $mail): array
    {
        $headers = array_values(
            array_filter(
                self::header_lines($mail['headers'] ?? []),
                static fn($line): bool => is_string($line) &&
                    $line !== '' &&
                    strncasecmp($line, self::HEADER . ':', strlen(self::HEADER) + 1) !== 0,
            ),
        );
        $from = '';
        $type = '';
        $charset = '';
        $boundary = false;
        foreach ($headers as $line) {
            [$name, $value] = array_map('trim', explode(':', $line, 2)) + [1 => ''];
            $boundary = $boundary || stripos($line, 'boundary=') !== false;
            if (strcasecmp($name, 'From') === 0 && $value !== '') {
                $from = $value;
            } elseif (strcasecmp($name, 'Content-Type') === 0 && $value !== '') {
                $type = trim((string) strtok($value, ';'));
                $charset = preg_match('/charset=\s*"?([^";\s]+)/i', $value, $found) === 1 ? $found[1] : $charset;
            }
        }

        // The own filters set the sender of the website. They run again when the email is sent, with the settings of that time.
        remove_filter('wp_mail_from', [Transport::class, 'from'], PHP_INT_MAX);
        remove_filter('wp_mail_from_name', [Transport::class, 'from_name'], PHP_INT_MAX);
        try {
            $sender = self::sender($from);
        } finally {
            add_filter('wp_mail_from', [Transport::class, 'from'], PHP_INT_MAX);
            add_filter('wp_mail_from_name', [Transport::class, 'from_name'], PHP_INT_MAX);
        }
        if ($sender !== '') {
            $from = $sender;
            $headers = self::replace_line($headers, 'From', $sender);
        }

        $html = false;
        $plain_part = self::carried($mail)['plain_part'];
        $final = ['', $charset];
        // A finished multipart text names its boundary in the header and stays as it is.
        if (!$boundary) {
            $given = [
                $type !== '' ? $type : 'text/plain',
                $charset !== '' ? $charset : (string) get_bloginfo('charset'),
            ];
            // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filters of WordPress core.
            $final = self::carried($mail)['finished']
                ? $given
                : [
                    strtolower(trim((string) strtok((string) apply_filters('wp_mail_content_type', $given[0]), ';'))),
                    (string) apply_filters('wp_mail_charset', $given[1]),
                ];
            // phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            // Without a boundary the text is the HTML part. The sending plugin adds the plain text, but only during its own call.
            if ($final[0] === 'multipart/alternative') {
                $plain_part = true;
                $final[0] = 'text/html';
            }
            $html = $final[0] === 'text/html';
            if ($final !== $given) {
                $headers = self::replace_line(
                    $headers,
                    'Content-Type',
                    $final[0] . '; charset=' . Settings::clean_line($final[1]),
                );
            }
        }
        return [
            'headers' => $headers,
            'html' => $html,
            'plain_part' => $plain_part,
            'calendar' => $final[0] === 'text/calendar',
            'from' => Log::addresses([Blocked::ascii($from)]) !== [] ? $from : '',
            'charset' => $final[1],
            'boundary' => $boundary,
        ];
    }

    /**
     * Address WordPress sends from when nobody chose a sender, built the same way as in wp_mail(). It is not a valid
     * address where the website has no domain.
     */
    public static function default_sender(): string
    {
        return 'wordpress@' . preg_replace('/^www\./', '', (string) wp_parse_url(network_home_url(), PHP_URL_HOST));
    }

    /**
     * Sender after the filters of WordPress, or an empty string if they changed nothing.
     */
    private static function sender(string $from): string
    {
        $address = self::default_sender();
        $name = 'WordPress';
        if (preg_match('/^([^<]*)<([^>]*)/', $from, $parts) === 1) {
            $name = trim(str_replace('"', '', $parts[1])) !== '' ? trim(str_replace('"', '', $parts[1])) : $name;
            $address = trim($parts[2]);
        } elseif ($from !== '') {
            $address = $from;
        }
        // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filters of WordPress core.
        $final = [
            Settings::clean_line(apply_filters('wp_mail_from', $address)),
            trim(str_replace(['"', '<', '>'], '', Settings::clean_line(apply_filters('wp_mail_from_name', $name)))),
        ];
        // phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        return $final === [$address, $name] || $final[0] === '' ? '' : $final[1] . ' <' . $final[0] . '>';
    }

    /**
     * Further headers of an email as lines, for example List-Unsubscribe, so an email that is sent again carries them too.
     */
    public static function further_headers(array $mail): array
    {
        $lines = [];
        foreach (self::header_lines($mail['headers'] ?? []) as $name => $value) {
            if (is_int($name)) {
                [$name, $value] = explode(':', is_string($value) ? $value : '', 2) + [1 => ''];
            }
            $name = trim((string) $name);
            $value = is_scalar($value) ? Settings::clean_line($value) : '';
            if (
                $value !== '' &&
                preg_match('/^[A-Za-z0-9-]+$/D', $name) === 1 &&
                !in_array(
                    strtolower($name),
                    array_merge(self::OWN_HEADERS, [strtolower(self::HEADER), strtolower(Tracking::HEADER)]),
                    true,
                )
            ) {
                $lines[] = $name . ': ' . $value;
            }
        }
        return $lines;
    }

    /**
     * An address with its name, in the form wp_mail() reads. A name that would break the line is left out.
     */
    public static function person(string $address, string $name): string
    {
        $name = trim(str_replace('"', '', $name));
        return $name === '' || preg_match('/[<>\\\\,;:[:cntrl:]]/', $name) === 1
            ? $address
            : $name . ' <' . $address . '>';
    }

    /**
     * Splits stored recipients into address and name.
     */
    private static function people(array $lines): array
    {
        $people = [];
        foreach ($lines as $line) {
            foreach (Log::addresses([$line]) as $address) {
                $people[] = [$address, str_contains($line, '<') ? trim((string) strstr($line, '<', true)) : ''];
            }
        }
        return $people;
    }

    /**
     * Addresses and names from one header of a stored message.
     */
    private static function header_people(array $data, string $name): array
    {
        $people = [];
        foreach ($data['headers'] as $line) {
            if (strncasecmp($line, $name . ':', strlen($name) + 1) === 0) {
                array_push($people, ...self::people(explode(',', substr($line, strlen($name) + 1))));
            }
        }
        return $people;
    }

    /**
     * Replaces every header line of this name with a single new one at the beginning.
     */
    private static function replace_line(array $headers, string $name, string $value): array
    {
        $headers = array_filter(
            $headers,
            static fn(string $line): bool => strcasecmp(trim((string) strtok($line, ':')), $name) !== 0,
        );
        return array_merge([$name . ': ' . $value], array_values($headers));
    }

    /**
     * The sender in the headers of an email for the archive: the number of its line, address and name. Null without one.
     */
    private static function sender_line(array $headers): ?array
    {
        foreach ($headers as $index => $line) {
            if (preg_match('/^From: (?:(.*) <)?([^<>]+)>?$/D', $line, $parts) === 1) {
                return [$index, $parts[2], $parts[1]];
            }
        }
        return null;
    }

    /**
     * Whether the address and the name of the sender in the headers of an email for the archive come from the settings. The
     * archive only notes this and not the sender from the settings, which a request for personal data would not find there.
     */
    public static function usual_sender(array $headers): array
    {
        [, $address, $name] = self::sender_line($headers) ?? [0, '', ''];
        $settings = Settings::get();
        return [strcasecmp($address, $settings['from']) === 0, $name === $settings['from_name']];
    }

    /**
     * The headers of a stored email with the address WordPress sends from by itself where the sender came from the settings.
     * Transport::from() replaces it when the email goes out, so one that waits in the queue gets the sender of that day.
     * $usual comes from usual_sender(). What another plugin chose stays.
     */
    public static function renew_sender(array $headers, array $usual): array
    {
        $sender = self::sender_line($headers);
        if ($sender !== null) {
            [$index, $address, $name] = $sender;
            $address = $usual[0] ? self::default_sender() : $address;
            // Without a name in the header the one from the settings is used.
            $headers[$index] = 'From: ' . ($usual[1] || $name === '' ? $address : "$name <$address>");
        }
        return $headers;
    }

    /**
     * True for a readable file on this server. Paths with a scheme such as phar:// or https:// are refused.
     */
    private static function readable_file(string $path): bool
    {
        return !preg_match('#^[a-z][a-z0-9+.-]*://#i', $path) && is_file($path) && is_readable($path);
    }

    /**
     * Copies the attachments of a sent message for the archive. Returns null if they are too many, too large or not readable.
     */
    public static function mailer_files(array $files): ?array
    {
        $snapshot = ['attachments' => [], 'embeds' => []];
        $remaining = self::MAX_FILES;
        if (count($files) > self::MAX_FILE_COUNT) {
            return null;
        }
        foreach ($files as $file) {
            if (!$file[5] && !self::readable_file((string) $file[0])) {
                return null;
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local attachment with a size limit.
            $data = $file[5] ? $file[0] : file_get_contents($file[0], false, null, 0, $remaining + 1);
            if ($data === false || strlen($data) > $remaining) {
                return null;
            }
            $remaining -= strlen($data);
            $inline = $file[6] === 'inline';
            $snapshot[$inline ? 'embeds' : 'attachments'][] = [
                'name' => self::file_name((string) $file[2]),
                'key' => $inline ? (string) $file[7] : '',
                'type' => (string) $file[4],
                'data' => base64_encode($data),
            ];
        }
        return $snapshot;
    }

    /**
     * True if a stored message is HTML. Its first header is the content type.
     */
    public static function is_html(array $data): bool
    {
        return str_starts_with((string) ($data['headers'][0] ?? ''), 'Content-Type: text/html');
    }

    /**
     * Renders an archived message as an EML file with the time it was sent. It names the recipients the email went to. Returns
     * null if it cannot be built.
     */
    public static function eml(array $data, string $sender, string $sent): ?string
    {
        Connections::load_mailer();
        $mail = new Mailer(true);
        try {
            $mail->CharSet = 'UTF-8';
            $mail->isSMTP();
            $mail->MessageDate = gmdate('D, d M Y H:i:s', (int) strtotime($sent . ' UTC')) . ' +0000';
            $from = (string) current(preg_grep('/^From:/i', $data['headers']));
            $mail->setFrom(
                $sender,
                str_contains($from, '<') ? trim(substr($from, 5, (int) strpos($from, '<') - 5), " \"") : '',
            );
            $mail->Subject = (string) $data['subject'];
            $mail->Body = (string) $data['message'];
            $mail->AllowEmpty = true;
            $mail->isHTML(self::is_html($data));
            $blocked = $data['blocked'] ?? [];
            $reached = static fn(array $person): bool => !in_array(strtolower($person[0]), $blocked, true);
            $to = array_filter(self::people((array) $data['to']), $reached);
            $cc = array_filter(self::header_people($data, 'Cc'), $reached);
            $bcc = array_filter(self::header_people($data, 'Bcc'), $reached);
            // If all direct recipients were blocked, a copy took their place, but several hidden ones stay hidden.
            if ($to === [] && $cc !== []) {
                $to[] = array_shift($cc);
            } elseif ($to === [] && count($bcc) === 1) {
                $to = $bcc;
            }
            foreach ($to as [$address, $name]) {
                $mail->addAddress($address, $name);
            }
            foreach ($cc as [$address, $name]) {
                $mail->addCC($address, $name);
            }
            foreach (self::header_people($data, 'Reply-To') as [$address, $name]) {
                $mail->addReplyTo($address, $name);
            }
            foreach (preg_grep('/^' . Shop::HEADER . ':/i', self::further_headers($data), PREG_GREP_INVERT) as $line) {
                $mail->addCustomHeader($line);
            }
            self::add_files($mail, $data);
            return $mail->preSend() ? $mail->getSentMIMEMessage() : null;
        } catch (\PHPMailer\PHPMailer\Exception $error) {
            return null;
        }
    }

    /**
     * Undoes the encoding of a stored message whose text uses another character set than UTF-8.
     */
    public static function decode(array $mail): array
    {
        if (empty($mail['encoded'])) {
            return $mail;
        }
        $text = array_intersect_key($mail, array_flip(['to', 'subject', 'message', 'headers']));
        return map_deep($text, static fn($value) => is_string($value) ? (string) base64_decode($value, true) : $value) +
            $mail;
    }

    /**
     * Sends a captured message through wp_mail() and attaches its files from memory.
     * With $direct the message skips queue and send limit, $test marks it as a test email of the plugin for the connection $via
     * and $queued as an email that waited in the queue.
     * Files and marks belong to this one message only. Headers that came as a text go out as a text, each on a single line.
     */
    public static function send(
        array $mail,
        bool $direct = false,
        bool $test = false,
        string $via = Connections::PRIMARY,
        bool $queued = false,
    ): bool {
        $mail = self::decode($mail);
        $id = bin2hex(random_bytes(16));
        self::$in_flight[$id] = [
            'attachments' => $mail['attachments'] ?? [],
            'embeds' => $mail['embeds'] ?? [],
            'source' => (string) ($mail['source'] ?? ''),
            'former' => (array) ($mail['former'] ?? []),
            'raised' => (array) ($mail['raised'] ?? []),
            'repeats' => (array) ($mail['repeats'] ?? []),
            'missing' => !empty($mail['missing']),
            'plain_part' => !empty($mail['plain_part']),
            'finished' => empty($mail['finished'])
                ? []
                : ['html' => str_starts_with(self::header($mail, 'Content-Type'), 'text/html')] +
                    array_intersect_key($mail, ['subject' => '', 'message' => '']),
            'direct' => $direct,
            'test' => $test,
            'queued' => $queued,
            'via' => $via,
        ];
        $headers = (array) ($mail['headers'] ?? []);
        $headers[] = self::HEADER . ': ' . $id;
        // The filters of other plugins run once more and may only know the form the sending plugin chose. In a text, a line
        // break inside a header would turn its rest into a header of its own, for example a hidden copy to a stranger.
        if (!empty($mail['header_text'])) {
            $headers = implode("\r\n", str_replace(["\r", "\n"], ' ', $headers)) . "\r\n";
        }
        $restore = self::keep_content($id, $mail);
        try {
            return (bool) wp_mail($mail['to'], $mail['subject'], $mail['message'], $headers);
        } finally {
            unset(self::$in_flight[$id]);
            $restore();
        }
    }

    /**
     * The filter wp_mail already ran when the email was created. Text, subject and files stay as they were stored,
     * so a footer or a template is not added twice. Recipients and headers may still be changed, for example by a plugin
     * that sends all emails of a copy of the website to a test address. The transfer number always stays in the headers, and
     * headers another plugin has put into a list as one text become single lines again.
     * A test email has not run through the filter before, so nothing else of it is kept. Emails another plugin sends from
     * inside this filter are not touched. Returns the function that ends this.
     */
    private static function keep_content(string $id, array $mail): callable
    {
        $own = [];
        $enter = static function ($arguments) use ($id, &$own) {
            $own[] = is_array($arguments) && self::transfer($arguments) === $id;
            return $arguments;
        };
        $leave = static function ($arguments) use ($id, $mail, &$own) {
            if (array_pop($own) !== true) {
                return $arguments;
            }
            $arguments = is_array($arguments) ? $arguments : [];
            $headers = self::header_lines($arguments['headers'] ?? []);
            // Another plugin can put the whole text of send() into a list as one entry. WordPress would read one single header.
            foreach (array_values($headers) as $position => $line) {
                if (is_string($line) && str_contains($line, self::HEADER . ': ' . $id)) {
                    array_splice($headers, $position, 1, self::header_lines($line));
                    break;
                }
            }
            $headers = array_filter($headers);
            if (self::transfer(['headers' => $headers]) !== $id) {
                $headers[] = self::HEADER . ': ' . $id;
            }
            $arguments['headers'] = $headers;
            if (self::$in_flight[$id]['test']) {
                return $arguments;
            }
            return array_replace($arguments, [
                'to' => $arguments['to'] ?? $mail['to'],
                'subject' => $mail['subject'],
                'message' => $mail['message'],
                'attachments' => [],
                'embeds' => [],
            ]);
        };
        // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filter of WordPress core.
        add_filter('wp_mail', $enter, PHP_INT_MIN);
        add_filter('wp_mail', $leave, PHP_INT_MAX);
        // phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        return static function () use ($enter, $leave): void {
            remove_filter('wp_mail', $enter, PHP_INT_MIN);
            remove_filter('wp_mail', $leave, PHP_INT_MAX);
        };
    }

    /**
     * Takes the headers for the own use of the plugin out of the mailer. The one of send() leads to the attachments and
     * embedded images, which exist only in memory while wp_mail() accepts nothing but file paths. If other plugins have already
     * finished the content, it goes out as it was stored, so a template is not added twice.
     */
    public static function attach($mailer): void
    {
        foreach ($mailer->getCustomHeaders() as [$header, $value]) {
            if (strcasecmp($header, Shop::HEADER) === 0) {
                self::remove_header($mailer, $header, $value);
                if ($mailer instanceof Mailer) {
                    $mailer->s_edv_mail_order = absint($value);
                }
                continue;
            }
            if (strcasecmp($header, self::HEADER) !== 0) {
                continue;
            }
            self::remove_header($mailer, $header, $value);
            $files = self::$in_flight[trim($value)] ?? null;
            if ($files === null) {
                continue;
            }
            if ($files['finished'] !== []) {
                $mailer->clearAttachments();
                $mailer->Subject = $files['finished']['subject'];
                $mailer->Body = $files['finished']['message'];
                $mailer->isHTML($files['finished']['html']);
                $plain_part = $files['finished']['html'] && ($files['plain_part'] || $mailer->AltBody !== '');
                $mailer->AltBody = $plain_part ? $mailer->html2text($mailer->Body) : '';
            } elseif ($files['plain_part'] && $mailer->AltBody === '') {
                $mailer->AltBody = $mailer->html2text($mailer->Body);
            }
            self::add_files($mailer, $files);
            if ($mailer instanceof Mailer) {
                $mailer->s_edv_mail_incomplete = $files['missing'];
            }
        }
    }

    /**
     * Adds the stored attachments and embedded images to a mailer, which may also be one of another plugin.
     */
    private static function add_files($mailer, array $data): void
    {
        foreach ($data['attachments'] as $file) {
            $mailer->addStringAttachment(
                (string) base64_decode($file['data'], true),
                $file['name'],
                Mailer::ENCODING_BASE64,
                $file['type'] ?? '',
            );
        }
        foreach ($data['embeds'] as $file) {
            $mailer->addStringEmbeddedImage(
                (string) base64_decode($file['data'], true),
                $file['key'],
                $file['name'],
                Mailer::ENCODING_BASE64,
                $file['type'] ?? '',
            );
        }
    }

    /**
     * Removes a header with exactly this value from the mailer, also in versions of PHPMailer that can only delete all
     * headers at once.
     */
    public static function remove_header($mailer, string $name, string $value): void
    {
        if (method_exists($mailer, 'clearCustomHeader')) {
            $mailer->clearCustomHeader($name, $value);
            return;
        }
        $headers = $mailer->getCustomHeaders();
        $mailer->clearCustomHeaders();
        foreach ($headers as [$header, $content]) {
            if (strcasecmp($header, $name) !== 0 || $content !== $value) {
                $mailer->addCustomHeader($header, $content);
            }
        }
    }
}
