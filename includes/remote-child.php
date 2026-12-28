<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Answers a MainWP dashboard on this website, once the administrator has allowed it in the options.
 *
 * It can read the state, start a test email and set the storage time and the WordPress notifications. Access data, recipients and the
 * content of emails never leave the website this way.
 */
final class RemoteChild
{
    public const REQUEST = 's_edv_mail_request';
    public const ANSWER = 's_edv_mail_answer';

    /**
     * Connects the commands with MainWP Child, which calls the filter only after it has checked the signature of the dashboard.
     */
    public static function register(): void
    {
        add_filter('mainwp_child_extra_execution', [self::class, 'respond'], 10, 2);
    }

    /**
     * The options a dashboard may set: how long the log is kept and which WordPress emails are turned off.
     */
    public static function options(): array
    {
        return array_merge(['retention'], Settings::MUTED);
    }

    /**
     * Adds the answer to the one of MainWP Child. Requests for others pass through unchanged.
     */
    public static function respond($information, $post = [])
    {
        $raw = is_array($post) ? wp_unslash($post)[self::REQUEST] ?? null : null;
        if ($raw === null) {
            return $information;
        }
        $request = is_string($raw) && strlen($raw) < 10000 ? json_decode($raw, true, 4) : null;
        return [self::ANSWER => self::answer(is_array($request) ? $request : [])] +
            (is_array($information) ? $information : []);
    }

    /**
     * Executes one command and returns its result. Every answer names a state: ok, locked, invalid or changed.
     */
    private static function answer(array $request): array
    {
        if (!Settings::get()['mainwp']) {
            return ['state' => 'locked'];
        }
        return match ($request['command'] ?? '') {
            'status' => ['state' => 'ok'] + self::status(),
            'test' => self::test(is_string($request['id'] ?? null) ? $request['id'] : ''),
            'preview' => self::preview(is_array($request['options'] ?? null) ? $request['options'] : []),
            'options' => self::set(
                is_array($request['options'] ?? null) ? $request['options'] : [],
                is_int($request['confirmed'] ?? null) ? $request['confirmed'] : 0,
            ),
            default => ['state' => 'invalid'],
        };
    }

    /**
     * State of the sending in numbers, without addresses or subjects. Names it if the database gave no numbers.
     */
    private static function status(): array
    {
        $totals = Reports::totals(7);
        return [
            'version' => VERSION,
            'active' => Settings::enabled(),
            'copy' => SiteCopy::held(),
            'marked' => SiteCopy::state() === 'copy',
            'uncounted' => $totals === null,
            'sent' => $totals['accepted'] ?? 0,
            'failed' => $totals['failed'] ?? 0,
            'unclear' => $totals['unclear'] ?? 0,
            'waiting' => Queue::waiting(),
            'problems' => count(Health::problems()),
            'last' => Log::last_accepted(),
        ];
    }

    /**
     * Sends a test email to the administrator of this website. MainWP repeats a request after a connection error,
     * so the result of a known request is only returned again.
     */
    private static function test(string $id): array
    {
        if (!wp_is_uuid($id, 4)) {
            return ['state' => 'invalid'];
        }
        $key = 's_edv_mail_remote_' . md5($id);
        $known = get_transient($key);
        if (is_array($known)) {
            return $known;
        }
        $to = (string) get_option('admin_email');
        $answer =
            ['state' => 'ok', 'accepted' => TestMail::obstacle($to) === '' && TestMail::send($to)['sent']] +
            self::status();
        set_transient($key, $answer, HOUR_IN_SECONDS);
        return $answer;
    }

    /**
     * Number of waiting emails the options of the dashboard would delete. Changes nothing.
     */
    private static function preview(array $options): array
    {
        $days = (int) ($options['retention'] ?? 0);
        $lost = in_array($days, Settings::RETENTION, true) ? Queue::lost_with($days) : -1;
        return $lost < 0 ? ['state' => 'invalid'] : ['state' => 'ok', 'lost' => $lost];
    }

    /**
     * Stores the options the dashboard sent. All others stay as they are. If a shorter storage time would delete waiting
     * emails, nothing changes unless their exact number was confirmed.
     */
    private static function set(array $options, int $confirmed): array
    {
        $preview = self::preview($options);
        if ($preview['state'] !== 'ok') {
            return $preview;
        }
        if ($preview['lost'] > 0 && $preview['lost'] !== $confirmed) {
            return ['state' => 'changed', 'lost' => $preview['lost']] + self::status();
        }
        $errors = Settings::save_options(
            array_intersect_key($options, array_flip(self::options())) + ['retention_confirmed' => $confirmed] +
                Settings::get(),
        );
        return ['state' => $errors === [] ? 'ok' : 'invalid'] + self::status();
    }
}
